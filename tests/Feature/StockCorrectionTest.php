<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * FT-INV-02, the one-line correction (C-10, CAP-42 P2, BR-16, POS-LINE-CORRECT): one SO document is created
 * and posted in one commit from a flagged Kasir line. Races with a sale are in
 * tests/Concurrency/QuickRegistrationRaceTest.php.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $this->owner = userWithRole('owner');
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->spidol = Product::factory()->create(['name' => 'Spidol permanen hitam', 'code' => 'P000005', 'unit_id' => $this->pcs, 'price' => 9500]);
    $this->kantong = Product::factory()->create(['name' => 'Kantong', 'unit_id' => $this->pcs, 'track_stock' => false]);
    $this->meter = Product::factory()->create(['name' => 'Plastik', 'unit_id' => Unit::query()->where('code', 'm')->value('id')]);
});

function correctionReceive(Product $product, int $qty, int $cost): void
{
    DB::transaction(fn () => Receiving::post(test()->admin, test()->outlet, [['product_id' => $product->id, 'entered_qty_milli' => $qty * 1000, 'unit_cost' => $cost]]));
}

function correct(User $user, Product $product, int $countedMilli, ?string $key = null)
{
    return test()->actingAs($user)->postJson('/stock/corrections', ['client_uuid' => $key ?? (string) Str::uuid(), 'product_id' => $product->id, 'counted_qty_milli' => $countedMilli]);
}

function correctionBalance(Product $product): object
{
    return DB::table('stock_balances')->where('product_id', $product->id)->first(['qty_milli', 'value']) ?? (object) ['qty_milli' => 0, 'value' => 0];
}

describe('FT-INV-02 (one-line correction)', function () {
    it('creates and posts one SO line: an increase at the current average, with its ledger movement', function () {
        correctionReceive($this->spidol, 3, 2_000); // 3 pcs, 6.000
        $r = correct($this->admin, $this->spidol, 10_000)->assertOk()
            ->assertJson(['product_id' => $this->spidol->id, 'produk' => 'Spidol permanen hitam', 'unit' => 'pcs', 'system_qty_milli' => 3000, 'counted_qty_milli' => 10_000, 'delta_qty_milli' => 7000, 'replayed' => false]);
        $number = $r->json('number');
        expect($number)->toMatch('/^SO-LTS1-\d{6}-0001$/');

        $doc = DB::table('stock_documents')->where('number', $number)->sole();
        $line = DB::table('stock_count_lines')->where('stock_document_id', $doc->id)->sole();
        expect($doc)->type->toBe('SO')->status->toBe('POSTED')->source->toBe('correction')->outlet_id->toBe($this->outlet->id)
            ->created_by->toBe($this->admin->id)->posted_by->toBe($this->admin->id)->scope_category_id->toBeNull()
            ->and($line)->system_qty_milli->toBe(3000)->counted_qty_milli->toBe(10_000)->delta_qty_milli->toBe(7000)->value_delta->toBe(14_000)
            ->and(DB::table('stock_movements')->where('type', 'COUNT')->sole())
            ->qty_milli->toBe(7000)->value->toBe(14_000)->qty_after_milli->toBe(10_000)->value_after->toBe(20_000)
            ->document_number->toBe($number)->source_type->toBe('stock_count_line')->source_id->toBe((int) $line->id)
            ->and(correctionBalance($this->spidol))->qty_milli->toBe(10_000)->value->toBe(20_000)
            ->and(auditEvents('stock_count.posted')->sole()->data)->toMatchArray(['number' => $number, 'lines' => 1, 'adjusted' => 1, 'source' => 'correction', 'system_qty_milli' => 3000, 'counted_qty_milli' => 10_000]);
        // It shows in Riwayat dokumen like any count (the owner may correct too).
        expect(collect($this->getJson('/stock/documents?type=SO')->json('data'))->pluck('number'))->toContain($number);
        correct($this->owner, $this->spidol, 10_000)->assertOk();
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('removes value by the moving average on a decrease and may count down to zero', function () {
        correctionReceive($this->spidol, 10, 2_000); // 10 pcs, 20.000
        correct($this->admin, $this->spidol, 4000)->assertOk()->assertJson(['delta_qty_milli' => -6000]);
        expect(correctionBalance($this->spidol))->qty_milli->toBe(4000)->value->toBe(8_000)
            ->and(DB::table('stock_movements')->where('type', 'COUNT')->value('value'))->toBe(-12_000);
        correct($this->admin, $this->spidol, 0)->assertOk()->assertJson(['delta_qty_milli' => -4000, 'counted_qty_milli' => 0]);
        expect(correctionBalance($this->spidol))->qty_milli->toBe(0)->value->toBe(0)->and(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('values an increase at the last purchase cost when the balance is empty, and at 0 without any cost history', function () {
        correctionReceive($this->spidol, 2, 3_000);
        correct($this->admin, $this->spidol, 0)->assertOk(); // empties it; the last cost stays 3.000 a piece
        correct($this->admin, $this->spidol, 4000)->assertOk();
        expect(correctionBalance($this->spidol))->qty_milli->toBe(4000)->value->toBe(12_000);

        correct($this->admin, $this->meter, 1500)->assertOk()->assertJson(['unit' => 'm', 'delta_qty_milli' => 1500]);
        expect(correctionBalance($this->meter))->qty_milli->toBe(1500)->value->toBe(0)->and(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('records a count that equals the balance as a document without a movement', function () {
        correctionReceive($this->spidol, 3, 2_000);
        correct($this->admin, $this->spidol, 3000)->assertOk()->assertJson(['delta_qty_milli' => 0]);
        expect(DB::table('stock_documents')->where('source', 'correction')->count())->toBe(1)
            ->and(DB::table('stock_movements')->where('type', 'COUNT')->count())->toBe(0)
            ->and(auditEvents('stock_count.posted')->sole()->data)->toMatchArray(['adjusted' => 0]);
    });

    it('numbers its documents with the other SO documents of the day, in order and without gaps', function () {
        correct($this->admin, $this->spidol, 5000)->assertOk()->assertJsonPath('number', fn ($n) => str_ends_with($n, '-0001'));
        $count = $this->postJson('/stock/counts', ['client_uuid' => (string) Str::uuid()])->assertOk()->json('number');
        correct($this->admin, $this->spidol, 6000)->assertOk()->assertJsonPath('number', fn ($n) => str_ends_with($n, '-0003'));
        expect($count)->toEndWith('-0002');
        // A rejected request releases its number: the next one follows without a gap.
        correct($this->admin, $this->kantong, 1000)->assertStatus(422);
        correct($this->admin, $this->spidol, 7000)->assertOk()->assertJsonPath('number', fn ($n) => str_ends_with($n, '-0004'));
    });

    it('is closed to a Kasir and to anyone without both stock.count and stock.count_post', function () {
        correctionReceive($this->spidol, 3, 2_000);
        correct($this->kasir, $this->spidol, 5000)->assertForbidden();
        expect(correctionBalance($this->spidol)->qty_milli)->toBe(3000)->and(DB::table('stock_documents')->where('type', 'SO')->count())->toBe(0);
    });

    it('validates the product and the counted quantity and writes nothing when it refuses', function () {
        correctionReceive($this->spidol, 3, 2_000);
        correct($this->admin, $this->spidol, -1000)->assertStatus(422)->assertJsonPath('error.fields.counted_qty_milli', ['Jumlah tidak valid.']);
        correct($this->admin, $this->spidol, 1500)->assertStatus(422)->assertJsonPath('error.fields.counted_qty_milli', ['Jumlah tidak valid.']); // pcs: whole numbers only
        correct($this->admin, $this->spidol, 99_999_001)->assertStatus(422);
        correct($this->admin, $this->kantong, 1000)->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Stok produk ini tidak dicatat.']);
        $this->postJson('/stock/corrections', ['client_uuid' => (string) Str::uuid(), 'product_id' => 999_999, 'counted_qty_milli' => 1000])
            ->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Produk tidak ditemukan.']);
        $this->postJson('/stock/corrections', ['client_uuid' => 'x', 'product_id' => $this->spidol->id])->assertStatus(422);
        expect(correctionBalance($this->spidol)->qty_milli)->toBe(3000)
            ->and(DB::table('stock_documents')->where('type', 'SO')->count())->toBe(0)->and(DB::table('document_sequences')->where('doc_type', 'SO')->count())->toBe(0);
    });

    it('replays a repeated key without a second document and refuses the key for other data', function () {
        correctionReceive($this->spidol, 3, 2_000);
        $key = (string) Str::uuid();
        $first = correct($this->admin, $this->spidol, 8000, $key)->assertOk();
        correct($this->admin, $this->spidol, 8000, $key)->assertOk()->assertJson(['replayed' => true, 'number' => $first->json('number'), 'delta_qty_milli' => 5000]);
        correct($this->admin, $this->spidol, 9000, $key)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(DB::table('stock_documents')->where('type', 'SO')->count())->toBe(1)->and(DB::table('stock_movements')->where('type', 'COUNT')->count())->toBe(1)
            ->and(correctionBalance($this->spidol)->qty_milli)->toBe(8000);
    });

    it('lets a flagged sale go through after the correction, and corrects a negative balance when the outlet allows it', function () {
        // The flag of POS-LINE-CORRECT: 3 wanted, 2 in the system; the shelf holds 5.
        correctionReceive($this->spidol, 2, 2_000);
        $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 0, 'client_uuid' => (string) Str::uuid()])->assertRedirect('/pos');
        $cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
        $sell = fn (int $qty) => $this->actingAs($this->kasir)->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->spidol->id, 'qty_milli' => $qty, 'expected_price' => 9500]],
            'payments' => [['payment_method_id' => $cash, 'tendered' => 50_000]],
        ]);
        $sell(3000)->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK')->assertJsonPath('error.message', 'Stok Spidol permanen hitam tidak cukup. Tersedia 2.');
        correct($this->admin, $this->spidol, 5000)->assertOk();
        $sell(3000)->assertOk();
        expect(correctionBalance($this->spidol)->qty_milli)->toBe(2000);

        $this->outlet->forceFill(['allow_negative_stock' => true])->save();
        $sell(5000)->assertOk(); // -3
        expect(correctionBalance($this->spidol)->qty_milli)->toBe(-3000);
        correct($this->admin, $this->spidol, 1000)->assertOk()->assertJson(['system_qty_milli' => -3000, 'delta_qty_milli' => 4000]);
        expect(correctionBalance($this->spidol)->qty_milli)->toBe(1000)->and(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('issues no number while numbering is blocked after a restore', function () {
        DB::table('system_identity')->insert(['app' => 'kasir-latansa', 'instance_id' => (string) Str::uuid(), 'environment' => 'disposable']);
        DB::table('system_identity')->update(['numbering_blocked' => true]);
        correct($this->admin, $this->spidol, 1000)->assertStatus(409)->assertJsonPath('error.code', 'NUMBERING_BLOCKED');
        expect(DB::table('stock_documents')->count())->toBe(0);
    });
});
