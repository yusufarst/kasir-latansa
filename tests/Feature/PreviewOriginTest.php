<?php

use App\Http\Middleware\PreviewOrigin;
use App\Models\Outlet;
use App\Models\User;

/*
 * FT-PREVIEW-01, REV-14 (owner reset 2026-12-11): in the preview Codespace the forwarder reaches the app as localhost,
 * yet redirects, the intended URL after sign-in and generated URLs must use the codespace's public
 * origin. The origin is configured, never taken from a forwarded header, and production ignores it.
 */

const PREVIEW_ORIGIN_FIXTURE = 'https://demo-codespace-8000.preview.example.test';

it('sends a guest to the preview origin and keeps it as the intended URL', function () {
    config(['kasir.preview_origin' => PREVIEW_ORIGIN_FIXTURE]);

    $this->get('http://localhost:8000/reports')->assertRedirect(PREVIEW_ORIGIN_FIXTURE.'/login');
    expect(session('url.intended'))->toBe(PREVIEW_ORIGIN_FIXTURE.'/reports')
        ->and(url('/login'))->toBe(PREVIEW_ORIGIN_FIXTURE.'/login')
        ->and(asset('build/app.js'))->toBe(PREVIEW_ORIGIN_FIXTURE.'/build/app.js');
});

it('signs in and lands on the preview origin, never on localhost', function () {
    config(['kasir.preview_origin' => PREVIEW_ORIGIN_FIXTURE]);
    $outlet = Outlet::factory()->create(['code' => 'LTS1']);
    userWithRole('admin', [$outlet], ['username' => 'admin_preview', 'password' => 'rahasia-demo-1']);

    $response = $this->post('http://localhost:8000/login', ['username' => 'admin_preview', 'password' => 'rahasia-demo-1']);
    expect($response->headers->get('Location'))->toStartWith(PREVIEW_ORIGIN_FIXTURE)->not->toContain('localhost');
    expect(auth()->user())->toBeInstanceOf(User::class);
});

it('ignores forwarded headers: without a configured origin the app keeps the request origin', function () {
    config(['kasir.preview_origin' => null]);

    $location = $this->get('/reports', ['X-Forwarded-Host' => 'attacker.example', 'X-Forwarded-Proto' => 'https'])
        ->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith('http://localhost')->toEndWith('/login')->not->toContain('attacker');
});

it('accepts only a plain https origin and nothing in production', function (mixed $value, ?string $expected) {
    config(['kasir.preview_origin' => $value]);
    expect(PreviewOrigin::origin())->toBe($expected);
})->with([
    'codespace origin' => [PREVIEW_ORIGIN_FIXTURE, PREVIEW_ORIGIN_FIXTURE],
    'with a port' => ['https://preview.example.test:8443', 'https://preview.example.test:8443'],
    'plain http' => ['http://preview.example.test', null],
    'with a path' => ['https://preview.example.test/x', null],
    'with credentials' => ['https://user@preview.example.test', null],
    'single label' => ['https://localhost', null],
    'empty' => ['', null],
    'unset' => [null, null],
]);

it('is ignored in production', function () {
    config(['kasir.preview_origin' => PREVIEW_ORIGIN_FIXTURE]);
    $this->app->detectEnvironment(fn () => 'production');

    expect(PreviewOrigin::origin())->toBeNull();
});
