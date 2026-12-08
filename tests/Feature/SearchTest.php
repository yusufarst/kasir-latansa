<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Permissions;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * FT-SEARCH-01: Pencarian Cepat records (`search`), COMMON-STANDARD §5.4 and R1, against PostgreSQL 18.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->other = Outlet::factory()->create(['code' => 'LTS2']);
    $this->owner = userWithRole('owner');
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Rina']);
    $this->kasir2 = userWithRole('cashier', [$this->outlet], ['name' => 'Dodi']);
    $this->kasirFar = userWithRole('cashier', [$this->other], ['name' => 'Wulan']);
    $this->adminFar = userWithRole('admin', [$this->other], ['name' => 'Tari']);
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->jasa = Product::factory()->create(['name' => 'Jasa fotokopi', 'price' => 10_000, 'track_stock' => false]);
    foreach ([$this->kasir, $this->kasir2, $this->admin, $this->kasirFar] as $u) {
        $this->actingAs($u)->post('/shifts', ['opening_float' => 100_000, 'client_uuid' => (string) Str::uuid()])->assertRedirect();
    }
});

/** One cash sale of the untracked Jasa product by $user; returns the sale number. */
function searchSale(User $user, int $qty = 1): string
{
    return test()->actingAs($user)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => [['product_id' => test()->jasa->id, 'qty_milli' => $qty * 1000, 'expected_price' => 10_000]],
        'payments' => [['payment_method_id' => test()->cash, 'tendered' => $qty * 10_000]],
    ])->assertOk()->json('number');
}

/** A posted receiving document (TB) of a new tracked product in $outlet; returns the product. */
function searchReceive(Outlet $outlet, string $name = 'Buku uji', int $cost = 2_200): Product
{
    $product = Product::factory()->create(['name' => $name, 'price' => 18_000]);
    DB::transaction(fn () => Receiving::post(test()->admin, $outlet, [['product_id' => $product->id, 'entered_qty_milli' => 10_000, 'unit_cost' => $cost]]));

    return $product;
}

function searchGroups(User $user, string $q, array $extra = []): array
{
    return collect(test()->actingAs($user)->getJson('/search?'.http_build_query(['q' => $q] + $extra))->assertOk()->json('groups'))->keyBy('key')->all();
}

function documentNumbers(Outlet $outlet): array
{
    return DB::table('stock_documents')->where('outlet_id', $outlet->id)->orderBy('id')->pluck('number')->all();
}

describe('FT-SEARCH-01', function () {
    it('returns no records for fewer than 2 characters and requires a signed-in user', function () {
        searchSale($this->kasir);
        searchReceive($this->outlet);
        foreach (['', 'L', ' L ', '  '] as $q) {
            $this->actingAs($this->admin)->getJson('/search?'.http_build_query(['q' => $q]))->assertOk()->assertExactJson(['q' => trim($q), 'groups' => []]);
        }
        $this->actingAs($this->admin)->getJson('/search')->assertOk()->assertJsonPath('groups', []);
        auth()->logout();
        $this->getJson('/search?q=LTS')->assertUnauthorized();
    });

    it('limits every group to 5 items with its full total', function () {
        foreach (range(1, 7) as $i) {
            searchSale($this->admin);
            searchReceive($this->outlet, "Buku tulis $i");
        }
        $groups = searchGroups($this->admin, 'LTS1');
        expect($groups['sales']['total'])->toBe(7)->and($groups['sales']['items'])->toHaveCount(5)
            ->and($groups['documents']['total'])->toBe(7)->and($groups['documents']['items'])->toHaveCount(5);
        $products = searchGroups($this->admin, 'Buku tulis');
        expect($products['products']['total'])->toBe(7)->and($products['products']['items'])->toHaveCount(5)
            ->and($products['products']['more'])->toContain('/products');
        // An empty group is left out instead of shown with a zero total.
        expect(searchGroups($this->admin, 'tidak-ada-yang-cocok'))->toBe([]);
    });

    it('offers each group only with its permission', function () {
        $sale = searchSale($this->kasir);
        searchReceive($this->outlet, 'Pensil uji');

        // Kasir: no products, no stock documents, even for a matching query.
        $kasir = searchGroups($this->kasir, 'LTS1');
        expect(array_keys($kasir))->toBe(['sales'])->and($kasir['sales']['items'][0]['title'])->toBe($sale);
        expect(searchGroups($this->kasir, 'Pensil'))->toBe([]);
        // Admin Operasional and Owner: all three.
        expect(array_keys(searchGroups($this->admin, 'LTS1')))->toBe(['sales', 'documents']);
        expect(array_keys(searchGroups($this->admin, 'Pensil')))->toBe(['products']);
        expect(array_keys(searchGroups($this->owner, 'LTS1')))->toBe(['sales', 'documents']);
        expect(array_keys(searchGroups($this->owner, 'Pensil')))->toBe(['products']);
        // The group order follows docs/04 §5.3: Produk, Penjualan, Dokumen stok.
        $this->jasa->update(['name' => 'LTS1 papan']);
        expect(array_keys(searchGroups($this->admin, 'LTS1')))->toBe(['products', 'sales', 'documents']);
    });

    it('lets a Kasir find own sales, or any sale of the outlet only by its exact number', function () {
        $mine = searchSale($this->kasir);
        $theirs = searchSale($this->kasir2);
        $adminSale = searchSale($this->admin);

        $partial = searchGroups($this->kasir, substr($mine, 0, 8));
        expect(collect($partial['sales']['items'])->pluck('title')->all())->toBe([$mine]);
        // A partial number of another cashier's sale finds nothing; the exact number finds it, dashes or not.
        expect(searchGroups($this->kasir, substr($theirs, -9)))->toBe([]);
        expect(searchGroups($this->kasir, $theirs)['sales']['items'][0]['title'])->toBe($theirs);
        expect(searchGroups($this->kasir, strtolower(str_replace('-', '', $theirs)))['sales']['items'][0]['title'])->toBe($theirs);
        expect(searchGroups($this->kasir, $adminSale)['sales']['total'])->toBe(1);
        // The result links to the sale.
        expect(searchGroups($this->kasir, $theirs)['sales']['items'][0]['href'])->toBe(route('sales.show', $theirs));
        // Sales.view_all sees every sale of the outlet by a partial number.
        expect(searchGroups($this->admin, substr($theirs, -9))['sales']['total'])->toBe(1);
        expect(searchGroups($this->admin, 'LTS1')['sales']['total'])->toBe(3);
    });

    it('ranks an exact number first, ahead of newer partial matches such as its return', function () {
        $first = searchSale($this->kasir);
        searchSale($this->kasir);
        $this->actingAs($this->admin)->postJson("/sales/$first/returns", [
            'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => $this->cash,
            'lines' => [['sale_line_id' => DB::table('sale_lines')->where('sale_id', DB::table('sales')->where('number', $first)->value('id'))->value('id'), 'qty_milli' => 1000]],
        ])->assertOk();
        $return = DB::table('sale_returns')->value('number');

        $items = searchGroups($this->admin, $first)['sales']['items'];
        // The return number contains the sale number, so both match; the sale is the exact one.
        expect(collect($items)->pluck('title')->all())->toBe([$first, $return])
            ->and($items[1]['href'])->toBe(route('sales.show', $first));
        // Without dashes the exact number still ranks first.
        expect(searchGroups($this->admin, str_replace('-', '', $first))['sales']['items'][0]['title'])->toBe($first);
        // A Kasir finds the return of their own sale.
        expect(searchGroups($this->kasir, $return)['sales']['items'][0]['title'])->toBe($return);
    });

    it('finds stock documents of the outlet by number, exact first, linking to the document', function () {
        searchReceive($this->outlet, 'Buku satu');
        searchReceive($this->outlet, 'Buku dua');
        [$one, $two] = documentNumbers($this->outlet);

        $groups = searchGroups($this->admin, $two);
        expect($groups['documents']['items'])->toHaveCount(1)
            ->and($groups['documents']['items'][0]['title'])->toBe($two)
            ->and($groups['documents']['items'][0]['href'])->toBe(route('stock.documents.show', $two));
        expect(searchGroups($this->admin, strtolower($one))['documents']['items'][0]['title'])->toBe($one);
        // Documents of a type search by their prefix.
        expect(searchGroups($this->admin, 'TB-LTS1')['documents']['total'])->toBe(2);
        expect($this->actingAs($this->admin)->get($groups['documents']['items'][0]['href']))->assertOk();
    });

    it('never shows records of an outlet outside the user assignment (R1), whatever the request says', function () {
        $far = searchSale($this->kasirFar);
        $near = searchSale($this->kasir);
        searchReceive($this->other, 'Buku jauh');
        $farDoc = documentNumbers($this->other)[0];

        expect(searchGroups($this->kasir, $far))->toBe([]);
        expect(searchGroups($this->admin, $far))->toBe([]);
        expect(searchGroups($this->admin, $farDoc))->toBe([]);
        expect(searchGroups($this->admin, 'LTS2'))->toBe([]);
        // A request parameter never widens the scope.
        expect(searchGroups($this->admin, $far, ['outlet_id' => $this->other->id, 'outlet' => $this->other->code]))->toBe([]);
        expect(searchGroups($this->admin, 'LTS1')['sales']['items'])->toHaveCount(1);
        // The other outlet's own staff see their own records only.
        expect(searchGroups($this->adminFar, $far)['sales']['total'])->toBe(1);
        expect(searchGroups($this->adminFar, $near))->toBe([]);
        expect(searchGroups($this->adminFar, $farDoc)['documents']['total'])->toBe(1);
        expect(searchGroups($this->adminFar, 'LTS1'))->toBe([]);
    });

    it('matches % and _ literally', function () {
        searchSale($this->kasir);
        searchReceive($this->outlet, 'Diskon 50% asli');
        searchReceive($this->outlet, 'Diskon 50X palsu');
        searchReceive($this->outlet, 'Kertas A_B');
        searchReceive($this->outlet, 'Kertas AXB');

        $percent = searchGroups($this->admin, '50%');
        expect(collect($percent['products']['items'])->pluck('title')->all())->toBe(['Diskon 50% asli']);
        $underscore = searchGroups($this->admin, 'A_B');
        expect(collect($underscore['products']['items'])->pluck('title')->all())->toBe(['Kertas A_B']);
        // A wildcard alone matches nothing, in every group.
        expect(searchGroups($this->admin, '%%'))->toBe([]);
        expect(searchGroups($this->admin, '__'))->toBe([]);
        expect(searchGroups($this->admin, 'LT_1'))->toBe([]);
        expect(searchGroups($this->admin, 'L%1'))->toBe([]);
        expect(searchGroups($this->kasir, 'LT%'))->toBe([]);
        expect(searchGroups($this->admin, 'TB-LTS_'))->toBe([]);
        expect(searchGroups($this->admin, '\\'))->toBe([]);
    });

    it('carries no cost price in any response, with or without reports.costing', function () {
        $product = searchReceive($this->outlet, 'Buku mahal', 7_777);
        $sale = searchSale($this->admin);
        $doc = documentNumbers($this->outlet)[0];
        expect(Permissions::has($this->owner, 'reports.costing'))->toBeTrue()
            ->and(Permissions::has($this->admin, 'reports.costing'))->toBeFalse();

        foreach ([$this->admin, $this->owner, $this->kasir] as $user) {
            foreach (['Buku mahal', 'LTS1', $sale, $doc, $product->code] as $q) {
                $body = json_encode($this->actingAs($user)->getJson('/search?'.http_build_query(['q' => $q]))->assertOk()->json());
                expect($body)->not->toMatch('/cost|hpp|avg|value|profit|laba/i')
                    ->and($body)->not->toContain('7777')->and($body)->not->toContain('7.777');
            }
        }
    });

    it('answers 429 after 60 requests a minute per user', function () {
        foreach (range(1, 60) as $i) {
            $this->actingAs($this->admin)->getJson('/search?q=a')->assertOk();
        }
        $this->actingAs($this->admin)->getJson('/search?q=a')->assertStatus(429);
        // The limit is per user.
        $this->actingAs($this->kasir)->getJson('/search?q=a')->assertOk();
    });
});
