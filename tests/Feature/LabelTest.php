<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Support\Barcode\Code128;
use App\Support\Barcode\SvgBarcode;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * FT-PROD-01, label part (CAP-16, docs/04 PR-07, COMMON-STANDARD IS-21): quantity 1-200, size, a code that
 * belongs to the product, Code 128 or EAN-13 output, a code too long for the size refused; and the receipt code
 * of PR-02 (CAP-25) at the end of the sale receipt.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->product = Product::factory()->create(['code' => 'P000123', 'name' => 'Pulpen gel hitam 0,5 mm', 'price' => 4500, 'unit_id' => $this->pcs]);
    $this->actingAs($this->admin);
});

function addBarcode(Product $product, string $code): void
{
    ProductBarcode::query()->create(['product_id' => $product->id, 'code' => $code, 'created_by' => test()->admin->id]);
}

/** The viewBox width of the n-th barcode in the view: modules including both quiet zones. */
function labelModules(string $html, int $index = 0): int
{
    preg_match_all('/viewBox="0 0 (\d+) 1"/', $html, $m);

    return (int) $m[1][$index];
}

describe('FT-PROD-01 labels', function () {
    it('prints one label per row on a 58 mm roll with the Code 128 of the product code', function () {
        $response = $this->get("/products/{$this->product->id}/labels?qty=3&size=58")->assertOk();
        $html = $response->getContent();

        expect($html)->toContain('@page { size: 58mm auto; margin: 0; }')
            ->and(substr_count($html, 'class="label"'))->toBe(3)
            ->and(substr_count($html, 'Pulpen gel hitam 0,5 mm'))->toBe(3 + 1) // the name on each label and in the title
            ->and(substr_count($html, '>P000123<'))->toBe(3)
            ->and(substr_count($html, 'shape-rendering="crispEdges"'))->toBe(3);
        // Code 128 of P000123 is 90 modules and a quiet zone of 10 on each side, at 0.375 mm (3 dots at 203 dpi).
        expect(labelModules($html))->toBe(Code128::modules('P000123') + 20)->toBe(110);
        expect($html)->toContain('width="'.SvgBarcode::mm(110 * 375).'mm"')->toContain('height="12mm"');
        // Black only, no price: a price change never leaves stale labels.
        expect($html)->not->toContain('4.500')->not->toContain('4500');
        $response->assertHeader('Cache-Control', 'no-store, private');
    });

    it('defaults to one label of the product code on 58 mm, and prints 80 mm rolls', function () {
        $html = $this->get("/products/{$this->product->id}/labels")->assertOk()->getContent();
        expect(substr_count($html, 'class="label"'))->toBe(1)->and($html)->toContain('size: 58mm auto');

        $html = $this->get("/products/{$this->product->id}/labels?qty=2&size=80")->assertOk()->getContent();
        expect($html)->toContain('size: 80mm auto')->and(substr_count($html, 'class="label"'))->toBe(2);
    });

    it('lays an A4 sheet out as 3 x 8 labels of 70 x 37 mm and starts a new sheet after 24', function () {
        $html = $this->get("/products/{$this->product->id}/labels?qty=30&size=a4")->assertOk()->getContent();

        expect($html)->toContain('@page { size: A4; margin: 0; }')
            ->toContain('grid-template-columns: repeat(3, 70mm)')->toContain('grid-auto-rows: 37mm')
            ->toContain('.label { width: 70mm; height: 37mm;')
            ->and(substr_count($html, '<section class="sheet">'))->toBe(2)
            ->and(substr_count($html, 'class="label"'))->toBe(30);
    });

    it('accepts 1 and 200 and refuses anything outside 1 to 200', function () {
        $this->get("/products/{$this->product->id}/labels?qty=1")->assertOk();
        expect(substr_count($this->get("/products/{$this->product->id}/labels?qty=200&size=80")->getContent(), 'class="label"'))->toBe(200);

        foreach (['0', '201', '-1', 'abc', '1.5', '', ' '] as $qty) {
            if (trim($qty) === '') {
                continue; // an empty query value is "not given" and means the default of 1
            }
            $this->get("/products/{$this->product->id}/labels?".http_build_query(['qty' => $qty]))
                ->assertStatus(422)->assertSee('Jumlah label 1 sampai 200.');
            $this->getJson("/products/{$this->product->id}/labels?".http_build_query(['qty' => $qty]))
                ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION')->assertJsonPath('error.fields.qty.0', 'Jumlah label 1 sampai 200.');
        }
    });

    it('refuses an unknown size, and a code that is not the product code or one of its barcodes', function () {
        $other = Product::factory()->create(['code' => 'P000999', 'unit_id' => $this->pcs]);
        addBarcode($other, '8991111222233');
        addBarcode($this->product, 'AB-12');

        $this->getJson("/products/{$this->product->id}/labels?size=100")->assertStatus(422)->assertJsonPath('error.fields.size.0', 'Pilih ukuran 58 mm, 80 mm, atau A4.');
        $this->getJson("/products/{$this->product->id}/labels?size=A4")->assertStatus(422);
        // Another product's code or barcode, an unknown code, and a different case of the barcode (barcodes are case-sensitive).
        foreach (['P000999', '8991111222233', 'NOPE', 'ab-12', 'p000123'] as $code) {
            $this->getJson("/products/{$this->product->id}/labels?".http_build_query(['code' => $code]))
                ->assertStatus(422)->assertJsonPath('error.fields.code.0', 'Pilih kode produk atau salah satu barcodenya.');
        }
        // The page version answers 422 with the message and no labels, never a redirect that the print frame could follow.
        $this->get("/products/{$this->product->id}/labels?code=NOPE")->assertStatus(422)->assertSee('Pilih kode produk')->assertDontSee('class="label"', false);
        // The product's own barcode is fine.
        expect(substr_count($this->get("/products/{$this->product->id}/labels?".http_build_query(['code' => 'AB-12', 'qty' => 2]))->getContent(), '>AB-12<'))->toBe(2);
    });

    it('checks the query without printing when the dialog asks with Accept: application/json', function () {
        $this->getJson("/products/{$this->product->id}/labels?qty=4&size=80")->assertOk()
            ->assertExactJson(['labels' => 4, 'size' => '80', 'code' => 'P000123', 'type' => 'code128']);
    });

    it('prints an EAN-13 or UPC-A barcode as EAN-13 and anything else as Code 128', function () {
        addBarcode($this->product, '4006381333931');   // valid EAN-13
        addBarcode($this->product, '036000291452');    // valid UPC-A
        addBarcode($this->product, '4006381333932');   // 13 digits with a wrong check digit
        addBarcode($this->product, '0012345');         // leading zeros kept, Code 128

        foreach ([['4006381333931', 'ean13', 95 + 20], ['036000291452', 'upca', 95 + 20], ['4006381333932', 'code128', Code128::modules('4006381333932') + 20], ['0012345', 'code128', Code128::modules('0012345') + 20]] as [$code, $type, $modules]) {
            $this->getJson("/products/{$this->product->id}/labels?".http_build_query(['code' => $code]))->assertOk()->assertJsonPath('type', $type);
            $html = $this->get("/products/{$this->product->id}/labels?".http_build_query(['code' => $code]))->assertOk()->getContent();
            expect(labelModules($html))->toBe($modules)->and($html)->toContain(">$code<");
        }
    });

    it('refuses a code too long for the size at the minimum module width, and shrinks to 0.33 mm only when that fits', function () {
        $code = 'ABCDEFGHIJKLMN'; // 14 letters: 189 modules + 20 quiet = 209
        addBarcode($this->product, $code);
        $query = fn (string $size) => '/products/'.$this->product->id.'/labels?'.http_build_query(['code' => $code, 'size' => $size]);

        // 209 modules need 69 mm at 0.33 mm: too wide for 58 mm rolls (48 mm) and for a 70 mm A4 cell (66 mm), fine on 80 mm rolls (72 mm).
        $this->getJson($query('58'))->assertStatus(422)->assertJsonPath('error.fields.code.0', 'Kode terlalu panjang untuk label ini.');
        $this->getJson($query('a4'))->assertStatus(422)->assertJsonPath('error.fields.code.0', 'Kode terlalu panjang untuk label ini.');
        $this->get($query('58'))->assertStatus(422)->assertSee('Kode terlalu panjang untuk label ini.');
        $html = $this->get($query('80'))->assertOk()->getContent();
        expect($html)->toContain('width="'.SvgBarcode::mm(209 * 330).'mm"'); // 0.33 mm modules: 68.97 mm, never below the IS-21 minimum

        // A 64 character barcode fits no size.
        $long = str_repeat('9', 63).'X';
        addBarcode($this->product, $long);
        foreach (['58', '80', 'a4'] as $size) {
            $this->getJson('/products/'.$this->product->id.'/labels?'.http_build_query(['code' => $long, 'size' => $size]))->assertStatus(422);
        }
    });

    it('refuses a code with characters Code 128 cannot hold', function () {
        $this->product->forceFill(['code' => 'Pensil é'])->save();
        $this->getJson("/products/{$this->product->id}/labels")->assertStatus(422)->assertJsonPath('error.fields.code.0', 'Kode ini tidak bisa dibuat menjadi barcode.');
    });

    it('needs products.view and a product that exists', function () {
        $this->actingAs($this->kasir)->get("/products/{$this->product->id}/labels")->assertForbidden();
        $this->actingAs($this->admin)->get('/products/999999/labels')->assertNotFound();
        $this->actingAs($this->admin)->get('/products/abc/labels')->assertNotFound();
        auth()->logout();
        $this->get("/products/{$this->product->id}/labels")->assertRedirect('/login');
    });

    it('writes nothing', function () {
        $before = [DB::table('audit_logs')->count(), DB::table('idempotency_keys')->count(), DB::table('products')->count(), DB::table('stock_movements')->count()];
        $this->get("/products/{$this->product->id}/labels?qty=5")->assertOk();
        expect([DB::table('audit_logs')->count(), DB::table('idempotency_keys')->count(), DB::table('products')->count(), DB::table('stock_movements')->count()])->toBe($before);
    });
});

describe('PR-02 receipt code (CAP-25)', function () {
    it('ends the receipt with the sale number without dashes as Code 128, the number with dashes underneath', function () {
        $buku = Product::factory()->create(['price' => 18_000, 'unit_id' => $this->pcs]);
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $buku->id, 'entered_qty_milli' => 5_000, 'unit_cost' => 9_000]]));
        $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 100_000, 'client_uuid' => (string) Str::uuid()]);
        $cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
        $number = $this->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $buku->id, 'qty_milli' => 1000, 'expected_price' => 18_000]],
            'payments' => [['payment_method_id' => $cash, 'tendered' => 20_000]],
        ])->assertOk()->json('number');
        expect($number)->toMatch('/^LTS1-\d{6}-\d{4}$/');

        $plain = str_replace('-', '', $number);
        $html = $this->get("/sales/$number/receipt")->assertOk()->getContent();
        $modules = Code128::modules($plain) + 20;

        expect($html)->toContain('class="rcode"')
            ->toContain('aria-label="Kode struk '.$number.'"')
            ->toContain('width="'.SvgBarcode::mm($modules * 250).'mm"')   // module 0.25 mm: two dots at 203 dpi
            ->toContain('height="10mm"')                                   // bars of at least 8 mm
            ->toContain('viewBox="0 0 '.$modules.' 1"')                    // quiet zones of 10 modules each side
            ->toContain('<div class="num">'.$number.'</div>');
        // It is the last thing before the manual print tools, after the footer, and it fits 58 mm paper.
        expect(strpos($html, 'class="rcode"'))->toBeGreaterThan(strpos($html, '<footer'))->toBeLessThan(strpos($html, 'id="tools"'));
        expect($modules * 0.25)->toBeLessThan(58.0);
        // The copy carries it too, and the lookup accepts what a scanner reads (without dashes).
        expect($this->get("/sales/$number/receipt?copy=1")->assertOk()->getContent())->toContain('class="rcode"')->toContain('SALINAN');
        $this->get('/sales?q='.$plain)->assertRedirect("/sales/$number");
    });
});
