<?php

namespace App\Support\Catalog;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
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
     * @param  array{name: string, code: ?string, category_id: ?int, unit_id: int, price: ?int, min_stock_milli: int,
     *               track_stock: bool, is_sellable: bool, barcodes: list<string>, photo_sha256: ?string, remove_photo: bool}  $data
     */
    public static function create(User $user, array $data): Product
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

        Audit::record('product.created', $product, [
            'code' => $product->code, 'name' => $product->name, 'price' => $product->price, 'barcodes' => $barcodes,
        ], $product->code);
        if ($product->photo_sha256) {
            Audit::record('product.photo_set', $product, [], $product->code);
        }
        CatalogVersion::bump();

        return $product;
    }

    /** @param  array<string, mixed>  $data  as create, plus version */
    public static function update(User $user, Product $product, array $data, int $version): Product
    {
        $locked = OptimisticLock::check($product, $version);
        $priceGiven = array_key_exists('price', $data) && $data['price'] !== null;
        self::guardPrice($user, $priceGiven ? $data['price'] : null, $locked->price);
        self::guardUnit((int) $data['unit_id'], (int) $data['min_stock_milli']);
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

        $existing = $locked->barcodes()->pluck('code')->all();
        foreach (array_diff($existing, $barcodes) as $removed) {
            ProductBarcode::query()->where('product_id', $locked->id)->where('code', $removed)->delete();
            Audit::record('product.barcode_removed', $locked, ['code' => $removed], $locked->code);
        }
        foreach (array_diff($barcodes, $existing) as $added) {
            self::persist(fn () => ProductBarcode::query()->create(['product_id' => $locked->id, 'code' => $added, 'created_by' => $user->id]), $added);
            Audit::record('product.barcode_added', $locked, ['code' => $added], $locked->code);
        }

        if ($newPhoto !== $oldPhoto) {
            Audit::record($newPhoto ? 'product.photo_set' : 'product.photo_removed', $locked, [], $locked->code);
            DB::afterCommit(fn () => ProductPhotos::release($oldPhoto));
        }
        CatalogVersion::bump();

        return $locked;
    }

    public static function toggle(User $user, Product $product): Product
    {
        $locked = Product::query()->whereKey($product->id)->lock('for no key update')->firstOrFail();
        $locked->forceFill(['is_active' => ! $locked->is_active, 'updated_by' => $user->id, 'version' => $locked->version + 1])->save();
        Audit::record($locked->is_active ? 'product.activated' : 'product.deactivated', $locked, [], $locked->code);
        CatalogVersion::bump();

        return $locked;
    }

    /** 'P' + 6 digits from product_code_seq, skipping a code someone typed by hand (BR-19); every value drawn is registered (docs/09 §8). */
    public static function nextCode(): string
    {
        Numbering::assertOpen();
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
