<?php

use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PreviewSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractProps;

/*
 * FT-CONTRACT-03 (COMMON-GAP-002): contracts/props/<component>.json is the props schema of every Inertia page,
 * recorded from real responses on the synthetic preview dataset at a fixed time (one Owner, Admin Operasional and
 * Kasir visit of each screen, every report tab, and the states of the auth and error pages). The test regenerates
 * it: a prop added, removed, renamed or retyped without the contract fails here; so does a page component without
 * a contract. admin/recovery is recorded by the RCV-START tests, which own the recovery fixture.
 * Regenerate: KASIR_WRITE_CONTRACTS=1 php artisan test --filter=FT-CONTRACT-03
 */

/** Pages whose props another test records, with the test that does. */
const PROPS_RECORDED_ELSEWHERE = ['admin/recovery' => 'tests/Feature/RecoveryRequestTest.php'];

function propsOf(TestResponse $response): array
{
    $page = $response->viewData('page');

    return [$page['component'], $page['props']];
}

describe('FT-CONTRACT-03 page props contract', function () {
    it('equals the props of every page on the preview dataset', function () {
        $this->withoutVite();
        Storage::fake('local');
        config(['kasir.showcase_days' => 7, 'kasir.flags.KASIR_COSTING' => 'on']);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 15:30:00', 'Asia/Jakarta'));
        $this->seed(PreviewSeeder::class);
        // Planner statistics for the rows just written in this test's transaction (autovacuum never sees them),
        // so the report queries keep a sane plan under the statement timeout the seeder's commits leave set.
        DB::statement('ANALYZE');

        $owner = User::query()->where('username', 'owner1')->firstOrFail();
        $admin = User::query()->where('username', 'admin1')->firstOrFail();
        $cashier = User::query()->where('username', 'kasir1')->firstOrFail();
        // The Owner's active outlet: the records come from it.
        $outlet = $this->actingAs($owner)->get('/dashboard')->viewData('page')['props']['outlet']['id'];
        $sale = DB::table('sales')->where('outlet_id', $outlet)->where('status', 'COMPLETED')->orderBy('id')->value('number');
        $voided = DB::table('sales')->where('outlet_id', $outlet)->where('status', 'VOIDED')->orderBy('id')->value('number');
        $product = DB::table('products')->orderBy('id')->value('id');
        $openShift = Shift::query()->where('outlet_id', $outlet)->where('status', 'OPEN')->orderBy('id')->firstOrFail();
        $closedShift = DB::table('shifts')->where('outlet_id', $outlet)->where('status', 'CLOSED')->orderBy('id')->value('id');
        $count = DB::table('stock_documents')->where('outlet_id', $outlet)->where('type', 'SO')->orderBy('id')->value('id');
        // A draft too: its system quantities are not sent before the review (BR-16).
        $draftCount = DB::table('stock_documents')->where('outlet_id', $outlet)->where('type', 'SO')->where('status', 'DRAFT')->orderBy('id')->value('id');
        $documents = DB::table('stock_documents')->where('outlet_id', $outlet)->where('type', '!=', 'SO')
            ->selectRaw('min(number) as number')->groupBy('type')->pluck('number')->sort()->values()->all();
        $document = $documents[0] ?? null;
        expect([$sale, $voided, $product, $closedShift, $count, $draftCount, $document])->each->not->toBeNull();

        $tabs = ['summary', 'products', 'payments', 'shifts', 'cash', 'returns', 'stock', 'profit'];
        $visits = [
            [$owner, ['/dashboard', '/dashboard?period=this_month', '/admin', '/admin/audit', '/admin/backup', '/admin/backup/key', '/admin/outlet',
                '/admin/payment-methods', '/admin/units', '/admin/users', '/admin/users/create', "/admin/users/{$cashier->id}/edit",
                '/categories', '/products', '/products/create', "/products/{$product}/edit", '/products/import',
                ...array_map(fn ($t) => "/reports?tab={$t}", $tabs), '/sales', "/sales/{$sale}", "/sales/{$voided}", "/sales/{$sale}/return",
                '/settings/device', '/settings/password', '/settings/pin', '/settings/profile', '/settings/two-factor',
                '/shifts', "/shifts/{$closedShift}", "/shifts/{$openShift->id}", '/stock', '/stock/counts', "/stock/counts/{$count}", "/stock/counts/{$draftCount}",
                '/stock/documents', ...array_map(fn ($n) => "/stock/documents/{$n}", $documents), '/stock/issue', "/stock/items/{$product}", '/stock/receive',
                '/user/confirm-password', '/pemulihan', '/sales/TIDAK-ADA']],
            [$admin, ['/dashboard', '/products', '/sales', '/shifts', '/stock', '/reports']],
            [User::query()->findOrFail($openShift->user_id), ['/pos', "/shifts/{$openShift->id}/close", '/sales']],
        ];

        $seen = [];
        foreach ($visits as [$user, $urls]) {
            foreach ($urls as $url) {
                $response = $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get($url);
                expect($response->status())->toBeIn([200, 404], "{$user->username} {$url}");
                [$component, $props] = propsOf($response);
                $seen[$component][] = $props;
            }
        }
        // Guest and special states: the sign-in page, the two-factor challenge, the forced password change.
        auth()->logout();
        [$component, $props] = propsOf($this->get('/login')->assertOk());
        $seen[$component][] = $props;
        [$component, $props] = propsOf($this->withSession(['login.id' => $owner->id, 'login.remember' => false])->get('/two-factor-challenge')->assertOk());
        $seen[$component][] = $props;
        $cashier->forceFill(['must_change_password' => true])->save();
        [$component, $props] = propsOf($this->actingAs($cashier)->get('/password/required')->assertOk());
        $seen[$component][] = $props;

        $pages = collect(glob(resource_path('js/pages/{,*/,*/*/}*.tsx'), GLOB_BRACE))
            ->map(fn ($f) => str_replace([resource_path('js/pages/'), '.tsx'], '', $f))->sort()->values()->all();
        expect(array_values(array_diff($pages, array_keys($seen), array_keys(PROPS_RECORDED_ELSEWHERE))))->toBe([], 'pages without recorded props');

        // The shared props, from screens that override none of them (Beranda, the cashier's POS and the sign-in page).
        $sharedKeys = array_flip(ContractProps::sharedKeys());
        $shared = ContractProps::shape(...array_map(fn (array $props) => array_intersect_key($props, $sharedKeys), [...$seen['dashboard'], ...$seen['pos/index'], ...$seen['auth/login']]));
        $diffs = [];
        [$committed, $generated] = ContractProps::compare('_shared', $shared);
        if ($committed !== $generated) {
            $diffs[] = '_shared';
        }
        foreach ($seen as $component => $responses) {
            [$committed, $generated] = ContractProps::compare($component, ContractProps::page($responses, $shared));
            if ($committed !== $generated) {
                $diffs[] = $component;
            }
        }
        expect($diffs)->toBe([], 'contracts/props is stale: KASIR_WRITE_CONTRACTS=1 php artisan test --filter=FT-CONTRACT-03');

        // No stray contract: every file belongs to a page.
        $files = collect(glob(base_path(ContractProps::DIR.'/{,*/,*/*/}*.json'), GLOB_BRACE))
            ->map(fn ($f) => str_replace([base_path(ContractProps::DIR.'/'), '.json'], '', $f))->sort()->values()->all();
        expect(array_values(array_diff($files, [...$pages, '_shared'])))->toBe([]);
    });

    it('reads keys, types, optional keys, nullable values and maps', function () {
        expect(ContractProps::shape(['a' => 1, 'b' => ['x' => 'y']], ['a' => null, 'b' => null, 'c' => true]))
            ->toBe(['a' => 'int|null', 'b' => ['__nullable' => true, '__shape' => ['x' => 'string']], 'c?' => 'bool'])
            ->and(ContractProps::shape(['list' => [['n' => 1], ['n' => 2, 'o' => 1.5]], 'map' => [7 => 'x', 9 => 'y']]))
            ->toBe(['list' => [['n' => 'int', 'o?' => 'float']], 'map' => ['*' => 'string']])
            ->and(ContractProps::shape(['a' => []], ['a' => [1]]))->toBe(['a' => ['int']]);
    });
});
