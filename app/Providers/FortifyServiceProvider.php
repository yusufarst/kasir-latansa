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
 * username + IP and 20 per IP. Registration, reset and verification views
 * are not registered because those features are off.
 */
class FortifyServiceProvider extends ServiceProvider
{
    /** The names an account can have (users_username_ck, docs/03 §3.1); no other name is looked up. */
    private const USERNAME = '/\A[a-z0-9._-]{3,30}\z/';

    public function register(): void
    {
        // Contract routes only: routes/auth.php registers them explicitly.
        Fortify::ignoreRoutes();
    }

    public function boot(): void
    {
        Fortify::authenticateUsing(function (Request $request): ?User {
            $username = self::accountName($request);
            $user = $username === null ? null : User::query()->whereRaw('lower(username) = ?', [$username])->first();

            $passwordOk = $user && Hash::check((string) $request->input('password'), $user->password);
            if ($passwordOk && $user->is_active) {
                return $user;
            }

            event('kasir.login.failed', [$username ?? self::typedName($request), $request]);

            if ($passwordOk) {
                // Only someone who knows the password learns the account is inactive.
                throw ValidationException::withMessages(['username' => trans('auth.inactive')]);
            }

            return null;
        });

        Fortify::loginView(fn () => Inertia::render('auth/login'));
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));

        // KSR-19: 5 tries a minute per account name and address, 20 per address over every name. Names no account
        // can have share one count.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('name:'.self::accountName($request).'|'.$request->ip()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        // Password confirmation (KASIR-NEW-07): 5 tries a minute per account, 20 per address (one outlet can share one).
        RateLimiter::for('confirm-password', fn (Request $request) => [
            Limit::perMinute(5)->by('user:'.$request->user()?->id),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by((string) $request->session()->get('login.id'));
        });
    }

    /**
     * The account name a sign-in is for, or null when no account can have it (KSR-19). The lookup and the limiter
     * both use this one value, so every attempt on an account is counted on that account.
     */
    private static function accountName(Request $request): ?string
    {
        $input = $request->input('username');
        $name = is_string($input) ? Str::lower(Str::trim($input)) : '';

        return preg_match(self::USERNAME, $name) === 1 ? $name : null;
    }

    /** The name as typed, for the audit entry of a refused sign-in: printable characters only. */
    private static function typedName(Request $request): string
    {
        return (string) preg_replace('/\p{C}+/u', '', Str::lower(Str::trim((string) $request->input('username'))));
    }
}
