<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Support\Catalog\ReferenceData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
 * FT-LIST-01 (docs/06 §4, COMMON-STANDARD §3.8, §5.4), the product list; stock (VS4) and sales (VS7)
 * add their lists here.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->actingAs(userWithRole('admin', [$this->outlet]));
});

function seedProducts(int $count, Outlet $outlet): void
{
    foreach (range(1, $count) as $i) {
        $p = Product::factory()->create(['name' => sprintf('Barang %03d', $i), 'price' => 1000 * (($i * 7) % 53 + 1)]);
        DB::table('stock_balances')->insert(['outlet_id' => $outlet->id, 'product_id' => $p->id, 'qty_milli' => 1000 * (($i * 11) % 37)]);
    }
}

describe('FT-LIST-01 products', function () {
    it('numbers page 2 from 26 and keeps counting with Muat lebih banyak', function () {
        seedProducts(60, $this->outlet);

        $first = $this->getJson('/products')->assertOk();
        expect($first->json('from'))->toBe(1)->and($first->json('data'))->toHaveCount(25)
            ->and($first->json('total'))->toBe(60)->and($first->json('nextPage'))->toBe(2);

        $second = $this->getJson('/products?page=2')->assertOk();
        expect($second->json('from'))->toBe(26)->and($second->json('data.0.name'))->toBe('Barang 026');

        $third = $this->getJson('/products?page=3');
        expect($third->json('from'))->toBe(51)->and($third->json('data'))->toHaveCount(10)->and($third->json('nextPage'))->toBeNull();
    });

    it('numbers from 1 again after a filter or sort, in the new order', function () {
        seedProducts(30, $this->outlet);

        $byPrice = $this->getJson('/products?sort=price&dir=desc')->json();
        $prices = array_column($byPrice['data'], 'price');
        expect($byPrice['from'])->toBe(1)->and($prices)->toBe(collect($prices)->sortDesc()->values()->all());

        $byStock = $this->getJson('/products?sort=stock&dir=asc')->json();
        $stock = array_column($byStock['data'], 'stockMilli');
        expect($stock)->toBe(collect($stock)->sort()->values()->all());

        $filtered = $this->getJson('/products?q=barang 01')->json();
        expect($filtered['from'])->toBe(1)->and($filtered['total'])->toBe(10);
    });

    it('falls back to name ascending for a sort key outside the whitelist', function () {
        seedProducts(5, $this->outlet);
        $names = array_column($this->getJson('/products?sort=cost&dir=sideways')->json('data'), 'name');
        expect($names)->toBe(['Barang 001', 'Barang 002', 'Barang 003', 'Barang 004', 'Barang 005']);
    });

    it('keeps the same query count with 5 and 50 rows', function () {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson('/products?per=50')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        seedProducts(5, $this->outlet);
        $count(); // warm-up: the first request also resolves the session's outlet
        $five = $count();
        seedProducts(45, $this->outlet);
        $fifty = $count();

        expect(Model::preventsLazyLoading())->toBeTrue();
        expect($fifty)->toBe($five);
    });
});
