<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Unit;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-SHIFT-01/02 under real contention: a count racing checkouts and cash movements either sees a
 * movement in its expected cash or the movement is refused; nothing lands in a counted shift
 * unseen, so the frozen totals always reconcile (INV-06).
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $admin = userWithRole('admin', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->product = Product::factory()->create(['price' => 10_000, 'unit_id' => $pcs]);
    DB::transaction(fn () => Receiving::post($admin, $this->outlet, [['product_id' => $this->product->id, 'entered_qty_milli' => 100_000, 'unit_cost' => 1_000]]));
    $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 100_000, 'client_uuid' => (string) Str::uuid()]);
    $this->shift = Shift::query()->sole();
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
});

describe('FT-SHIFT-02 (concurrency)', function () {
    it('counts every sale and cash movement that committed before it and refuses the rest', function () {
        $sale = fn () => $this->actingAs($this->kasir)->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->product->id, 'qty_milli' => 1000, 'expected_price' => 10_000]],
            'payments' => [['payment_method_id' => $this->cash, 'tendered' => 10_000]],
        ])->json('error.code') ?? 'OK';
        $move = fn () => $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/cash-movements", [
            'client_uuid' => (string) Str::uuid(), 'direction' => 'in', 'amount' => 5_000, 'reason' => 'tambah_modal',
        ])->json('error.code') ?? 'OK';
        $count = fn () => $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/count", [
            'client_uuid' => (string) Str::uuid(), 'counted_cash' => 0,
        ])->json('expected_cash');

        $results = Race::run([$sale, $sale, $move, $count, $sale, $move]);
        expect(collect($results)->every('ok'))->toBeTrue(json_encode($results));

        $codes = collect($results)->except(3)->pluck('value');
        expect($codes->every(fn ($c) => in_array($c, ['OK', 'SHIFT_COUNTED'], true)))->toBeTrue(json_encode($results));

        // What the count saw is exactly what committed into the shift.
        $sales = DB::table('sales')->count();
        $moves = DB::table('cash_movements')->count();
        expect($results[3]['value'])->toBe(100_000 + 10_000 * $sales + 5_000 * $moves)
            ->and($sales + $moves)->toBe($codes->filter(fn ($c) => $c === 'OK')->count());

        $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/close", ['client_uuid' => (string) Str::uuid(), 'note' => 'uji'])->assertOk();
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('closes once when two closes race', function () {
        $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 100_000])->assertOk();
        $close = fn () => $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/close", ['client_uuid' => (string) Str::uuid()])->status();

        $statuses = collect(Race::run([$close, $close, $close]))->pluck('value')->sort()->values()->all();
        expect($statuses)->toBe([200, 409, 409])
            ->and(DB::table('audit_logs')->where('event', 'shift.closed')->count())->toBe(1);
    });
});
