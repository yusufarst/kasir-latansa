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
 * FT-INV-01 and FT-INV-02 under real contention: parallel issues never drive a blocked balance
 * negative (INV-11) and their numbers stay unique and gap-free; a count post racing a sale applies
 * BR-16 to whatever balance it locks; a count posts once; a product's first count line is saved once.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->admin2 = userWithRole('admin', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->product = Product::factory()->create(['price' => 5_000, 'unit_id' => $pcs]);
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->product->id, 'entered_qty_milli' => 10_000, 'unit_cost' => 2_000]]));
});

function raceCall($test, $user, string $method, string $uri, array $body = []): string
{
    return $test->actingAs($user)->json($method, $uri, ['client_uuid' => (string) Str::uuid()] + $body)->json('error.code') ?? 'OK';
}

describe('FT-INV-01 and FT-INV-02 (concurrency)', function () {
    it('never issues below zero while negative stock is blocked', function () {
        $issue = fn () => raceCall($this, $this->admin, 'POST', '/stock/issue', ['reason' => 'rusak', 'lines' => [['product_id' => $this->product->id, 'entered_qty_milli' => 3000]]]);
        $results = Race::run([$issue, $issue, $issue, $issue]);
        expect(collect($results)->every('ok'))->toBeTrue(json_encode($results));
        $codes = collect($results)->pluck('value')->countBy()->all();
        ksort($codes); // the order in which the four racers finish is not fixed
        expect($codes)->toBe(['INSUFFICIENT_STOCK' => 1, 'OK' => 3]);

        expect(DB::table('stock_balances')->value('qty_milli'))->toBe(1_000)
            ->and(DB::table('stock_documents')->where('type', 'BK')->pluck('number')->map(fn ($n) => (int) substr($n, -4))->sort()->values()->all())->toBe([1, 2, 3]);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('applies the counted difference to the balance it locks when a sale races the post', function () {
        $count = $this->actingAs($this->admin)->postJson('/stock/counts', ['client_uuid' => (string) Str::uuid()])->json('document_id');
        $this->actingAs($this->admin)->putJson("/stock/counts/$count/lines", ['client_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'counted_qty_milli' => 9000])->assertOk();
        $this->actingAs($this->admin)->postJson("/stock/counts/$count/review", ['client_uuid' => (string) Str::uuid()])->assertOk();
        $this->actingAs($this->admin2)->post('/shifts', ['opening_float' => 0, 'client_uuid' => (string) Str::uuid()]);
        $cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');

        $sale = fn () => raceCall($this, $this->admin2, 'POST', '/pos/checkout', [
            'lines' => [['product_id' => $this->product->id, 'qty_milli' => 2000, 'expected_price' => 5_000]],
            'payments' => [['payment_method_id' => $cash, 'tendered' => 10_000]],
        ]);
        $post = fn () => raceCall($this, $this->admin, 'POST', "/stock/counts/$count/post");
        $results = Race::run([$sale, $post]);
        expect(collect($results)->pluck('value')->all())->toBe(['OK', 'OK'], json_encode($results));

        // 10 − 2 sold − 1 counted difference, in either order (BR-16).
        expect(DB::table('stock_balances')->value('qty_milli'))->toBe(7_000);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('posts a count once when posts and a cancel race', function () {
        $count = $this->actingAs($this->admin)->postJson('/stock/counts', ['client_uuid' => (string) Str::uuid()])->json('document_id');
        $this->actingAs($this->admin)->putJson("/stock/counts/$count/lines", ['client_uuid' => (string) Str::uuid(), 'product_id' => $this->product->id, 'counted_qty_milli' => 8000])->assertOk();
        $this->actingAs($this->admin)->postJson("/stock/counts/$count/review", ['client_uuid' => (string) Str::uuid()])->assertOk();
        $post = fn () => raceCall($this, $this->admin, 'POST', "/stock/counts/$count/post");
        $cancel = fn () => raceCall($this, $this->admin2, 'POST', "/stock/counts/$count/cancel");

        $codes = collect(Race::run([$post, $post, $cancel]))->pluck('value');
        expect($codes->filter(fn ($c) => $c === 'OK'))->toHaveCount(1)
            ->and($codes->filter(fn ($c) => $c === 'DOCUMENT_STATE'))->toHaveCount(2);
        $posted = DB::table('stock_documents')->where('id', $count)->value('status') === 'POSTED';
        expect(DB::table('stock_movements')->where('type', 'COUNT')->count())->toBe($posted ? 1 : 0)
            ->and(DB::table('stock_balances')->value('qty_milli'))->toBe($posted ? 8_000 : 10_000);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('saves a product\'s first count line once when two counters race', function () {
        $count = $this->actingAs($this->admin)->postJson('/stock/counts', ['client_uuid' => (string) Str::uuid()])->json('document_id');
        $save = fn ($user, $qty) => fn () => raceCall($this, $user, 'PUT', "/stock/counts/$count/lines", ['product_id' => $this->product->id, 'counted_qty_milli' => $qty]);

        $codes = collect(Race::run([$save($this->admin, 4000), $save($this->admin2, 6000)]))->pluck('value')->sort()->values()->all();
        expect($codes)->toBe(['OK', 'STALE_VERSION'])
            ->and(DB::table('stock_count_lines')->count())->toBe(1)
            ->and(DB::table('stock_count_lines')->value('version'))->toBe(1);
    });
});
