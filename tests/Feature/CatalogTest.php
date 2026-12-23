<?php

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Support\Catalog\CatalogVersion;
use App\Support\Catalog\QuickRegistration;
use App\Support\Catalog\ReferenceData;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\Stock\Receiving;
use App\Support\Stock\StockCount;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * FT-PROD-01 (VS2 part, docs/06 §4): codes, barcodes (BR-19), deactivation (BR-21), categories, the
 * catalog version, price audit and R6; the unit fixed after the first movement (KASIR-GAP-003). The
 * label print view joins with VS12.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Dimas Operasional']);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->actingAs($this->admin);
});

describe('FT-PROD-01', function () {
    it('generates P000123-style codes and keeps codes unique case-insensitively', function () {
        DB::statement('ALTER SEQUENCE product_code_seq RESTART WITH 1'); // sequences ignore test rollbacks
        $this->post('/products', productPayload())->assertRedirect('/products');
        $this->post('/products', productPayload(['name' => 'Pensil 2B']))->assertRedirect('/products');
        expect(Product::query()->orderBy('id')->pluck('code')->all())->toBe(['P000001', 'P000002']);

        // A hand-typed code that the sequence would reach next is skipped.
        $this->post('/products', productPayload(['name' => 'Manual', 'code' => 'p000003']))->assertSessionHasNoErrors();
        $this->post('/products', productPayload(['name' => 'Berikutnya']))->assertSessionHasNoErrors();
        expect(Product::query()->where('name', 'Berikutnya')->value('code'))->toBe('P000004');

        $this->from('/products/create')->post('/products', productPayload(['name' => 'Kembar', 'code' => 'P000001']))
            ->assertSessionHasErrors(['code' => 'Kode sudah dipakai oleh Pulpen gel hitam.']);
    });

    it('stores barcodes exactly as scanned: leading zeros, case and length', function () {
        $this->post('/products', productPayload(['barcodes' => [' 0012345678905 ', 'Ab-12', str_repeat('9', 64)]]))->assertSessionHasNoErrors();
        expect(ProductBarcode::query()->orderBy('id')->pluck('code')->all())->toBe(['0012345678905', 'Ab-12', str_repeat('9', 64)]);

        $this->from('/products/create');
        $this->post('/products', productPayload(['name' => 'B', 'barcodes' => [str_repeat('9', 65)]]))->assertSessionHasErrors('barcodes.0');
        $this->post('/products', productPayload(['name' => 'C', 'barcodes' => ["bad\tcode"]]))->assertSessionHasErrors('barcodes.0');
        $this->post('/products', productPayload(['name' => 'D', 'barcodes' => ['X1', 'X1']]))->assertSessionHasErrors(['barcodes.1' => 'Barcode ini sudah ada di daftar.']);

        // Case-sensitive: ab-12 is another barcode.
        $this->post('/products', productPayload(['name' => 'E', 'barcodes' => ['ab-12']]))->assertSessionHasNoErrors();
    });

    it('refuses a barcode another product holds, or that equals another product code', function () {
        $first = Product::factory()->create(['name' => 'Spidol', 'code' => 'SPD-01']);
        ProductBarcode::query()->create(['product_id' => $first->id, 'code' => '8991234500055', 'created_by' => $this->admin->id]);
        $this->from('/products/create');

        $this->post('/products', productPayload(['barcodes' => ['8991234500055']]))
            ->assertSessionHasErrors(['barcodes.0' => 'Barcode sudah dipakai oleh Spidol.']);
        $this->postJson('/products', productPayload(['barcodes' => ['8991234500055']]))
            ->assertStatus(422)->assertJsonPath('error.code', 'BARCODE_TAKEN');
        $this->post('/products', productPayload(['barcodes' => ['spd-01']]))
            ->assertSessionHasErrors(['barcodes.0' => 'Barcode sudah dipakai oleh Spidol.']);
        $this->post('/products', productPayload(['code' => '8991234500055']))
            ->assertSessionHasErrors(['code' => 'Kode ini dipakai sebagai barcode Spidol.']);
        expect(Product::query()->count())->toBe(1);
    });

    it('adds and removes barcodes on edit with audit', function () {
        $this->post('/products', productPayload(['barcodes' => ['111', '222']]));
        $product = Product::query()->firstOrFail();

        $this->put("/products/{$product->id}", productPayload(['barcodes' => ['222', '333'], 'version' => 1, 'client_uuid' => null]))
            ->assertSessionHasNoErrors();
        expect($product->barcodes()->pluck('code')->all())->toBe(['222', '333']);
        expect(auditEvents('product.barcode_removed')->pluck('data.code')->all())->toBe(['111']);
        expect(auditEvents('product.barcode_added')->pluck('data.code')->all())->toBe(['333']);
    });

    it('audits a price change from old to new and refuses a stale edit', function () {
        $product = Product::factory()->create(['price' => 4500]);
        $this->put("/products/{$product->id}", productPayload(['code' => $product->code, 'price' => 5000, 'version' => 1, 'client_uuid' => null]))->assertSessionHasNoErrors();
        expect(auditEvents('product.price_changed')->first()->data)->toEqual(['old' => 4500, 'new' => 5000]);

        $this->from("/products/{$product->id}/edit")
            ->put("/products/{$product->id}", productPayload(['code' => $product->code, 'price' => 6000, 'version' => 1, 'client_uuid' => null]))
            ->assertSessionHasErrors(['form' => 'Data ini baru diubah oleh Dimas Operasional. Muat ulang lalu terapkan lagi.']);
        expect($product->fresh()->price)->toBe(5000);
    });

    it('refuses price fields to a user without products.price (R6)', function () {
        $role = Permissions::contract();
        // No contract role has products.manage without products.price; simulate one by removing the grant.
        $contract = $role;
        $contract['roles']['admin']['grants'] = array_values(array_diff($contract['roles']['admin']['grants'], ['products.price']));
        (new ReflectionProperty(Permissions::class, 'contract'))->setValue(null, $contract);

        try {
            $this->postJson('/products', productPayload(['price' => 4500]))->assertForbidden();
            $this->post('/products', productPayload(['price' => null]))->assertSessionHasNoErrors();
            $product = Product::query()->firstOrFail();
            expect($product->price)->toBe(0);
            $this->putJson("/products/{$product->id}", productPayload(['code' => $product->code, 'price' => 100, 'version' => 1, 'client_uuid' => null]))->assertForbidden();
            $this->put("/products/{$product->id}", productPayload(['code' => $product->code, 'price' => null, 'name' => 'Baru', 'version' => 1, 'client_uuid' => null]))->assertSessionHasNoErrors();
            expect($product->fresh())->name->toBe('Baru')->price->toBe(0);
        } finally {
            Permissions::forget();
        }
    });

    it('deactivates instead of deleting and bumps the catalog version on every change', function () {
        $v0 = CatalogVersion::current();
        $this->post('/products', productPayload());
        $product = Product::query()->firstOrFail();
        expect(CatalogVersion::current())->toBe($v0 + 1);

        $this->post("/products/{$product->id}/toggle")->assertRedirect();
        expect($product->fresh()->is_active)->toBeFalse()->and(CatalogVersion::current())->toBe($v0 + 2);
        expect(auditEvents('product.deactivated'))->toHaveCount(1);
        expect(Product::query()->count())->toBe(1);

        $this->post("/products/{$product->id}/toggle");
        expect($product->fresh()->is_active)->toBeTrue();
        expect(Route::has('products.destroy'))->toBeFalse();
    });

    it('replays a repeated create (FT-IDEM-01)', function () {
        $payload = productPayload();
        $this->post('/products', $payload);
        $this->post('/products', $payload)->assertRedirect('/products');
        expect(Product::query()->count())->toBe(1);
        expect(auditEvents('product.created'))->toHaveCount(1);
    });

    it('keeps unit and category for Simpan & tambah lagi', function () {
        $cat = Category::factory()->create();
        $this->post('/products', productPayload(['category_id' => $cat->id, 'next' => 1]))
            ->assertRedirect("/products/create?unit_id={$this->pcs}&category_id={$cat->id}");
        $this->get("/products/create?category_id={$cat->id}&unit_id={$this->pcs}")
            ->assertInertia(fn ($p) => $p->component('products/form')->where('defaults.categoryId', $cat->id)->where('defaults.unitId', $this->pcs));
    });

    it('refuses fractions of a unit without decimals', function () {
        $this->from('/products/create')->post('/products', productPayload(['min_stock_milli' => 1500]))
            ->assertSessionHasErrors(['min_stock_milli' => 'Satuan ini tidak memakai desimal.']);
        $meter = Unit::query()->where('code', 'm')->value('id');
        $this->post('/products', productPayload(['unit_id' => $meter, 'min_stock_milli' => 1500]))->assertSessionHasNoErrors();
    });

    it('creates a category from the product form and hands its id back to select it, also on a replay (KASIR-GAP-011)', function () {
        $key = (string) Str::uuid();
        $this->from('/products/create')->post('/categories', ['name' => 'Map Plastik', 'client_uuid' => $key])->assertRedirect('/products/create');
        $id = Category::query()->where('name', 'Map Plastik')->value('id');
        $this->get('/products/create')->assertInertia(fn ($p) => $p->component('products/form')
            ->hasFlash('createdCategory.id', $id)->hasFlash('createdCategory.name', 'Map Plastik')
            ->where('categories', fn ($c) => collect($c)->contains('id', $id)));
        // A lost response resent with the same key selects the same category and creates nothing new.
        $this->from('/products/create')->post('/categories', ['name' => 'Map Plastik', 'client_uuid' => $key])->assertRedirect('/products/create');
        $this->get('/products/create')->assertInertia(fn ($p) => $p->hasFlash('createdCategory.id', $id));
        expect(Category::query()->where('name', 'Map Plastik')->count())->toBe(1);
    });

    it('manages categories: unique names, rename with version, deactivate keeps products', function () {
        $this->post('/categories', ['name' => 'Kertas', 'client_uuid' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->from('/categories')->post('/categories', ['name' => ' kertas ', 'client_uuid' => (string) Str::uuid()])
            ->assertSessionHasErrors(['name' => 'Nama kategori sudah dipakai.']);
        $cat = Category::query()->firstOrFail();
        $product = Product::factory()->create(['category_id' => $cat->id]);

        $this->put("/categories/{$cat->id}", ['name' => 'Kertas & Buku', 'version' => 1])->assertSessionHasNoErrors();
        $this->from('/categories')->put("/categories/{$cat->id}", ['name' => 'Lain', 'version' => 1])->assertSessionHasErrors('form');
        $this->post("/categories/{$cat->id}/toggle")->assertSessionHasNoErrors();

        expect($cat->fresh())->name->toBe('Kertas & Buku')->is_active->toBeFalse();
        expect($product->fresh()->category_id)->toBe($cat->id);
        expect(auditEvents('category.created'))->toHaveCount(1);
        expect(auditEvents('category.updated'))->toHaveCount(1);
        expect(auditEvents('category.deactivated'))->toHaveCount(1);

        // The list counts products per category, including those of an inactive one.
        Product::factory()->create(['category_id' => $cat->id]);
        $this->get('/categories')->assertOk()->assertInertia(fn ($p) => $p
            ->component('categories/index')
            ->where('categories.0.name', 'Kertas & Buku')
            ->where('categories.0.products', 2));

        // Hidden from pickers, kept on the product's own form.
        $this->get('/products/create')->assertInertia(fn ($p) => $p->where('categories', []));
        $this->get("/products/{$product->id}/edit")->assertInertia(fn ($p) => $p->where('categories.0.id', $cat->id));
    });

    it('serves the catalog with an ETag of its content and looks up barcode before code', function () {
        $a = Product::factory()->create(['code' => '12345', 'name' => 'A']);
        $b = Product::factory()->create(['code' => 'B-1', 'name' => 'B']);
        ProductBarcode::query()->create(['product_id' => $b->id, 'code' => '12345', 'created_by' => $this->admin->id]);
        Product::factory()->create(['is_active' => false, 'name' => 'Nonaktif']);

        $response = $this->getJson('/catalog')->assertOk();
        expect($response->json('products'))->toHaveCount(2)
            ->and($response->json('version'))->toBe(CatalogVersion::current())
            ->and($response->json('products.1.barcodes.0.code'))->toBe('12345');
        $this->getJson('/catalog', ['If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);

        // A stock change is not a catalog change, but the catalog carries the stock: the old ETag no longer
        // matches, so the screen gets the new stock instead of its cached copy (E2E-POS-05 after a correction).
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $a->id, 'entered_qty_milli' => 7_000, 'unit_cost' => 1_000]]));
        expect(CatalogVersion::current())->toBe($response->json('version'));
        $fresh = $this->getJson('/catalog', ['If-None-Match' => $response->headers->get('ETag')])->assertOk();
        expect($fresh->headers->get('ETag'))->not->toBe($response->headers->get('ETag'))
            ->and(collect($fresh->json('products'))->firstWhere('id', $a->id)['stockMilli'])->toBe(7_000);
        $this->getJson('/catalog', ['If-None-Match' => $fresh->headers->get('ETag')])->assertStatus(304);

        $this->getJson('/catalog/lookup?code=12345')->assertOk()->assertJsonPath('product.id', $b->id)->assertJsonPath('match', 'barcode');
        $this->getJson('/catalog/lookup?code=b-1')->assertOk()->assertJsonPath('product.id', $b->id)->assertJsonPath('match', 'code');
        $this->getJson('/catalog/lookup?code=1234')->assertNotFound();
        expect($a->id)->toBeInt();
    });

    it('changes the ETag when a restore lets a movement id come back with other stock (VS16-A)', function () {
        $a = Product::factory()->create(['name' => 'A']);
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $a->id, 'entered_qty_milli' => 3_000, 'unit_cost' => 1_000]]));
        $before = $this->getJson('/catalog')->assertOk();
        $mark = (int) DB::table('stock_movements')->max('id');

        // A restore of an older package: the last movement and its stock are gone, and the id sequence
        // continues from the restored data, so the next movement gets the same id with another quantity.
        // The ledger is append-only (INV-10); a restore bypasses the trigger as the superuser does.
        DB::statement('SET session_replication_role = replica');
        DB::table('stock_movements')->where('id', $mark)->delete();
        DB::statement('SET session_replication_role = DEFAULT');
        DB::table('stock_balances')->where('product_id', $a->id)->delete();
        DB::statement("SELECT setval(pg_get_serial_sequence('stock_movements', 'id'), ?, false)", [$mark]);
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $a->id, 'entered_qty_milli' => 8_000, 'unit_cost' => 1_000]]));
        expect((int) DB::table('stock_movements')->max('id'))->toBe($mark);

        $after = $this->getJson('/catalog', ['If-None-Match' => $before->headers->get('ETag')])->assertOk();
        expect(collect($after->json('products'))->firstWhere('id', $a->id)['stockMilli'])->toBe(8_000);
    });

    it('opens an exact scanned code and reports a scan miss', function () {
        $p = Product::factory()->create(['code' => 'P000777']);
        ProductBarcode::query()->create(['product_id' => $p->id, 'code' => '0099', 'created_by' => $this->admin->id]);

        $this->get('/products?q=0099&scan=1')->assertRedirect("/products/{$p->id}/edit");
        $this->get('/products?q=p000777')->assertRedirect("/products/{$p->id}/edit");
        $this->get('/products?q=777000&scan=1')->assertInertia(fn ($a) => $a->where('scanMiss', '777000')->where('products.total', 0));
    });

    it('finds products in Pencarian Cepat for products.view only', function () {
        Product::factory()->create(['name' => 'Kertas HVS A4']);
        $this->getJson('/search?q=hvs')->assertJsonPath('groups.0.key', 'products')->assertJsonPath('groups.0.total', 1);
        $this->actingAs(userWithRole('cashier', [$this->outlet]))->getJson('/search?q=hvs')->assertJsonPath('groups', []);
    });
});

describe('FT-PROD-01 unit fixed after the first movement (KASIR-GAP-003)', function () {
    function unitChange(Product $product, string $unit)
    {
        $product = $product->fresh();

        return test()->from("/products/{$product->id}/edit")->put("/products/{$product->id}", productPayload([
            'name' => $product->name, 'code' => $product->code, 'unit_id' => Unit::query()->where('code', $unit)->value('id'),
            'track_stock' => $product->track_stock, 'version' => $product->fresh()->version, 'client_uuid' => null,
        ]));
    }

    it('refuses a unit change once the product has history', function (Closure $history, array $tables) {
        $product = Product::factory()->create(['name' => 'Kertas', 'unit_id' => $this->pcs, 'price' => 5_000])->fresh();
        $history($product);
        $product = $product->fresh();
        foreach ($tables as $table) {
            expect(DB::table($table)->where('product_id', $product->id)->exists())->toBeTrue($table);
        }
        $this->get("/products/{$product->id}/edit")->assertInertia(fn ($p) => $p->where('product.unitLocked', true));
        $audits = DB::table('audit_logs')->count();
        $version = $product->fresh()->version;

        unitChange($product, 'rim')->assertSessionHasErrors(['unit_id' => 'Satuan tidak bisa diubah setelah ada transaksi.']);
        expect($product->fresh()->only(['unit_id', 'version']))->toBe(['unit_id' => $this->pcs, 'version' => $version])
            ->and(DB::table('audit_logs')->count())->toBe($audits);

        // The rest of the form still saves with the same unit.
        $this->put("/products/{$product->id}", productPayload(['name' => 'Kertas HVS', 'code' => $product->code, 'track_stock' => $product->track_stock, 'version' => $version, 'client_uuid' => null]))
            ->assertSessionHasNoErrors();
        expect($product->fresh()->name)->toBe('Kertas HVS');
    })->with([
        'a received quantity (movement and document line)' => [fn (Product $p) => DB::transaction(fn () => Receiving::post(test()->admin, test()->outlet, [['product_id' => $p->id, 'entered_qty_milli' => 2_000, 'unit_cost' => 1_000]])),
            ['stock_movements', 'stock_document_lines']],
        'a sale line' => [function (Product $p) {
            $p->forceFill(['track_stock' => false])->save();
            $kasir = userWithRole('cashier', [test()->outlet]);
            test()->actingAs($kasir)->post('/shifts', ['opening_float' => 0, 'client_uuid' => (string) Str::uuid()]);
            test()->actingAs($kasir)->postJson('/pos/checkout', ['client_uuid' => (string) Str::uuid(),
                'lines' => [['product_id' => $p->id, 'qty_milli' => 1_000, 'expected_price' => 5_000]],
                'payments' => [['payment_method_id' => DB::table('payment_methods')->where('kind', 'cash')->value('id'), 'tendered' => 5_000]]])->assertOk();
            test()->actingAs(test()->admin);
        }, ['sale_lines']],
        'a line of a draft count' => [function (Product $p) {
            $doc = StockCount::start(test()->admin, test()->outlet, (string) Str::uuid(), null)->response['document_id'];
            StockCount::upsert(test()->admin, test()->outlet, $doc, ['client_uuid' => (string) Str::uuid(), 'product_id' => $p->id, 'counted_qty_milli' => 3_000]);
        }, ['stock_count_lines']],
    ]);

    it('allows a unit change before any movement', function () {
        $product = Product::factory()->create(['name' => 'Kertas', 'unit_id' => $this->pcs]);
        $this->get("/products/{$product->id}/edit")->assertInertia(fn ($p) => $p->where('product.unitLocked', false));
        unitChange($product, 'rim')->assertSessionHasNoErrors();
        expect($product->fresh()->unit_id)->toBe(Unit::query()->where('code', 'rim')->value('id'))
            ->and(auditEvents('product.updated')->last()->data)->toHaveKey('unit_id');
    });
});

describe('FT-PROD-01 no balance leaves the ledger (KASIR-GAP-014)', function () {
    it('refuses to stop tracking or deactivate a product with a balance, and allows both at 0', function () {
        $product = Product::factory()->create(['name' => 'Map plastik', 'unit_id' => $this->pcs, 'price' => 3_000])->fresh();
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $product->id, 'entered_qty_milli' => 4_000, 'unit_cost' => 2_000]]));
        $version = $product->fresh()->version;
        $audits = DB::table('audit_logs')->count();

        $this->from("/products/{$product->id}/edit")->put("/products/{$product->id}", productPayload(['name' => $product->name, 'code' => $product->code, 'track_stock' => false, 'version' => $version, 'client_uuid' => null]))
            ->assertSessionHasErrors(['track_stock' => 'Produk ini masih punya stok. Koreksi stoknya ke 0 lewat Hitung stok dulu.']);
        $this->from('/products')->post("/products/{$product->id}/toggle")
            ->assertSessionHasErrors(['product' => 'Produk ini masih punya stok. Koreksi stoknya ke 0 lewat Hitung stok dulu.']);
        expect($product->fresh()->only(['track_stock', 'is_active', 'version']))->toBe(['track_stock' => true, 'is_active' => true, 'version' => $version])
            ->and(DB::table('audit_logs')->count())->toBe($audits);

        // A count to 0 leaves a COUNT movement in the ledger; then both are allowed.
        $doc = StockCount::start($this->admin, $this->outlet, (string) Str::uuid(), null)->response['document_id'];
        StockCount::upsert($this->admin, $this->outlet, $doc, ['client_uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'counted_qty_milli' => 0]);
        StockCount::review($this->admin, $this->outlet, $doc, (string) Str::uuid());
        StockCount::post($this->admin, $this->outlet, $doc, (string) Str::uuid());
        expect(DB::table('stock_balances')->where('product_id', $product->id)->first())->qty_milli->toBe(0)->value->toBe(0);

        $this->post("/products/{$product->id}/toggle")->assertSessionHasNoErrors();
        expect($product->fresh()->is_active)->toBeFalse();
        $this->post("/products/{$product->id}/toggle")->assertSessionHasNoErrors();
        $this->put("/products/{$product->id}", productPayload(['name' => $product->name, 'code' => $product->code, 'track_stock' => false, 'version' => $product->fresh()->version, 'client_uuid' => null]))
            ->assertSessionHasNoErrors();
        expect($product->fresh()->only(['track_stock', 'is_active']))->toBe(['track_stock' => false, 'is_active' => true]);
    });
});

describe('FT-PROD-01 money limit (KASIR-DEF-009)', function () {
    it('keeps a product price within the money limit every screen accepts: Rp 999.999.999', function () {
        $this->from('/products/create')->post('/products', productPayload(['price' => 1_000_000_000]))->assertSessionHasErrors('price');
        $this->post('/products', productPayload(['name' => 'Termahal', 'price' => 999_999_999]))->assertSessionHasNoErrors();
        $product = Product::query()->where('name', 'Termahal')->firstOrFail();
        $this->from("/products/{$product->id}/edit")->put("/products/{$product->id}", productPayload([
            'name' => 'Termahal', 'code' => $product->code, 'price' => 1_000_000_000, 'version' => $product->version,
        ]))->assertSessionHasErrors('price');

        // Quick registration (BR-32) takes the same limit.
        $owner = userWithRole('owner');
        $this->actingAs($owner)->postJson('/products/quick', [
            'client_uuid' => (string) Str::uuid(), 'context' => 'catalog', 'name' => 'Cepat', 'barcode' => '8990000000013',
            'unit_id' => $this->pcs, 'price' => 1_000_000_000, 'track_stock' => false,
        ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION')->assertJsonStructure(['error' => ['fields' => ['price']]]);

        // The database refuses a price above the limit whatever writes it.
        expect(fn () => DB::table('products')->where('id', $product->id)->update(['price' => 1_000_000_000]))
            ->toThrow(QueryException::class);
    });

    it('uses one money limit for prices, costs, payments, the opening float and cash in and out', function () {
        expect(Money::MAX)->toBe(999_999_999)
            ->and(QuickRegistration::MAX_PRICE)->toBe(Money::MAX);
        $forms = json_decode((string) file_get_contents(base_path('contracts/forms.json')), true)['routes'];
        foreach ([['products.store', 'price'], ['products.update', 'price'], ['products.quick-store', 'price'], ['pos.checkout', 'lines.*.expected_price'],
            ['pos.checkout', 'payments.*.amount'], ['pos.checkout', 'payments.*.tendered'], ['pos.checkout', 'discount.value'],
            ['stock.receive.store', 'lines.*.unit_cost'], ['shifts.store', 'opening_float'], ['shifts.cash-movements.store', 'amount']] as [$route, $field]) {
            expect($forms[$route]['fields'][$field]['max'] ?? null)->toBe(999_999_999, "{$route} {$field}");
        }
    });
});
