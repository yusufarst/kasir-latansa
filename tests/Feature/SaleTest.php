<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use App\Support\Shifts\ShiftCash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * FT-SALE-01 (without discounts, which arrive with VS12), FT-SALE-02 and FT-SHIFT-01 (open), docs/06
 * §4: checkout C-01 end to end over HTTP against PostgreSQL 18. Races between processes are in
 * tests/Concurrency/CheckoutRaceTest.php.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Sari Kasir']);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $meter = Unit::query()->where('code', 'm')->value('id');
    $this->pulpen = Product::factory()->create(['code' => 'P000003', 'name' => 'Pulpen gel', 'price' => 4500, 'unit_id' => $pcs]);
    $this->kertas = Product::factory()->create(['code' => 'P000001', 'name' => 'HVS A4', 'price' => 52000, 'unit_id' => $pcs]);
    $this->plastik = Product::factory()->create(['code' => 'P000010', 'name' => 'Plastik sampul', 'price' => 9999, 'unit_id' => $meter]);
    $this->kantong = Product::factory()->create(['code' => 'P000012', 'name' => 'Kantong', 'price' => 500, 'unit_id' => $pcs, 'track_stock' => false]);
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [
        ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 10_000, 'unit_cost' => 2000],
        ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 5_000, 'unit_cost' => 2600],
        ['product_id' => $this->kertas->id, 'entered_qty_milli' => 3_000, 'unit_cost' => 3333],
        ['product_id' => $this->plastik->id, 'entered_qty_milli' => 50_000, 'unit_cost' => 1500],
    ]));
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->qris = DB::table('payment_methods')->where('name', 'QRIS')->value('id');
});

function openShift(User $user, int $float = 200000): void
{
    test()->actingAs($user)->post('/shifts', ['opening_float' => $float, 'client_uuid' => (string) Str::uuid()])->assertRedirect('/pos');
}

/** A checkout request body; lines as [product, qty in thousandths, shown price]. */
function cart(array $lines, array $payments, ?string $key = null): array
{
    return [
        'client_uuid' => $key ?? (string) Str::uuid(),
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'qty_milli' => $l[1], 'expected_price' => $l[2] ?? $l[0]->price], $lines),
        'payments' => $payments,
    ];
}

function balance(Product $product): object
{
    return DB::table('stock_balances')->where('product_id', $product->id)->first();
}

/** INV-01, INV-02 and INV-04 over everything written so far. */
function expectSalesInvariants(): void
{
    foreach (DB::table('stock_balances')->get() as $b) {
        $sum = DB::table('stock_movements')->where('outlet_id', $b->outlet_id)->where('product_id', $b->product_id)
            ->selectRaw('coalesce(sum(qty_milli), 0) AS q, coalesce(sum(value), 0) AS v')->first();
        $last = DB::table('stock_movements')->where('outlet_id', $b->outlet_id)->where('product_id', $b->product_id)->orderByDesc('id')->first();
        expect((int) $sum->q)->toBe((int) $b->qty_milli)->and((int) $sum->v)->toBe((int) $b->value);
        if ($last) {
            expect((int) $last->qty_after_milli)->toBe((int) $b->qty_milli)->and((int) $last->value_after)->toBe((int) $b->value);
        }
    }
    foreach (Sale::query()->with(['lines', 'payments'])->get() as $sale) {
        expect($sale->subtotal)->toBe($sale->lines->sum('line_amount'))
            ->and($sale->grand_total)->toBe($sale->lines->sum('net_amount'))
            ->and($sale->grand_total)->toBe($sale->payments->sum('amount'));
        $cash = $sale->payments->firstWhere('kind', 'cash');
        expect($sale->change_amount)->toBe($cash ? $sale->cash_tendered - $cash->amount : 0);
        foreach ($sale->lines->where('track_stock', true) as $line) {
            expect(DB::table('stock_movements')->where('source_type', 'sale_line')->where('source_id', $line->id)->where('type', 'SALE')->count())->toBe(1);
        }
        foreach ($sale->lines->where('track_stock', false) as $line) {
            expect(DB::table('stock_movements')->where('source_type', 'sale_line')->where('source_id', $line->id)->exists())->toBeFalse();
        }
    }
}

describe('FT-SHIFT-01', function () {
    it('opens a shift with a float, prefilled from the previous shift, and refuses a second open', function () {
        $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->component('pos/index')->where('shift', null)->where('suggestedFloat', 0));
        openShift($this->kasir, 150000);
        $this->get('/pos')->assertInertia(fn ($p) => $p->where('shift.status', 'OPEN')->where('shift.openingFloat', 150000));

        $this->from('/pos')->post('/shifts', ['opening_float' => 100000, 'client_uuid' => (string) Str::uuid()])
            ->assertSessionHasErrors(['form' => 'Anda masih punya shift yang terbuka di outlet ini.']);
        $this->post('/shifts', ['opening_float' => -1, 'client_uuid' => (string) Str::uuid()])->assertSessionHasErrors('opening_float');
        expect(DB::table('shifts')->count())->toBe(1)->and(auditEvents('shift.opened'))->toHaveCount(1);

        DB::table('shifts')->update(['status' => 'CLOSED', 'difference' => 0, 'closed_at' => now()]);
        $this->get('/pos')->assertInertia(fn ($p) => $p->where('shift', null)->where('suggestedFloat', 150000));
    });

    it('replays a repeated open with the same key instead of failing', function () {
        $key = (string) Str::uuid();
        $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 50000, 'client_uuid' => $key])->assertRedirect('/pos');
        $this->post('/shifts', ['opening_float' => 50000, 'client_uuid' => $key])->assertRedirect('/pos')->assertSessionHasNoErrors();
        expect(DB::table('shifts')->count())->toBe(1);
    });
});

describe('FT-SALE-01', function () {
    it('takes cash to the rupiah: no rounding of the total, the tendered amount or the change (KASIR-GAP-007)', function () {
        // Owner decision 2026-12-13: no cash rounding. 1,333 m of Plastik at 9.999 is 13.329, paid in cash as is.
        openShift($this->kasir);
        $short = $this->postJson('/pos/checkout', cart([[$this->plastik, 1333]], [['payment_method_id' => $this->cash, 'tendered' => 13328]]));
        expect($short->status())->toBe(422)->and(Sale::query()->count())->toBe(0);
        $this->postJson('/pos/checkout', cart([[$this->plastik, 1333]], [['payment_method_id' => $this->cash, 'tendered' => 13329]]))
            ->assertOk()->assertJson(['grand_total' => 13329, 'cash_tendered' => 13329, 'change_amount' => 0]);
        $this->postJson('/pos/checkout', cart([[$this->plastik, 1333]], [['payment_method_id' => $this->cash, 'tendered' => 13330]]))
            ->assertOk()->assertJson(['grand_total' => 13329, 'cash_tendered' => 13330, 'change_amount' => 1]);
        // The drawer expects exactly what was taken: float 200.000 + 2 × 13.329.
        $shift = DB::table('shifts')->where('user_id', $this->kasir->id)->value('id');
        expect(ShiftCash::totals((int) $shift)['expected_cash'])->toBe(200_000 + 2 * 13_329);
        expectSalesInvariants();
    });

    it('sells for cash with change, snapshots, costs, movements, number and audit', function () {
        openShift($this->kasir);
        // Pulpen: 15 pcs worth 33.000 (BR-15 example); 4 sold → cost mulDiv(33.000, 4, 15) = 8.800.
        $response = $this->postJson('/pos/checkout', cart([[$this->pulpen, 4000], [$this->kantong, 2000]], [['payment_method_id' => $this->cash, 'tendered' => 50000]]))
            ->assertOk()->assertJson(['grand_total' => 19000, 'cash_tendered' => 50000, 'change_amount' => 31000, 'replayed' => false]);

        $sale = Sale::query()->with(['lines', 'payments'])->sole();
        expect($response->json('number'))->toBe($sale->number)->toMatch('/^LTS1-\d{6}-0001$/')
            ->and($sale)->user_id->toBe($this->kasir->id)->outlet_id->toBe($this->outlet->id)->status->toBe('COMPLETED')
            ->and($sale->lines[0])->product_name->toBe('Pulpen gel')->unit_code->toBe('pcs')->unit_price->toBe(4500)
            ->line_amount->toBe(18000)->cost_amount->toBe(8800)->cost_missing->toBeFalse()
            ->and($sale->lines[1])->track_stock->toBeFalse()->cost_amount->toBe(0)
            ->and($sale->payments->sole())->kind->toBe('cash')->amount->toBe(19000);
        expect(balance($this->pulpen))->qty_milli->toBe(11000)->value->toBe(24200);
        expect(DB::table('stock_balances')->where('product_id', $this->kantong->id)->exists())->toBeFalse();
        expect(auditEvents('sale.completed')->sole()->data['grand_total'])->toBe(19000);
        expectSalesInvariants();

        // A later price change never touches the sale's snapshot (BR-20).
        $this->pulpen->forceFill(['price' => 5000])->save();
        expect($sale->lines[0]->fresh()->unit_price)->toBe(4500);
    });

    it('rounds decimal lines HALF_UP and pays exactly with QRIS', function () {
        openShift($this->kasir);
        // 1,333 m × 9.999 = 13.328,667 → 13.329 (BR-03).
        $this->postJson('/pos/checkout', cart([[$this->plastik, 1333]], [['payment_method_id' => $this->qris, 'amount' => 13329]]))
            ->assertOk()->assertJson(['grand_total' => 13329, 'change_amount' => 0, 'cash_tendered' => null]);
        expect(Sale::query()->sole()->payments->sole())->kind->toBe('noncash')->method_name->toBe('QRIS');
        $this->postJson('/pos/checkout', cart([[$this->plastik, 1000]], [['payment_method_id' => $this->qris, 'amount' => 9000]]))
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION');
        $this->postJson('/pos/checkout', cart([[$this->pulpen, 1500]], [['payment_method_id' => $this->qris, 'amount' => 6750]]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.qty_milli' => ['Jumlah tidak valid.']]);
        expectSalesInvariants();
    });

    it('applies BR-07 payment rules', function () {
        openShift($this->kasir);
        $pay = fn (array $payments) => $this->postJson('/pos/checkout', cart([[$this->kertas, 1000]], $payments));
        $pay([['payment_method_id' => $this->cash, 'tendered' => 51999]])->assertStatus(422)->assertJsonPath('error.fields', ['payments.0.tendered' => ['Uang diterima kurang dari tagihan.']]);
        $pay([['payment_method_id' => $this->qris, 'amount' => 60000]])->assertStatus(422);
        $pay([['payment_method_id' => $this->cash, 'tendered' => 60000], ['payment_method_id' => $this->cash, 'tendered' => 60000]])->assertStatus(422);
        $pay([['payment_method_id' => $this->qris, 'amount' => 52000], ['payment_method_id' => $this->cash, 'tendered' => 1000]])->assertStatus(422);
        DB::table('payment_methods')->where('id', $this->qris)->update(['requires_reference' => true]);
        $pay([['payment_method_id' => $this->qris, 'amount' => 52000]])->assertStatus(422)->assertJsonPath('error.fields', ['payments.0.reference' => ['Isi nomor referensi pembayaran.']]);
        // Split: QRIS 30.000 + cash tendered 50.000 → cash applied 22.000, change 28.000.
        $pay([['payment_method_id' => $this->qris, 'amount' => 30000, 'reference' => 'QR-1'], ['payment_method_id' => $this->cash, 'tendered' => 50000]])
            ->assertOk()->assertJson(['change_amount' => 28000]);
        expect(Sale::query()->count())->toBe(1);
        expectSalesInvariants();
    });

    it('takes the business date and number day from WIB, so 00:10 WIB belongs to the new day', function () {
        openShift($this->kasir);
        $this->travelTo(new DateTimeImmutable('2026-12-05 17:10:00 UTC')); // 00:10 WIB on 6 December
        $this->postJson('/pos/checkout', cart([[$this->pulpen, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 5000]]))
            ->assertOk()->assertJsonPath('number', 'LTS1-261206-0001');
        expect(Sale::query()->sole()->business_date->format('Y-m-d'))->toBe('2026-12-06');
    });
});

describe('FT-SALE-02', function () {
    it('replays the same key with the first result and refuses a different payload with it', function () {
        openShift($this->kasir);
        $body = cart([[$this->pulpen, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 10000]]);
        $first = $this->postJson('/pos/checkout', $body)->assertOk()->json();
        $this->postJson('/pos/checkout', $body)->assertOk()->assertJson(['number' => $first['number'], 'replayed' => true, 'change_amount' => 5500]);
        $this->postJson('/pos/checkout', ['payments' => [['payment_method_id' => $this->cash, 'tendered' => 20000]]] + $body)
            ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(Sale::query()->count())->toBe(1);
    });

    it('lists every line whose price changed and writes nothing', function () {
        openShift($this->kasir);
        $this->postJson('/pos/checkout', cart([[$this->pulpen, 1000, 4000], [$this->kertas, 1000, 50000], [$this->plastik, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 100000]]))
            ->assertStatus(409)->assertJsonPath('error.code', 'PRICE_CHANGED')
            ->assertJsonPath('error.message', 'Harga 2 barang berubah. Periksa dengan pelanggan, lalu bayar lagi.')
            ->assertJsonPath('error.details.lines', [
                ['product_id' => $this->pulpen->id, 'price' => 4500, 'shown' => 4000],
                ['product_id' => $this->kertas->id, 'price' => 52000, 'shown' => 50000],
            ]);
        expect(Sale::query()->count())->toBe(0)->and(DB::table('stock_movements')->where('type', 'SALE')->count())->toBe(0)
            ->and(DB::table('idempotency_keys')->where('action', 'pos.checkout')->count())->toBe(0);
    });

    it('refuses products that cannot be sold, listing them all', function () {
        openShift($this->kasir);
        $this->kertas->forceFill(['is_active' => false])->save();
        $this->plastik->forceFill(['price' => 0])->save();
        $this->postJson('/pos/checkout', cart([[$this->kertas, 1000, 52000], [$this->plastik, 1000, 9999]], [['payment_method_id' => $this->cash, 'tendered' => 100000]]))
            ->assertStatus(409)->assertJsonPath('error.code', 'PRODUCT_NOT_SELLABLE')
            ->assertJsonPath('error.message', 'HVS A4 belum bisa dijual: nonaktif.')
            ->assertJsonCount(2, 'error.details.lines');
    });

    it('aggregates repeated lines before the stock check and refuses short lines with what is available', function () {
        openShift($this->kasir);
        // Kertas has 3: two lines of 2 together exceed it.
        $this->postJson('/pos/checkout', cart([[$this->kertas, 2000], [$this->kertas, 2000]], [['payment_method_id' => $this->cash, 'tendered' => 300000]]))
            ->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('error.message', 'Stok HVS A4 tidak cukup. Tersedia 3.')
            ->assertJsonPath('error.details.lines.0.available_milli', 3000);
        // Two lines of 1 merge into one sale line of 2.
        $this->postJson('/pos/checkout', cart([[$this->kertas, 1000], [$this->kertas, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 104000]]))->assertOk();
        expect(Sale::query()->sole()->lines->sole()->qty_milli)->toBe(2000);
        expectSalesInvariants();
    });

    it('requires an open shift of the cashier and refuses a counted one', function () {
        $body = fn () => cart([[$this->pulpen, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 5000]]);
        $this->actingAs($this->kasir)->postJson('/pos/checkout', $body())->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_NOT_OPEN');
        openShift($this->kasir);
        DB::table('shifts')->update(['status' => 'COUNTED']);
        $this->postJson('/pos/checkout', $body())->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_COUNTED');
        // Another cashier's open shift does not count.
        $other = userWithRole('cashier', [$this->outlet]);
        $this->actingAs($other)->postJson('/pos/checkout', $body())->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_NOT_OPEN');
    });

    it('records the server values whatever a tampered request claims', function () {
        openShift($this->kasir);
        $other = userWithRole('cashier', [$this->outlet]);
        $otherOutlet = Outlet::factory()->create(['code' => 'LTS2']);
        $body = cart([[$this->pulpen, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 5000, 'amount' => 1, 'kind' => 'noncash']]);
        $body['lines'][0] += ['unit_price' => 1, 'line_amount' => 1, 'cost_amount' => 0, 'discount_amount' => 4000];
        $body += ['user_id' => $other->id, 'outlet_id' => $otherOutlet->id, 'shift_id' => 999, 'grand_total' => 1, 'subtotal' => 1,
            'change_amount' => 99999, 'status' => 'VOIDED', 'number' => 'X-1', 'business_date' => '2020-01-01', 'discount_amount' => 4000];

        $this->postJson('/pos/checkout', $body)->assertOk()->assertJson(['grand_total' => 4500, 'change_amount' => 500]);
        expect(Sale::query()->with('lines')->sole())
            ->user_id->toBe($this->kasir->id)->outlet_id->toBe($this->outlet->id)->status->toBe('COMPLETED')
            ->grand_total->toBe(4500)->discount_amount->toBe(0)->number->toStartWith('LTS1-')
            ->and(Sale::query()->sole()->lines->sole())->unit_price->toBe(4500)->cost_amount->toBeGreaterThan(0);
        expectSalesInvariants();
    });

    it('answers the status endpoint: recorded, not recorded, and another user\'s key as not found', function () {
        openShift($this->kasir);
        $body = cart([[$this->pulpen, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 5000]]);
        $this->getJson("/pos/checkout/{$body['client_uuid']}")->assertOk()->assertExactJson(['recorded' => false]);
        $sale = $this->postJson('/pos/checkout', $body)->json();
        $this->getJson("/pos/checkout/{$body['client_uuid']}")->assertOk()
            ->assertJson(['recorded' => true, 'number' => $sale['number'], 'change_amount' => 500]);

        $this->actingAs(userWithRole('cashier', [$this->outlet]))->getJson("/pos/checkout/{$body['client_uuid']}")->assertNotFound();
        $this->getJson('/pos/checkout/not-a-uuid')->assertNotFound();
    });

    it('leaves no gap in numbers after a rolled-back checkout', function () {
        openShift($this->kasir);
        $ok = fn () => $this->postJson('/pos/checkout', cart([[$this->pulpen, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 5000]]))->assertOk()->json('number');
        $first = $ok();
        $this->postJson('/pos/checkout', cart([[$this->kertas, 9000]], [['payment_method_id' => $this->cash, 'tendered' => 999999]]))->assertStatus(409);
        $second = $ok();
        expect([substr($first, -4), substr($second, -4)])->toBe(['0001', '0002']);
    });

    it('takes the last purchase cost for a negative-allowed outlet and flags missing cost', function () {
        DB::table('outlets')->update(['allow_negative_stock' => true]);
        $nocost = Product::factory()->create(['name' => 'Tanpa riwayat', 'price' => 1000]);
        openShift($this->kasir);
        // Kertas 3 pcs worth 9.999 (3 × 3.333): selling 5 takes 9.999 + 2 × 3.333 at the last cost.
        $this->postJson('/pos/checkout', cart([[$this->kertas, 5000], [$nocost, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 300000]]))->assertOk();
        $lines = Sale::query()->sole()->lines;
        expect($lines[0])->cost_amount->toBe(9999 + 6666)->cost_missing->toBeFalse()
            ->and($lines[1])->cost_amount->toBe(0)->cost_missing->toBeTrue();
        expect(balance($this->kertas))->qty_milli->toBe(-2000)->value->toBe(-6666);
        expectSalesInvariants();
    });

    it('clears the value left by negative stock with a REVALUE movement when a receipt lifts it (KASIR-DEF-005 option A)', function () {
        DB::table('outlets')->update(['allow_negative_stock' => true]);
        openShift($this->kasir);
        // Kertas 3 pcs worth 9.999; selling 5 leaves -2 pcs worth -6.666 (last cost 3.333).
        $this->postJson('/pos/checkout', cart([[$this->kertas, 5000]], [['payment_method_id' => $this->cash, 'tendered' => 300000]]))->assertOk();
        expect(balance($this->kertas))->qty_milli->toBe(-2000)->value->toBe(-6666);
        // 3 pcs received at 1.000 would make 1 pcs worth -3.666. Option A: the balance is valued at what came in,
        // 1 pcs worth 1.000, and the +4.666 left behind is one REVALUE row with the receipt line as its source.
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->kertas->id, 'entered_qty_milli' => 3_000, 'unit_cost' => 1000]]));
        expect(balance($this->kertas))->qty_milli->toBe(1000)->value->toBe(1000);
        $rows = DB::table('stock_movements')->where('product_id', $this->kertas->id)->orderByDesc('id')->limit(2)->get()->reverse()->values();
        expect($rows[0])->type->toBe('RECEIVE')->qty_milli->toBe(3000)->value->toBe(3000)->qty_after_milli->toBe(1000)->value_after->toBe(-3666)
            ->and($rows[1])->type->toBe('REVALUE')->qty_milli->toBe(0)->value->toBe(4666)->qty_after_milli->toBe(1000)->value_after->toBe(1000)
            ->and($rows[1]->source_type)->toBe($rows[0]->source_type)->and($rows[1]->source_id)->toBe($rows[0]->source_id)
            ->and($rows[1]->document_number)->toBe($rows[0]->document_number);
        // The receipt line keeps its real purchase value; nothing of the history changes.
        expect(DB::table('stock_document_lines')->where('id', $rows[0]->source_id)->value('value'))->toBe(3000);
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());

        // The next sale takes the received cost, not flagged; never a negative cost.
        $this->actingAs($this->kasir)->postJson('/pos/checkout', cart([[$this->kertas, 1000]], [['payment_method_id' => $this->cash, 'tendered' => 52000]]))->assertOk();
        $line = Sale::query()->latest('id')->first()->lines[0];
        expect($line)->cost_amount->toBe(1000)->cost_missing->toBeFalse()
            ->and(balance($this->kertas))->qty_milli->toBe(0)->value->toBe(0);
        expectSalesInvariants();
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
    });

    it('revalues to zero when a receipt brings negative stock exactly to zero, and a one-line correction that lifts it (KASIR-DEF-005 option A)', function () {
        DB::table('outlets')->update(['allow_negative_stock' => true]);
        openShift($this->kasir);
        $this->postJson('/pos/checkout', cart([[$this->kertas, 5000]], [['payment_method_id' => $this->cash, 'tendered' => 300000]]))->assertOk();
        // -2 pcs worth -6.666; 2 pcs at 1.000 bring it to 0 pcs, which must be worth 0, not -4.666.
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->kertas->id, 'entered_qty_milli' => 2_000, 'unit_cost' => 1000]]));
        expect(balance($this->kertas))->qty_milli->toBe(0)->value->toBe(0)
            ->and(DB::table('stock_movements')->where('product_id', $this->kertas->id)->where('type', 'REVALUE')->sum('value'))->toEqual(4666);

        // Sold below zero again (last cost now 1.000), then received 1 at 1.000 (still below zero: no correction),
        // then a count of 2 lifts it: the count adds 3 × 1.000 and the balance must be worth 2 × 1.000.
        $this->actingAs($this->kasir)->postJson('/pos/checkout', cart([[$this->kertas, 2000]], [['payment_method_id' => $this->cash, 'tendered' => 200000]]))->assertOk();
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->kertas->id, 'entered_qty_milli' => 1_000, 'unit_cost' => 1000]]));
        expect(balance($this->kertas))->qty_milli->toBe(-1000)->value->toBe(-1000)
            ->and(DB::table('stock_movements')->where('product_id', $this->kertas->id)->where('type', 'REVALUE')->count())->toBe(1);
        $this->actingAs($this->admin)->postJson('/stock/corrections', ['client_uuid' => (string) Str::uuid(), 'product_id' => $this->kertas->id, 'counted_qty_milli' => 2000])->assertOk();
        expect(balance($this->kertas))->qty_milli->toBe(2000)->value->toBe(2000)
            ->and(DB::table('stock_movements')->where('product_id', $this->kertas->id)->where('type', 'REVALUE')->count())->toBe(1);
        expectSalesInvariants();
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
    });

    it('writes no REVALUE movement when the value already fits: a void back above zero, a plain receipt (KASIR-DEF-005 option A)', function () {
        DB::table('outlets')->update(['allow_negative_stock' => true]);
        openShift($this->kasir);
        // Selling 5 of 3 and voiding the sale puts back exactly what it took: 3 pcs worth 9.999 again.
        $this->postJson('/pos/checkout', cart([[$this->kertas, 5000]], [['payment_method_id' => $this->cash, 'tendered' => 300000]]))->assertOk();
        $sale = Sale::query()->latest('id')->first();
        $this->actingAs($this->admin)->postJson("/sales/{$sale->number}/void", ['client_uuid' => (string) Str::uuid(), 'reason' => 'salah_input'])->assertOk();
        expect(balance($this->kertas))->qty_milli->toBe(3000)->value->toBe(9999);
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->kertas->id, 'entered_qty_milli' => 2_000, 'unit_cost' => 1000]]));
        expect(balance($this->kertas))->qty_milli->toBe(5000)->value->toBe(11999)
            ->and(DB::table('stock_movements')->where('type', 'REVALUE')->exists())->toBeFalse();
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
    });

    it('answers a refused CHECK constraint with DATA_CHECK, not a server error (KASIR-DEF-005)', function () {
        // A command's transaction that a CHECK constraint refuses (rolled back like every commit).
        Route::middleware('web')->post('/__check-violation', fn () => DB::transaction(fn () => DB::statement("DO $$ BEGIN RAISE check_violation USING MESSAGE = 'cek'; END $$")));
        $this->actingAs($this->kasir)->postJson('/__check-violation')->assertStatus(409)->assertJsonPath('error.code', 'DATA_CHECK')
            ->assertJsonPath('error.message', 'Data ini tidak bisa disimpan karena melanggar aturan pencatatan. Tidak ada yang berubah. Laporkan ke Owner bila terulang.');
        $this->actingAs($this->kasir)->from('/pos')->post('/__check-violation')->assertRedirect('/pos')->assertSessionHasErrors('form');
    });
});
