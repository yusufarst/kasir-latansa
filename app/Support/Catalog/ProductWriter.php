<?php

namespace App\Support\Catalog;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductPack;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
use App\Support\NumberingFence;
use App\Support\OptimisticLock;
use App\Support\Permissions;
use App\Support\Tx;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and updates products (PF-SAVE, BR-19–BR-21, R6). Runs inside the caller's transaction:
 * barcode and code rules, price permission, audit with old and new price, photo reference changes
 * and the catalog version bump.
 */
final class ProductWriter
{
    /** BR-19: 1–64 printable ASCII characters, no outer spaces (stored as scanned after trimming). */
    public const BARCODE_PATTERN = '/^[\x21-\x7E](?:[\x20-\x7E]{0,62}[\x21-\x7E])?$/';

    /**
     * The unit's decimal flag, read FOR SHARE inside the transaction: a flag change (UnitController
     * locks the unit FOR UPDATE) waits, so a whole-number unit never gets a fractional minimum stock.
     */
    private static function guardUnit(int $unitId, int $minStockMilli): void
    {
        $unit = DB::selectOne('SELECT allows_decimal FROM units WHERE id = ? FOR SHARE', [$unitId]);
        if ($unit !== null && ! $unit->allows_decimal && $minStockMilli % 1000 !== 0) {
            throw ValidationException::withMessages(['min_stock_milli' => 'Satuan ini tidak memakai desimal.']);
        }
    }

    /**
     * `$bump = false` leaves the catalog version to the caller, which bumps it last (step f of the lock
     * order, docs/03 §5) after locks of an earlier step, as quick registration does (C-16).
     *
     * @param  array{name: string, code: ?string, category_id: ?int, unit_id: int, price: ?int, min_stock_milli: int,
     *               track_stock: bool, is_sellable: bool, barcodes: list<string>, photo_sha256: ?string, remove_photo: bool,
     *               packs?: list<array{id: ?int, name: string, factor: int, barcode: ?string}>}  $data  `packs` absent leaves the packs alone
     */
    public static function create(User $user, array $data, bool $bump = true): Product
    {
        self::guardPrice($user, $data['price'] ?? null, 0);
        self::guardUnit((int) $data['unit_id'], (int) $data['min_stock_milli']);
        $code = $data['code'] ?? null;
        $code = $code === null || $code === '' ? self::nextCode() : $code;
        self::guardCode($code, null);
        $barcodes = self::guardBarcodes($data['barcodes'], null);

        $product = self::persist(fn () => Product::query()->create([
            'code' => $code,
            'name' => $data['name'],
            'category_id' => $data['category_id'],
            'unit_id' => $data['unit_id'],
            'price' => $data['price'] ?? 0,
            'min_stock_milli' => $data['min_stock_milli'],
            'track_stock' => $data['track_stock'],
            'is_sellable' => $data['is_sellable'],
            'photo_sha256' => $data['photo_sha256'],
            'created_by' => $user->id,
        ]));
        foreach ($barcodes as $barcode) {
            self::persist(fn () => ProductBarcode::query()->create(['product_id' => $product->id, 'code' => $barcode, 'created_by' => $user->id]), $barcode);
        }
        if (array_key_exists('packs', $data)) {
            self::syncPacks($user, $product, $data['packs'], $barcodes);
        }

        Audit::record('product.created', $product, [
            'code' => $product->code, 'name' => $product->name, 'price' => $product->price, 'barcodes' => $barcodes,
        ], $product->code);
        if ($product->photo_sha256) {
            Audit::record('product.photo_set', $product, [], $product->code);
        }
        if ($bump) {
            CatalogVersion::bump();
        }

        return $product;
    }

    /**
     * Adds one barcode, or a pack's barcode, to a product the caller holds FOR NO KEY UPDATE (BR-19;
     * quick registration "attach"). The barcode may be neither another barcode nor another product's code;
     * a concurrent duplicate loses on the unique index with the same BARCODE_TAKEN. No version bump and no
     * catalog bump here: the caller does both, last.
     */
    public static function attachBarcode(User $user, Product $locked, string $barcode, ?int $packId = null): void
    {
        self::guardBarcodes([$barcode], $locked->id);
        self::persist(fn () => ProductBarcode::query()->create([
            'product_id' => $locked->id, 'pack_id' => $packId, 'code' => $barcode, 'created_by' => $user->id,
        ]), $barcode);
        Audit::record('product.barcode_added', $locked, ['code' => $barcode, 'pack_id' => $packId], $locked->code);
    }

    /** @param  array<string, mixed>  $data  as create, plus version */
    public static function update(User $user, Product $product, array $data, int $version): Product
    {
        $locked = OptimisticLock::check($product, $version);
        $priceGiven = array_key_exists('price', $data) && $data['price'] !== null;
        self::guardPrice($user, $priceGiven ? $data['price'] : null, $locked->price);
        self::guardUnit((int) $data['unit_id'], (int) $data['min_stock_milli']);
        if ((int) $data['unit_id'] !== (int) $locked->unit_id) {
            // KASIR-GAP-003 (docs/03 products.unit_id): FOR UPDATE conflicts with the FOR KEY SHARE that every new
            // movement, sale, document or count line takes on the product through its foreign key, so the check
            // below sees each one that committed first and any later one waits for this transaction.
            DB::select('SELECT 1 FROM products WHERE id = ? FOR UPDATE', [$locked->id]);
            if (self::unitLocked($locked->id)) {
                throw ValidationException::withMessages(['unit_id' => 'Satuan tidak bisa diubah setelah ada transaksi.']);
            }
        }
        if ($locked->track_stock && ! $data['track_stock'] && self::holdsStock($locked->id)) {
            // KASIR-GAP-014: switching tracking off would hide a balance from the ledger and the stock value.
            throw ValidationException::withMessages(['track_stock' => self::HOLDS_STOCK]);
        }
        $code = ($data['code'] ?? '') === '' ? $locked->code : $data['code'];
        self::guardCode($code, $locked->id);
        $barcodes = self::guardBarcodes($data['barcodes'], $locked->id);

        $before = $locked->only(['code', 'name', 'category_id', 'unit_id', 'min_stock_milli', 'track_stock', 'is_sellable']);
        $oldPrice = $locked->price;
        $oldPhoto = $locked->photo_sha256;
        $photo = $data['photo_sha256'] ?? null;
        $newPhoto = $photo ?? ($data['remove_photo'] ? null : $oldPhoto);

        $locked->forceFill([
            'code' => $code,
            'name' => $data['name'],
            'category_id' => $data['category_id'],
            'unit_id' => $data['unit_id'],
            'price' => $priceGiven ? $data['price'] : $oldPrice,
            'min_stock_milli' => $data['min_stock_milli'],
            'track_stock' => $data['track_stock'],
            'is_sellable' => $data['is_sellable'],
            'photo_sha256' => $newPhoto,
            'updated_by' => $user->id,
        ]);
        self::persist(fn () => $locked->save());

        $changes = [];
        foreach ($before as $field => $old) {
            if ($old !== $locked->{$field}) {
                $changes[$field] = [$old, $locked->{$field}];
            }
        }
        if ($changes !== []) {
            Audit::record('product.updated', $locked, $changes, $locked->code);
        }
        if ($oldPrice !== $locked->price) {
            Audit::record('product.price_changed', $locked, ['old' => $oldPrice, 'new' => $locked->price], $locked->code);
        }

        // Pack barcodes belong to their pack and are synced with the packs below, never with this list.
        $existing = $locked->barcodes()->whereNull('pack_id')->pluck('code')->all();
        foreach (array_diff($existing, $barcodes) as $removed) {
            ProductBarcode::query()->where('product_id', $locked->id)->whereNull('pack_id')->where('code', $removed)->delete();
            Audit::record('product.barcode_removed', $locked, ['code' => $removed], $locked->code);
        }
        foreach (array_diff($barcodes, $existing) as $added) {
            self::persist(fn () => ProductBarcode::query()->create(['product_id' => $locked->id, 'code' => $added, 'created_by' => $user->id]), $added);
            Audit::record('product.barcode_added', $locked, ['code' => $added], $locked->code);
        }

        if (array_key_exists('packs', $data)) {
            self::syncPacks($user, $locked, $data['packs'], $barcodes);
        }

        if ($newPhoto !== $oldPhoto) {
            Audit::record($newPhoto ? 'product.photo_set' : 'product.photo_removed', $locked, [], $locked->code);
            DB::afterCommit(fn () => ProductPhotos::release($oldPhoto));
        }
        CatalogVersion::bump();

        return $locked;
    }

    /** The unit is fixed once the product has a stock movement, a sale line, a stock document line or a count line. */
    public static function unitLocked(int $productId): bool
    {
        foreach (['stock_movements', 'sale_lines', 'stock_document_lines', 'stock_count_lines'] as $table) {
            if (DB::table($table)->where('product_id', $productId)->exists()) {
                return true;
            }
        }

        return false;
    }

    public const HOLDS_STOCK = 'Produk ini masih punya stok. Koreksi stoknya ke 0 lewat Hitung stok dulu.';

    /**
     * A balance that is not zero in any outlet (quantity or value). Takes the product FOR UPDATE first: that conflicts
     * with the FOR KEY SHARE a new stock movement takes on the product through its foreign key, so the check sees
     * every movement that committed before it and a later one waits for the caller's transaction.
     */
    public static function holdsStock(int $productId): bool
    {
        DB::select('SELECT 1 FROM products WHERE id = ? FOR UPDATE', [$productId]);

        return DB::table('stock_balances')->where('product_id', $productId)
            ->where(fn ($q) => $q->where('qty_milli', '!=', 0)->orWhere('value', '!=', 0))->exists();
    }

    public static function toggle(User $user, Product $product): Product
    {
        $locked = Product::query()->whereKey($product->id)->lock('for no key update')->firstOrFail();
        if ($locked->is_active && $locked->track_stock && self::holdsStock($locked->id)) {
            // KASIR-GAP-014: an inactive product drops out of the stock list and value; correct it to 0 first.
            throw ValidationException::withMessages(['product' => self::HOLDS_STOCK]);
        }
        $locked->forceFill(['is_active' => ! $locked->is_active, 'updated_by' => $user->id, 'version' => $locked->version + 1])->save();
        Audit::record($locked->is_active ? 'product.activated' : 'product.deactivated', $locked, [], $locked->code);
        CatalogVersion::bump();

        return $locked;
    }

    /** Packs per product (CAP-09): enough for a dus, a lusin and a karton. */
    public const MAX_PACKS = 5;

    /**
     * Saves the pack section of the product form (PF-PACK, BR-02, BR-19) in the product's transaction.
     *
     * Packs are matched by id. Documents keep a snapshot of the pack name and factor, so a rename is always safe.
     * The factor of a pack that any stock document line references is locked: changing it would silently change
     * the meaning of open drafts and of "= n pcs" on history. Removing a pack deactivates it, used or not (the row
     * stays, docs/09 §2.1; its barcodes are released). Adding a name that an inactive pack already has reactivates
     * that pack (a used one only with the same factor); renaming an active pack to it releases the inactive pack's
     * name. Removals run first so a name can be re-added.
     *
     * @param  list<array{id: ?int, name: string, factor: int, barcode: ?string}>  $packs
     * @param  list<string>  $plainBarcodes  the product's own barcodes of this save
     */
    private static function syncPacks(User $user, Product $product, array $packs, array $plainBarcodes): void
    {
        $existing = ProductPack::query()->where('product_id', $product->id)->lockForUpdate()->orderBy('id')->get()->keyBy('id');
        $used = DB::table('stock_document_lines')->whereIn('pack_id', $existing->keys()->all())->distinct()->pluck('pack_id')->flip();

        $names = [];
        $codes = $plainBarcodes;
        foreach ($packs as $i => $row) {
            $key = mb_strtolower($row['name']);
            if (isset($names[$key])) {
                throw ValidationException::withMessages(["packs.$i.name" => 'Nama kemasan ini sudah ada di daftar.']);
            }
            $names[$key] = true;
            if (($row['barcode'] ?? null) !== null && in_array($row['barcode'], $codes, true)) {
                throw ValidationException::withMessages(["packs.$i.barcode" => 'Barcode ini sudah ada di daftar.']);
            }
            $codes[] = $row['barcode'] ?? null;
        }

        $kept = collect($packs)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        foreach ($existing as $pack) {
            if (! $pack->is_active || in_array($pack->id, $kept, true)) {
                continue;
            }
            ProductBarcode::query()->where('pack_id', $pack->id)->delete();
            // A pack is a business record (docs/09 §2.1, KASIR-DEF-007): removing it always deactivates it.
            $pack->forceFill(['is_active' => false])->save();
            Audit::record('product.pack_removed', $product, ['name' => $pack->name, 'factor_milli' => $pack->factor_milli, 'deactivated' => true, 'used' => $used->has($pack->id)], $product->code);
        }

        foreach ($packs as $i => $row) {
            $factor = $row['factor'] * 1000;
            $pack = isset($row['id']) ? $existing->get((int) $row['id']) : null;
            if (isset($row['id']) && ($pack === null || ! $pack->is_active)) {
                throw ValidationException::withMessages(["packs.$i.name" => 'Kemasan ini sudah tidak ada. Muat ulang halaman.']);
            }
            $sameName = $existing->first(fn (ProductPack $k) => $k->id !== $pack?->id && mb_strtolower($k->name) === mb_strtolower($row['name']));
            if ($sameName !== null && ! $sameName->is_active && $pack !== null) {
                // An active pack takes the name of a removed one: the removed row stays (documents keep their own
                // snapshot of the name) and gives the name up.
                $sameName->forceFill(['name' => '#'.$sameName->id])->save();
                Audit::record('product.pack_updated', $product, ['name' => [$row['name'], $sameName->name], 'pack' => $sameName->name, 'released' => true], $product->code);
                $sameName = null;
            }
            if ($sameName !== null && ($sameName->is_active || $pack !== null)) {
                throw ValidationException::withMessages(["packs.$i.name" => 'Nama kemasan ini sudah dipakai kemasan lain.']);
            }
            if ($pack === null && $sameName !== null) {
                $pack = $sameName; // an inactive pack of the same name comes back
                $pack->forceFill(['is_active' => true]);
                Audit::record('product.pack_added', $product, ['name' => $pack->name, 'factor_milli' => $pack->factor_milli, 'reactivated' => true], $product->code);
            }

            if ($pack === null) {
                $pack = self::persistPack(fn () => ProductPack::query()->create(['product_id' => $product->id, 'name' => $row['name'], 'factor_milli' => $factor]), $i);
                Audit::record('product.pack_added', $product, ['name' => $pack->name, 'factor_milli' => $factor], $product->code);
            } else {
                if ((int) $pack->factor_milli !== $factor && $used->has($pack->id)) {
                    throw ValidationException::withMessages(["packs.$i.factor" => "Isi kemasan {$pack->name} tidak bisa diubah karena sudah dipakai dokumen stok. Hapus kemasan ini lalu buat yang baru."]);
                }
                $changes = [];
                foreach (['name' => $row['name'], 'factor_milli' => $factor] as $field => $new) {
                    if ($pack->{$field} !== $new) {
                        $changes[$field] = [$pack->{$field}, $new];
                        $pack->{$field} = $new;
                    }
                }
                self::persistPack(fn () => $pack->save(), $i);
                if ($changes !== []) {
                    Audit::record('product.pack_updated', $product, $changes + ['pack' => $pack->name], $product->code);
                }
            }
            self::syncPackBarcode($user, $product, $pack, $row['barcode'] ?? null, $i);
        }
    }

    /** The pack barcode of the form is the pack's first barcode; others added elsewhere (quick registration) stay. BR-19. */
    private static function syncPackBarcode(User $user, Product $product, ProductPack $pack, ?string $barcode, int $i): void
    {
        $current = ProductBarcode::query()->where('pack_id', $pack->id)->orderBy('id')->first();
        if ($current?->code === $barcode) {
            return;
        }
        if ($barcode !== null) {
            $field = "packs.$i.barcode";
            if (! preg_match(self::BARCODE_PATTERN, $barcode)) {
                throw ValidationException::withMessages([$field => 'Barcode 1–64 karakter tanpa spasi di awal atau akhir.']);
            }
            $owner = ProductBarcode::query()->join('products', 'products.id', '=', 'product_barcodes.product_id')
                ->where('product_barcodes.code', $barcode)->where(fn ($q) => $q->whereNull('product_barcodes.pack_id')->orWhere('product_barcodes.pack_id', '<>', $pack->id))
                ->value('products.name') ?? Product::query()->whereRaw('lower(code) = lower(?)', [$barcode])->value('name');
            if ($owner !== null) {
                throw new ApiError('BARCODE_TAKEN', ['produk' => $owner], fields: [$field => ApiError::message('BARCODE_TAKEN', ['produk' => $owner])]);
            }
        }
        if ($current !== null) {
            $current->delete();
            Audit::record('product.barcode_removed', $product, ['code' => $current->code, 'pack_id' => $pack->id], $product->code);
        }
        if ($barcode !== null) {
            self::persist(fn () => ProductBarcode::query()->create(['product_id' => $product->id, 'pack_id' => $pack->id, 'code' => $barcode, 'created_by' => $user->id]), $barcode);
            Audit::record('product.barcode_added', $product, ['code' => $barcode, 'pack_id' => $pack->id], $product->code);
        }
    }

    /** A name taken by a concurrent save loses on the unique index with the same field error. */
    private static function persistPack(\Closure $write, int $i): mixed
    {
        try {
            return Tx::run($write);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(["packs.$i.name" => 'Nama kemasan ini sudah dipakai kemasan lain.']);
        }
    }

    /** 'P' + 6 digits from product_code_seq, skipping a code someone typed by hand (BR-19); every value drawn is registered (docs/09 §8). */
    public static function nextCode(): string
    {
        Numbering::assertOpen();
        NumberingFence::enter();
        do {
            $n = (int) DB::selectOne("SELECT nextval('product_code_seq') AS n")->n;
            IssuanceRegister::productCode($n);
            $code = 'P'.str_pad((string) $n, 6, '0', STR_PAD_LEFT);
        } while (Product::query()->whereRaw('lower(code) = lower(?)', [$code])->exists());

        return $code;
    }

    /** R6: price fields need products.price; without it a create keeps 0 and an update keeps the price. */
    private static function guardPrice(User $user, ?int $price, int $current): void
    {
        if ($price !== null && $price !== $current && ! Permissions::has($user, 'products.price')) {
            throw new ApiError('FORBIDDEN');
        }
    }

    private static function guardCode(string $code, ?int $productId): void
    {
        $taken = Product::query()->whereRaw('lower(code) = lower(?)', [$code])->when($productId, fn ($q) => $q->whereKeyNot($productId))->value('name');
        if ($taken !== null) {
            throw ValidationException::withMessages(['code' => "Kode sudah dipakai oleh {$taken}."]);
        }
        $barcodeOf = ProductBarcode::query()->join('products', 'products.id', '=', 'product_barcodes.product_id')
            ->whereRaw('lower(product_barcodes.code) = lower(?)', [$code])
            ->when($productId, fn ($q) => $q->where('product_barcodes.product_id', '<>', $productId))
            ->value('products.name');
        if ($barcodeOf !== null) {
            throw ValidationException::withMessages(['code' => "Kode ini dipakai sebagai barcode {$barcodeOf}."]);
        }
    }

    /**
     * @param  list<string>  $barcodes  trimmed by the caller
     * @return list<string>
     */
    private static function guardBarcodes(array $barcodes, ?int $productId): array
    {
        $fields = [];
        $seen = [];
        foreach ($barcodes as $i => $barcode) {
            if (! preg_match(self::BARCODE_PATTERN, $barcode)) {
                $fields["barcodes.$i"] = 'Barcode 1–64 karakter tanpa spasi di awal atau akhir.';
            } elseif (isset($seen[$barcode])) {
                $fields["barcodes.$i"] = 'Barcode ini sudah ada di daftar.';
            }
            $seen[$barcode] = true;
        }
        if ($fields !== []) {
            throw ValidationException::withMessages($fields);
        }

        foreach ($barcodes as $i => $barcode) {
            $owner = ProductBarcode::query()->join('products', 'products.id', '=', 'product_barcodes.product_id')
                ->where('product_barcodes.code', $barcode)
                ->when($productId, fn ($q) => $q->where('product_barcodes.product_id', '<>', $productId))
                ->value('products.name');
            $owner ??= Product::query()->whereRaw('lower(code) = lower(?)', [$barcode])
                ->when($productId, fn ($q) => $q->whereKeyNot($productId))->value('name');
            if ($owner !== null) {
                throw self::taken($i, $owner);
            }
        }

        return array_values($barcodes);
    }

    private static function taken(int|string $index, string $product): ApiError
    {
        return new ApiError('BARCODE_TAKEN', ['produk' => $product], fields: ["barcodes.$index" => ApiError::message('BARCODE_TAKEN', ['produk' => $product])]);
    }

    /** Maps a unique-index race (two saves at once) to the same field errors. */
    private static function persist(\Closure $write, ?string $barcode = null): mixed
    {
        try {
            return Tx::run($write);
        } catch (UniqueConstraintViolationException $e) {
            if ($barcode !== null || str_contains($e->getMessage(), 'product_barcodes')) {
                $owner = ProductBarcode::query()->where('code', $barcode)->first()?->product?->name ?? 'produk lain';

                throw new ApiError('BARCODE_TAKEN', ['produk' => $owner], fields: ['barcodes' => ApiError::message('BARCODE_TAKEN', ['produk' => $owner])]);
            }
            throw ValidationException::withMessages(['code' => 'Kode sudah dipakai produk lain.']);
        }
    }
}
