<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\DB;
use Tests\Support\Race;

/*
 * FT-PROD-01, catalog ETag under real commits (VS16-A): a stock movement whose id was allocated earlier
 * may commit later. The ETag must never let a client keep a copy that misses that commit.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->a = Product::factory()->create(['name' => 'Buku Tulis', 'unit_id' => $pcs])->fresh();
    $this->b = Product::factory()->create(['name' => 'Pensil 2B', 'unit_id' => $pcs])->fresh();
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->a->id, 'entered_qty_milli' => 10_000, 'unit_cost' => 1_000]]));
});

it('never answers 304 to a copy that misses a movement committed after a later id', function () {
    // An open transaction takes the lower id and changes the stock of B, but has not committed yet.
    $hold = Race::pdo();
    $hold->beginTransaction();
    $held = (int) $hold->query(sprintf(
        "INSERT INTO stock_movements (outlet_id, product_id, type, qty_milli, value, qty_after_milli, value_after, source_type, source_id, document_number, user_id, business_date)
         VALUES (%d, %d, 'RECEIVE', 5000, 5000, 5000, 5000, 'stock_document_line', 0, 'TEST-1', %d, CURRENT_DATE) RETURNING id",
        $this->outlet->id, $this->b->id, $this->admin->id,
    ))->fetchColumn();
    $hold->exec(sprintf(
        'INSERT INTO stock_balances (outlet_id, product_id, qty_milli, value) VALUES (%d, %d, 5000, 5000)
         ON CONFLICT (outlet_id, product_id) DO UPDATE SET qty_milli = 5000, value = 5000',
        $this->outlet->id, $this->b->id,
    ));

    // A later movement commits first: it has the higher id.
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->a->id, 'entered_qty_milli' => 2_000, 'unit_cost' => 1_000]]));
    expect((int) DB::table('stock_movements')->max('id'))->toBeGreaterThan($held);

    $first = $this->actingAs($this->admin)->getJson('/catalog')->assertOk();
    $stockOf = fn ($response, Product $p) => collect($response->json('products'))->firstWhere('id', $p->id)['stockMilli'];
    expect($stockOf($first, $this->b))->toBe(0);

    $hold->commit();

    // The highest id is unchanged, yet B's stock is now 5. The cached copy must not be confirmed.
    expect((int) DB::table('stock_movements')->max('id'))->toBeGreaterThan($held);
    $again = $this->getJson('/catalog', ['If-None-Match' => $first->headers->get('ETag')])->assertOk();
    expect($stockOf($again, $this->b))->toBe(5_000)
        ->and($again->headers->get('ETag'))->not->toBe($first->headers->get('ETag'));
    $this->getJson('/catalog', ['If-None-Match' => $again->headers->get('ETag')])->assertStatus(304);
});
