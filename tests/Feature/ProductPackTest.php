<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductPack;
use App\Models\Unit;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-PROD-02 (pack part, PF-PACK, CAP-09, BR-02, BR-19): packs are saved with the product in one transaction with
 * audit; a pack a stock document uses keeps its factor and is deactivated, not deleted; pack barcodes share the
 * barcode namespace; a pack still converts on Terima.
 */

beforeEach(function () {
    $this->withoutVite();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Dimas Operasional']);
    $this->actingAs($this->admin);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
});

function savePack(array $packs, ?Product $product = null, array $over = []): TestResponse
{
    $payload = productPayload($over + ['packs' => $packs, 'sync_packs' => true]);
    if ($product === null) {
        return test()->post('/products', $payload);
    }
    unset($payload['client_uuid']);

    return test()->put("/products/{$product->id}", $payload + ['version' => $product->fresh()->version, 'name' => $product->name]);
}

function usedByDocument(Product $product, ProductPack $pack): void
{
    DB::transaction(fn () => Receiving::post(test()->admin, test()->outlet, [
        ['product_id' => $product->id, 'entered_qty_milli' => 2_000, 'unit_cost' => 24_000, 'pack_id' => $pack->id],
    ]));
}

describe('FT-PROD-02 packs', function () {
    it('creates packs and their barcodes with the product, audited', function () {
        savePack([['id' => null, 'name' => ' Dus ', 'factor' => 12, 'barcode' => '8990000000012']], null, ['barcodes' => ['8990000000001']])->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $pack = ProductPack::query()->sole();
        expect($pack->name)->toBe('Dus')->and($pack->factor_milli)->toBe(12_000)->and($pack->is_active)->toBeTrue()
            ->and(ProductBarcode::query()->where('pack_id', $pack->id)->value('code'))->toBe('8990000000012')
            ->and(ProductBarcode::query()->whereNull('pack_id')->pluck('code')->all())->toBe(['8990000000001'])
            ->and(auditEvents('product.pack_added')->pluck('data.name')->all())->toBe(['Dus']);

        // The catalog (Terima, Keluarkan, Kasir) sees the pack and its barcode.
        $catalog = $this->getJson('/catalog')->assertOk()->json('products.0');
        expect($catalog['packs'])->toBe([['id' => $pack->id, 'name' => 'Dus', 'factorMilli' => 12_000]])
            ->and(collect($catalog['barcodes'])->firstWhere('code', '8990000000012')['packId'])->toBe($pack->id);

        // The edit form lists the pack apart from the plain barcodes.
        $this->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $p) => $p
            ->where('product.barcodes', fn ($b) => collect($b)->pluck('code')->all() === ['8990000000001'])
            ->where('product.packs', [['id' => $pack->id, 'name' => 'Dus', 'factor' => 12, 'barcode' => '8990000000012', 'used' => false]]));
    });

    it('validates name, factor and the pack barcode (BR-19)', function () {
        $first = Product::factory()->create(['name' => 'Spidol', 'code' => 'SPD-01']);
        ProductBarcode::query()->create(['product_id' => $first->id, 'code' => '8991111111111', 'created_by' => $this->admin->id]);
        $this->from('/products/create');

        savePack([['id' => null, 'name' => '', 'factor' => 12, 'barcode' => null]])->assertSessionHasErrors(['packs.0.name' => 'Nama kemasan wajib diisi.']);
        savePack([['id' => null, 'name' => str_repeat('x', 21), 'factor' => 12, 'barcode' => null]])->assertSessionHasErrors('packs.0.name');
        foreach ([1, 0, -3, 'abc', 1.5] as $bad) {
            savePack([['id' => null, 'name' => 'Dus', 'factor' => $bad, 'barcode' => null]])->assertSessionHasErrors(['packs.0.factor' => 'Isi kemasan harus bilangan bulat lebih dari 1.']);
        }
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => null], ['id' => null, 'name' => 'dus', 'factor' => 24, 'barcode' => null]])
            ->assertSessionHasErrors(['packs.1.name' => 'Nama kemasan ini sudah ada di daftar.']);
        // Barcode: another product's barcode or code, the product's own barcode, a duplicate between packs, bad characters.
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => '8991111111111']])->assertSessionHasErrors('packs.0.barcode');
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => 'spd-01']])->assertSessionHasErrors('packs.0.barcode');
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => 'B1']], null, ['barcodes' => ['B1']])->assertSessionHasErrors('packs.0.barcode');
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => "bad\tcode"]])->assertSessionHasErrors('packs.0.barcode');
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => 'C1'], ['id' => null, 'name' => 'Lusin', 'factor' => 12, 'barcode' => 'C1']])->assertSessionHasErrors('packs.1.barcode');
        expect(Product::query()->where('name', 'Pulpen gel hitam')->count())->toBe(0)->and(ProductPack::query()->count())->toBe(0); // all or nothing
    });

    it('changes, renames and removes an unused pack freely', function () {
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => 'D1']])->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $pack = ProductPack::query()->sole();

        savePack([['id' => $pack->id, 'name' => 'Karton', 'factor' => 24, 'barcode' => 'D2']], $product)->assertSessionHasNoErrors();
        expect($pack->fresh()->only(['name', 'factor_milli']))->toBe(['name' => 'Karton', 'factor_milli' => 24_000])
            ->and(ProductBarcode::query()->where('pack_id', $pack->id)->pluck('code')->all())->toBe(['D2'])
            ->and(auditEvents('product.pack_updated'))->toHaveCount(1);

        // Clearing the barcode frees it; the plain barcode list of the same save is untouched.
        savePack([['id' => $pack->id, 'name' => 'Karton', 'factor' => 24, 'barcode' => null]], $product)->assertSessionHasNoErrors();
        expect(ProductBarcode::query()->where('pack_id', $pack->id)->count())->toBe(0);

        // KASIR-DEF-007: an unused pack is deactivated too, never deleted (docs/09 §2.1).
        savePack([], $product)->assertSessionHasNoErrors();
        expect(ProductPack::query()->count())->toBe(1)->and($pack->fresh()->is_active)->toBeFalse()
            ->and(auditEvents('product.pack_removed')->first()->data)->toMatchArray(['deactivated' => true, 'used' => false])
            ->and($this->getJson('/catalog')->json('products.0.packs'))->toBe([]);

        // Adding its name again brings it back, with any factor since no document used it.
        savePack([['id' => null, 'name' => 'karton', 'factor' => 6, 'barcode' => null]], $product)->assertSessionHasNoErrors();
        expect($pack->fresh()->only(['is_active', 'factor_milli']))->toBe(['is_active' => true, 'factor_milli' => 6_000])->and(ProductPack::query()->count())->toBe(1);

        // An active pack may take the name of a removed one: the removed row stays and gives the name up.
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => null]], $product)->assertSessionHasNoErrors();
        $dus = ProductPack::query()->where('name', 'Dus')->sole();
        savePack([['id' => $dus->id, 'name' => 'Karton', 'factor' => 12, 'barcode' => null]], $product)->assertSessionHasNoErrors();
        expect($dus->fresh()->only(['name', 'is_active']))->toBe(['name' => 'Karton', 'is_active' => true])
            ->and($pack->fresh()->only(['name', 'is_active']))->toBe(['name' => '#'.$pack->id, 'is_active' => false])
            ->and(ProductPack::query()->count())->toBe(2);
    });

    it('leaves packs and pack barcodes alone when the form does not send the section', function () {
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => 'E1']])->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $payload = productPayload(['barcodes' => []]);
        unset($payload['client_uuid']);
        $this->put("/products/{$product->id}", $payload + ['version' => $product->version])->assertSessionHasNoErrors();
        expect(ProductPack::query()->where('is_active', true)->count())->toBe(1)->and(ProductBarcode::query()->where('code', 'E1')->exists())->toBeTrue();

        // Saving the plain barcodes never removes a pack barcode, even with the section sent.
        savePack([['id' => ProductPack::query()->value('id'), 'name' => 'Dus', 'factor' => 12, 'barcode' => 'E1']], $product->fresh(), ['barcodes' => ['E2']])->assertSessionHasNoErrors();
        expect(ProductBarcode::query()->orderBy('id')->pluck('code')->all())->toBe(['E1', 'E2']);
    });

    it('keeps the factor of a pack a document used; removing it deactivates it and frees its barcode', function () {
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => 'F1']])->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $pack = ProductPack::query()->sole();
        usedByDocument($product, $pack);
        $line = DB::table('stock_document_lines')->first();
        expect((int) $line->qty_milli)->toBe(24_000)->and($line->pack_name)->toBe('Dus')->and((int) $line->factor_milli)->toBe(12_000);
        $this->get("/products/{$product->id}/edit")->assertInertia(fn (Assert $p) => $p->where('product.packs.0.used', true));

        $this->from("/products/{$product->id}/edit");
        savePack([['id' => $pack->id, 'name' => 'Dus', 'factor' => 10, 'barcode' => 'F1']], $product)
            ->assertSessionHasErrors(['packs.0.factor' => 'Isi kemasan Dus tidak bisa diubah karena sudah dipakai dokumen stok. Hapus kemasan ini lalu buat yang baru.']);
        expect($pack->fresh()->factor_milli)->toBe(12_000);

        // A rename is safe: documents keep their snapshot of the old name and factor.
        savePack([['id' => $pack->id, 'name' => 'Kardus', 'factor' => 12, 'barcode' => 'F1']], $product)->assertSessionHasNoErrors();
        expect($pack->fresh()->name)->toBe('Kardus')->and(DB::table('stock_document_lines')->value('pack_name'))->toBe('Dus');

        // Removal deactivates: the row stays for the document, the barcode is released, Terima no longer offers it.
        savePack([], $product)->assertSessionHasNoErrors();
        expect($pack->fresh()->is_active)->toBeFalse()->and(ProductBarcode::query()->where('code', 'F1')->exists())->toBeFalse()
            ->and(auditEvents('product.pack_removed')->first()->data['deactivated'])->toBeTrue()
            ->and($this->getJson('/catalog')->json('products.0.packs'))->toBe([]);
        $this->postJson('/stock/receive', ['client_uuid' => (string) Str::uuid(), 'lines' => [['product_id' => $product->id, 'entered_qty_milli' => 1_000, 'pack_id' => $pack->id]]])
            ->assertStatus(422);

        // The same name with the same factor brings the pack back; another factor is refused.
        savePack([['id' => null, 'name' => 'kardus', 'factor' => 6, 'barcode' => null]], $product)->assertSessionHasErrors('packs.0.factor');
        savePack([['id' => null, 'name' => 'kardus', 'factor' => 12, 'barcode' => 'F1']], $product)->assertSessionHasNoErrors();
        expect($pack->fresh()->is_active)->toBeTrue()->and(ProductPack::query()->count())->toBe(1)->and(ProductBarcode::query()->where('pack_id', $pack->id)->value('code'))->toBe('F1');
    });

    it('needs the product permission and keeps the version rule', function () {
        $kasir = userWithRole('cashier', [$this->outlet]);
        $this->actingAs($kasir)->post('/products', productPayload(['packs' => [['name' => 'Dus', 'factor' => 12]], 'sync_packs' => true]))->assertForbidden();
        expect(ProductPack::query()->count())->toBe(0);

        $this->actingAs($this->admin);
        savePack([['id' => null, 'name' => 'Dus', 'factor' => 12, 'barcode' => null]])->assertSessionHasNoErrors();
        $product = Product::query()->sole();
        $stale = productPayload(['packs' => [], 'sync_packs' => true]);
        unset($stale['client_uuid']);
        $this->putJson("/products/{$product->id}", $stale + ['version' => $product->version + 5])->assertStatus(409);
        expect(ProductPack::query()->where('is_active', true)->count())->toBe(1);
    });
});
