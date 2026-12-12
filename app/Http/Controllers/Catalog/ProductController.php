<?php

namespace App\Http\Controllers\Catalog;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Support\Catalog\ProductPhotos;
use App\Support\Catalog\ProductWriter;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Tx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-PRODUCTS and SCR-PRODUCT-FORM (PROD-*, PF-*). The list sorts and filters on the server with a
 * whitelist and numbers rows from the page offset (COMMON-STANDARD §5.4, FT-LIST-01); "Muat lebih banyak"
 * asks the same route for JSON. Stock figures are the current outlet's (R1).
 */
class ProductController
{
    public const PER_PAGE = 25;

    private const SORTS = ['name', 'price', 'stock'];

    public function index(Request $request, OutletContext $outlet): Response|JsonResponse|RedirectResponse
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 64);
        $page = max(1, (int) $request->query('page', 1));
        $sort = in_array($request->query('sort'), self::SORTS, true) ? (string) $request->query('sort') : 'name';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $filters = [
            'category' => is_numeric($request->query('category')) ? (int) $request->query('category') : null,
            'status' => in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : null,
            'noprice' => $request->boolean('noprice'),
            'nophoto' => $request->boolean('nophoto'),
            // Beranda queues (HOME-ATTN-UNPRICED, HOME-OPS-NOPHOTO) count sellable products only.
            'sellable' => $request->boolean('sellable'),
        ];

        // A scan or an exact code opens the product (PROD-SEARCH, IS-07: barcode first, then product code).
        $scanMiss = null;
        if ($q !== '' && $page === 1 && ! $request->wantsJson()) {
            $exact = ProductBarcode::query()->where('code', $q)->value('product_id')
                ?? Product::query()->whereRaw('lower(code) = lower(?)', [$q])->value('id');
            if ($exact !== null && Permissions::has($request->user(), 'products.manage')) {
                return redirect()->route('products.edit', $exact);
            }
            if ($exact === null && $request->boolean('scan')) {
                $scanMiss = $q;
            }
        }

        $query = Product::query()
            ->with(['category:id,name', 'unit:id,code,allows_decimal'])
            ->leftJoin('stock_balances as sb', fn ($j) => $j->on('sb.product_id', '=', 'products.id')->where('sb.outlet_id', '=', $outlet->id()))
            ->select('products.*', DB::raw('coalesce(sb.qty_milli, 0) as stock_milli'))
            ->when($q !== '', fn (Builder $b) => $b->where(fn (Builder $w) => $w
                ->whereRaw('lower(products.name) like lower(?)', [self::like($q)])
                ->orWhereRaw('lower(products.code) like lower(?)', [self::like($q)])
                ->orWhereExists(fn ($e) => $e->from('product_barcodes')->whereColumn('product_barcodes.product_id', 'products.id')->where('product_barcodes.code', $q))))
            ->when($filters['category'], fn (Builder $b, int $id) => $b->where('products.category_id', $id))
            ->when($filters['status'] === 'active', fn (Builder $b) => $b->where('products.is_active', true))
            ->when($filters['status'] === 'inactive', fn (Builder $b) => $b->where('products.is_active', false))
            ->when($filters['noprice'], fn (Builder $b) => $b->where('products.price', 0))
            ->when($filters['nophoto'], fn (Builder $b) => $b->whereNull('products.photo_sha256'))
            ->when($filters['sellable'], fn (Builder $b) => $b->where('products.is_sellable', true));

        $total = (clone $query)->toBase()->getCountForPagination();
        match ($sort) {
            'price' => $query->orderBy('products.price', $dir),
            'stock' => $query->orderBy('stock_milli', $dir),
            default => $query->orderByRaw('lower(products.name) '.$dir),
        };
        $rows = $query->orderBy('products.id')->forPage($page, self::PER_PAGE)->get();

        $from = ($page - 1) * self::PER_PAGE + 1;
        $products = [
            'from' => $from,
            'total' => $total,
            'data' => $rows->map(fn (Product $p) => self::row($p))->all(),
            'nextPage' => $from + $rows->count() - 1 < $total ? $page + 1 : null,
        ];

        if ($request->wantsJson()) {
            return response()->json($products);
        }

        return Inertia::render('products/index', [
            'products' => $products,
            'filters' => $filters + ['q' => $q],
            'sort' => ['key' => $sort, 'dir' => $dir],
            'scanMiss' => $scanMiss,
            'categories' => Category::query()->where('is_active', true)->orWhere('id', $filters['category'])->orderByRaw('lower(name)')->get(['id', 'name']),
            'outletName' => $outlet->current()?->name,
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('products/form', [
            'product' => null,
            'defaults' => [
                'unitId' => Unit::query()->whereKey($request->integer('unit_id'))->value('id') ?? Unit::query()->where('code', 'pcs')->value('id'),
                'categoryId' => Category::query()->whereKey($request->integer('category_id'))->where('is_active', true)->value('id'),
            ],
        ] + self::formOptions(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $user = $request->user();
        $photo = $request->file('photo') ? ProductPhotos::store($request->file('photo')) : null;
        $payload = ['photo_sha256' => $photo, 'remove_photo' => false] + $data;

        $result = Commit::run($user, 'products.store', $data['client_uuid'], $payload, function () use ($user, $payload): CommitResult {
            $product = ProductWriter::create($user, $payload);

            return new CommitResult(['product_id' => $product->id, 'code' => $product->code], 'product', $product->id);
        });

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => $result->replayed ? 'Produk ini sudah tersimpan sebelumnya.' : 'Produk disimpan.']);

        return $request->boolean('next')
            ? redirect()->route('products.create', array_filter(['unit_id' => $data['unit_id'], 'category_id' => $data['category_id']]))
            : redirect()->route('products.index');
    }

    public function edit(Product $product): Response
    {
        $product->load(['barcodes' => fn ($q) => $q->orderBy('id'), 'unit', 'packs' => fn ($q) => $q->where('is_active', true)->orderBy('id')]);
        $usedPacks = DB::table('stock_document_lines')->whereIn('pack_id', $product->packs->pluck('id'))->distinct()->pluck('pack_id')->flip();

        return Inertia::render('products/form', [
            'product' => [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'categoryId' => $product->category_id,
                'unitId' => $product->unit_id,
                // KASIR-GAP-003: the unit is fixed once the product has history.
                'unitLocked' => ProductWriter::unitLocked($product->id),
                'price' => $product->price,
                'minStockMilli' => $product->min_stock_milli,
                'trackStock' => $product->track_stock,
                'isSellable' => $product->is_sellable,
                'isActive' => $product->is_active,
                'photo' => self::photo($product->photo_sha256),
                'barcodes' => $product->barcodes->whereNull('pack_id')->values()->map(fn ($b) => ['id' => $b->id, 'code' => $b->code])->all(),
                'packs' => $product->packs->map(fn ($k) => [
                    'id' => $k->id, 'name' => $k->name, 'factor' => intdiv($k->factor_milli, 1000),
                    'barcode' => $product->barcodes->firstWhere('pack_id', $k->id)?->code,
                    // A pack a stock document uses keeps its factor (PF-PACK); removing it only deactivates it.
                    'used' => $usedPacks->has($k->id),
                ])->all(),
                'version' => $product->version,
            ],
            'defaults' => null,
        ] + self::formOptions($product));
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $data = $this->validated($request, $product);
        $user = $request->user();
        $photo = $request->file('photo') ? ProductPhotos::store($request->file('photo')) : null;

        Tx::run(fn () => ProductWriter::update($user, $product, ['photo_sha256' => $photo] + $data, (int) $data['version']));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Produk disimpan.']);

        return redirect()->route('products.index');
    }

    public function toggle(Request $request, Product $product): RedirectResponse
    {
        $updated = Tx::run(fn () => ProductWriter::toggle($request->user(), $product));
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $updated->is_active ? "{$updated->name} diaktifkan." : "{$updated->name} dinonaktifkan.",
            'undo' => ['url' => route('products.toggle', $updated), 'action' => 'PROD-TOGGLE'],
        ]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Product $product): array
    {
        $barcodes = collect((array) $request->input('barcodes', []))->map(fn ($b) => trim((string) $b))->filter(fn ($b) => $b !== '')->values()->all();
        $packs = collect((array) $request->input('packs', []))->filter(fn ($k) => is_array($k))->map(fn ($k) => [
            'id' => ($k['id'] ?? null) === null || $k['id'] === '' ? null : $k['id'],
            'name' => trim((string) ($k['name'] ?? '')),
            'factor' => $k['factor'] ?? null,
            'barcode' => trim((string) ($k['barcode'] ?? '')) === '' ? null : trim((string) $k['barcode']),
        ])->values()->all();
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'code' => trim((string) $request->input('code')),
            'barcodes' => $barcodes,
            'packs' => $packs,
        ]);
        $unitDecimal = (bool) Unit::query()->whereKey($request->integer('unit_id'))->value('allows_decimal');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:30', 'regex:/^\S(.*\S)?$/'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $product?->category_id))],
            'unit_id' => ['required', 'integer', Rule::exists('units', 'id')],
            'price' => ['nullable', 'integer', 'min:0', 'max:'.Money::MAX],
            'min_stock_milli' => ['nullable', 'integer', 'min:0', 'max:999999999999', $unitDecimal ? 'multiple_of:1' : 'multiple_of:1000'],
            'track_stock' => ['boolean'],
            'is_sellable' => ['boolean'],
            'barcodes' => ['array', 'max:20'],
            'barcodes.*' => ['string', 'max:64'],
            'sync_packs' => ['boolean'],
            'packs' => ['array', 'max:'.ProductWriter::MAX_PACKS],
            'packs.*.id' => ['nullable', 'integer'],
            'packs.*.name' => ['required', 'string', 'max:20'],
            'packs.*.factor' => ['required', 'integer', 'min:2', 'max:1000000'],
            'packs.*.barcode' => ['nullable', 'string', 'max:64'],
            'photo' => ['nullable', 'file'],
            'remove_photo' => ['boolean'],
            'client_uuid' => $product ? ['prohibited'] : ['required', 'uuid'],
            'version' => $product ? ['required', 'integer', 'min:1'] : ['prohibited'],
        ], [
            'name.required' => 'Nama produk wajib diisi.',
            'unit_id.required' => 'Pilih satuan.',
            'min_stock_milli.multiple_of' => 'Satuan ini tidak memakai desimal.',
            'code.regex' => 'Kode tanpa spasi di awal atau akhir.',
            'barcodes.max' => 'Maksimal 20 barcode per produk.',
            'packs.max' => 'Maksimal '.ProductWriter::MAX_PACKS.' kemasan per produk.',
            'packs.*.name.required' => 'Nama kemasan wajib diisi.',
            'packs.*.name.max' => 'Nama kemasan maksimal 20 karakter.',
            'packs.*.factor.required' => 'Isi kemasan wajib diisi.',
            'packs.*.factor.integer' => 'Isi kemasan harus bilangan bulat lebih dari 1.',
            'packs.*.factor.min' => 'Isi kemasan harus bilangan bulat lebih dari 1.',
            'packs.*.factor.max' => 'Isi kemasan terlalu besar.',
            'packs.*.barcode.max' => 'Barcode maksimal 64 karakter.',
        ]);

        return [
            'name' => $data['name'],
            'code' => $data['code'] ?? null,
            'category_id' => $data['category_id'] ?? null,
            'unit_id' => (int) $data['unit_id'],
            'price' => array_key_exists('price', $data) && $data['price'] !== null ? (int) $data['price'] : null,
            'min_stock_milli' => (int) ($data['min_stock_milli'] ?? 0),
            'track_stock' => $request->boolean('track_stock', true),
            'is_sellable' => $request->boolean('is_sellable', true),
            'barcodes' => $barcodes,
            // The pack section is applied only when the form sent it (an empty list removes every pack).
            ...($request->boolean('sync_packs') ? ['packs' => array_map(fn ($k) => [
                'id' => $k['id'] === null ? null : (int) $k['id'], 'name' => $k['name'], 'factor' => (int) $k['factor'], 'barcode' => $k['barcode'],
            ], $data['packs'] ?? [])] : []),
            'remove_photo' => $request->boolean('remove_photo'),
            'client_uuid' => $data['client_uuid'] ?? null,
            'version' => $data['version'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private static function formOptions(?Product $product): array
    {
        return [
            'units' => Unit::query()->orderBy('id')->get(['id', 'code', 'name', 'allows_decimal'])
                ->map(fn (Unit $u) => ['id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'allowsDecimal' => $u->allows_decimal])->all(),
            'categories' => Category::query()->where('is_active', true)->orWhere('id', $product?->category_id)->orderByRaw('lower(name)')->get(['id', 'name']),
        ];
    }

    /** @return array<string, mixed> */
    public static function row(Product $p): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'category' => $p->category?->name,
            'unit' => $p->unit->code,
            'allowsDecimal' => $p->unit->allows_decimal,
            'price' => $p->price,
            'stockMilli' => $p->track_stock ? (int) $p->stock_milli : null,
            'minStockMilli' => $p->min_stock_milli,
            'isActive' => $p->is_active,
            'isSellable' => $p->is_sellable,
            'thumb' => $p->photo_sha256 ? route('products.photo', $p->photo_sha256.'-thumb.webp') : null,
        ];
    }

    /** @return array{thumb: string, card: string, full: string}|null */
    public static function photo(?string $sha256): ?array
    {
        return $sha256 === null ? null : [
            'thumb' => route('products.photo', $sha256.'-thumb.webp'),
            'card' => route('products.photo', $sha256.'-card.webp'),
            'full' => route('products.photo', $sha256.'.webp'),
        ];
    }

    private static function like(string $q): string
    {
        return '%'.addcslashes($q, '\\%_').'%';
    }
}
