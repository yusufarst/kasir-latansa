<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Money;
use App\Support\Stock\Receiving;
use App\Support\Tx;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-SALE-02 under real contention (docs/06 §2 concurrency harness): cashiers in separate processes
 * and connections race for the same stock, keys, shift and numbers. After every scenario the
 * ledger, the sale totals and the numbering are checked.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->cashiers = collect(range(1, 4))->map(function ($i) {
        $user = userWithRole('cashier', [$this->outlet], ['name' => "Kasir $i"]);
        DB::table('shifts')->insert(['outlet_id' => $this->outlet->id, 'user_id' => $user->id, 'status' => 'OPEN', 'opening_float' => 0,
            'opened_at' => now(), 'business_date' => now('Asia/Jakarta')->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    });
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->p = collect(range(1, 3))->map(fn ($i) => Product::factory()->create(['name' => "Barang $i", 'price' => 1000 * $i, 'unit_id' => $pcs])->fresh());
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [
        ['product_id' => $this->p[0]->id, 'entered_qty_milli' => 1_000, 'unit_cost' => 700],
        ['product_id' => $this->p[1]->id, 'entered_qty_milli' => 50_000, 'unit_cost' => 1300],
        ['product_id' => $this->p[2]->id, 'entered_qty_milli' => 15_000, 'unit_cost' => 2200],
    ]));
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
});

/** One checkout over HTTP as the cashier; lines as [product, qty in thousandths, shown price?]. */
function raceCheckout(User $cashier, array $lines, ?string $key = null, int $tendered = 999_999): array
{
    $body = [
        'client_uuid' => $key ?? (string) Str::uuid(),
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'qty_milli' => $l[1], 'expected_price' => $l[2] ?? $l[0]->price], $lines),
        'payments' => [['payment_method_id' => DB::table('payment_methods')->where('kind', 'cash')->value('id'), 'tendered' => $tendered]],
    ];
    $r = test()->actingAs($cashier)->postJson('/pos/checkout', $body);
    $json = json_decode((string) $r->getContent(), true) ?? [];

    return ['status' => $r->status(), 'code' => $json['error']['code'] ?? null, 'number' => $json['number'] ?? null, 'replayed' => $json['replayed'] ?? null];
}

/** Ledger = balances, totals = lines = payments, one movement per tracked line, unique gap-free numbers. */
function expectCheckoutInvariants(): void
{
    foreach (DB::table('stock_balances')->get() as $b) {
        $sum = DB::table('stock_movements')->where('outlet_id', $b->outlet_id)->where('product_id', $b->product_id)
            ->selectRaw('coalesce(sum(qty_milli), 0) AS q, coalesce(sum(value), 0) AS v')->first();
        expect((int) $sum->q)->toBe((int) $b->qty_milli)->and((int) $sum->v)->toBe((int) $b->value)
            ->and((int) $b->qty_milli)->toBeGreaterThanOrEqual(0);
    }
    $sales = Sale::query()->with(['lines', 'payments'])->get();
    foreach ($sales as $sale) {
        expect($sale->grand_total)->toBe($sale->lines->sum('net_amount'))->and($sale->grand_total)->toBe($sale->payments->sum('amount'))
            ->and(DB::table('stock_movements')->where('type', 'SALE')->whereIn('source_id', $sale->lines->pluck('id'))->count())->toBe($sale->lines->count());
    }
    $numbers = $sales->pluck('number')->map(fn ($n) => (int) substr($n, -4))->sort()->values()->all();
    expect($numbers)->toBe($numbers === [] ? [] : range(1, count($numbers)));
    expect(DB::table('idempotency_keys')->where('action', 'pos.checkout')->count())->toBe($sales->count());
}

describe('FT-SALE-02', function () {
    it('sells the last unit to exactly one of two cashiers', function () {
        $results = Race::run([
            fn () => raceCheckout($this->cashiers[0], [[$this->p[0], 1000]]),
            fn () => raceCheckout($this->cashiers[1], [[$this->p[0], 1000]]),
        ]);

        $codes = collect($results)->pluck('value.code');
        expect($codes->filter(fn ($c) => $c === null))->toHaveCount(1, json_encode($results))
            ->and($codes->filter(fn ($c) => $c === 'INSUFFICIENT_STOCK'))->toHaveCount(1);
        expect(DB::table('stock_balances')->where('product_id', $this->p[0]->id)->value('qty_milli'))->toBe(0);
        expectCheckoutInvariants();
    });

    it('completes carts with the same products in opposite order without a deadlock reaching anyone', function () {
        [$a, $b, $c] = $this->p->all();
        $results = Race::run([
            fn () => raceCheckout($this->cashiers[0], [[$b, 1000], [$c, 1000]]),
            fn () => raceCheckout($this->cashiers[1], [[$c, 1000], [$b, 1000]]),
            fn () => raceCheckout($this->cashiers[2], [[$b, 2000], [$c, 1000], [$b, 1000]]),
            fn () => raceCheckout($this->cashiers[3], [[$c, 2000], [$b, 1000]]),
        ]);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results));
        expect(DB::table('stock_balances')->where('product_id', $b->id)->value('qty_milli'))->toBe(50_000 - 6_000)
            ->and(DB::table('stock_balances')->where('product_id', $c->id)->value('qty_milli'))->toBe(15_000 - 5_000);
        expectCheckoutInvariants();
    });

    it('records one sale for simultaneous duplicates and refuses the same key with different data', function () {
        $key = (string) Str::uuid();
        $same = Race::run(array_fill(0, 4, fn () => raceCheckout($this->cashiers[0], [[$this->p[1], 1000]], $key)));
        expect(collect($same)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($same))
            ->and(collect($same)->pluck('value.number')->unique())->toHaveCount(1)
            ->and(collect($same)->where('value.replayed', false))->toHaveCount(1);

        $other = (string) Str::uuid();
        $diff = Race::run(array_map(fn ($q) => fn () => raceCheckout($this->cashiers[1], [[$this->p[1], $q]], $other), [1000, 2000, 3000]));
        expect(collect($diff)->pluck('value.code')->filter(fn ($c) => $c === 'IDEMPOTENCY_CONFLICT'))->toHaveCount(2, json_encode($diff));
        expect(Sale::query()->count())->toBe(2);
        expectCheckoutInvariants();
    });

    it('replays a resubmission that races an in-flight commit, so a lost response never duplicates', function () {
        $key = (string) Str::uuid();
        $results = Race::run([
            fn () => raceCheckout($this->cashiers[0], [[$this->p[2], 1000]], $key),
            function () use ($key) {
                usleep(30_000);
                $status = json_decode((string) test()->actingAs($this->cashiers[0])->getJson("/pos/checkout/$key")->getContent(), true);

                // "Not recorded" may mean still in flight: the client resubmits the same key.
                return ['status_seen' => $status['recorded']] + raceCheckout($this->cashiers[0], [[$this->p[2], 1000]], $key);
            },
        ]);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results))
            ->and($results[0]['value']['number'])->toBe($results[1]['value']['number'])
            ->and(Sale::query()->count())->toBe(1);
        expectCheckoutInvariants();
    });

    it('never charges a mixed price when a checkout races a price change', function () {
        $product = $this->p[1];
        $edit = productPayload(['name' => $product->name, 'code' => $product->code, 'unit_id' => $product->unit_id, 'price' => 2500, 'version' => $product->version]);
        unset($edit['client_uuid']);

        [$sale, $change] = Race::run([
            fn () => raceCheckout($this->cashiers[0], [[$product, 1000]]),
            fn () => test()->actingAs($this->admin)->putJson("/products/{$product->id}", $edit)->status(),
        ]);

        expect($change['value'])->toBe(302, json_encode([$sale, $change]));
        if ($sale['value']['code'] === null) {
            expect(Sale::query()->sole()->lines->sole()->unit_price)->toBe(2000); // committed before the edit
        } else {
            expect($sale['value']['code'])->toBe('PRICE_CHANGED')->and(Sale::query()->count())->toBe(0);
        }
        expect($product->fresh()->price)->toBe(2500);
        expectCheckoutInvariants();
    });

    it('either puts a sale into the shift or refuses it when the shift is being closed', function () {
        $cashier = $this->cashiers[0];
        $shiftId = DB::table('shifts')->where('user_id', $cashier->id)->value('id');
        [$sale] = Race::run([
            fn () => raceCheckout($cashier, [[$this->p[1], 1000]]),
            fn () => Tx::run(function () use ($shiftId) {
                DB::select('SELECT id FROM shifts WHERE id = ? FOR UPDATE', [$shiftId]);
                DB::update("UPDATE shifts SET status = 'COUNTED', counted_at = now() WHERE id = ?", [$shiftId]);

                return DB::table('sales')->where('shift_id', $shiftId)->sum('grand_total');
            }),
        ]);

        expect(in_array($sale['value']['code'], [null, 'SHIFT_COUNTED'], true))->toBeTrue(json_encode($sale));
        expect(Sale::query()->count())->toBe($sale['value']['code'] === null ? 1 : 0);
        expectCheckoutInvariants();
    });

    it('keeps the moving average of some serial order when a sale races a receiving', function () {
        // Barang 3: 15 pcs worth 33.000 (BR-15 example). Sell 4 and receive 5 at 2.600 concurrently.
        $product = $this->p[2];
        [$sale] = Race::run([
            fn () => raceCheckout($this->cashiers[0], [[$product, 4000]]),
            fn () => Tx::run(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $product->id, 'entered_qty_milli' => 5000, 'unit_cost' => 2600]])),
        ]);
        expect($sale['value']['code'])->toBeNull(json_encode($sale));

        $cost = Sale::query()->sole()->lines->sole()->cost_amount;
        $saleFirst = [Money::mulDiv(33000, 4000, 15000), 33000 - Money::mulDiv(33000, 4000, 15000) + 13000];
        $receiveFirst = [Money::mulDiv(46000, 4000, 20000), 46000 - Money::mulDiv(46000, 4000, 20000)];
        $final = (int) DB::table('stock_balances')->where('product_id', $product->id)->value('value');
        expect(in_array([$cost, $final], [$saleFirst, $receiveFirst], true))->toBeTrue(json_encode([$cost, $final, $saleFirst, $receiveFirst]));
        expect(DB::table('stock_balances')->where('product_id', $product->id)->value('qty_milli'))->toBe(16_000);
        expectCheckoutInvariants();
    });

    it('numbers parallel sales uniquely and without gaps', function () {
        $results = Race::run($this->cashiers->map(fn ($c) => fn () => raceCheckout($c, [[$this->p[1], 1000]]))->all());

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 200))->toBeTrue(json_encode($results))
            ->and(collect($results)->pluck('value.number')->unique())->toHaveCount(4);
        expectCheckoutInvariants();
    });

    it('turns a held balance lock into BUSY and writes nothing', function () {
        $hold = Race::pdo();
        $hold->beginTransaction();
        $hold->query("SELECT 1 FROM stock_balances WHERE product_id = {$this->p[1]->id} FOR UPDATE");
        [$sale] = Race::run([fn () => raceCheckout($this->cashiers[0], [[$this->p[1], 1000]])]);
        $hold->rollBack();

        expect($sale['value'])->status->toBe(503)->code->toBe('BUSY');
        expect(Sale::query()->count())->toBe(0);
        expectCheckoutInvariants();
    });
});

describe('FT-SALE-02 (single connection)', function () {
    it('rolls an injected failure after the movements back completely, number included', function () {
        // A trigger on the audit insert, the last write of a checkout, fails the whole transaction.
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION fail_sale_audit() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN IF NEW.event = 'sale.completed' THEN RAISE EXCEPTION 'injected failure'; END IF; RETURN NEW; END; $$;
            CREATE TRIGGER fail_sale_audit BEFORE INSERT ON audit_logs FOR EACH ROW EXECUTE FUNCTION fail_sale_audit();
            SQL);
        config(['logging.default' => 'null']); // the 500 is deliberate; keep its trace out of the test output
        $failed = raceCheckout($this->cashiers[0], [[$this->p[1], 1000]]);
        expect($failed['status'])->toBe(500);
        expect(Sale::query()->count())->toBe(0)
            ->and(DB::table('sale_lines')->count())->toBe(0)
            ->and(DB::table('stock_movements')->where('type', 'SALE')->count())->toBe(0)
            ->and(DB::table('document_sequences')->where('doc_type', 'SALE')->count())->toBe(0)
            ->and(DB::table('idempotency_keys')->where('action', 'pos.checkout')->count())->toBe(0)
            ->and(DB::table('stock_balances')->where('product_id', $this->p[1]->id)->value('qty_milli'))->toBe(50_000);

        DB::unprepared('DROP TRIGGER fail_sale_audit ON audit_logs; DROP FUNCTION fail_sale_audit();');
        expect(raceCheckout($this->cashiers[0], [[$this->p[1], 1000]])['number'])->toEndWith('-0001');
        expectCheckoutInvariants();
    });
});
