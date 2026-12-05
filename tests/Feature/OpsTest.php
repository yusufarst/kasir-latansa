<?php

use App\Models\Outlet;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use Database\Seeders\DemoSeeder;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;

/*
 * FT-OPS-01 (docs/06 §4), the VS0 part: health and version endpoints, security headers, CSRF,
 * generic errors with a reference, the JSON error envelope and the DemoSeeder guard. The
 * kasir:install, kasir:integrity, maintenance and numbering parts arrive with their slices.
 */

describe('FT-OPS-01', function () {
    it('answers the health check', function () {
        $this->get('/up')->assertOk();
    });

    it('returns only the build version, uncached', function () {
        config(['kasir.version' => 'abc1234']);

        $response = $this->getJson('/version')->assertOk()->assertExactJson(['version' => 'abc1234']);
        expect($response->headers->get('Cache-Control'))->toContain('no-store');
    });

    it('sends the security headers and a request ID on every response', function () {
        $response = $this->get('/login')->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy')
            ->assertHeader('Permissions-Policy')
            ->assertHeader('Cross-Origin-Opener-Policy');
        expect($response->headers->get('X-Request-Id'))->toMatch('/^[A-Za-z0-9-]{8,64}$/');
    });

    it('sends HSTS only over HTTPS', function () {
        $this->get('https://localhost/login')->assertHeader('Strict-Transport-Security');
        $this->get('http://localhost/login')->assertHeaderMissing('Strict-Transport-Security');
    });

    it('keeps a valid incoming request ID and replaces an invalid one', function () {
        $this->get('/up', ['X-Request-Id' => 'abc-123-def'])->assertHeader('X-Request-Id', 'abc-123-def');
        $id = $this->get('/up', ['X-Request-Id' => str_repeat('<', 10)])->headers->get('X-Request-Id');
        expect($id)->not->toContain('<');
    });

    it('rejects a state change without a CSRF token with 419', function () {
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $this->post('/login', ['username' => 'x', 'password' => 'y'])->assertStatus(419);
        $this->postJson('/login', ['username' => 'x', 'password' => 'y'])
            ->assertStatus(419)
            ->assertJsonPath('error.code', 'SESSION_EXPIRED');
    });

    it('renders a generic error page with a reference and no internals', function () {
        config(['app.debug' => false]);
        $user = User::factory()->owner()->create();

        $response = $this->actingAs($user)->get('/does-not-exist')->assertNotFound();
        $response->assertInertia(fn ($page) => $page->component('errors/show')->where('status', 404)->has('reference'));
    });

    it('answers JSON requests with the error envelope', function () {
        $user = User::factory()->owner()->create();

        $this->actingAs($user)->getJson('/does-not-exist')
            ->assertNotFound()
            ->assertJsonPath('error.code', 'NOT_FOUND')
            ->assertJsonPath('error.message', 'Halaman atau data tidak ditemukan.')
            ->assertJsonStructure(['error' => ['code', 'message', 'details' => ['reference']]]);
    });

    it('answers a signed-out JSON request with SESSION_EXPIRED', function () {
        $this->getJson('/search?q=ab')->assertUnauthorized()->assertJsonPath('error.code', 'SESSION_EXPIRED');
    });

    it('validates JSON input with field errors in the envelope', function () {
        $user = User::factory()->owner()->create();

        $this->actingAs($user)->patchJson('/settings/profile', ['name' => '', 'version' => 1])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION')
            ->assertJsonStructure(['error' => ['fields' => ['name']]]);
    });

    it('refuses to run the DemoSeeder in production', function () {
        $this->app['env'] = 'production';

        expect(fn () => $this->app->make(DemoSeeder::class)->run())->toThrow(RuntimeException::class);
        expect(User::query()->count())->toBe(0);
    });

    it('seeds synthetic demo users outside production, idempotently', function () {
        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        expect(User::query()->pluck('role', 'username')->all())
            ->toEqual([
                'owner1' => 'owner', 'admin1' => 'admin', 'admin_nopin' => 'admin',
                'kasir1' => 'cashier', 'kasir2' => 'cashier', 'kasir_lts2' => 'cashier',
            ]);
        expect(Outlet::query()->orderBy('code')->pluck('code')->all())->toBe(['LTS1', 'LTS2']);
        expect(User::query()->where('username', 'kasir_lts2')->first()->outlets()->pluck('code')->all())->toBe(['LTS2']);
    });

    it('installs the first outlet, reference data and owner once (kasir:install)', function () {
        $this->artisan('kasir:install', ['--outlet-code' => 'lts1', '--outlet-name' => 'Toko Uji', '--owner-username' => 'Pemilik', '--owner-name' => 'Pemilik Uji'])
            ->expectsOutputToContain('Kata sandi sementara Owner')
            ->assertSuccessful();

        $owner = User::query()->where('role', 'owner')->sole();
        expect($owner)->username->toBe('pemilik')->must_change_password->toBeTrue();
        expect(Outlet::query()->pluck('code')->all())->toBe(['LTS1']);
        expect(DB::table('units')->pluck('code')->all())->toContain('pcs', 'rim', 'm');
        expect(DB::table('payment_methods')->where('kind', 'cash')->value('name'))->toBe('Tunai');
        expect(DB::table('system_counters')->where('name', 'catalog')->value('value'))->toBe(1);
        $hash = $owner->password;

        $this->artisan('kasir:install', ['--owner-username' => 'lain'])
            ->expectsOutputToContain('Sudah terpasang')
            ->doesntExpectOutputToContain('Kata sandi sementara')
            ->assertSuccessful();
        expect(User::query()->count())->toBe(1)->and($owner->fresh()->password)->toBe($hash);
        expect(DB::table('units')->count())->toBe(count(ReferenceData::UNITS));
    });

    it('runs the migrations from empty and re-runs them as a no-op', function () {
        $this->artisan('migrate', ['--pretend' => true])->assertSuccessful();
        $this->artisan('migrate')->expectsOutputToContain('Nothing to migrate')->assertSuccessful();
    });
});
