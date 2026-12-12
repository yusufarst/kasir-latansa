<?php

namespace App\Support\Catalog;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Approvals\Approvals;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\Numbering;
use App\Support\Permissions;
use App\Support\Qty;
use App\Support\Stock\CountPosting;
use App\Support\Stock\StockCount;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quick registration, commit C-16 (CAP-11, BR-19, BR-32, R6, docs/03 §5): an unknown barcode is registered
 * where it is scanned, attached to an existing product, or an unpriced product gets its price.
 *
 *  - `new`: product, barcode and optionally a price. On the Kasir screen (`pos`) the price and *Jumlah di
 *    toko sekarang* are required and one commit also posts the opening count, an SO document with one line
 *    (system 0, counted = that quantity), so the sale that follows keeps the ledger complete (BR-13) and
 *    never drives the balance negative (BR-14). From Terima and Hitung the price is optional.
 *  - `attach`: the barcode joins an existing product, or one of its packs (a scan then adds the pack factor).
 *  - `price`: the missing selling price of a sellable product (Kasir screen only).
 *
 * Authorization: Admin Operasional and Owner directly (products.manage for new and attach, products.price for
 * a price or the price of a new product); a holder of pos.sell, i.e. a Kasir, through a single-use
 * `products.quick_register` approval bound to mode, code, product, pack, name, unit, price and opening quantity. Lock order: the existing product
 * FOR NO KEY UPDATE (b2), its new balance (c), the approval token (d), the SO number (e), the catalog version
 * (f). A rejected request rolls everything back, so a token is only spent by a commit that succeeds.
 */
final class QuickRegistration
{
    public const ACTION = 'products.quick-store';

    public const APPROVAL = 'products.quick_register';

    public const MODES = ['new', 'attach', 'price'];

    /** The screen the request comes from: it decides the price rule, the opening count and the needed permission. */
    public const CONTEXTS = ['pos' => 'pos.sell', 'receive' => 'stock.receive', 'count' => 'stock.count'];

    public const MAX_PRICE = Money::MAX;

    /**
     * @param  array{client_uuid: string, mode: string, context: string, code: string, product_id: ?int, pack_id: ?int, name: ?string, unit_id: ?int,
     *               category_id: ?int, price: ?int, opening_qty_milli: ?int, approval_token: ?string}  $in
     */
    public static function commit(User $user, Outlet $outlet, array $in): CommitResult
    {
        $mode = $in['mode'];
        $context = $in['context'];
        $price = $in['price'] ?? null;
        $token = $in['approval_token'] ?? null;

        if (! Permissions::has($user, self::CONTEXTS[$context])) {
            throw new ApiError('FORBIDDEN');
        }
        $needsToken = ! self::direct($user, $mode, $price);
        if ($needsToken && ! Permissions::allows($user, 'approval:'.self::APPROVAL)) {
            throw new ApiError('FORBIDDEN');
        }
        self::checkShape($in);

        $payload = [
            'outlet_id' => $outlet->id, 'mode' => $mode, 'context' => $context, 'code' => $in['code'], 'product_id' => $in['product_id'] ?? null,
            'pack_id' => $in['pack_id'] ?? null, 'name' => $in['name'] ?? null, 'unit_id' => $in['unit_id'] ?? null,
            'category_id' => $in['category_id'] ?? null, 'price' => $price, 'opening_qty_milli' => $in['opening_qty_milli'] ?? null,
        ];

        // A resubmitted key replays the recorded answer without these early answers (the barcode belongs to the
        // first attempt's own product by then, and its token is spent), so they run only while the key is new.
        // The key is read again after the barcode: a duplicate that sees the first attempt's product sees its
        // key too, because both commit together, and then replays instead of failing.
        $known = fn (): bool => DB::table('idempotency_keys')->where('key', $in['client_uuid'])->exists();
        if (! $known()) {
            $owner = $mode === 'price' ? null : self::barcodeOwner($in['code'], $mode === 'attach' ? (int) $in['product_id'] : null);
            if ($owner !== null && ! $known()) {
                throw new ApiError('BARCODE_TAKEN', ['produk' => $owner->name], ['product_id' => (int) $owner->id], ['code' => ApiError::message('BARCODE_TAKEN', ['produk' => $owner->name])]);
            }
            if ($owner === null && $needsToken && ($token === null || $token === '') && ! $known()) {
                throw new ApiError('APPROVAL_REQUIRED', [], ['action' => self::APPROVAL, 'approvers' => Approvals::approversFor(self::APPROVAL, $outlet, $user)]);
            }
        }
        $binds = self::approvalBinds($payload);

        return Commit::run($user, self::ACTION, $in['client_uuid'], $payload, function () use ($user, $outlet, $payload, $needsToken, $token, $binds): CommitResult {
            return match ($payload['mode']) {
                'new' => self::register($user, $outlet, $payload, $needsToken, $token, $binds),
                'attach' => self::attach($user, $outlet, $payload, $needsToken, $token, $binds),
                'price' => self::fillPrice($user, $outlet, $payload, $needsToken, $token, $binds),
            };
        }, $outlet->id);
    }

    /**
     * The binds of the products.quick_register approval: what the approver is shown and what is stored, for the
     * mode at hand (the fields another mode ignores are null), so a token backs exactly this price, quantity,
     * name, unit and pack.
     *
     * @param  array<string, mixed>  $p  the request payload
     * @return array<string, int|string|null>
     */
    public static function approvalBinds(array $p): array
    {
        $mode = $p['mode'];
        $new = $mode === 'new';

        return [
            'mode' => $mode,
            'code' => $p['code'],
            'product_id' => $new ? null : (int) $p['product_id'],
            'pack_id' => $mode === 'attach' && $p['pack_id'] !== null ? (int) $p['pack_id'] : null,
            'name' => $new ? $p['name'] : null,
            'unit_id' => $new && $p['unit_id'] !== null ? (int) $p['unit_id'] : null,
            'price' => $mode === 'attach' || $p['price'] === null ? null : (int) $p['price'],
            'opening_qty_milli' => $new && $p['opening_qty_milli'] !== null ? (int) $p['opening_qty_milli'] : null,
        ];
    }

    /**
     * The lists the SCR-QREG dialog needs on Kasir, Terima and Hitung (unit and optional category).
     *
     * @return array{units: list<array{id: int, code: string, name: string, allowsDecimal: bool}>, categories: list<array{id: int, name: string}>}
     */
    public static function options(): array
    {
        return [
            'units' => Unit::query()->orderBy('id')->get(['id', 'code', 'name', 'allows_decimal'])
                ->map(fn (Unit $u) => ['id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'allowsDecimal' => (bool) $u->allows_decimal])->all(),
            'categories' => Category::query()->where('is_active', true)->orderByRaw('lower(name)')->get(['id', 'name'])
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name])->all(),
        ];
    }

    /**
     * R6 and BR-32: whether the user's own permissions cover the request, so no approval is needed.
     * A new product with a price needs products.price as well as products.manage.
     */
    public static function direct(User $user, string $mode, ?int $price): bool
    {
        return match ($mode) {
            'new' => Permissions::has($user, 'products.manage') && ($price === null || $price === 0 || Permissions::has($user, 'products.price')),
            'attach' => Permissions::has($user, 'products.manage'),
            'price' => Permissions::has($user, 'products.price'),
            default => false,
        };
    }

    /** Field rules that depend on the mode and on the screen (CS-06: the client's choice of screen is checked, not trusted). */
    private static function checkShape(array $in): void
    {
        $errors = [];
        $mode = $in['mode'];
        $pos = $in['context'] === 'pos';
        if ($mode === 'price' && ! $pos) {
            $errors['mode'] = 'Isi harga hanya dari layar Kasir.';
        }
        if ($mode === 'new') {
            if (($in['name'] ?? null) === null || $in['name'] === '') {
                $errors['name'] = 'Nama produk wajib diisi.';
            }
            if (($in['unit_id'] ?? null) === null) {
                $errors['unit_id'] = 'Pilih satuan.';
            }
            if ($pos && (($in['price'] ?? 0) < 1)) {
                $errors['price'] = 'Harga jual wajib diisi.';
            }
            if ($pos && ($in['opening_qty_milli'] ?? 0) < 1000) {
                $errors['opening_qty_milli'] = 'Jumlah di toko minimal 1.';
            }
            if (! $pos && ($in['opening_qty_milli'] ?? null) !== null) {
                $errors['opening_qty_milli'] = 'Jumlah awal hanya dari layar Kasir.';
            }
        } else {
            if (($in['product_id'] ?? null) === null) {
                $errors['product_id'] = 'Pilih produk.';
            }
            if ($mode === 'price' && (($in['price'] ?? 0) < 1)) {
                $errors['price'] = 'Harga jual wajib diisi.';
            }
            if ($mode === 'attach' && ($in['price'] ?? null) !== null) {
                $errors['price'] = 'Harga tidak diubah di sini.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** BR-19 before the transaction, for a fast answer: the authoritative check runs again under the locks. */
    private static function barcodeOwner(string $code, ?int $exceptProductId): ?object
    {
        return DB::selectOne(
            'SELECT p.id, p.name FROM product_barcodes b JOIN products p ON p.id = b.product_id WHERE b.code = ? LIMIT 1',
            [$code],
        ) ?? DB::selectOne('SELECT id, name FROM products WHERE lower(code) = lower(?) AND id IS DISTINCT FROM ? LIMIT 1', [$code, $exceptProductId]);
    }

    /** @param  array<string, mixed>  $p */
    private static function register(User $user, Outlet $outlet, array $p, bool $needsToken, ?string $token, array $binds): CommitResult
    {
        Numbering::assertOpen();
        $pos = $p['context'] === 'pos';

        $unit = DB::selectOne('SELECT allows_decimal FROM units WHERE id = ? FOR SHARE', [$p['unit_id']]);
        if ($unit === null) {
            throw ValidationException::withMessages(['unit_id' => 'Pilih satuan.']);
        }
        $qty = $p['opening_qty_milli'];
        if ($pos && ($qty < 1000 || $qty > StockCount::MAX_QTY_MILLI || (! $unit->allows_decimal && ! Qty::isWhole($qty)))) {
            throw ValidationException::withMessages(['opening_qty_milli' => $qty < 1000 ? 'Jumlah di toko minimal 1.' : 'Jumlah tidak valid.']);
        }

        // The price is set below, under this commit's authorization, so ProductWriter's own R6 guard is not asked.
        $product = ProductWriter::create($user, [
            'name' => $p['name'], 'code' => null, 'category_id' => $p['category_id'], 'unit_id' => $p['unit_id'], 'price' => null,
            'min_stock_milli' => 0, 'track_stock' => true, 'is_sellable' => true, 'barcodes' => [$p['code']],
            'photo_sha256' => null, 'remove_photo' => false,
        ], bump: false);
        if (($p['price'] ?? 0) > 0) {
            DB::table('products')->where('id', $product->id)->update(['price' => $p['price'], 'updated_at' => now()]);
            Audit::record('product.price_changed', $product, ['old' => 0, 'new' => $p['price']], $product->code);
        }

        // (c) the new product's balance row at this outlet (C-16), then (d) the token.
        $balance = StockLedger::lock($outlet->id, [$product->id])[$product->id];
        $approverId = $needsToken ? Approvals::consume($token, self::APPROVAL, $binds, $user, $outlet->id) : null;

        // (e) the opening count of the Kasir screen (BR-32): one SO line, system 0, counted = Jumlah di toko sekarang.
        $number = null;
        if ($pos) {
            $number = Numbering::next($outlet->id, $outlet->code, 'SO', BusinessTime::date());
            CountPosting::post($outlet->id, $number, 'quick_register', $user->id, $product->id, $balance, $qty);
            Audit::record('stock_count.posted', null, [
                'number' => $number, 'lines' => 1, 'adjusted' => 1, 'source' => 'quick_register', 'product' => $product->code,
                'system_qty_milli' => 0, 'counted_qty_milli' => $qty,
            ], $number, $outlet->id, $user, $approverId);
        }
        Audit::record('product.quick_registered', $product, ['mode' => 'new', 'context' => $p['context'], 'code' => $p['code']], $product->code, $outlet->id, $user, $approverId);
        // (f)
        $version = CatalogVersion::bump();

        return new CommitResult([
            'mode' => 'new', 'product_id' => $product->id, 'product_code' => $product->code, 'name' => $product->name,
            'barcode' => $p['code'], 'price' => (int) ($p['price'] ?? 0), 'pack_id' => null, 'number' => $number, 'catalog_version' => $version,
        ], 'product', $product->id);
    }

    /** @param  array<string, mixed>  $p */
    private static function attach(User $user, Outlet $outlet, array $p, bool $needsToken, ?string $token, array $binds): CommitResult
    {
        $product = self::lockProduct((int) $p['product_id']);
        if (! $product->is_active) {
            throw ValidationException::withMessages(['product_id' => "{$product->name} nonaktif."]);
        }
        $packId = $p['pack_id'] ?? null;
        if ($packId !== null && ! DB::table('product_packs')->where('id', $packId)->where('product_id', $product->id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['pack_id' => 'Kemasan tidak valid.']);
        }

        ProductWriter::attachBarcode($user, $product, $p['code'], $packId);
        self::touch($product, $user);
        $approverId = $needsToken ? Approvals::consume($token, self::APPROVAL, $binds, $user, $outlet->id) : null;
        Audit::record('product.quick_registered', $product, ['mode' => 'attach', 'context' => $p['context'], 'code' => $p['code'], 'pack_id' => $packId], $product->code, $outlet->id, $user, $approverId);
        $version = CatalogVersion::bump();

        return new CommitResult([
            'mode' => 'attach', 'product_id' => $product->id, 'product_code' => $product->code, 'name' => $product->name,
            'barcode' => $p['code'], 'price' => $product->price, 'pack_id' => $packId, 'number' => null, 'catalog_version' => $version,
        ], 'product', $product->id);
    }

    /** @param  array<string, mixed>  $p */
    private static function fillPrice(User $user, Outlet $outlet, array $p, bool $needsToken, ?string $token, array $binds): CommitResult
    {
        $product = self::lockProduct((int) $p['product_id']);
        if (! $product->is_active || ! $product->is_sellable) {
            throw ValidationException::withMessages(['product_id' => $product->is_active ? "{$product->name} bukan barang jual." : "{$product->name} nonaktif."]);
        }
        // "Isi harga" fills a missing price: a price somebody set meanwhile is never overwritten here.
        if ($product->price > 0) {
            throw ValidationException::withMessages(['price' => "{$product->name} sudah punya harga jual."]);
        }

        $old = $product->price;
        $product->forceFill(['price' => $p['price']]);
        self::touch($product, $user);
        $approverId = $needsToken ? Approvals::consume($token, self::APPROVAL, $binds, $user, $outlet->id) : null;
        Audit::record('product.price_changed', $product, ['old' => $old, 'new' => $p['price']], $product->code, $outlet->id, $user, $approverId);
        Audit::record('product.quick_registered', $product, ['mode' => 'price', 'context' => $p['context'], 'code' => $p['code']], $product->code, $outlet->id, $user, $approverId);
        $version = CatalogVersion::bump();

        return new CommitResult([
            'mode' => 'price', 'product_id' => $product->id, 'product_code' => $product->code, 'name' => $product->name,
            'barcode' => null, 'price' => (int) $p['price'], 'pack_id' => null, 'number' => null, 'catalog_version' => $version,
        ], 'product', $product->id);
    }

    /** (b2) The product FOR NO KEY UPDATE: an edit of a master row (docs/03 §5 lock rules). */
    private static function lockProduct(int $id): Product
    {
        $product = Product::query()->whereKey($id)->lock('for no key update')->first();
        if ($product === null) {
            throw ValidationException::withMessages(['product_id' => 'Produk tidak ditemukan.']);
        }

        return $product;
    }

    /** Raises the version, so a product form loaded before this change refuses to save over it (STALE_VERSION). */
    private static function touch(Product $product, User $user): void
    {
        $product->forceFill(['version' => $product->version + 1, 'updated_by' => $user->id])->save();
    }
}
