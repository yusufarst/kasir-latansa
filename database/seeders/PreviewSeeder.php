<?php

namespace Database\Seeders;

use App\Support\BusinessTime;
use App\Support\Ops\SystemIdentity;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon as IlluminateCarbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The preview entry point: the DemoSeeder accounts and catalog, then ShowcaseSeeder's rich history.
 *
 * A database that already holds the showcase (a sale and the owner account) is left exactly as it is, so
 * rebuilding the preview environment keeps its data. Everything else is refused by the two seeders' own
 * guards (production, a production-marked database, or a database with sales but no showcase accounts).
 * Note that `php artisan db:seed` itself refuses a database that holds sales (App\Console\Guarded), so a
 * rebuild script should check for the data first or treat that refusal as "already seeded".
 */
class PreviewSeeder extends Seeder
{
    public const SKIPPED = 'Data demo sudah ada; tidak diubah.';

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('PreviewSeeder tidak boleh dijalankan di production.');
        }
        if (app(SystemIdentity::class)->state(fresh: true) === SystemIdentity::PRODUCTION) {
            throw new RuntimeException('Refused: PreviewSeeder writes synthetic data and the database identity says production (docs/09 §4).');
        }
        if ($this->alreadySeeded()) {
            $this->command?->info(self::SKIPPED);

            return;
        }

        // The demo accounts and opening stock are dated at the start of the simulated history, so no account,
        // product or receiving looks newer than the sales that follow.
        $start = CarbonImmutable::now(BusinessTime::zone())->startOfDay()->subDays(max(7, (int) config('kasir.showcase_days', 425)))->addMinutes(300);
        $previous = Carbon::getTestNow();
        try {
            foreach ([Carbon::class, CarbonImmutable::class, IlluminateCarbon::class] as $clock) {
                $clock::setTestNow($start);
            }
            $this->call(DemoSeeder::class);
        } finally {
            foreach ([Carbon::class, CarbonImmutable::class, IlluminateCarbon::class] as $clock) {
                $clock::setTestNow($previous);
            }
        }
        $this->call(ShowcaseSeeder::class);
    }

    /** True when the database holds sales and the demo owner: the showcase is there. */
    public function alreadySeeded(): bool
    {
        return DB::table('sales')->exists() && DB::table('users')->where('username', 'owner1')->exists();
    }
}
