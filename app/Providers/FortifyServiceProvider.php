<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

/**
 * Username sign-in (docs/02 §1, §5): case-insensitive username, inactive
 * users refused with the same generic message, 5 attempts per minute per
 * username + IP. Registration, reset and verification views are not
 * registered because those features are off.
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Contract routes only: routes/auth.php registers them explicitly.
        Fortify::ignoreRoutes();
    }

    public function boot(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $username = Str::lower(trim((string) $request->input('username')));
            $user = User::query()->whereRaw('lower(username) = ?', [$username])->first();

            $passwordOk = $user && Hash::check((string) $request->input('password'), $user->password);
            if ($passwordOk && $user->is_active) {
                return $user;
            }

            event('kasir.login.failed', [$username, $request]);

            if ($passwordOk) {
                // Only someone who knows the password learns the account is inactive.
                throw ValidationException::withMessages(['username' => trans('auth.inactive')]);
            }

            return null;
        });

        Fortify::loginView(fn () => Inertia::render('auth/login'));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));

        RateLimiter::for('login', function (Request $request) {
            $key = Str::transliterate(Str::lower((string) $request->input('username'))).'|'.$request->ip();

            return Limit::perMinute(5)->by($key);
        });

        // Password confirmation (KASIR-NEW-07): 5 tries a minute per account, 20 per address (one outlet can share one).
        RateLimiter::for('confirm-password', fn (Request $request) => [
            Limit::perMinute(5)->by('user:'.$request->user()?->id),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->session()->get('login.id'));
        });
    }
}
