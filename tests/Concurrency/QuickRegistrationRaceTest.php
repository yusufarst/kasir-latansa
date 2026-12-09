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
 * FT-PROD-02 and FT-INV-02 under real contention (docs/06 §2): quick registrations and one-line
 * corrections racing each other and a sale, each worker in its own process and connection. The ledger
 * invariants (INV-01, INV-11), unique numbers and one record per key are checked after every scenario.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->admin2 = userWithRole('admin', [$this->outlet]);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->product = Product::factory()->create(['price' => 5_000, 'unit_id' => $this->pcs]);
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->product->id, 'entered_qty_milli' => 10_000, 'unit_cost' => 2_000]]));
});

/** What a worker reports back from one HTTP call: the error code or OK, plus the number when there is one. */
function qrRaceCall($test, $user, string $uri, array $body): array
{
    $r = $test->actingAs($user)->postJson($uri, $body + ['client_uuid' => (string) Str::uuid()]);

    return ['code' => $r->json('error.code') ?? 'OK', 'number' => $r->json('number'), 'replayed' => $r->json('replayed')];
}

function qrRaceNew(array $extra = []): array
{
    return $extra + ['mode' => 'new', 'context' => 'pos', 'code' => '8991234599990', 'name' => 'Penggaris 30 cm', 'unit_id' => Unit::query()->where('code', 'pcs')->value('id'), 'price' => 4000, 'opening_qty_milli' => 5000];
}

describe('FT-PROD-02 and FT-INV-02 (concurrency)', function () {
    it('gives a barcode registered twice at once to one product, with one opening count and no number gap', function () {
        $register = fn () => qrRaceCall($this, $this->admin, '/products/quick', qrRaceNew());
        $other = fn () => qrRaceCall($this, $this->admin2, '/products/quick', qrRaceNew(['name' => 'Penggaris besi']));
        $results = Race::run([$register, $other, $register]);

        expect(collect($results)->every('ok'))->toBeTrue(json_encode($results));
        $codes = collect($results)->pluck('value.code')->countBy()->all();
        ksort($codes);
        expect($codes)->toBe(['BARCODE_TAKEN' => 2, 'OK' => 1], json_encode($results));
        expect(Product::query()->count())->toBe(2)
            ->and(DB::table('product_barcodes')->where('code', '8991234599990')->count())->toBe(1)
            ->and(DB::table('stock_documents')->where('source', 'quick_register')->pluck('number')->all())->toHaveCount(1)
            ->and(DB::table('document_sequences')->where('doc_type', 'SO')->value('last_no'))->toBe(1)
            ->and(DB::table('stock_movements')->where('type', 'COUNT')->count())->toBe(1);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('registers the same request once when it is sent in parallel with one key', function () {
        $body = qrRaceNew(['client_uuid' => (string) Str::uuid()]);
        $send = fn () => qrRaceCall($this, $this->admin, '/products/quick', $body);
        $results = Race::run([$send, $send, $send]);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['code'] === 'OK'))->toBeTrue(json_encode($results));
        expect(collect($results)->pluck('value.replayed')->filter()->count())->toBe(2)
            ->and(collect($results)->pluck('value.number')->unique()->count())->toBe(1)
            ->and(Product::query()->count())->toBe(2)
            ->and(DB::table('stock_movements')->where('type', 'COUNT')->count())->toBe(1);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('gives parallel registrations distinct codes and consecutive SO numbers', function () {
        $workers = array_map(fn ($i) => fn () => qrRaceCall($this, $this->admin, '/products/quick', qrRaceNew(['code' => "89912345999$i", 'name' => "Penggaris $i"])), [1, 2, 3, 4]);
        $results = Race::run($workers);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['code'] === 'OK'))->toBeTrue(json_encode($results));
        expect(DB::table('stock_documents')->where('source', 'quick_register')->pluck('number')->map(fn ($n) => (int) substr($n, -4))->sort()->values()->all())->toBe([1, 2, 3, 4])
            ->and(Product::query()->pluck('code')->unique()->count())->toBe(5);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('applies a one-line correction to the balance it locks when a sale races it', function () {
        $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 0, 'client_uuid' => (string) Str::uuid()]);
        $cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
        $sale = fn () => qrRaceCall($this, $this->kasir, '/pos/checkout', [
            'lines' => [['product_id' => $this->product->id, 'qty_milli' => 2000, 'expected_price' => 5_000]],
            'payments' => [['payment_method_id' => $cash, 'tendered' => 10_000]],
        ]);
        $correct = fn () => qrRaceCall($this, $this->admin, '/stock/corrections', ['product_id' => $this->product->id, 'counted_qty_milli' => 4000]);
        $results = Race::run([$sale, $correct]);
        expect(collect($results)->pluck('value.code')->all())->toBe(['OK', 'OK'], json_encode($results));

        // The correction reads the balance under its lock: either it ran after the sale (10 − 2 = 8, set to 4) or
        // before it (10, set to 4, then 2 sold), and the ledger agrees with the balance either way.
        $balance = DB::table('stock_balances')->where('product_id', $this->product->id)->value('qty_milli');
        $delta = (int) DB::table('stock_count_lines')->value('delta_qty_milli');
        expect([$balance, $delta])->toBeIn([[4_000, -4_000], [2_000, -6_000]]);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('numbers parallel corrections without gaps and never drives a blocked balance negative', function () {
        $correct = fn (int $qty) => fn () => qrRaceCall($this, $this->admin, '/stock/corrections', ['product_id' => $this->product->id, 'counted_qty_milli' => $qty]);
        $results = Race::run([$correct(3000), $correct(0), $correct(7000)]);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['code'] === 'OK'))->toBeTrue(json_encode($results));
        expect(DB::table('stock_documents')->where('source', 'correction')->pluck('number')->map(fn ($n) => (int) substr($n, -4))->sort()->values()->all())->toBe([1, 2, 3])
            ->and(DB::table('stock_balances')->where('product_id', $this->product->id)->value('qty_milli'))->toBeIn([3000, 0, 7000]);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });
})->group('concurrency');
