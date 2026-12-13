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
use Tests\Support\Race;

/*
 * FT-INV-01, KASIR-GAP-002 under real contention (docs/06 §2): the Owner cancels a receipt while a cashier sells
 * the stock it brought in. Exactly one wins: either the receipt is cancelled and the sale finds no stock, or
 * the sale goes through and the cancellation finds the stock used. The ledger and kasir:integrity hold.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->owner = userWithRole('owner');
    $this->cashier = userWithRole('cashier', [$this->outlet]);
    DB::table('shifts')->insert(['outlet_id' => $this->outlet->id, 'user_id' => $this->cashier->id, 'status' => 'OPEN', 'opening_float' => 0,
        'opened_at' => now(), 'business_date' => now('Asia/Jakarta')->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->product = Product::factory()->create(['name' => 'Barang', 'price' => 5_000, 'unit_id' => $pcs])->fresh();
});

function cancelRaceSell(User $cashier, Product $product): array
{
    $r = test()->actingAs($cashier)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => [['product_id' => $product->id, 'qty_milli' => 1_000, 'expected_price' => $product->price]],
        'payments' => [['payment_method_id' => DB::table('payment_methods')->where('kind', 'cash')->value('id'), 'tendered' => 99_999]],
    ]);

    return ['status' => $r->status(), 'code' => json_decode((string) $r->getContent(), true)['error']['code'] ?? null];
}

function cancelRaceCancel(User $owner, string $number): array
{
    $r = test()->actingAs($owner)->postJson("/stock/documents/$number/cancel", ['client_uuid' => (string) Str::uuid()]);

    return ['status' => $r->status(), 'code' => json_decode((string) $r->getContent(), true)['error']['code'] ?? null];
}

describe('FT-INV-01 receipt cancellation (concurrency, KASIR-GAP-002)', function () {
    it('lets either the sale or the cancellation of the receipt it sells from win, never both', function () {
        $outcomes = [];
        foreach (range(1, 4) as $round) {
            $id = DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->product->id, 'entered_qty_milli' => 1_000, 'unit_cost' => 3_000]]));
            $number = DB::table('stock_documents')->where('id', $id)->value('number');
            [$sale, $cancel] = Race::run([
                fn () => cancelRaceSell($this->cashier, $this->product),
                fn () => cancelRaceCancel($this->owner, $number),
            ]);
            expect($sale['ok'] && $cancel['ok'])->toBeTrue(json_encode([$sale, $cancel]));
            $pair = [$sale['value']['status'], $cancel['value']['code'] ?? $cancel['value']['status']];
            expect($pair)->toBeIn([[200, 'RECEIPT_USED'], [409, 200]], json_encode([$sale, $cancel]));
            if ($pair[0] === 409) {
                expect($sale['value']['code'])->toBe('INSUFFICIENT_STOCK');
            }
            $outcomes[] = $pair[0] === 200 ? 'sale' : 'cancel';

            // The single unit either left with the sale or went back with the receipt.
            $b = DB::table('stock_balances')->where('product_id', $this->product->id)->first();
            expect([(int) $b->qty_milli, (int) $b->value])->toBe([0, 0])
                ->and(DB::table('stock_documents')->where('id', $id)->value('status'))->toBe($pair[0] === 200 ? 'POSTED' : 'CANCELLED');
            expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
        }
        expect($outcomes)->toHaveCount(4);
    });
});
