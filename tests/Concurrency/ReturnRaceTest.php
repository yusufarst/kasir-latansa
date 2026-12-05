<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-RET-02 under real contention (INV-03): returns of one line serialise on the sale lock, so the
 * returned quantity never exceeds the sold one; a return racing a void leaves exactly one winner.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->admin2 = userWithRole('admin', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->product = Product::factory()->create(['price' => 10_000, 'unit_id' => $pcs]);
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->product->id, 'entered_qty_milli' => 100_000, 'unit_cost' => 1_000]]));
    foreach ([$this->admin, $this->admin2] as $u) {
        $this->actingAs($u)->post('/shifts', ['opening_float' => 100_000, 'client_uuid' => (string) Str::uuid()]);
    }
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->number = $this->actingAs($this->admin)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => [['product_id' => $this->product->id, 'qty_milli' => 3000, 'expected_price' => 10_000]],
        'payments' => [['payment_method_id' => $this->cash, 'tendered' => 30_000]],
    ])->json('number');
    $this->line = DB::table('sale_lines')->value('id');
});

describe('FT-RET-02 (concurrency)', function () {
    it('lets one of two returns of the remaining quantity through and refuses the other', function () {
        $return = fn ($user) => fn () => $this->actingAs($user)->postJson("/sales/{$this->number}/returns", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => $this->cash,
            'lines' => [['sale_line_id' => $this->line, 'qty_milli' => 2000, 'restock' => true]],
        ])->json('error.code') ?? 'OK';

        // 1 of 3 returned first; then two concurrent returns of the remaining 2.
        $this->actingAs($this->admin)->postJson("/sales/{$this->number}/returns", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => $this->cash,
            'lines' => [['sale_line_id' => $this->line, 'qty_milli' => 1000, 'restock' => true]],
        ])->assertOk();
        $results = Race::run([$return($this->admin), $return($this->admin2)]);
        expect(collect($results)->every('ok'))->toBeTrue(json_encode($results))
            ->and(collect($results)->pluck('value')->sort()->values()->all())->toBe(['OK', 'RETURN_EXCEEDS']);

        expect(DB::table('sale_lines')->value('returned_qty_milli'))->toBe(3000)
            ->and((int) DB::table('sale_return_lines')->sum('qty_milli'))->toBe(3000)
            ->and((int) DB::table('sale_returns')->sum('refund_amount'))->toBe(30_000)
            ->and(DB::table('stock_balances')->value('qty_milli'))->toBe(100_000);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('leaves exactly one winner when a return races a void', function () {
        $return = fn () => $this->actingAs($this->admin2)->postJson("/sales/{$this->number}/returns", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => $this->cash,
            'lines' => [['sale_line_id' => $this->line, 'qty_milli' => 1000, 'restock' => true]],
        ])->json('error.code') ?? 'OK';
        $void = fn () => $this->actingAs($this->admin)->postJson("/sales/{$this->number}/void", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_input',
        ])->json('error.code') ?? 'OK';

        $results = Race::run([$return, $void]);
        expect(collect($results)->every('ok'))->toBeTrue(json_encode($results));
        [$r, $v] = collect($results)->pluck('value')->all();
        expect([$r, $v])->toBeIn([['OK', 'VOID_NOT_ALLOWED'], ['DOCUMENT_STATE', 'OK']]);

        $voided = DB::table('sales')->value('status') === 'VOIDED';
        expect(DB::table('sale_returns')->count())->toBe($voided ? 0 : 1)
            ->and(DB::table('stock_balances')->value('qty_milli'))->toBe($voided ? 100_000 : 98_000);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });
});
