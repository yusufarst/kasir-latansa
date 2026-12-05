<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Money;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-INV-01 under real contention (docs/06 §2 concurrency harness): receivers in separate processes
 * and connections post receipts of the same products at once. Each scenario ends with
 * kasir:integrity and the numbering checked.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->receivers = collect(range(1, 4))->map(fn ($i) => userWithRole('admin', [$this->outlet], ['name' => "Admin $i"]));
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->p = collect(range(1, 3))->map(fn ($i) => Product::factory()->create(['name' => "Barang $i", 'unit_id' => $pcs]));
    // Barang 1 starts at 10 pcs worth 20.000 (BR-15 example).
    DB::transaction(fn () => Receiving::post($this->receivers[0], $this->outlet, [['product_id' => $this->p[0]->id, 'entered_qty_milli' => 10_000, 'unit_cost' => 2_000]]));
});

function raceReceive(User $user, array $lines, ?string $key = null): array
{
    $r = test()->actingAs($user)->postJson('/stock/receive', [
        'client_uuid' => $key ?? (string) Str::uuid(),
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'entered_qty_milli' => $l[1], 'unit_cost' => $l[2]], $lines),
    ]);
    $json = json_decode((string) $r->getContent(), true) ?? [];

    return ['status' => $r->status(), 'code' => $json['error']['code'] ?? null, 'number' => $json['number'] ?? null, 'replayed' => $json['replayed'] ?? null];
}

function expectReceivingInvariants(): void
{
    expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
    $numbers = DB::table('stock_documents')->pluck('number')->map(fn ($n) => (int) substr($n, -4))->sort()->values()->all();
    expect($numbers)->toBe(range(1, count($numbers)));
    expect(DB::table('idempotency_keys')->where('action', Receiving::ACTION)->count())->toBe(DB::table('stock_documents')->count() - 1);
}

describe('FT-INV-01 (concurrency)', function () {
    it('gives parallel receipts of one product the value of the serial sum, numbered without gaps', function () {
        $receipts = [[5_000, 2_600], [3_000, 2_100], [7_000, 1_999], [1_000, 3_333]];
        $results = Race::run(array_map(fn ($r, $i) => fn () => raceReceive($this->receivers[$i], [[$this->p[0], $r[0], $r[1]]]), $receipts, array_keys($receipts)));

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results));
        // Receiving adds exact costs, so every serial order ends at the same value; the last cost is the last committed receipt's.
        $balance = DB::table('stock_balances')->where('product_id', $this->p[0]->id)->first();
        $added = array_sum(array_map(fn ($r) => Money::mulDiv($r[0], $r[1], 1000), $receipts));
        expect((int) $balance->qty_milli)->toBe(10_000 + 16_000)->and((int) $balance->value)->toBe(20_000 + $added);
        $last = DB::table('stock_document_lines')->orderByDesc('id')->first();
        expect([(int) $balance->last_cost_value, (int) $balance->last_cost_qty_milli])->toBe([(int) $last->value, (int) $last->qty_milli]);
        expectReceivingInvariants();
    });

    it('serialises uncosted receipts so each takes the average of some serial order', function () {
        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $results = Race::run([
            fn () => raceReceive($this->receivers[0], [[$this->p[0], 5_000, 2_600]]),
            function () {
                config(['kasir.flags.KASIR_COSTING' => 'off']);

                return raceReceive($this->receivers[1], [[$this->p[0], 3_000, null]]);
            },
        ]);
        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results));

        $uncosted = (int) DB::table('stock_document_lines')->whereNull('unit_cost')->value('value');
        // Before the costed receipt: 3 pcs at 20.000/10; after it: 3 pcs at 33.000/15.
        expect($uncosted)->toBeIn([Money::mulDiv(20_000, 3_000, 10_000), Money::mulDiv(33_000, 3_000, 15_000)]);
        expect((int) DB::table('stock_balances')->where('product_id', $this->p[0]->id)->value('value'))->toBe(33_000 + $uncosted);
        expectReceivingInvariants();
    });

    it('locks multi-product receipts in a fixed order, so opposite orders never deadlock a user', function () {
        [$a, $b, $c] = $this->p->all();
        $results = Race::run([
            fn () => raceReceive($this->receivers[0], [[$a, 1_000, 100], [$b, 1_000, 100], [$c, 1_000, 100]]),
            fn () => raceReceive($this->receivers[1], [[$c, 1_000, 100], [$b, 1_000, 100], [$a, 1_000, 100]]),
            fn () => raceReceive($this->receivers[2], [[$b, 1_000, 100], [$c, 1_000, 100], [$a, 1_000, 100]]),
            fn () => raceReceive($this->receivers[3], [[$c, 1_000, 100], [$a, 1_000, 100]]),
        ]);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results));
        expect(DB::table('stock_balances')->where('product_id', $b->id)->value('qty_milli'))->toBe(3_000)
            ->and(DB::table('stock_balances')->where('product_id', $c->id)->value('qty_milli'))->toBe(4_000);
        expectReceivingInvariants();
    });

    it('posts one document for simultaneous duplicates of one key', function () {
        $key = (string) Str::uuid();
        $results = Race::run(array_fill(0, 4, fn () => raceReceive($this->receivers[0], [[$this->p[1], 2_000, 500]], $key)));

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results))
            ->and(collect($results)->pluck('value.number')->unique())->toHaveCount(1)
            ->and(collect($results)->where('value.replayed', false))->toHaveCount(1)
            ->and(DB::table('stock_balances')->where('product_id', $this->p[1]->id)->value('qty_milli'))->toBe(2_000);
        expectReceivingInvariants();
    });
});
