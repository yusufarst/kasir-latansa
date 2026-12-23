<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Shifts\ShiftCash;
use App\Support\Stock\Receiving;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-SHIFT-01 (cash movements) and FT-SHIFT-02 (blind count, recount, resume, close, recap), BR-09,
 * R4, C-11, C-13–C-15, against PostgreSQL 18.
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here; the pages render in E2E-SHIFT-01
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Rina']);
    $this->kasir2 = userWithRole('cashier', [$this->outlet], ['name' => 'Dodi']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->pulpen = Product::factory()->create(['price' => 115_000, 'unit_id' => $pcs]);
    DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 100_000, 'unit_cost' => 1_000]]));
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->qris = DB::table('payment_methods')->where('name', 'QRIS')->value('id');
    $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 200_000, 'client_uuid' => (string) Str::uuid()])->assertRedirect('/pos');
    $this->shift = Shift::query()->where('user_id', $this->kasir->id)->sole();
});

function sell(User $user, int $qty, array $payments): void
{
    test()->actingAs($user)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => [['product_id' => test()->pulpen->id, 'qty_milli' => $qty * 1000, 'expected_price' => 115_000]],
        'payments' => $payments,
    ])->assertOk();
}

function shiftCall(User $user, Shift $shift, string $action, array $body = [])
{
    return test()->actingAs($user)->postJson("/shifts/{$shift->id}/$action", ['client_uuid' => (string) Str::uuid()] + $body);
}

describe('FT-SHIFT-01 (cash movements)', function () {
    it('records cash in and out of the own open shift and changes the expected cash', function () {
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'in', 'amount' => 50_000, 'reason' => 'tambah_modal'])->assertOk();
        expect(ShiftCash::totals($this->shift->id)['expected_cash'])->toBe(250_000);
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'out', 'amount' => 80_000, 'reason' => 'beli_keperluan'])->assertOk();
        expect(ShiftCash::totals($this->shift->id)['expected_cash'])->toBe(170_000);
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'out', 'amount' => 1_000, 'reason' => 'lainnya'])
            ->assertStatus(422)->assertJsonPath('error.fields.note', ['Tulis keterangan untuk alasan Lainnya.']);

        expect(DB::table('cash_movements')->count())->toBe(2)->and(auditEvents('cash.moved'))->toHaveCount(2);
    });

    it('cash movement reply carries no expected cash for the shift owner', function () {
        // KASIR-NEW-05: the reply says only whether the drawer would be short, for the CASH-SUBMIT warning.
        $in = shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'in', 'amount' => 50_000, 'reason' => 'tambah_modal'])->assertOk();
        expect($in->json())->not->toHaveKey('expected_cash')->and($in->json('drawer_negative'))->toBeFalse();
        $out = shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'out', 'amount' => 300_000, 'reason' => 'setor_owner'])->assertOk();
        expect($out->json())->not->toHaveKey('expected_cash')->and($out->json('drawer_negative'))->toBeTrue()
            ->and(json_encode($out->json()))->not->toContain('-50000');
    });

    it('hides every component of the expected cash of an OPEN shift from every viewer', function () {
        // KASIR-DEF-004, KSR-22: float 200.000 + cash sale 115.000 + QRIS 115.000 + cash in 50.000 − cash out 30.000.
        sell($this->kasir, 1, [['payment_method_id' => $this->cash, 'tendered' => 115_000]]);
        sell($this->kasir, 1, [['payment_method_id' => $this->qris, 'amount' => 115_000]]);
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'in', 'amount' => 50_000, 'reason' => 'tambah_modal'])->assertOk();
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'out', 'amount' => 30_000, 'reason' => 'beli_keperluan'])->assertOk();

        $blind = fn (Assert $p) => $p->where('shift.openingFloat', 200_000)
            ->where('shift.cashSales', null)->where('shift.cashRefunds', null)->where('shift.cashIn', null)->where('shift.cashOut', null)
            ->where('shift.expectedCash', null)->where('shift.difference', null)
            ->where('shift.sales.completed', 2)->where('shift.sales.total', null)->where('shift.noncash', null);
        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}")->assertInertia(fn (Assert $p) => $blind($p->component('shifts/show')));
        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}/close")->assertInertia(fn (Assert $p) => $blind($p->component('shifts/close')));

        // The same for whoever may count it: an Admin Operasional and the Owner (BR-09). The page also carries no
        // cash movement, no earlier count and no amount of a sale, for anyone.
        $owner = userWithRole('owner', [], ['name' => 'Bu Owner']);
        $lists = fn (Assert $p) => $blind($p)->where('cashMovements', [])->where('counts', [])
            ->has('sales', 2)->where('sales.0.total', null)->where('sales.1.total', null);
        foreach ([$this->kasir, $this->admin, $owner] as $viewer) {
            $this->actingAs($viewer)->get("/shifts/{$this->shift->id}")->assertInertia(fn (Assert $p) => $lists($p));
            $this->actingAs($viewer)->get("/shifts/{$this->shift->id}/close")->assertInertia(fn (Assert $p) => $blind($p));
        }

        // Once counted, everyone who may open the shift sees every figure.
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 335_000])->assertOk()->assertJson(['expected_cash' => 335_000, 'difference' => 0]);
        foreach ([$this->kasir, $this->admin, $owner] as $viewer) {
            $this->actingAs($viewer)->get("/shifts/{$this->shift->id}")->assertInertia(fn (Assert $p) => $p
                ->where('shift.cashSales', 115_000)->where('shift.cashIn', 50_000)->where('shift.cashOut', 30_000)
                ->where('shift.expectedCash', 335_000)->where('shift.sales.total', 230_000)->where('shift.noncash', [['method' => 'QRIS', 'amount' => 115_000]])
                ->has('cashMovements', 2)->where('cashMovements.0.amount', 50_000)->has('counts', 1)->where('sales.0.total', 115_000));
        }

        // Back to selling, the shift is blind again for everyone, its earlier count included.
        shiftCall($this->kasir, $this->shift, 'resume')->assertOk();
        foreach ([$this->kasir, $this->admin, $owner] as $viewer) {
            $this->actingAs($viewer)->get("/shifts/{$this->shift->id}")->assertInertia(fn (Assert $p) => $lists($p));
        }
    });

    it('refuses cash movements into another user\'s shift and into a counted shift', function () {
        shiftCall($this->kasir2, $this->shift, 'cash-movements', ['direction' => 'in', 'amount' => 1_000, 'reason' => 'tambah_modal'])->assertForbidden();
        shiftCall($this->admin, $this->shift, 'cash-movements', ['direction' => 'in', 'amount' => 1_000, 'reason' => 'tambah_modal'])->assertForbidden();
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 200_000])->assertOk();
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'in', 'amount' => 1_000, 'reason' => 'tambah_modal'])
            ->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_COUNTED');
        expect(DB::table('cash_movements')->count())->toBe(0);
    });
});

describe('FT-SHIFT-02', function () {
    it('keeps a first count that did not match in front of the Owner after a recount that did (KASIR-GAP-009)', function () {
        $owner = userWithRole('owner', [], ['name' => 'Bu Owner']);
        sell($this->kasir, 2, [['payment_method_id' => $this->cash, 'tendered' => 230_000]]);
        // Expected 200.000 + 230.000 = 430.000. The first count is 400.000 short; the recount matches.
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 400_000])->assertOk()->assertJson(['seq' => 1, 'difference' => -30_000]);
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 430_000])->assertOk()->assertJson(['seq' => 2, 'difference' => 0]);
        shiftCall($this->kasir, $this->shift, 'close')->assertOk()->assertJson(['difference' => 0]);

        // Nothing is overwritten: both counts stay in the append-only history, each audited.
        expect(DB::table('shift_counts')->orderBy('seq')->get(['counted_cash', 'expected_cash'])->map(fn ($c) => [(int) $c->counted_cash, (int) $c->expected_cash])->all())
            ->toBe([[400_000, 430_000], [430_000, 430_000]])
            ->and($this->shift->fresh())->first_counted_cash->toBe(400_000)->difference->toBe(0);
        expect(auditEvents('shift.counted'))->toHaveCount(1)->and(auditEvents('shift.recounted'))->toHaveCount(1);

        // Beranda: the final difference is 0, and the recount and its first difference are shown and queued.
        $page = $this->actingAs($owner)->get('/dashboard')->assertOk()->viewData('page')['props'];
        expect($page['kpis']['cash'])->toMatchArray(['value' => 0, 'closed' => 1, 'first' => -30_000, 'recounted' => 1]);
        $cash = collect($page['attention'])->firstWhere('id', 'HOME-ATTN-CASH');
        expect($cash)->not->toBeNull()->and($cash)->toMatchArray(['count' => 1, 'total' => 0, 'recounted' => 1, 'route' => 'shifts.show']);

        // The shift list and the Kasir & shift report keep the first difference; so does the CSV.
        $row = $this->actingAs($owner)->getJson('/shifts?status=CLOSED')->json('data.0');
        expect($row)->toMatchArray(['difference' => 0, 'firstDifference' => -30_000]);
        $report = $this->actingAs($owner)->get('/reports?tab=shifts')->viewData('page')['props']['report']['shifts'][0];
        expect($report)->toMatchArray(['difference' => 0, 'firstDifference' => -30_000]);
        $csv = $this->actingAs($owner)->get('/reports/export?tab=shifts')->streamedContent();
        expect($csv)->toContain('Selisih hitungan pertama (Rp)')->and($csv)->toContain('-30000');
    });

    it('does not flag a recount when the first count already matched (KASIR-GAP-009)', function () {
        $owner = userWithRole('owner', [], ['name' => 'Bu Owner']);
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 200_000])->assertOk()->assertJson(['difference' => 0]);
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 200_000])->assertOk()->assertJson(['seq' => 2]);
        shiftCall($this->kasir, $this->shift, 'close')->assertOk();
        $page = $this->actingAs($owner)->get('/dashboard')->assertOk()->viewData('page')['props'];
        expect($page['kpis']['cash'])->toMatchArray(['value' => 0, 'first' => 0, 'recounted' => 0])
            ->and(collect($page['attention'])->firstWhere('id', 'HOME-ATTN-CASH'))->toBeNull()
            ->and($this->actingAs($owner)->getJson('/shifts?status=CLOSED')->json('data.0.firstDifference'))->toBeNull();
    });

    it('closes blind with the BR-09 example, keeps the first count and freezes the totals', function () {
        // Float 200.000 + cash sales 1.150.000 (10 x 115.000) − cash out 80.000 = expected 1.270.000; QRIS stays out of the drawer.
        sell($this->kasir, 10, [['payment_method_id' => $this->cash, 'tendered' => 1_150_000]]);
        sell($this->kasir, 1, [['payment_method_id' => $this->qris, 'amount' => 115_000]]);
        shiftCall($this->kasir, $this->shift, 'cash-movements', ['direction' => 'out', 'amount' => 80_000, 'reason' => 'setor_owner'])->assertOk();

        // Blind: the close page does not reveal the expected cash while the shift is open.
        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}/close")->assertInertia(fn (Assert $p) => $p
            ->component('shifts/close')->where('shift.status', 'OPEN')->where('shift.expectedCash', null)->where('shift.difference', null));

        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 1_260_000])->assertOk()
            ->assertJson(['seq' => 1, 'expected_cash' => 1_270_000, 'difference' => -10_000]);
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 1_265_000])->assertOk()->assertJson(['seq' => 2, 'difference' => -5_000]);

        shiftCall($this->kasir, $this->shift, 'close')->assertStatus(422)->assertJsonPath('error.fields.note', ['Tulis catatan selisih.']);
        shiftCall($this->kasir, $this->shift, 'close', ['note' => 'Uang receh kurang'])->assertOk()->assertJson(['difference' => -5_000]);

        expect($this->shift->fresh())
            ->status->toBe('CLOSED')->closed_by->toBe($this->kasir->id)
            ->first_counted_cash->toBe(1_260_000)->counted_cash->toBe(1_265_000)
            ->cash_sales->toBe(1_150_000)->cash_out->toBe(80_000)->expected_cash->toBe(1_270_000)->difference->toBe(-5_000);
        expect(DB::table('shift_counts')->orderBy('seq')->pluck('counted_cash')->all())->toBe([1_260_000, 1_265_000]);
        expect(auditEvents('shift.counted'))->toHaveCount(1)->and(auditEvents('shift.recounted'))->toHaveCount(1)->and(auditEvents('shift.closed'))->toHaveCount(1);
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());

        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}")->assertInertia(fn (Assert $p) => $p
            ->component('shifts/show')->where('shift.expectedCash', 1_270_000)->where('shift.noncash', [['method' => 'QRIS', 'amount' => 115_000]])
            ->where('counts.1.counted', 1_265_000)->where('can.print', true)->where('can.close', false));
        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}/print")->assertOk()
            ->assertSee('REKAP SHIFT')->assertSee('1.270.000')->assertSee('Kurang 5.000')->assertSee('Hitungan pertama');
    });

    it('needs no note when the count matches and resumes selling from a count', function () {
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 150_000])->assertOk();
        $this->actingAs($this->kasir)->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->pulpen->id, 'qty_milli' => 1000, 'expected_price' => 115_000]],
            'payments' => [['payment_method_id' => $this->cash, 'tendered' => 115_000]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_COUNTED');

        shiftCall($this->kasir, $this->shift, 'resume')->assertOk();
        expect($this->shift->fresh()->status)->toBe('OPEN');
        sell($this->kasir, 1, [['payment_method_id' => $this->cash, 'tendered' => 115_000]]);

        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 315_000])->assertOk()->assertJson(['seq' => 2, 'difference' => 0]);
        shiftCall($this->kasir, $this->shift, 'close')->assertOk()->assertJson(['difference' => 0]);
        expect($this->shift->fresh())->first_counted_cash->toBe(150_000)->close_note->toBeNull();
    });

    it('keeps a closed shift immutable, refusing further commands and direct updates', function () {
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 200_000])->assertOk();
        shiftCall($this->kasir, $this->shift, 'close')->assertOk();

        shiftCall($this->kasir, $this->shift, 'resume')->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_STATE');
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 1])->assertStatus(409)->assertJsonPath('error.code', 'SHIFT_NOT_OPEN');
        shiftCall($this->kasir, $this->shift, 'close')->assertStatus(409);
        expect(fn () => DB::table('shifts')->where('id', $this->shift->id)->update(['difference' => 1]))->toThrow(QueryException::class);
        expect(fn () => DB::table('shift_counts')->delete())->toThrow(QueryException::class);
    });

    it('lets a supervisor close another user\'s shift (R4) but not a fellow cashier', function () {
        shiftCall($this->kasir2, $this->shift, 'count', ['counted_cash' => 200_000])->assertForbidden();
        $this->actingAs($this->kasir2)->get("/shifts/{$this->shift->id}")->assertForbidden();

        // The supervisor counts blind too (BR-09): the expected cash comes only with the reply to the count.
        $this->actingAs($this->admin)->get("/shifts/{$this->shift->id}")->assertInertia(fn (Assert $p) => $p->where('shift.expectedCash', null)->where('can.close', true));
        $this->actingAs($this->admin)->get("/shifts/{$this->shift->id}/close")->assertInertia(fn (Assert $p) => $p->where('shift.expectedCash', null));

        shiftCall($this->admin, $this->shift, 'count', ['counted_cash' => 200_000])->assertOk()->assertJson(['expected_cash' => 200_000]);
        shiftCall($this->admin, $this->shift, 'close')->assertOk();
        expect($this->shift->fresh())->closed_by->toBe($this->admin->id)
            ->and(DB::table('shift_counts')->value('counted_by'))->toBe($this->admin->id);
        $this->actingAs($this->admin)->get("/shifts/{$this->shift->id}/print")->assertSee('Ditutup oleh');
    });

    it('lists own shifts for a cashier and all with filters for a supervisor, differences only once closed', function () {
        $this->actingAs($this->kasir2)->post('/shifts', ['opening_float' => 0, 'client_uuid' => (string) Str::uuid()]);
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 190_000])->assertOk();

        $this->actingAs($this->kasir)->get('/shifts')->assertInertia(fn (Assert $p) => $p
            ->component('shifts/index')->where('shifts.total', 1)->where('shifts.data.0.difference', null)->where('can.manage', false)->where('cashiers', []));
        $this->actingAs($this->admin)->get('/shifts')->assertInertia(fn (Assert $p) => $p->where('shifts.total', 2)->where('can.manage', true));
        $this->actingAs($this->admin)->get("/shifts?user={$this->kasir2->id}")->assertInertia(fn (Assert $p) => $p->where('shifts.total', 1)->where('shifts.data.0.cashier', 'Dodi'));
        $this->actingAs($this->kasir)->get("/shifts?user={$this->kasir2->id}")->assertInertia(fn (Assert $p) => $p->where('shifts.total', 1)->where('shifts.data.0.cashier', 'Rina'));

        shiftCall($this->kasir, $this->shift, 'close', ['note' => 'kurang'])->assertOk();
        $this->actingAs($this->kasir)->get('/shifts?status=CLOSED')->assertInertia(fn (Assert $p) => $p->where('shifts.total', 1)->where('shifts.data.0.difference', -10_000));
        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}/print?x=1")->assertOk();
    });

    it('prints only closed shifts and fails kasir:integrity when frozen totals disagree', function () {
        $this->actingAs($this->kasir)->get("/shifts/{$this->shift->id}/print")->assertNotFound();
        shiftCall($this->kasir, $this->shift, 'count', ['counted_cash' => 200_000])->assertOk();
        shiftCall($this->kasir, $this->shift, 'close')->assertOk();
        expect(Artisan::call('kasir:integrity'))->toBe(0);

        // A cash movement slipped in after the close (impossible through the app) breaks INV-06.
        DB::table('cash_movements')->insert(['shift_id' => $this->shift->id, 'outlet_id' => $this->outlet->id, 'user_id' => $this->kasir->id, 'direction' => 'in', 'amount' => 1, 'reason' => 'tambah_modal', 'created_at' => now()]);
        expect(Artisan::call('kasir:integrity'))->toBe(1);
        expect(Artisan::output())->toContain('FAIL INV-06');
    });
});
