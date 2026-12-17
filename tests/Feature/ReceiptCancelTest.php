<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-INV-01, KASIR-GAP-002: a posted receipt is cancelled whole (Owner, or Owner PIN) by a BK that removes
 * exactly its quantities and values while none of its stock has left; goods go back to the supplier with
 * a BK `retur_pemasok` valued at the receipt's cost.
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here; the pages render in E2E-INV-01
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->other = Outlet::factory()->create(['code' => 'LTS2']);
    $this->owner = userWithRole('owner', [], ['name' => 'Bu Owner']);
    $this->owner->forceFill(['pin_hash' => Hash::make('482916')])->save();
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $this->admin2 = userWithRole('admin', [$this->outlet], ['name' => 'Sari']);
    $this->admin2->forceFill(['pin_hash' => Hash::make('482916')])->save();
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->pulpen = Product::factory()->create(['name' => 'Pulpen gel', 'unit_id' => $pcs]);
    $this->spidol = Product::factory()->create(['name' => 'Spidol', 'unit_id' => $pcs]);
    $this->buku = Product::factory()->create(['name' => 'Buku', 'unit_id' => $pcs]);
});

/** Posts a receipt of [product, pcs, cost per pcs] lines and returns its number. */
function rcReceive(array $lines, ?Outlet $outlet = null): string
{
    $id = DB::transaction(fn () => Receiving::post(test()->admin, $outlet ?? test()->outlet, array_map(
        fn ($l) => ['product_id' => $l[0]->id, 'entered_qty_milli' => $l[1] * 1000, 'unit_cost' => $l[2]], $lines)));

    return DB::table('stock_documents')->where('id', $id)->value('number');
}

function rcBalance(Product $product): array
{
    $b = DB::table('stock_balances')->where('product_id', $product->id)->where('outlet_id', test()->outlet->id)->first();

    return $b === null ? [0, 0, null, null] : [(int) $b->qty_milli, (int) $b->value, $b->last_cost_value === null ? null : (int) $b->last_cost_value, $b->last_cost_qty_milli === null ? null : (int) $b->last_cost_qty_milli];
}

function rcCancel(User $user, string $number, array $extra = [])
{
    return test()->actingAs($user)->postJson("/stock/documents/$number/cancel", $extra + ['client_uuid' => (string) Str::uuid()]);
}

function rcReturn(User $user, ?string $receipt, array $lines, array $extra = [])
{
    return test()->actingAs($user)->postJson('/stock/issue', $extra + [
        'client_uuid' => (string) Str::uuid(), 'reason' => 'retur_pemasok', 'receipt_number' => $receipt,
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'entered_qty_milli' => $l[1] * 1000], $lines),
    ]);
}

function rcOwnerToken(User $requester, int $documentId): string
{
    return test()->actingAs($requester)->postJson('/approvals', [
        'client_uuid' => (string) Str::uuid(), 'action' => 'stock.receive_cancel', 'binds' => ['document_id' => $documentId],
        'approver_id' => test()->owner->id, 'pin' => '482916',
    ])->assertOk()->json('token');
}

function rcIntegrity(): void
{
    expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
}

describe('FT-INV-01 receipt cancellation (KASIR-GAP-002)', function () {
    it('puts quantity, value and last cost back exactly as before the receipt, once', function () {
        rcReceive([[$this->pulpen, 10, 2_000], [$this->spidol, 4, 1_500]]);
        $before = [rcBalance($this->pulpen), rcBalance($this->spidol), rcBalance($this->buku)];
        $tb = rcReceive([[$this->pulpen, 6, 3_333], [$this->buku, 5, 900], [$this->pulpen, 1, 4_000]]);
        expect(rcBalance($this->pulpen)[0])->toBe(17_000);

        $key = (string) Str::uuid();
        $reply = rcCancel($this->owner, $tb, ['client_uuid' => $key])->assertOk()->assertJson(['receipt' => $tb, 'replayed' => false]);
        expect([rcBalance($this->pulpen), rcBalance($this->spidol), rcBalance($this->buku)])->toBe($before);

        $bk = DB::table('stock_documents')->where('number', $reply->json('number'))->first();
        $receipt = DB::table('stock_documents')->where('number', $tb)->first();
        expect([$bk->type, $bk->reason, (int) $bk->source_document_id, $bk->status, $bk->approved_by])->toBe(['BK', 'batal_penerimaan', (int) $receipt->id, 'POSTED', null])
            ->and([$receipt->status, (int) $receipt->cancelled_by])->toBe(['CANCELLED', $this->owner->id])
            ->and(DB::table('stock_document_lines')->where('stock_document_id', $bk->id)->orderBy('line_no')->get(['line_no', 'qty_milli', 'value', 'unit_cost'])->map(fn ($l) => (array) $l)->all())
            ->toBe(DB::table('stock_document_lines')->where('stock_document_id', $receipt->id)->orderBy('line_no')->get(['line_no', 'qty_milli', 'value', 'unit_cost'])->map(fn ($l) => (array) $l)->all())
            ->and(auditEvents('stock.receipt_cancelled')->first()->subject_label)->toBe($tb);

        // The same key replays the answer; a new key finds the receipt already cancelled.
        $movements = DB::table('stock_movements')->count();
        rcCancel($this->owner, $tb, ['client_uuid' => $key])->assertOk()->assertJson(['number' => $bk->number, 'replayed' => true]);
        rcCancel($this->owner, $tb)->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_STATE');
        expect(DB::table('stock_movements')->count())->toBe($movements);
        rcIntegrity();

        // History: the receipt shows the BK that cancelled it, the BK shows its receipt; both are listed.
        $this->actingAs($this->admin)->get("/stock/documents/$tb")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('document.status', 'CANCELLED')->where('document.related', [['number' => $bk->number, 'reason' => 'batal_penerimaan']])
            ->where('can.cancel', false)->where('can.supplierReturn', false));
        $this->actingAs($this->admin)->get("/stock/documents/{$bk->number}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('document.reason', 'batal_penerimaan')->where('document.source', $tb));
        expect(collect($this->actingAs($this->admin)->getJson('/stock/documents')->json('data'))->pluck('number')->all())->toContain($tb, $bk->number);
    });

    it('keeps receipts that came in later and their last cost', function () {
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]);
        rcReceive([[$this->pulpen, 2, 2_500]]);
        rcCancel($this->owner, $tb)->assertOk();
        expect(rcBalance($this->pulpen))->toBe([2_000, 5_000, 5_000, 2_000]);
        rcIntegrity();
    });

    it('refuses once any of the received stock has left, and writes nothing', function (string $how) {
        rcReceive([[$this->pulpen, 10, 2_000]]);
        $tb = rcReceive([[$this->pulpen, 5, 3_000], [$this->spidol, 3, 1_000]]);
        match ($how) {
            'issue' => $this->actingAs($this->admin)->postJson('/stock/issue', ['client_uuid' => (string) Str::uuid(), 'reason' => 'rusak', 'lines' => [['product_id' => $this->spidol->id, 'entered_qty_milli' => 1000]]])->assertOk(),
            'count' => $this->actingAs($this->admin)->postJson('/stock/corrections', ['client_uuid' => (string) Str::uuid(), 'product_id' => $this->pulpen->id, 'counted_qty_milli' => 14_000])->assertOk(),
            'supplier return' => rcReturn($this->admin, $tb, [[$this->spidol, 1]])->assertOk(),
        };
        $state = [rcBalance($this->pulpen), rcBalance($this->spidol), DB::table('stock_movements')->count(), DB::table('stock_documents')->count()];

        rcCancel($this->owner, $tb)->assertStatus(409)
            ->assertJsonPath('error.code', 'RECEIPT_USED')
            ->assertJsonPath('error.message', fn (string $m) => str_contains($m, 'sudah mengalami mutasi keluar') && str_contains($m, 'Retur ke pemasok'));
        expect([rcBalance($this->pulpen), rcBalance($this->spidol), DB::table('stock_movements')->count(), DB::table('stock_documents')->count()])->toBe($state)
            ->and(DB::table('stock_documents')->where('number', $tb)->value('status'))->toBe('POSTED');
        rcIntegrity();
    })->with(['issue', 'count', 'supplier return']);

    it('cancels a receipt that lifted negative stock and was revalued, from its RECEIVE row (KASIR-DEF-005 option A)', function () {
        DB::table('outlets')->where('id', $this->outlet->id)->update(['allow_negative_stock' => true]);
        rcReceive([[$this->pulpen, 1, 3000]]);
        // Issued 3 of 1: -2 pcs worth -6.000 at the last cost.
        $this->actingAs($this->admin)->postJson('/stock/issue', ['client_uuid' => (string) Str::uuid(), 'reason' => 'rusak',
            'lines' => [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 3_000]]])->assertOk();
        expect(rcBalance($this->pulpen))->toBe([-2000, -6000, 3000, 1000]);
        // A lifts it to 1 pcs: valued at A's cost (1 × 1.000): -3.000 becomes 1.000, a REVALUE of +4.000; B follows.
        $a = rcReceive([[$this->pulpen, 3, 1000]]);
        expect(rcBalance($this->pulpen))->toBe([1000, 1000, 3000, 3000]);
        rcReceive([[$this->pulpen, 10, 1000]]);
        expect(rcBalance($this->pulpen))->toBe([11000, 11000, 10000, 10000]);

        // Nothing left since A: cancelling it removes A's own quantity and value; the REVALUE row stays in the ledger.
        rcCancel($this->owner, $a)->assertOk();
        expect(rcBalance($this->pulpen))->toBe([8000, 8000, 10000, 10000])
            ->and(DB::table('stock_movements')->where('product_id', $this->pulpen->id)->where('type', 'REVALUE')->pluck('value')->all())->toBe([4000]);
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
    });

    it('needs the Owner: an Admin Operasional cancels with the Owner\'s PIN only, a Kasir not at all', function () {
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]);
        $id = (int) DB::table('stock_documents')->where('number', $tb)->value('id');

        rcCancel($this->kasir, $tb)->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        rcCancel($this->admin, $tb)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED')
            ->assertJsonPath('error.details.approvers', [['id' => $this->owner->id, 'name' => 'Bu Owner', 'role' => 'Owner', 'lockedUntil' => null]]);
        // Another Admin Operasional cannot give it.
        $this->actingAs($this->admin)->postJson('/approvals', ['client_uuid' => (string) Str::uuid(), 'action' => 'stock.receive_cancel',
            'binds' => ['document_id' => $id], 'approver_id' => $this->admin2->id, 'pin' => '482916'])->assertStatus(403);
        $this->actingAs($this->admin)->get("/stock/documents/$tb")->assertInertia(fn (Assert $p) => $p
            ->where('can.cancel', true)->where('approvers', [['id' => $this->owner->id, 'name' => 'Bu Owner', 'role' => 'Owner', 'lockedUntil' => null]]));

        rcCancel($this->admin, $tb, ['approval_token' => rcOwnerToken($this->admin, $id)])->assertOk();
        expect((int) DB::table('stock_documents')->where('reason', 'batal_penerimaan')->value('approved_by'))->toBe($this->owner->id)
            ->and(auditEvents('stock.receipt_cancelled')->first()->approver_id)->toBe($this->owner->id)
            ->and(rcBalance($this->pulpen)[0])->toBe(0);
    });

    it('finds no receipt of another outlet and cancels no other document type', function () {
        $elsewhere = rcReceive([[$this->pulpen, 5, 3_000]], $this->other);
        rcCancel($this->owner, $elsewhere)->assertNotFound();
        rcReceive([[$this->pulpen, 5, 3_000]]);
        $bk = $this->actingAs($this->admin)->postJson('/stock/issue', ['client_uuid' => (string) Str::uuid(), 'reason' => 'rusak', 'lines' => [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]]])->json('number');
        rcCancel($this->owner, $bk)->assertNotFound();
        expect(DB::table('stock_documents')->where('status', 'CANCELLED')->count())->toBe(0);
    });
});

describe('FT-INV-01 supplier return (KASIR-GAP-002)', function () {
    it('removes the receipt\'s own cost, up to what the receipt brought in', function () {
        rcReceive([[$this->pulpen, 10, 2_000]]);
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]); // 15 pcs worth 35.000: the average is 2.333
        $reply = rcReturn($this->admin, $tb, [[$this->pulpen, 2]])->assertOk();
        $bk = DB::table('stock_documents')->where('number', $reply->json('number'))->first();
        expect([$bk->reason, (int) $bk->source_document_id])->toBe(['retur_pemasok', (int) DB::table('stock_documents')->where('number', $tb)->value('id')])
            ->and((int) DB::table('stock_document_lines')->where('stock_document_id', $bk->id)->value('value'))->toBe(6_000)
            ->and(array_slice(rcBalance($this->pulpen), 0, 2))->toBe([13_000, 29_000]);

        rcReturn($this->admin, $tb, [[$this->pulpen, 2], [$this->pulpen, 2]])->assertStatus(422)
            ->assertJsonPath('error.fields', ['lines.0.entered_qty_milli' => ['Paling banyak 3 pcs bisa diretur dari '.$tb.'.'], 'lines.1.entered_qty_milli' => ['Paling banyak 3 pcs bisa diretur dari '.$tb.'.']]);
        rcReturn($this->admin, strtolower($tb), [[$this->pulpen, 3]])->assertOk();
        rcReturn($this->admin, $tb, [[$this->pulpen, 1]])->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.entered_qty_milli' => ["Barang ini dari $tb sudah diretur semua."]]);
        expect(array_slice(rcBalance($this->pulpen), 0, 2))->toBe([10_000, 20_000]);
        rcIntegrity();
    });

    it('checks the receipt and its products', function () {
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]);
        rcReceive([[$this->spidol, 5, 1_000]]);
        rcReturn($this->admin, null, [[$this->pulpen, 1]])->assertStatus(422)->assertJsonPath('error.fields.receipt_number', ['Isi nomor penerimaan barang yang diretur.']);
        rcReturn($this->admin, 'TB-LTS1-000000-9999', [[$this->pulpen, 1]])->assertStatus(422)->assertJsonPath('error.fields.receipt_number', ['Nomor penerimaan tidak ditemukan di outlet ini.']);
        rcReturn($this->admin, $tb, [[$this->spidol, 1]])->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.product_id' => ["Produk ini tidak ada di penerimaan $tb."]]);
        $elsewhere = rcReceive([[$this->pulpen, 5, 3_000]], $this->other);
        rcReturn($this->admin, $elsewhere, [[$this->pulpen, 1]])->assertStatus(422)->assertJsonPath('error.fields.receipt_number', ['Nomor penerimaan tidak ditemukan di outlet ini.']);
        rcCancel($this->owner, $tb)->assertOk();
        rcReturn($this->admin, $tb, [[$this->pulpen, 1]])->assertStatus(422)->assertJsonPath('error.fields.receipt_number', ["Penerimaan $tb sudah dibatalkan."]);
        expect(DB::table('stock_documents')->where('reason', 'retur_pemasok')->count())->toBe(0);
    });

    it('never leaves value without stock or a negative value when the average fell below the receipt cost', function () {
        rcReceive([[$this->pulpen, 10, 1_000]]);
        $tb = rcReceive([[$this->pulpen, 10, 5_000]]); // 20 pcs worth 60.000
        $this->actingAs($this->admin)->postJson('/stock/issue', ['client_uuid' => (string) Str::uuid(), 'reason' => 'dipakai', 'lines' => [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 15_000]]])->assertOk();
        expect(array_slice(rcBalance($this->pulpen), 0, 2))->toBe([5_000, 15_000]); // 5 pcs at the average 3.000

        rcReturn($this->admin, $tb, [[$this->pulpen, 4]])->assertOk(); // 4 × 5.000 > 15.000 held: capped at the balance
        expect(array_slice(rcBalance($this->pulpen), 0, 2))->toBe([1_000, 0]);
        rcReturn($this->admin, $tb, [[$this->pulpen, 1]])->assertOk(); // empties the balance with its whole value (0)
        expect(array_slice(rcBalance($this->pulpen), 0, 2))->toBe([0, 0]);
        rcIntegrity();
    });

    it('presets the receipt on the issue page only for a posted receipt of the outlet', function () {
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]);
        $elsewhere = rcReceive([[$this->pulpen, 5, 3_000]], $this->other);
        $this->actingAs($this->admin)->get("/stock/issue?receipt=$tb")->assertOk()->assertInertia(fn (Assert $p) => $p->where('receipt', $tb)->where('reasons', fn ($r) => collect($r)->contains('retur_pemasok')));
        $this->actingAs($this->admin)->get("/stock/issue?receipt=$elsewhere")->assertOk()->assertInertia(fn (Assert $p) => $p->where('receipt', null));
        $this->actingAs($this->admin)->get("/stock/documents/$tb")->assertInertia(fn (Assert $p) => $p->where('can.supplierReturn', true)->where('can.cancel', true)->where('can.cancelDirect', false)->where('can.cancelReason', null)->where('approvers', fn ($a) => count($a) === 1));
    });

    it('exposes cancelReason and skips approvers on show when a receipt already has outgoing stock (KASIR-F17-303)', function () {
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]);
        $this->actingAs($this->admin)->postJson('/stock/issue', ['client_uuid' => (string) Str::uuid(), 'reason' => 'rusak', 'lines' => [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]]])->assertOk();

        $this->actingAs($this->admin)->get("/stock/documents/$tb")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('can.cancel', false)
            ->where('can.cancelDirect', false)
            ->where('can.cancelReason', fn ($r) => is_string($r) && str_contains($r, 'sudah mengalami mutasi keluar'))
            ->where('approvers', []));
    });

    it('marks cancelDirect false even when no Owner has set an approval PIN yet (KASIR-F17-304)', function () {
        $this->owner->forceFill(['pin_hash' => null])->save();
        $tb = rcReceive([[$this->pulpen, 5, 3_000]]);

        $this->actingAs($this->admin)->get("/stock/documents/$tb")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('can.cancel', true)
            ->where('can.cancelDirect', false)
            ->where('can.cancelReason', null)
            ->where('approvers', []));
    });
});
