<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * CAP-22 and CAP-21 (VS13): the transaction discount of BR-04 (FT-SALE-01 discounts and allocation, the
 * Kasir token of FT-APPR-01, idempotency of FT-IDEM-01) and the split payments of BR-07, over HTTP
 * against PostgreSQL 18. The money helpers are prefixed `disc` because Pest functions are global.
 */

beforeEach(function () {
    $this->withoutVite(); // Inertia props are asserted here; the pages render in E2E-POS-03
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi Admin']);
    $this->admin->forceFill(['pin_hash' => Hash::make('482916')])->save();
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Sari Kasir']);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->qris = DB::table('payment_methods')->where('name', 'QRIS')->value('id');
    $this->transfer = DB::table('payment_methods')->where('name', 'Transfer')->value('id');
});

/** An untracked product (no stock to receive) at the given price. */
function discProduct(int $price, bool $track = false): Product
{
    return Product::factory()->create(['price' => $price, 'unit_id' => Unit::query()->where('code', 'pcs')->value('id'), 'track_stock' => $track]);
}

function discShift(User $user): void
{
    test()->actingAs($user)->post('/shifts', ['opening_float' => 100000, 'client_uuid' => (string) Str::uuid()])->assertRedirect('/pos');
}

/** A checkout body; lines as [product, qty in thousandths]; pay in cash by default, exactly the net total. */
function discBody(array $lines, array $payments, ?array $discount = null, array $extra = []): array
{
    return [
        'client_uuid' => (string) Str::uuid(),
        'lines' => discLines($lines),
        'payments' => $payments,
    ] + ($discount !== null ? ['discount' => $discount] : []) + $extra;
}

function discCash(int $tendered): array
{
    return [['payment_method_id' => test()->cash, 'tendered' => $tendered]];
}

/** Checkout lines as [product, qty in thousandths]. */
function discLines(array $lines): array
{
    return array_map(fn ($l) => ['product_id' => $l[0]->id, 'qty_milli' => $l[1] ?? 1000, 'expected_price' => $l[0]->price], $lines);
}

/** A pos.discount approval for a Kasir, from the admin's PIN dialog, for this discount on this cart. */
function discToken(User $requester, string $type, int $value, array $lines, ?User $approver = null): string
{
    return test()->actingAs($requester)->postJson('/approvals', [
        'client_uuid' => (string) Str::uuid(), 'action' => 'pos.discount', 'binds' => ['discount_type' => $type, 'discount_value' => $value, 'lines' => discLines($lines)],
        'approver_id' => ($approver ?? test()->admin)->id, 'pin' => '482916',
    ])->assertOk()->json('token');
}

/** INV-02 for discounts: Σ line discounts = sale discount, net = gross − discount, total = Σ net = Σ payments. */
function discInvariants(): void
{
    foreach (Sale::query()->with(['lines', 'payments'])->get() as $sale) {
        expect($sale->lines->sum('discount_amount'))->toBe($sale->discount_amount)
            ->and($sale->grand_total)->toBe($sale->subtotal - $sale->discount_amount)
            ->and($sale->grand_total)->toBe($sale->lines->sum('net_amount'))
            ->and($sale->grand_total)->toBe($sale->payments->sum('amount'));
        foreach ($sale->lines as $line) {
            expect($line->net_amount)->toBe($line->line_amount - $line->discount_amount)->and($line->net_amount)->toBeGreaterThanOrEqual(0);
        }
    }
}

/** @return list<int> the discount of each line of the (only) sale, in line order */
function discShares(): array
{
    return Sale::query()->latest('id')->firstOrFail()->lines->sortBy('line_no')->pluck('discount_amount')->values()->all();
}

describe('BR-04 allocation (FT-SALE-01)', function () {
    it('example A: 10 % of 60.000 and 40.000 gives 6.000 and 4.000', function () {
        discShift($this->admin);
        $body = discBody([[discProduct(60000)], [discProduct(40000)]], discCash(90000), ['type' => 'percent', 'value' => 1000]);
        $this->postJson('/pos/checkout', $body)->assertOk()->assertJson(['grand_total' => 90000, 'change_amount' => 0]);

        $sale = Sale::query()->with('lines')->sole();
        expect($sale)->subtotal->toBe(100000)->discount_type->toBe('percent')->discount_input->toBe(1000)->discount_amount->toBe(10000)
            ->grand_total->toBe(90000)->discount_approved_by->toBeNull()
            ->and(discShares())->toBe([6000, 4000])
            ->and($sale->lines->pluck('net_amount')->all())->toBe([54000, 36000]);
        discInvariants();
    });

    it('example B: Rp 1.000 over three lines of 10.000 gives 334, 333, 333', function () {
        discShift($this->admin);
        $body = discBody([[discProduct(10000)], [discProduct(10000)], [discProduct(10000)]], discCash(29000), ['type' => 'amount', 'value' => 1000]);
        $this->postJson('/pos/checkout', $body)->assertOk()->assertJson(['grand_total' => 29000]);

        expect(discShares())->toBe([334, 333, 333])
            ->and(Sale::query()->sole())->discount_type->toBe('amount')->discount_input->toBe(1000)->discount_amount->toBe(1000);
        discInvariants();
    });

    it('example C: 12,5 % of 99.999 is 12.499,875 and rounds to 12.500', function () {
        discShift($this->admin);
        $this->postJson('/pos/checkout', discBody([[discProduct(99999)]], discCash(87499), ['type' => 'percent', 'value' => 1250]))
            ->assertOk()->assertJson(['grand_total' => 87499]);
        expect(Sale::query()->sole())->discount_amount->toBe(12500)->discount_input->toBe(1250);
        discInvariants();
    });

    it('gives leftover rupiah to the earlier line on equal fractions and keeps the sum exact', function () {
        discShift($this->admin);
        // 12.500 over three lines of 33.333: each exact share 4.166,67; the two leftover rupiah go to lines 1 and 2.
        $lines = [[discProduct(33333)], [discProduct(33333)], [discProduct(33333)]];
        $this->postJson('/pos/checkout', discBody($lines, discCash(87499), ['type' => 'amount', 'value' => 12500]))->assertOk();
        expect(discShares())->toBe([4167, 4167, 4166]);
        discInvariants();
    });

    it('gives leftover rupiah to the largest fraction first, whatever the line order', function () {
        discShift($this->admin);
        // Weights 1, 2, 7 (of 10) over Rp 5: exact shares 0,5 · 1,0 · 3,5 → floors 0, 1, 3 and one leftover to the 0,5 of line 1.
        $lines = [[discProduct(1000), 1000], [discProduct(2000), 1000], [discProduct(7000), 1000]];
        $this->postJson('/pos/checkout', discBody($lines, discCash(9995), ['type' => 'amount', 'value' => 5]))->assertOk();
        expect(discShares())->toBe([1, 1, 3]);
        discInvariants();
    });

    it('takes percentages with two decimals from basis points: 33,33 % and 0,5 %', function () {
        discShift($this->admin);
        $this->postJson('/pos/checkout', discBody([[discProduct(52000)]], discCash(52000 - 17332), ['type' => 'percent', 'value' => 3333]))->assertOk();
        expect(Sale::query()->latest('id')->first())->discount_amount->toBe(17332); // 17.331,6 rounds up
        $this->postJson('/pos/checkout', discBody([[discProduct(52000)]], discCash(51740), ['type' => 'percent', 'value' => 50]))->assertOk();
        expect(Sale::query()->latest('id')->first())->discount_amount->toBe(260)->discount_input->toBe(50);
        discInvariants();
    });

    it('applies to decimal quantities and keeps net equal to the rounded line amount minus its share', function () {
        discShift($this->admin);
        $metre = Product::factory()->create(['price' => 9999, 'unit_id' => Unit::query()->where('code', 'm')->value('id'), 'track_stock' => false]);
        // 1,333 m × 9.999 = 13.329 (BR-03); 10 % of 13.329 + 4.000 = 17.329 → 1.733.
        $this->postJson('/pos/checkout', discBody([[$metre, 1333], [discProduct(4000)]], discCash(15596), ['type' => 'percent', 'value' => 1000]))
            ->assertOk()->assertJson(['grand_total' => 15596]);
        expect(Sale::query()->sole())->discount_amount->toBe(1733);
        discInvariants();
    });
});

describe('discount limits (BR-04)', function () {
    it('refuses a discount above the subtotal, a discount equal to it, and writes nothing', function () {
        discShift($this->admin);
        $product = discProduct(20000);
        $try = fn (array $discount) => $this->postJson('/pos/checkout', discBody([[$product]], discCash(20000), $discount));

        $try(['type' => 'amount', 'value' => 20001])->assertStatus(422)->assertJsonPath('error.fields', ['discount.value' => ['Diskon melebihi subtotal.']]);
        $try(['type' => 'percent', 'value' => 10001])->assertStatus(422)->assertJsonPath('error.fields', ['discount.value' => ['Diskon melebihi subtotal.']]);
        // Equal to the subtotal: within BR-04, but a sale needs a total above Rp 0 for its payments (BR-07).
        $try(['type' => 'amount', 'value' => 20000])->assertStatus(422)->assertJsonPath('error.fields', ['discount.value' => ['Diskon tidak boleh menghabiskan seluruh total.']]);
        $try(['type' => 'percent', 'value' => 10000])->assertStatus(422)->assertJsonPath('error.fields', ['discount.value' => ['Diskon tidak boleh menghabiskan seluruh total.']]);

        // The largest allowed amount sells for Rp 1.
        $this->postJson('/pos/checkout', discBody([[$product]], discCash(1), ['type' => 'amount', 'value' => 19999]))->assertOk()->assertJson(['grand_total' => 1]);
        expect(Sale::query()->count())->toBe(1);
        discInvariants();
    });

    it('refuses a percentage that rounds to Rp 0 and malformed discounts', function () {
        discShift($this->admin);
        $product = discProduct(1000);
        $this->postJson('/pos/checkout', discBody([[$product]], discCash(1000), ['type' => 'percent', 'value' => 1]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['discount.value' => ['Diskon harus lebih dari Rp0.']]); // 0,01 % of 1.000 = 0,1
        foreach ([
            [['type' => 'rupiah', 'value' => 100], 'discount.type'],
            [['type' => 'amount', 'value' => 0], 'discount.value'],
            [['type' => 'amount', 'value' => -5], 'discount.value'],
            [['type' => 'amount', 'value' => 12.5], 'discount.value'],
            [['type' => 'amount', 'value' => 'abc'], 'discount.value'],
            [['type' => 'amount'], 'discount.value'],
            [['value' => 100], 'discount.type'],
        ] as [$discount, $field]) {
            $this->postJson('/pos/checkout', discBody([[$product]], discCash(1000), $discount))->assertStatus(422)->assertJsonValidationErrorFor($field, 'error.fields');
        }
        expect(Sale::query()->count())->toBe(0)->and(DB::table('idempotency_keys')->where('action', 'pos.checkout')->count())->toBe(0);
    });

    it('requires the payments to cover the net total, not the subtotal', function () {
        discShift($this->admin);
        $product = discProduct(50000);
        $discount = ['type' => 'percent', 'value' => 1000]; // 5.000 off → 45.000
        $this->postJson('/pos/checkout', discBody([[$product]], discCash(44999), $discount))
            ->assertStatus(422)->assertJsonPath('error.fields', ['payments.0.tendered' => ['Uang diterima kurang dari tagihan.']]);
        $this->postJson('/pos/checkout', discBody([[$product]], [['payment_method_id' => $this->qris, 'amount' => 50000]], $discount))
            ->assertStatus(422)->assertJsonPath('error.fields', ['payments.0.amount' => ['Jumlah melebihi sisa tagihan.']]);
        $this->postJson('/pos/checkout', discBody([[$product]], [['payment_method_id' => $this->qris, 'amount' => 45000]], $discount))
            ->assertOk()->assertJson(['grand_total' => 45000, 'cash_tendered' => null]);
        expect(Sale::query()->count())->toBe(1);
        discInvariants();
    });
});

describe('who may discount (D-04, R7, FT-APPR-01)', function () {
    it('lets Admin Operasional and the Owner discount directly, without an approver', function () {
        $owner = userWithRole('owner');
        foreach ([$this->admin, $owner] as $user) {
            discShift($user);
            $this->actingAs($user)->postJson('/pos/checkout', discBody([[discProduct(10000)]], discCash(9000), ['type' => 'amount', 'value' => 1000]))->assertOk();
        }
        expect(Sale::query()->count())->toBe(2)->and(Sale::query()->whereNotNull('discount_approved_by')->count())->toBe(0)
            ->and(DB::table('approvals')->count())->toBe(0);
        // A token sent by a holder is ignored, not consumed.
        $cart = [[discProduct(10000)]];
        $token = discToken($this->kasir, 'amount', 500, $cart);
        $this->actingAs($this->admin)->postJson('/pos/checkout', discBody($cart, discCash(9500), ['type' => 'amount', 'value' => 500], ['approval_token' => $token]))->assertOk();
        expect(DB::table('approvals')->whereNull('used_at')->count())->toBe(1);
        discInvariants();
    });

    it('asks a Kasir for an approval and lists the approvers, writing nothing', function () {
        discShift($this->kasir);
        $this->postJson('/pos/checkout', discBody([[discProduct(10000)]], discCash(9000), ['type' => 'amount', 'value' => 1000]))
            ->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED')
            ->assertJsonPath('error.details.action', 'pos.discount')
            ->assertJsonPath('error.details.approvers.0.name', 'Andi Admin');
        expect(Sale::query()->count())->toBe(0)->and(DB::table('idempotency_keys')->where('action', 'pos.checkout')->count())->toBe(0);
    });

    it('accepts a Kasir with a token for exactly this type and value, records the approver and audits it', function () {
        discShift($this->kasir);
        $cart = [[discProduct(20000)]];
        $token = discToken($this->kasir, 'percent', 1500, $cart);
        $this->postJson('/pos/checkout', discBody($cart, discCash(17000), ['type' => 'percent', 'value' => 1500], ['approval_token' => $token]))
            ->assertOk()->assertJson(['grand_total' => 17000]);

        $sale = Sale::query()->sole();
        expect($sale)->discount_type->toBe('percent')->discount_input->toBe(1500)->discount_amount->toBe(3000)->discount_approved_by->toBe($this->admin->id);
        expect(DB::table('approvals')->sole()->used_at)->not->toBeNull();

        $discounted = auditEvents('sale.discounted')->sole();
        expect($discounted)->approver_id->toBe($this->admin->id)->user_id->toBe($this->kasir->id)->subject_label->toBe($sale->number)
            ->and($discounted->data)->toEqual(['type' => 'percent', 'input' => 1500, 'amount' => 3000, 'subtotal' => 20000, 'approved' => true]);
        expect(auditEvents('sale.completed')->sole()->data)->toMatchArray(['subtotal' => 20000, 'discount' => 3000, 'grand_total' => 17000]);
        discInvariants();
    });

    it('refuses a missing, wrong, other-value, other-type, expired, foreign or used token', function () {
        discShift($this->kasir);
        $other = userWithRole('cashier', [$this->outlet]);
        $product = discProduct(20000);
        $send = fn (?string $token, string $type = 'amount', int $value = 2000) => $this->actingAs($this->kasir)->postJson(
            '/pos/checkout',
            discBody([[$product]], discCash(20000 - 2000), ['type' => $type, 'value' => $value], $token === null ? [] : ['approval_token' => $token]),
        );

        $send(null)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED');
        $send('not-a-token')->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');

        $token = discToken($this->kasir, 'amount', 2000, [[$product]]);
        $send($token, 'amount', 2500)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');   // other value
        $send($token, 'percent', 2000)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');  // other type, same number
        // Another requester cannot use it.
        discShift($other);
        $this->actingAs($other)->postJson('/pos/checkout', discBody([[$product]], discCash(18000), ['type' => 'amount', 'value' => 2000], ['approval_token' => $token]))
            ->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(DB::table('approvals')->whereNull('used_at')->count())->toBe(1); // none of the refusals consumed it

        // Expired after 300 s.
        DB::update("UPDATE approvals SET created_at = now() - interval '301 seconds', expires_at = now() - interval '1 second' WHERE used_at IS NULL");
        $send($token)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');

        // A fresh token works once; its reuse is refused with a new key.
        $fresh = discToken($this->kasir, 'amount', 2000, [[$product]]);
        $send($fresh)->assertOk();
        $send($fresh)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(Sale::query()->count())->toBe(1);
        discInvariants();
    });

    it('backs only the cart it was approved for: other lines, quantities or prices are refused (GAP-004)', function () {
        discShift($this->kasir);
        $a = discProduct(10000);
        $b = discProduct(5000);
        $token = discToken($this->kasir, 'percent', 1000, [[$a, 1000]]);
        $send = fn (array $cart, int $total) => $this->postJson('/pos/checkout', discBody($cart, discCash($total), ['type' => 'percent', 'value' => 1000], ['approval_token' => $token]));

        $send([[$a, 1000], [$b, 1000]], 13500)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        $send([[$a, 5000]], 45000)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        $send([[$b, 1000]], 4500)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(Sale::query()->count())->toBe(0)->and(DB::table('approvals')->sole()->used_at)->toBeNull();

        // A price changed since the approval is another cart too.
        $a->forceFill(['price' => 12000])->save();
        $send([[$a->fresh(), 1000]], 10800)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        $a->forceFill(['price' => 10000])->save();

        $send([[$a->fresh(), 1000]], 9000)->assertOk();
        expect(Sale::query()->sole()->discount_approved_by)->toBe($this->admin->id);
    });

    it('leaves the token usable when the checkout is refused for another reason, and the key reusable', function () {
        discShift($this->kasir);
        $tracked = discProduct(20000, track: true); // no stock received: INSUFFICIENT_STOCK
        $token = discToken($this->kasir, 'amount', 2000, [[$tracked]]);
        $this->postJson('/pos/checkout', discBody([[$tracked]], discCash(18000), ['type' => 'amount', 'value' => 2000], ['approval_token' => $token]))
            ->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        expect(DB::table('approvals')->sole()->used_at)->toBeNull()->and(Sale::query()->count())->toBe(0);

        $tracked->forceFill(['track_stock' => false])->save();
        $this->postJson('/pos/checkout', discBody([[$tracked]], discCash(18000), ['type' => 'amount', 'value' => 2000], ['approval_token' => $token]))->assertOk();
        expect(DB::table('approvals')->sole()->used_at)->not->toBeNull();
    });

    it('refuses any discount while KASIR_DISCOUNT is off, for holders and for a Kasir with a token', function () {
        discShift($this->kasir);
        discShift($this->admin);
        $cart = [[discProduct(10000)]];
        $token = discToken($this->kasir, 'amount', 1000, $cart);
        config(['kasir.flags.KASIR_DISCOUNT' => 'off']);

        $body = fn () => discBody($cart, discCash(9000), ['type' => 'amount', 'value' => 1000], ['approval_token' => $token]);
        $this->actingAs($this->kasir)->postJson('/pos/checkout', $body())->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->actingAs($this->admin)->postJson('/pos/checkout', $body())->assertForbidden();
        expect(Sale::query()->count())->toBe(0)->and(DB::table('approvals')->sole()->used_at)->toBeNull();

        // Selling without a discount is untouched.
        $this->actingAs($this->kasir)->postJson('/pos/checkout', discBody([[discProduct(10000)]], discCash(10000)))->assertOk();
        expect(Sale::query()->sole())->discount_type->toBeNull()->discount_amount->toBe(0);
        expect(auditEvents('sale.discounted'))->toHaveCount(0);
    });

    it('offers the discount and its approvers on the Kasir screen only while the flag is on', function () {
        discShift($this->kasir);
        $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('can.discount', true)->where('can.discountDirect', false)
            ->where('approvers.0.name', 'Andi Admin')->has('approvers', 1));
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn ($p) => $p->where('can.discount', true)->where('can.discountDirect', true)->where('approvers', []));
        config(['kasir.flags.KASIR_DISCOUNT' => 'off']);
        $this->actingAs($this->kasir)->get('/pos')->assertInertia(fn ($p) => $p->where('can.discount', false)->where('can.discountDirect', false)->where('approvers', []));
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn ($p) => $p->where('can.discount', false)->where('can.discountDirect', false));
    });
});

describe('idempotency (FT-IDEM-01) with a discount', function () {
    it('replays the same key and payload, token included or not, and refuses a different discount with it', function () {
        discShift($this->kasir);
        $cart = [[discProduct(10000)]];
        $token = discToken($this->kasir, 'amount', 1000, $cart);
        $body = discBody($cart, discCash(9000), ['type' => 'amount', 'value' => 1000], ['approval_token' => $token]);
        $first = $this->postJson('/pos/checkout', $body)->assertOk()->json();

        // A lost answer is retried with the same key: the replay needs no token and consumes nothing.
        $this->postJson('/pos/checkout', $body)->assertOk()->assertJson(['number' => $first['number'], 'replayed' => true]);
        $key = $body['client_uuid'];
        unset($body['approval_token']);
        $this->postJson('/pos/checkout', $body)->assertOk()->assertJson(['number' => $first['number'], 'replayed' => true]);
        // The same key with another discount is another payload, with or without the token.
        $this->postJson('/pos/checkout', ['discount' => ['type' => 'amount', 'value' => 900]] + $body)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $this->postJson('/pos/checkout', ['discount' => ['type' => 'percent', 'value' => 1000], 'approval_token' => $token] + $body)->assertStatus(409);
        // A new key gets no free ride: the used token is gone, and a Kasir without one is asked for it.
        $fresh = discBody($cart, discCash(9000), ['type' => 'amount', 'value' => 1000]);
        $this->postJson('/pos/checkout', $fresh)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED');
        $this->postJson('/pos/checkout', $fresh + ['approval_token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(Sale::query()->count())->toBe(1)->and(DB::table('idempotency_keys')->where('key', $key)->count())->toBe(1);

        // A holder: the same key and payload replays; dropping or changing the discount is a conflict.
        discShift($this->admin);
        $this->actingAs($this->admin);
        $key = (string) Str::uuid();
        $lines = [[discProduct(10000)]];
        $send = fn (array $payments, ?array $discount) => $this->postJson('/pos/checkout', ['client_uuid' => $key] + discBody($lines, $payments, $discount));
        $send(discCash(9000), ['type' => 'amount', 'value' => 1000])->assertOk();
        $send(discCash(9000), ['type' => 'amount', 'value' => 1000])->assertOk()->assertJson(['replayed' => true]);
        $send(discCash(9000), ['type' => 'amount', 'value' => 999])->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $send(discCash(9000), ['type' => 'percent', 'value' => 1000])->assertStatus(409);
        $send(discCash(10000), null)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        expect(Sale::query()->count())->toBe(2)->and(auditEvents('sale.discounted'))->toHaveCount(2);
        discInvariants();
    });
});

describe('after the sale', function () {
    it('shows the discount on the receipt and the sale detail, with the approver', function () {
        discShift($this->kasir);
        $cart = [[discProduct(13500)], [discProduct(9500)]];
        $token = discToken($this->kasir, 'amount', 1500, $cart);
        $number = $this->postJson('/pos/checkout', discBody($cart, discCash(21500), ['type' => 'amount', 'value' => 1500], ['approval_token' => $token]))
            ->assertOk()->json('number');

        $this->get("/sales/$number/receipt")->assertOk()->assertSeeInOrder(['Subtotal', '23.000', 'Diskon', '-1.500', 'TOTAL', '21.500']);
        $this->get("/sales/$number")->assertInertia(fn ($p) => $p->where('sale.subtotal', 23000)->where('sale.discount', 1500)->where('sale.discountApprover', 'Andi Admin')
            ->where('sale.total', 21500)->where('sale.lines.0.gross', 13500)->where('sale.lines.0.amount', 13500 - 880)->where('sale.lines.1.gross', 9500));

        // A sale discounted by a holder has no approver name.
        discShift($this->admin);
        $own = $this->actingAs($this->admin)->postJson('/pos/checkout', discBody([[discProduct(10000)]], discCash(9000), ['type' => 'amount', 'value' => 1000]))->json('number');
        $this->get("/sales/$own")->assertInertia(fn ($p) => $p->where('sale.discount', 1000)->where('sale.discountApprover', null));
    });

    it('returns at the discounted net amount (BR-12) and keeps the integrity check passing', function () {
        discShift($this->admin);
        $a = discProduct(60000);
        $b = discProduct(40000);
        $number = $this->postJson('/pos/checkout', discBody([[$a, 2000], [$b, 1000]], discCash(144000), ['type' => 'percent', 'value' => 1000]))->assertOk()->json('number');
        // 2 × 60.000 + 40.000 = 160.000, 10 % = 16.000: the lines take 12.000 and 4.000.
        expect(Sale::query()->sole())->subtotal->toBe(160000)->discount_amount->toBe(16000)->grand_total->toBe(144000);

        $lineA = DB::table('sale_lines')->where('product_id', $a->id)->first();
        $lineB = DB::table('sale_lines')->where('product_id', $b->id)->first();
        expect([$lineA->discount_amount, $lineA->net_amount, $lineB->discount_amount, $lineB->net_amount])->toBe([12000, 108000, 4000, 36000]);

        $return = fn (array $lines) => $this->postJson("/sales/$number/returns", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => $this->cash, 'lines' => $lines,
        ]);
        // One of the two units of A: half of its net 108.000, not of its gross 120.000.
        $return([['sale_line_id' => $lineA->id, 'qty_milli' => 1000]])->assertOk()->assertJson(['refund_amount' => 54000]);
        // The other unit takes the exact remainder, and B comes back whole.
        $return([['sale_line_id' => $lineA->id, 'qty_milli' => 1000], ['sale_line_id' => $lineB->id, 'qty_milli' => 1000]])->assertOk()->assertJson(['refund_amount' => 54000 + 36000]);
        expect((int) DB::table('sale_returns')->sum('refund_amount'))->toBe(144000);

        expect(Artisan::call('kasir:integrity'))->toBe(0);
        expect(Artisan::output())->toContain('Integrity: PASS');
    });

    it('passes the integrity check after every kind of discount sale', function () {
        discShift($this->admin);
        discShift($this->kasir);
        $this->actingAs($this->admin)->postJson('/pos/checkout', discBody([[discProduct(10000)], [discProduct(10000)], [discProduct(10000)]], discCash(29000), ['type' => 'amount', 'value' => 1000]))->assertOk();
        $this->postJson('/pos/checkout', discBody([[discProduct(99999)]], [['payment_method_id' => $this->qris, 'amount' => 87499]], ['type' => 'percent', 'value' => 1250]))->assertOk();
        $cart = [[discProduct(7777)], [discProduct(3333)]];
        $this->actingAs($this->kasir)->postJson('/pos/checkout', discBody($cart, discCash(11000), ['type' => 'percent', 'value' => 333], ['approval_token' => discToken($this->kasir, 'percent', 333, $cart)]))->assertOk();
        $this->actingAs($this->kasir)->postJson('/pos/checkout', discBody([[discProduct(500)]], discCash(500)))->assertOk();

        expect(Artisan::call('kasir:integrity'))->toBe(0);
        expect(Artisan::output())->toContain('Integrity: PASS');
        discInvariants();
    });
});

describe('split payments (CAP-21, BR-07)', function () {
    it('QRIS 100.000 + cash tendered 50.000 on 125.000 applies 25.000 cash and gives 25.000 change', function () {
        discShift($this->kasir);
        $payments = [['payment_method_id' => $this->qris, 'amount' => 100000, 'reference' => 'QR-1'], ['payment_method_id' => $this->cash, 'tendered' => 50000]];
        $this->postJson('/pos/checkout', discBody([[discProduct(125000)]], $payments))->assertOk()
            ->assertJson(['grand_total' => 125000, 'cash_tendered' => 50000, 'change_amount' => 25000]);

        $sale = Sale::query()->with('payments')->sole();
        expect($sale->payments->map(fn ($p) => [$p->kind, $p->amount, $p->reference])->all())->toBe([['noncash', 100000, 'QR-1'], ['cash', 25000, null]]);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
        discInvariants();
    });

    it('splits after a discount: the payments cover the net total', function () {
        discShift($this->admin);
        // 125.000 − 10 % = 112.500: QRIS 100.000, transfer 2.500 and cash tendered 20.000 → cash applied 10.000.
        $payments = [
            ['payment_method_id' => $this->qris, 'amount' => 100000],
            ['payment_method_id' => $this->transfer, 'amount' => 2500, 'reference' => 'TF-9'],
            ['payment_method_id' => $this->cash, 'tendered' => 20000],
        ];
        $this->postJson('/pos/checkout', discBody([[discProduct(125000)]], $payments, ['type' => 'percent', 'value' => 1000]))->assertOk()
            ->assertJson(['grand_total' => 112500, 'change_amount' => 10000]);
        expect(Sale::query()->sole()->payments->sum('amount'))->toBe(112500);
        discInvariants();
    });

    it('accepts non-cash rows alone when they add up exactly, and several rows of the same method', function () {
        discShift($this->kasir);
        $this->postJson('/pos/checkout', discBody([[discProduct(50000)]], [
            ['payment_method_id' => $this->qris, 'amount' => 30000], ['payment_method_id' => $this->qris, 'amount' => 20000],
        ]))->assertOk()->assertJson(['change_amount' => 0, 'cash_tendered' => null]);
        discInvariants();
    });

    it('refuses two cash rows, non-cash above what is due, a short or needless cash row and an uncovered total', function () {
        discShift($this->kasir);
        $product = discProduct(125000);
        $pay = fn (array $payments) => $this->postJson('/pos/checkout', discBody([[$product]], $payments));
        $qris = fn (int $amount) => ['payment_method_id' => $this->qris, 'amount' => $amount];
        $cash = fn (int $tendered) => ['payment_method_id' => $this->cash, 'tendered' => $tendered];

        $pay([$cash(100000), $cash(100000)])->assertStatus(422)->assertJsonPath('error.fields', ['payments.1.payment_method_id' => ['Tunai hanya boleh satu kali.']]);
        $pay([$qris(130000)])->assertStatus(422)->assertJsonPath('error.fields', ['payments.0.amount' => ['Jumlah melebihi sisa tagihan.']]);
        $pay([$qris(100000), $qris(30000), $cash(10000)])->assertStatus(422)->assertJsonPath('error.fields', ['payments.1.amount' => ['Jumlah melebihi sisa tagihan.']]);
        $pay([$qris(100000), $cash(24999)])->assertStatus(422)->assertJsonPath('error.fields', ['payments.1.tendered' => ['Uang diterima kurang dari tagihan.']]);
        $pay([$qris(125000), $cash(10000)])->assertStatus(422)->assertJsonPath('error.fields', ['payments.1.tendered' => ['Tagihan sudah lunas tanpa tunai.']]);
        $pay([$qris(100000)])->assertStatus(422)->assertJsonPath('error.fields', ['payments' => ['Jumlah pembayaran belum sama dengan total.']]);
        $this->postJson('/pos/checkout', discBody([[$product]], [$qris(100000), $cash(25000), $cash(25000)]))->assertStatus(422);

        expect(Sale::query()->count())->toBe(0)->and(DB::table('idempotency_keys')->where('action', 'pos.checkout')->count())->toBe(0);
    });
});
