<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Audit;
use App\Support\Database\PostgresConcurrencyErrorDetector;
use App\Support\OutletContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One acting outlet per request (R1); reset between requests and queue jobs.
        $this->app->scoped(OutletContext::class);

        // Deadlock and serialization retries by SQLSTATE, not by message text (docs/03 §5).
        $this->app->singleton(ConcurrencyErrorDetector::class, PostgresConcurrencyErrorDetector::class);
    }

    public function boot(): void
    {
        Date::use(CarbonImmutable::class);
        DB::prohibitDestructiveCommands($this->app->isProduction());
        Model::preventLazyLoading(! $this->app->isProduction());

        // COMMON-STANDARD §4: Laravel hashing, at least 8 characters.
        Password::defaults(fn () => Password::min(8));

        $this->auditAuthentication();

        RateLimiter::for('search', fn (Request $request) => Limit::perMinute(60)->by((string) $request->user()?->id));
        // PIN attempts are also counted per approver (BR-25); this bounds a requester's submissions.
        RateLimiter::for('approvals', fn (Request $request) => Limit::perMinute(20)->by((string) $request->user()?->id));
    }

    /** Sign-in events of docs/03 §13 (BR-26). */
    private function auditAuthentication(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            /** @var User $user */
            $user = $event->user;
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            Audit::record('auth.login', $user, ['remember' => $event->remember], $user->username, user: $user);
        });
        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->user instanceof User) {
                Audit::record('auth.logout', $event->user, [], $event->user->username, user: $event->user);
            }
        });
        // Username tried only, never the password (docs/03 §13).
        Event::listen('kasir.login.failed', function (string $username): void {
            Audit::record('auth.login_failed', null, ['username' => mb_substr($username, 0, 60)], mb_substr($username, 0, 60));
        });
        $twoFactor = fn (string $change) => function (object $event) use ($change): void {
            Audit::record('auth.two_factor_changed', $event->user, ['change' => $change], $event->user->username, user: $event->user);
        };
        Event::listen(TwoFactorAuthenticationEnabled::class, $twoFactor('enabled'));
        Event::listen(TwoFactorAuthenticationConfirmed::class, $twoFactor('confirmed'));
        Event::listen(TwoFactorAuthenticationDisabled::class, $twoFactor('disabled'));
        Event::listen(RecoveryCodesGenerated::class, $twoFactor('recovery_codes_regenerated'));
    }
}
