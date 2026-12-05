<?php

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Race;

/*
 * FT-IDEM-01 and FT-PROD-01 under real contention (docs/06 §2 concurrency harness): parallel requests
 * from separate processes and connections against PostgreSQL 18, with the invariants checked after
 * each scenario. Checkout, receiving, return and shift races join with VS3, VS4, VS6 and VS7.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Dimas Operasional']);
    $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik']);
});

/** What a worker reports back from one HTTP call. */
function httpResult(TestResponse $r): array
{
    return ['status' => $r->status(), 'code' => json_decode((string) $r->getContent(), true)['error']['code'] ?? null];
}

/** Invariant: every stored key of an action points at exactly one existing record, and nothing else exists. */
function expectOneRecordPerKey(string $action, string $table): void
{
    $keys = DB::table('idempotency_keys')->where('action', $action)->get();
    expect($keys->pluck('result_id')->filter()->count())->toBe($keys->count())
        ->and(DB::table($table)->whereIn('id', $keys->pluck('result_id'))->count())->toBe($keys->count());
}

describe('FT-IDEM-01', function () {
    it('creates one product for parallel requests with one key, and replays it to the others', function () {
        $payload = productPayload(['name' => 'Map plastik kancing']);
        $results = Race::run(array_fill(0, 4, fn () => httpResult($this->actingAs($this->admin)->postJson('/products', $payload))));

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 302))->toBeTrue(json_encode($results));
        expect(Product::query()->count())->toBe(1)
            ->and(DB::table('idempotency_keys')->where('key', $payload['client_uuid'])->count())->toBe(1)
            ->and(auditEvents('product.created'))->toHaveCount(1);
        expectOneRecordPerKey('products.store', 'products');
    });

    it('lets one of several different payloads with one key win and refuses the rest with IDEMPOTENCY_CONFLICT', function () {
        $key = (string) Str::uuid();
        $results = Race::run(array_map(
            fn ($i) => fn () => httpResult($this->actingAs($this->admin)->postJson('/products', productPayload(['name' => "Produk $i", 'client_uuid' => $key]))),
            range(1, 4),
        ));

        $codes = collect($results)->map(fn ($r) => $r['value']['code'] ?? $r['error']);
        expect($codes->filter(fn ($c) => $c === null)->count())->toBe(1, json_encode($results))
            ->and($codes->filter(fn ($c) => $c === 'IDEMPOTENCY_CONFLICT')->count())->toBe(3);
        expect(Product::query()->count())->toBe(1);
        expectOneRecordPerKey('products.store', 'products');
    });

    it('gives parallel products unique generated codes', function () {
        $results = Race::run(array_map(
            fn ($i) => fn () => httpResult($this->actingAs($this->admin)->postJson('/products', productPayload(['name' => "Barang $i"]))),
            range(1, 6),
        ));

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 302))->toBeTrue(json_encode($results));
        $codes = Product::query()->pluck('code');
        expect($codes)->toHaveCount(6)->and($codes->unique())->toHaveCount(6)
            ->and($codes->every(fn ($c) => preg_match('/^P\d{6}$/', $c) === 1))->toBeTrue();
        expectOneRecordPerKey('products.store', 'products');
    });

    it('gives one barcode claimed by two new products at once to one of them', function () {
        $results = Race::run(array_map(
            fn ($i) => fn () => httpResult($this->actingAs($this->admin)->postJson('/products', productPayload(['name' => "Pulpen $i", 'barcodes' => ['8991234500031']]))),
            [1, 2],
        ));

        $codes = collect($results)->map(fn ($r) => $r['value']['code'] ?? $r['error']);
        expect($codes->filter(fn ($c) => $c === null))->toHaveCount(1, json_encode($results))
            ->and($codes->filter(fn ($c) => $c === 'BARCODE_TAKEN'))->toHaveCount(1);
        expect(Product::query()->count())->toBe(1)
            ->and(DB::table('product_barcodes')->where('code', '8991234500031')->count())->toBe(1);
        expectOneRecordPerKey('products.store', 'products');
    });

    it('creates one category and one user for parallel requests with one key', function () {
        $category = ['name' => 'Kertas', 'client_uuid' => (string) Str::uuid()];
        $user = ['name' => 'Sari Kasir', 'username' => 'sari.kasir', 'role' => 'cashier', 'outlet_ids' => [$this->outlet->id], 'client_uuid' => (string) Str::uuid()];

        $results = Race::run([
            ...array_fill(0, 3, fn () => httpResult($this->actingAs($this->admin)->postJson('/categories', $category))),
            ...array_fill(0, 3, fn () => httpResult($this->actingAs($this->owner)->postJson('/admin/users', $user))),
        ]);

        expect(collect($results)->every(fn ($r) => $r['ok'] && $r['value']['status'] === 302))->toBeTrue(json_encode($results));
        expect(Category::query()->count())->toBe(1)
            ->and(User::query()->where('username', 'sari.kasir')->count())->toBe(1)
            ->and(auditEvents('user.created'))->toHaveCount(1);
        expectOneRecordPerKey('categories.store', 'categories');
        expectOneRecordPerKey('admin.users.store', 'users');
    });
})->group('concurrency');
