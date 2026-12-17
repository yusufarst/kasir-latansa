<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Shifts\ShiftCash;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-SALE-03 (void), FT-RET-01 and FT-RET-02 (returns), FT-ACL-02 (R-VIEW, R1) and FT-LIST-01
 * (sales list), BR-10–BR-12, against PostgreSQL 18.
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here; the pages render in E2E-SALES-01
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Rina']);
    $this->kasir2 = userWithRole('cashier', [$this->outlet], ['name' => 'Dodi']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $this->admin->forceFill(['pin_hash' => Hash::make('482916')])->save();
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->buku = Product::factory()->create(['price' => 18_000, 'unit_id' => $pcs]);
    $this->jasa = Product::factory()->create(['price' => 10_000, 'unit_id' => $pcs, 'track_stock' => false]);
    // 3 pcs valued 6.600 → each line of 3 snapshots cost 6.600 (BR-12 example).
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->buku->id, 'entered_qty_milli' => 30_000, 'unit_cost' => 2_200]]));
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->qris = DB::table('payment_methods')->where('name', 'QRIS')->value('id');
    foreach ([$this->kasir, $this->kasir2, $this->admin] as $u) {
        $this->actingAs($u)->post('/shifts', ['opening_float' => 100_000, 'client_uuid' => (string) Str::uuid()]);
    }
    $this->shift = Shift::query()->where('user_id', $this->kasir->id)->sole();
});

/** A checkout by $user; returns the sale number. */
function checkoutAs(User $user, array $lines, ?array $payments = null): string
{
    $total = array_sum(array_map(fn ($l) => $l[1] * $l[0]->price, $lines));

    return test()->actingAs($user)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'qty_milli' => $l[1] * 1000, 'expected_price' => $l[0]->price], $lines),
        'payments' => $payments ?? [['payment_method_id' => test()->cash, 'tendered' => $total]],
    ])->assertOk()->json('number');
}

function lineOf(string $number, int $productId): object
{
    return DB::table('sale_lines as l')->join('sales as s', 's.id', '=', 'l.sale_id')->where('s.number', $number)->where('l.product_id', $productId)->select('l.*')->sole();
}

function returnSale(User $user, string $number, array $lines, array $extra = [])
{
    return test()->actingAs($user)->postJson("/sales/$number/returns", $extra + [
        'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => test()->cash, 'lines' => $lines,
    ]);
}

function voidSale(User $user, string $number, array $extra = [])
{
    return test()->actingAs($user)->postJson("/sales/$number/void", $extra + ['client_uuid' => (string) Str::uuid(), 'reason' => 'salah_input']);
}

function approvalToken(User $requester, User $approver, string $action, int $saleId, array $binds = []): string
{
    return test()->actingAs($requester)->postJson('/approvals', [
        'client_uuid' => (string) Str::uuid(), 'action' => $action, 'binds' => ['sale_id' => $saleId] + $binds, 'approver_id' => $approver->id, 'pin' => '482916',
    ])->assertOk()->json('token');
}

/** The binds of a sales.return approval for these request lines: the refund method and the lines as recorded. */
function returnBinds(array $lines, ?int $method = null, string $reason = 'salah_barang'): array
{
    $rows = [];
    foreach ($lines as $line) {
        if ((int) $line['qty_milli'] === 0) {
            continue;
        }
        $rows[] = ['sale_line_id' => $line['sale_line_id'], 'qty_milli' => $line['qty_milli'], 'restock' => (bool) ($line['restock'] ?? $reason !== 'rusak')];
    }

    return ['refund_method_id' => $method ?? test()->cash, 'lines' => $rows];
}

function balanceOf(Product $product): object
{
    return DB::table('stock_balances')->where('product_id', $product->id)->first(['qty_milli', 'value']);
}

function expectedCash(Shift $shift): int
{
    return ShiftCash::totals($shift->id)['expected_cash'];
}

describe('FT-SALE-03 (void)', function () {
    it('voids in an open shift for Admin Operasional: stock back at line cost, out of expected cash, idempotent', function () {
        $number = checkoutAs($this->kasir, [[$this->buku, 3], [$this->jasa, 1]]);
        expect(balanceOf($this->buku))->qty_milli->toBe(27_000)->value->toBe(59_400)
            ->and(expectedCash($this->shift))->toBe(164_000);

        $key = (string) Str::uuid();
        voidSale($this->admin, $number, ['client_uuid' => $key])->assertOk()->assertJson(['status' => 'VOIDED', 'replayed' => false]);
        voidSale($this->admin, $number, ['client_uuid' => $key])->assertOk()->assertJson(['status' => 'VOIDED', 'replayed' => true]);

        expect(balanceOf($this->buku))->qty_milli->toBe(30_000)->value->toBe(66_000)
            ->and(DB::table('stock_movements')->where('type', 'SALE_VOID')->count())->toBe(1) // untracked Jasa has none
            ->and(expectedCash($this->shift))->toBe(100_000)
            ->and(auditEvents('sale.voided'))->toHaveCount(1)
            ->and(DB::table('sales')->where('number', $number)->value('voided_by'))->toBe($this->admin->id);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('needs an approval token for a Kasir, bound to the sale, and records the approver', function () {
        $number = checkoutAs($this->kasir, [[$this->buku, 1]]);
        $other = checkoutAs($this->kasir, [[$this->buku, 1]]);
        $saleId = DB::table('sales')->where('number', $number)->value('id');

        voidSale($this->kasir, $number)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED')
            ->assertJsonPath('error.details.approvers.0.name', 'Andi');
        $token = approvalToken($this->kasir, $this->admin, 'sales.void', $saleId);
        voidSale($this->kasir, $other, ['approval_token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        voidSale($this->kasir, $number, ['approval_token' => $token])->assertOk();
        voidSale($this->kasir, $other, ['approval_token' => $token])->assertStatus(403);

        expect(DB::table('sales')->where('number', $number)->value('void_approved_by'))->toBe($this->admin->id)
            ->and(DB::table('audit_logs')->where('event', 'sale.voided')->value('approver_id'))->toBe($this->admin->id);
    });

    it('refuses a voided sale, a sale with returns and a sale whose shift is counted or closed', function () {
        $voided = checkoutAs($this->kasir, [[$this->buku, 1]]);
        voidSale($this->admin, $voided)->assertOk();
        voidSale($this->admin, $voided)->assertStatus(409)->assertJsonPath('error.code', 'VOID_NOT_ALLOWED');

        $returned = checkoutAs($this->kasir, [[$this->buku, 2]]);
        $returnLines = [['sale_line_id' => lineOf($returned, $this->buku->id)->id, 'qty_milli' => 1000]];
        returnSale($this->kasir, $returned, $returnLines, ['approval_token' => approvalToken($this->kasir, $this->admin, 'sales.return', DB::table('sales')->where('number', $returned)->value('id'), returnBinds($returnLines))])->assertOk();
        voidSale($this->admin, $returned)->assertStatus(409)->assertJsonPath('error.message', 'Transaksi ini tidak bisa dibatalkan: sudah ada retur. Gunakan Retur.');

        $late = checkoutAs($this->kasir, [[$this->buku, 1]]);
        $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 0])->assertOk();
        voidSale($this->admin, $late)->assertStatus(409)->assertJsonPath('error.code', 'VOID_NOT_ALLOWED');
        $this->actingAs($this->kasir)->postJson("/shifts/{$this->shift->id}/close", ['client_uuid' => (string) Str::uuid(), 'note' => 'uji'])->assertOk();
        voidSale($this->admin, $late)->assertStatus(409)->assertJsonPath('error.message', 'Transaksi ini tidak bisa dibatalkan: shift transaksi ini sudah ditutup. Gunakan Retur.');

        voidSale($this->admin, $late, ['reason' => 'lainnya'])->assertStatus(422)->assertJsonPath('error.fields.note', ['Tulis alasan pembatalan.']);
        voidSale($this->admin, $late, ['reason' => 'iseng'])->assertStatus(422);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });
});

describe('FT-RET-01', function () {
    it('returns partially then finally with BR-12 amounts, the remainder and cost portions only when restocked', function () {
        $number = checkoutAs($this->admin, [[$this->buku, 3]]);
        $line = lineOf($number, $this->buku->id);
        // Line of 3 at 18.000, net 54.000, cost 6.600.
        expect($line->net_amount)->toBe(54_000)->and($line->cost_amount)->toBe(6_600);
        $adminShift = Shift::query()->where('user_id', $this->admin->id)->sole();

        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000, 'restock' => true]])
            ->assertOk()->assertJson(['refund_amount' => 18_000, 'refund_kind' => 'cash']);
        expect(balanceOf($this->buku))->qty_milli->toBe(28_000)->value->toBe(61_600);
        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 2000]], ['reason' => 'rusak'])
            ->assertOk()->assertJson(['refund_amount' => 36_000]);

        $rows = DB::table('sale_return_lines')->orderBy('id')->get();
        expect($rows->pluck('amount')->all())->toBe([18_000, 36_000])
            ->and($rows->pluck('cost_amount')->all())->toBe([2_200, 4_400])
            ->and($rows->pluck('restock')->all())->toBe([true, false]) // Rusak defaults to not restocked
            ->and(balanceOf($this->buku)->qty_milli)->toBe(28_000)
            ->and(lineOf($number, $this->buku->id)->returned_qty_milli)->toBe(3000)
            ->and(expectedCash($adminShift))->toBe(100_000) // 154.000 sold − 54.000 refunded in cash
            ->and(DB::table('sale_returns')->pluck('number')->every(fn ($n) => str_starts_with($n, 'RT-LTS1-')))->toBeTrue();

        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]])
            ->assertStatus(422)->assertJsonPath('error.code', 'RETURN_EXCEEDS');
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('takes the exact remainder on non-divisible amounts', function () {
        // 1,5 m at 6.667 → net 10.001 (half up); thirds of 0,5 m give 3.334, 3.334, then the remainder 3.333.
        $meter = Unit::query()->where('code', 'm')->value('id');
        $pita = Product::factory()->create(['price' => 6_667, 'unit_id' => $meter, 'track_stock' => false]);
        $number = $this->actingAs($this->admin)->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $pita->id, 'qty_milli' => 1500, 'expected_price' => 6_667]],
            'payments' => [['payment_method_id' => $this->cash, 'tendered' => 20_000]],
        ])->assertOk()->json('number');
        $line = lineOf($number, $pita->id);
        expect($line->net_amount)->toBe(10_001);

        $refunds = collect([500, 500, 500])->map(fn ($q) => returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => $q]])->assertOk()->json('refund_amount'));
        expect($refunds->all())->toBe([3_334, 3_334, 3_333])
            ->and(DB::table('stock_movements')->where('type', 'RETURN')->count())->toBe(0); // untracked line: no movement
    });

    it('needs a token for a Kasir, refunds by the default method and lowers the initiator\'s drawer', function () {
        $number = checkoutAs($this->kasir2, [[$this->buku, 2]], [['payment_method_id' => $this->qris, 'amount' => 36_000]]);
        $sale = DB::table('sales')->where('number', $number)->first();
        $line = lineOf($number, $this->buku->id);

        returnSale($this->kasir, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED');
        $this->actingAs($this->kasir)->get("/sales/$number/return")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('sales/return')->where('defaultRefundMethod', $this->qris)->where('shiftOpen', true)
            ->where('sale.lines.0.qtyMilli', 2000)->has('approvers', 1));

        $token = approvalToken($this->kasir, $this->admin, 'sales.return', $sale->id, returnBinds([['sale_line_id' => $line->id, 'qty_milli' => 1000]]));
        returnSale($this->kasir, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]], ['approval_token' => $token])->assertOk();
        expect(DB::table('sale_returns')->value('approved_by'))->toBe($this->admin->id)
            ->and(DB::table('sale_returns')->value('shift_id'))->toBe($this->shift->id)
            ->and(expectedCash($this->shift))->toBe(82_000); // a cash refund from Rina's drawer
    });

    it('backs only the approved lines, quantities, restock and refund method with a Kasir\'s token (GAP-004)', function () {
        $number = checkoutAs($this->kasir, [[$this->buku, 2], [$this->jasa, 1]]);
        $sale = DB::table('sales')->where('number', $number)->first();
        $l1 = ['sale_line_id' => lineOf($number, $this->buku->id)->id, 'qty_milli' => 1000];
        $l2 = ['sale_line_id' => lineOf($number, $this->jasa->id)->id, 'qty_milli' => 1000];
        $token = approvalToken($this->kasir, $this->admin, 'sales.return', $sale->id, returnBinds([$l1]));

        returnSale($this->kasir, $number, [$l1, $l2], ['approval_token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        returnSale($this->kasir, $number, [['qty_milli' => 2000] + $l1], ['approval_token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        returnSale($this->kasir, $number, [['restock' => false] + $l1], ['approval_token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        returnSale($this->kasir, $number, [$l1], ['approval_token' => $token, 'refund_method_id' => $this->qris])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(DB::table('sale_returns')->count())->toBe(0)->and(DB::table('approvals')->whereNull('used_at')->count())->toBe(1);

        // Exactly what was approved: a line left at 0 is not part of the return.
        returnSale($this->kasir, $number, [$l1, ['qty_milli' => 0] + $l2], ['approval_token' => $token])->assertOk();
        expect(DB::table('sale_returns')->count())->toBe(1)->and(DB::table('sale_return_lines')->count())->toBe(1);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('returns a sale of a closed shift by its exact number and refuses without an open shift', function () {
        $number = checkoutAs($this->kasir2, [[$this->buku, 1]]);
        $shift2 = Shift::query()->where('user_id', $this->kasir2->id)->sole();
        $this->actingAs($this->kasir2)->postJson("/shifts/{$shift2->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 118_000])->assertOk();
        $line = lineOf($number, $this->buku->id);

        // Dodi's shift is counted: no refund from his drawer.
        returnSale($this->kasir2, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]])->assertStatus(403); // token first
        $this->actingAs($this->kasir2)->postJson("/shifts/{$shift2->id}/close", ['client_uuid' => (string) Str::uuid()])->assertOk();
        $sale = DB::table('sales')->where('number', $number)->first();
        $token = approvalToken($this->kasir2, $this->admin, 'sales.return', $sale->id, returnBinds([['sale_line_id' => $line->id, 'qty_milli' => 1000]]));
        returnSale($this->kasir2, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]], ['approval_token' => $token])
            ->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_NOT_OPEN');

        // Admin, with an open shift, returns it by the dashless number.
        returnSale($this->admin, str_replace('-', '', $number), [['sale_line_id' => $line->id, 'qty_milli' => 1000]])->assertOk();
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });
});

describe('FT-RET-02', function () {
    it('refuses a voided sale with DOCUMENT_STATE and validates lines', function () {
        $number = checkoutAs($this->admin, [[$this->buku, 2]]);
        $line = lineOf($number, $this->buku->id);
        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 0]])->assertStatus(422)->assertJsonPath('error.fields.lines', ['Isi jumlah retur minimal satu barang.']);
        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 500]])->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.qty_milli' => ['Jumlah tidak valid.']]);
        returnSale($this->admin, $number, [['sale_line_id' => 999_999, 'qty_milli' => 1000]])->assertStatus(422);
        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]], ['reason' => 'lainnya'])->assertStatus(422)->assertJsonPath('error.fields.note', ['Tulis alasan retur.']);

        voidSale($this->admin, $number)->assertOk();
        returnSale($this->admin, $number, [['sale_line_id' => $line->id, 'qty_milli' => 1000]])
            ->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_STATE')->assertJsonPath('error.message', 'Dokumen ini sudah dibatalkan.');
        expect(DB::table('sale_returns')->count())->toBe(0);
    });

    it('prints the return receipt with RETUR and the original number', function () {
        $number = checkoutAs($this->admin, [[$this->buku, 2]]);
        $rt = returnSale($this->admin, $number, [['sale_line_id' => lineOf($number, $this->buku->id)->id, 'qty_milli' => 1000]])->assertOk()->json('number');
        $this->actingAs($this->kasir)->get("/returns/$rt/receipt")->assertOk()
            ->assertSee('RETUR')->assertSee($rt)->assertSee($number)->assertSee('18.000');
    });
});

describe('FT-SALE-01 receipts (PR-01, PR-02, BR-27)', function () {
    it('prints the receipt, the return receipt and the shift recap at the paper width of the device (KASIR-DEF-002)', function () {
        $number = checkoutAs($this->kasir, [[$this->buku, 2]]);
        $rt = returnSale($this->admin, $number, [['sale_line_id' => lineOf($number, $this->buku->id)->id, 'qty_milli' => 1000]])->assertOk()->json('number');
        $this->actingAs($this->kasir);
        foreach (["/sales/$number/receipt?copy=1", "/returns/$rt/receipt"] as $url) {
            expect($this->get($url.(str_contains($url, '?') ? '&' : '?').'width=80')->assertOk()->getContent())->toContain('size: 80mm auto')->toContain('width: 80mm');
            expect($this->get($url)->assertOk()->getContent())->toContain('size: 58mm auto');
            expect($this->get($url.(str_contains($url, '?') ? '&' : '?').'width=72')->assertOk()->getContent())->toContain('size: 58mm auto');
        }
        $shift = Shift::query()->where('user_id', $this->kasir2->id)->sole(); // opened with 100.000, no sales
        $this->actingAs($this->kasir2)->postJson("/shifts/{$shift->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 100_000])->assertOk();
        $this->actingAs($this->kasir2)->postJson("/shifts/{$shift->id}/close", ['client_uuid' => (string) Str::uuid()])->assertOk();
        expect($this->actingAs($this->kasir2)->get("/shifts/{$shift->id}/print?width=80")->assertOk()->getContent())->toContain('size: 80mm auto');
        expect($this->actingAs($this->kasir2)->get("/shifts/{$shift->id}/print")->assertOk()->getContent())->toContain('size: 58mm auto');
    });

    it('prints one original per sale; every later receipt is SALINAN whatever the client asks (KASIR-DEF-003)', function () {
        $number = checkoutAs($this->kasir, [[$this->buku, 1]]);
        // Another viewer first: a copy, which leaves the original to the selling cashier.
        expect($this->actingAs($this->admin)->get("/sales/$number/receipt")->assertOk()->getContent())->toContain('SALINAN');
        $first = $this->actingAs($this->kasir)->get("/sales/$number/receipt")->assertOk()->getContent();
        expect($first)->not->toContain('SALINAN')->not->toContain('DIBATALKAN');
        expect(DB::table('sales')->where('number', $number)->value('receipt_printed_at'))->not->toBeNull();
        foreach (range(1, 2) as $_) {
            expect($this->actingAs($this->kasir)->get("/sales/$number/receipt")->assertOk()->getContent())->toContain('SALINAN');
        }
        // A copy asked first never takes the original.
        $other = checkoutAs($this->kasir, [[$this->buku, 1]]);
        expect($this->actingAs($this->kasir)->get("/sales/$other/receipt?copy=1")->assertOk()->getContent())->toContain('SALINAN');
        expect(DB::table('sales')->where('number', $other)->value('receipt_printed_at'))->toBeNull();
        expect($this->actingAs($this->kasir)->get("/sales/$other/receipt")->assertOk()->getContent())->not->toContain('SALINAN');
    });

    it('marks the receipt of a voided sale DIBATALKAN and never prints it as an original (KASIR-DEF-003)', function () {
        $number = checkoutAs($this->admin, [[$this->buku, 1]]);
        voidSale($this->admin, $number)->assertOk();
        $html = $this->actingAs($this->admin)->get("/sales/$number/receipt")->assertOk()->getContent();
        expect($html)->toContain('DIBATALKAN')->toContain('SALINAN')->toContain('TRANSAKSI DIBATALKAN')->toContain('tidak berlaku sebagai bukti pembayaran');
        expect(DB::table('sales')->where('number', $number)->value('receipt_printed_at'))->toBeNull();
        expect($this->actingAs($this->kasir)->get("/sales/$number/receipt?copy=1")->assertOk()->getContent())->toContain('DIBATALKAN');
        $ok = checkoutAs($this->admin, [[$this->buku, 1]]);
        expect($this->actingAs($this->admin)->get("/sales/$ok/receipt")->assertOk()->getContent())->not->toContain('DIBATALKAN');
    });

    it('renders manual print toolbar and top-window guard on receipt, return, and shift print views (KASIR-F17-305)', function () {
        $number = checkoutAs($this->kasir, [[$this->buku, 2]]);
        $rt = returnSale($this->admin, $number, [['sale_line_id' => lineOf($number, $this->buku->id)->id, 'qty_milli' => 1000]])->assertOk()->json('number');
        $shift = Shift::query()->where('user_id', $this->kasir2->id)->sole();
        $this->actingAs($this->kasir2)->postJson("/shifts/{$shift->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 100_000])->assertOk();
        $this->actingAs($this->kasir2)->postJson("/shifts/{$shift->id}/close", ['client_uuid' => (string) Str::uuid()])->assertOk();

        $this->actingAs($this->kasir);
        foreach (["/sales/$number/receipt?copy=1", "/returns/$rt/receipt"] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-action="PRINT-MANUAL"', false)
                ->assertSee('window.top === window', false);
        }
        $this->actingAs($this->kasir2)->get("/shifts/{$shift->id}/print")->assertOk()
            ->assertSee('data-action="PRINT-MANUAL"', false)
            ->assertSee('window.top === window', false);
    });
});

describe('FT-ACL-02 (R-VIEW, R1) and FT-LIST-01 (sales)', function () {
    it('lists own sales for a Kasir but opens any outlet sale by its exact number', function () {
        $mine = checkoutAs($this->kasir, [[$this->buku, 1]]);
        $theirs = checkoutAs($this->kasir2, [[$this->buku, 1]]);

        $this->actingAs($this->kasir)->get('/sales')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('sales/index')->where('sales.total', 1)->where('sales.data.0.number', $mine)->where('can.viewAll', false));
        $this->actingAs($this->admin)->get('/sales')->assertOk()->assertInertia(fn (Assert $p) => $p->where('sales.total', 2)->has('cashiers', 2));

        $this->actingAs($this->kasir)->get('/sales?q='.str_replace('-', '', $theirs))->assertRedirect("/sales/$theirs");
        $this->actingAs($this->kasir)->get("/sales/$theirs")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('sales/show')->where('sale.number', $theirs)->where('can.void', true)->where('can.reprint', true)->has('approvers', 1));
        $this->actingAs($this->kasir)->get('/sales?q=PJ-XXXX')->assertOk()->assertInertia(fn (Assert $p) => $p->where('scanMiss', 'PJ-XXXX'));
    });

    it('hides other outlets\' sales and returns behind 404', function () {
        $other = Outlet::factory()->create(['code' => 'LTS2']);
        $number = checkoutAs($this->admin, [[$this->buku, 1]]);
        $outsider = userWithRole('admin', [$other]);
        $this->actingAs($outsider)->get("/sales/$number")->assertNotFound();
        $this->actingAs($outsider)->postJson("/sales/$number/void", ['client_uuid' => (string) Str::uuid(), 'reason' => 'salah_input'])->assertNotFound();
        $this->actingAs($outsider)->get("/sales/$number/return")->assertNotFound();
        expect(DB::table('sales')->where('number', $number)->value('status'))->toBe('COMPLETED');
    });
});
