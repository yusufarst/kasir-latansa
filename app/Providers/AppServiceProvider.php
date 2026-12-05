<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Date::use(CarbonImmutable::class);
        DB::prohibitDestructiveCommands($this->app->isProduction());
        Model::preventLazyLoading(! $this->app->isProduction());

        // COMMON-STANDARD §4: Laravel hashing, at least 8 characters.
        Password::defaults(fn () => Password::min(8));

        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(60)->by((string) $request->user()?->id));
    }
}
