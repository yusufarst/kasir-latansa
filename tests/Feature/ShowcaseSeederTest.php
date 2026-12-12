<?php

use App\Models\User;
use App\Support\BusinessTime;
use Database\Seeders\DemoSeeder;
use Database\Seeders\PreviewSeeder;
use Database\Seeders\ShowcaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * The preview dataset (VS16-C): PreviewSeeder = DemoSeeder + ShowcaseSeeder, written only through the real
 * domain services over a short simulated history, so the whole ledger passes kasir:integrity; and the
 * refusals of the seeders on production (FT-DB-02 style).
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here
    Storage::fake('local'); // the generated product photos go to a throwaway disk
    config(['kasir.showcase_days' => 21]);
});

/** The row counts a second PreviewSeeder run must leave alone. */
function showcaseCounts(): array
{
    return [
        'sales' => DB::table('sales')->count(),
        'stock_movements' => DB::table('stock_movements')->count(),
        'audit_logs' => DB::table('audit_logs')->count(),
    ];
}

describe('PreviewSeeder', function () {
    it('builds a consistent, rich dataset and leaves it alone on a second run', function () {
        $this->seed(PreviewSeeder::class);
        // Planner statistics for the rows just written in this test's transaction (autovacuum never sees them),
        // so the report queries keep a sane plan under the statement timeout the seeder's commits leave set.
        DB::statement('ANALYZE');

        $this->artisan('kasir:integrity')->assertSuccessful();

        $first = showcaseCounts();
        expect($first['sales'])->toBeGreaterThan(60)
            ->and(DB::table('sales')->distinct()->count('business_date'))->toBeGreaterThanOrEqual(15)
            ->and(DB::table('sale_returns')->count())->toBeGreaterThanOrEqual(1)
            ->and(DB::table('sales')->where('status', 'VOIDED')->count())->toBeGreaterThanOrEqual(1)
            ->and(DB::table('shifts')->where('status', 'CLOSED')->where('difference', '<>', 0)->exists())->toBeTrue()
            ->and(DB::table('shifts')->where('status', 'OPEN')->where('business_date', BusinessTime::date())->exists())->toBeTrue()
            ->and(DB::table('products')->whereNotNull('photo_sha256')->count())->toBeGreaterThan(10)
            ->and(DB::table('products')->whereNull('photo_sha256')->count())->toBeGreaterThan(5)
            ->and(DB::table('stock_balances')->where('qty_milli', '<', 0)->exists())->toBeFalse();

        $admin = User::query()->where('username', 'admin1')->firstOrFail();
        expect($this->actingAs($admin)->getJson('/stock?filter=low')->json('total'))->toBeGreaterThanOrEqual(1)
            ->and($this->actingAs($admin)->getJson('/stock?filter=empty')->json('total'))->toBeGreaterThanOrEqual(1);

        $owner = User::query()->where('username', 'owner1')->firstOrFail();
        $this->actingAs($owner)->get('/dashboard?period=30d')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('kpis.net.value', fn ($net) => $net > 0)
            ->where('kpis.transactions.value', fn ($count) => $count > 0)
            ->where('costing.cost', fn ($cost) => $cost > 0));

        // A second run changes nothing and says so.
        $output = new BufferedOutput;
        $command = new class extends Command
        {
            protected $signature = 'preview:probe';
        };
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output));
        app(PreviewSeeder::class)->setCommand($command)->run();

        expect($output->fetch())->toContain('Data demo sudah ada; tidak diubah.')
            ->and(showcaseCounts())->toBe($first);
        // The guarded command refuses the same database before the seeder runs, so it cannot change it either.
        $this->artisan('db:seed', ['--class' => PreviewSeeder::class, '--force' => true])->assertFailed();
        expect(showcaseCounts())->toBe($first);
    });
});

describe('seeder refusals (FT-DB-02)', function () {
    it('refuse a database that says production, whatever APP_ENV is', function () {
        DB::statement("INSERT INTO system_identity (instance_id, environment) VALUES (gen_random_uuid(), 'production')");

        foreach ([PreviewSeeder::class, ShowcaseSeeder::class, DemoSeeder::class] as $seeder) {
            expect(fn () => app($seeder)->run())->toThrow(RuntimeException::class, 'identity says production');
        }
        expect(User::query()->count())->toBe(0);
    });

    it('refuse APP_ENV production', function () {
        $this->app['env'] = 'production';

        foreach ([PreviewSeeder::class, ShowcaseSeeder::class] as $seeder) {
            expect(fn () => app($seeder)->run())->toThrow(RuntimeException::class, 'production');
        }
        expect(User::query()->count())->toBe(0);
    });

    it('needs the demo accounts first', function () {
        expect(fn () => app(ShowcaseSeeder::class)->run())->toThrow(RuntimeException::class, 'DemoSeeder');
        expect(DB::table('sales')->count())->toBe(0);
    });
});
