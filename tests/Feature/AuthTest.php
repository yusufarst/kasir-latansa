<?php

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;

/*
 * FT-AUTH-01…03 (docs/06 §4): sign-in, forced password change, account changes and 2FA.
 */

beforeEach(function () {
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
});

function fakeSession(User $user, string $id): void
{
    DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
}

describe('FT-AUTH-01', function () {
    it('signs in by username case-insensitively and audits it', function () {
        $user = userWithRole('cashier', [$this->outlet], ['username' => 'kasir.satu']);

        $this->post('/login', ['username' => 'KASIR.Satu', 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        expect($user->fresh()->last_login_at)->not->toBeNull();
        expect(auditEvents('auth.login'))->toHaveCount(1)->and(auditEvents('auth.login')->first()->user_id)->toBe($user->id);
    });

    it('gives one generic message for an unknown user or a wrong password and audits only the username', function () {
        userWithRole('cashier', [$this->outlet], ['username' => 'kasir1']);

        $this->from('/login')->post('/login', ['username' => 'kasir1', 'password' => 'salah'])
            ->assertRedirect('/login')->assertSessionHasErrors(['username' => 'Username atau kata sandi salah.']);
        $this->from('/login')->post('/login', ['username' => 'tidakada', 'password' => 'salah'])
            ->assertSessionHasErrors(['username' => 'Username atau kata sandi salah.']);
        $this->assertGuest();

        $failed = auditEvents('auth.login_failed');
        expect($failed)->toHaveCount(2)
            ->and($failed->pluck('data')->all())->toBe([['username' => 'kasir1'], ['username' => 'tidakada']])
            ->and(json_encode($failed->pluck('data')))->not->toContain('salah');
    });

    it('throttles after five attempts per minute', function () {
        userWithRole('cashier', [$this->outlet], ['username' => 'kasir1']);
        foreach (range(1, 5) as $_) {
            $this->post('/login', ['username' => 'kasir1', 'password' => 'salah']);
        }

        $this->post('/login', ['username' => 'kasir1', 'password' => 'password'])->assertStatus(429);
        $this->assertGuest();
    });

    it('counts every spelling of an account name on that account (KSR-19)', function () {
        $user = userWithRole('cashier', [$this->outlet], ['username' => 'kasir1']);
        $spellings = ['KASIR1', "  kasir1\t", "\u{200B}kasir1", "kasir1\u{00AD}\u{2060}", "\u{212A}asir1"];

        foreach ($spellings as $spelling) {
            $this->post('/login', ['username' => $spelling, 'password' => 'password'])->assertRedirect('/');
            $this->assertAuthenticatedAs($user);
            $this->post('/logout');
        }
        $this->travel(61)->seconds();
        foreach ($spellings as $spelling) {
            $this->post('/login', ['username' => $spelling, 'password' => 'salah'])->assertSessionHasErrors('username');
        }
        foreach (['kasir1', ...$spellings] as $spelling) {
            $this->post('/login', ['username' => $spelling, 'password' => 'password'])->assertStatus(429);
        }
        $this->assertGuest();
    });

    it('treats a name no account can have as unknown, audits it and counts all of them together (KSR-19)', function () {
        userWithRole('cashier', [$this->outlet], ['username' => 'kasir1']);
        $names = ["kas\u{200B}ir1", "ka\u{0301}sir1", "\u{FF4B}asir1", "kasir1\0x", 'kasir1 x', "kasir1\xFF", 'k1', str_repeat('k', 31)];

        foreach ($names as $name) {
            $this->post('/login', ['username' => $name, 'password' => 'password'])
                ->assertSessionHasErrors(['username' => 'Username atau kata sandi salah.']);
            $this->assertGuest();
            $this->travel(61)->seconds();
        }
        expect(auditEvents('auth.login_failed')->pluck('subject_label')->all())
            ->toBe(['kasir1', "ka\u{0301}sir1", "\u{FF4B}asir1", 'kasir1x', 'kasir1 x', 'kasir1?', 'k1', str_repeat('k', 31)]);

        foreach (array_slice($names, 0, 5) as $name) {
            $this->post('/login', ['username' => $name, 'password' => 'password'])->assertSessionHasErrors('username');
        }
        $this->post('/login', ['username' => $names[5], 'password' => 'password'])->assertStatus(429);
        // A real name keeps its own count.
        $this->post('/login', ['username' => 'kasir1', 'password' => 'password'])->assertRedirect('/');
    });

    it('limits sign-in per address (20 a minute), over every username (KSR-19)', function () {
        config(['auth.timebox_duration' => 1]); // only how long a refusal takes
        userWithRole('cashier', [$this->outlet], ['username' => 'kasir1']);
        foreach (range(1, 20) as $n) {
            $this->post('/login', ['username' => "tidakada{$n}", 'password' => 'password'])->assertSessionHasErrors('username');
        }

        $this->post('/login', ['username' => 'kasir1', 'password' => 'password'])->assertStatus(429);
        $this->assertGuest();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->post('/login', ['username' => 'kasir1', 'password' => 'password'])->assertRedirect('/');
        $this->post('/logout');
        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->post('/login', ['username' => 'kasir1', 'password' => 'password'])->assertRedirect('/');
    });

    it('answers a username that is not text as a wrong entry and counts it (KSR-19)', function () {
        foreach (range(1, 5) as $_) {
            $this->post('/login', ['username' => ['kasir1'], 'password' => 'password'])->assertSessionHasErrors('username');
        }
        $this->post('/login', ['username' => ['kasir1'], 'password' => 'password'])->assertStatus(429);
        $this->assertGuest();
    });

    it('refuses an inactive user, telling only someone who knows the password', function () {
        userWithRole('cashier', [$this->outlet], ['username' => 'kasir1', 'is_active' => false]);

        $this->post('/login', ['username' => 'kasir1', 'password' => 'salah'])
            ->assertSessionHasErrors(['username' => 'Username atau kata sandi salah.']);
        $this->post('/login', ['username' => 'kasir1', 'password' => 'password'])
            ->assertSessionHasErrors(['username' => 'Akun nonaktif. Hubungi Owner.']);
        $this->assertGuest();
    });

    it('signs out a deactivated user on the next request', function () {
        $user = userWithRole('cashier', [$this->outlet]);
        $this->actingAs($user)->get('/settings/profile')->assertOk();

        $user->forceFill(['is_active' => false])->save();
        $this->get('/settings/profile')->assertRedirect('/login');
        $this->assertGuest();
    });

    it('logs out and audits it', function () {
        $user = userWithRole('cashier', [$this->outlet]);

        $this->actingAs($user)->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        expect(auditEvents('auth.logout'))->toHaveCount(1);
    });

    it('answers forbidden registration, reset and verification routes with 404', function () {
        foreach (['/register', '/forgot-password', '/reset-password/abc', '/email/verify', '/settings/appearance'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/register')->assertNotFound();
    });
});

describe('FT-AUTH-02', function () {
    it('forces the temporary password to be replaced before any other page', function () {
        $user = userWithRole('cashier', [$this->outlet], ['must_change_password' => true]);

        $this->actingAs($user)->get('/settings/profile')->assertRedirect('/password/required');
        $this->get('/admin/users')->assertRedirect('/password/required');
        $this->get('/password/required')->assertOk()->assertInertia(fn ($p) => $p->component('auth/required-password'));

        $this->put('/password/required', ['password' => 'password', 'password_confirmation' => 'password'])
            ->assertSessionHasErrors('password');
        $this->put('/password/required', ['password' => 'rahasia-baru-1', 'password_confirmation' => 'rahasia-baru-1'])
            ->assertRedirect('/');

        expect($user->fresh()->must_change_password)->toBeFalse();
        expect(auditEvents('auth.password_changed'))->toHaveCount(1);
        $this->get('/settings/profile')->assertOk();

        $this->put('/password/required', ['password' => 'rahasia-baru-2', 'password_confirmation' => 'rahasia-baru-2'])
            ->assertForbidden();
        expect(Hash::check('rahasia-baru-1', $user->fresh()->password))->toBeTrue();
    });

    it('accepts the required password form only while a temporary password must be replaced (NEW-01)', function () {
        $user = userWithRole('owner', [], ['password' => 'rahasia-lama-1']);

        $this->actingAs($user)->put('/password/required', ['password' => 'rahasia-baru-1', 'password_confirmation' => 'rahasia-baru-1'])
            ->assertForbidden();

        $user->refresh();
        expect(Hash::check('rahasia-lama-1', $user->password))->toBeTrue();
        expect(auditEvents('auth.password_changed'))->toHaveCount(0);
    });

    it('changes the profile name with the loaded version and refuses a stale one', function () {
        $user = userWithRole('cashier', [$this->outlet], ['name' => 'Nama Lama']);
        $other = userWithRole('owner', [], ['name' => 'Rina Pemilik']);

        $this->actingAs($user)->get('/settings/profile')
            ->assertInertia(fn ($p) => $p->component('settings/profile')->where('profile.version', 1)->where('profile.username', $user->username));
        $this->patch('/settings/profile', ['name' => '  Nama Baru ', 'version' => 1])->assertRedirect();
        expect($user->fresh())->name->toBe('Nama Baru')->version->toBe(2);

        $user->fresh()->forceFill(['updated_by' => $other->id])->save();
        $this->from('/settings/profile')->patch('/settings/profile', ['name' => 'Lagi', 'version' => 1])
            ->assertSessionHasErrors(['form' => 'Data ini baru diubah oleh Rina Pemilik. Muat ulang lalu terapkan lagi.']);
        expect($user->fresh()->name)->toBe('Nama Baru');
    });

    it('changes the password, ends the other sessions and keeps this one', function () {
        $user = userWithRole('cashier', [$this->outlet]);
        fakeSession($user, 'other-device');

        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'password', 'password' => 'rahasia-baru-2', 'password_confirmation' => 'rahasia-baru-2',
        ])->assertSessionHasNoErrors()->assertRedirect();

        expect(DB::table('sessions')->where('id', 'other-device')->exists())->toBeFalse();
        expect(auditEvents('auth.password_changed'))->toHaveCount(1);
        $this->get('/settings/profile')->assertOk();
    });

    it('rejects a wrong current password', function () {
        $user = userWithRole('cashier', [$this->outlet]);

        $this->actingAs($user)->put('/settings/password', [
            'current_password' => 'keliru', 'password' => 'rahasia-baru-2', 'password_confirmation' => 'rahasia-baru-2',
        ])->assertSessionHasErrors('current_password');
    });

    it('ends all sessions of a user whose password an owner resets', function () {
        $owner = userWithRole('owner');
        $user = userWithRole('cashier', [$this->outlet]);
        fakeSession($user, 'counter-1');

        $this->actingAs($owner)->post("/admin/users/{$user->id}/reset-password")->assertRedirect();

        expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
        expect($user->fresh()->must_change_password)->toBeTrue();
    });
});

describe('FT-AUTH-03', function () {
    it('asks for the password before the security page', function () {
        $admin = userWithRole('admin', [$this->outlet]);

        $this->actingAs($admin)->get('/settings/two-factor')->assertRedirect('/user/confirm-password');
        $this->post('/user/confirm-password', ['password' => 'keliru'])->assertSessionHasErrors('password');
        $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect();
        $this->get('/settings/two-factor')->assertOk()
            ->assertInertia(fn ($p) => $p->component('settings/two-factor')->where('enabled', false)->where('pending', false));
    });

    it('limits password confirmation per user (5 a minute) and per address (20 a minute) (KASIR-NEW-07)', function () {
        $admin = userWithRole('admin', [$this->outlet]);

        $this->actingAs($admin);
        foreach (range(1, 5) as $try) {
            $this->post('/user/confirm-password', ['password' => 'keliru'])->assertSessionHasErrors('password');
        }
        $this->post('/user/confirm-password', ['password' => 'password'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect();

        // Per address: 20 tries from one address, spread over accounts, then every account there waits.
        $this->travel(61)->seconds();
        foreach (range(1, 5) as $n) {
            $user = userWithRole('admin', [$this->outlet]);
            foreach (range(1, 4) as $try) {
                $this->actingAs($user)->post('/user/confirm-password', ['password' => 'keliru'])->assertSessionHasErrors('password');
            }
        }
        $fresh = userWithRole('admin', [$this->outlet]);
        $this->actingAs($fresh)->post('/user/confirm-password', ['password' => 'password'])->assertStatus(429);
        $this->actingAs($fresh)->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])
            ->post('/user/confirm-password', ['password' => 'password'])->assertRedirect();
    });

    it('enables, confirms, challenges at sign-in, accepts a recovery code and disables 2FA', function () {
        $owner = userWithRole('owner', [], ['username' => 'owner1']);
        $google = app(Google2FA::class);

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/user/two-factor-authentication')->assertRedirect();
        $owner->refresh();
        expect($owner->two_factor_secret)->not->toBeNull()->and($owner->two_factor_confirmed_at)->toBeNull();

        $this->getJson('/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg', 'url']);
        $this->post('/user/confirmed-two-factor-authentication', ['code' => '000000'])
            ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', 'code');
        $secret = decrypt($owner->two_factor_secret);
        $this->post('/user/confirmed-two-factor-authentication', ['code' => $google->getCurrentOtp($secret)])->assertRedirect();
        expect($owner->fresh()->two_factor_confirmed_at)->not->toBeNull();

        $codes = $this->getJson('/user/two-factor-recovery-codes')->assertOk()->json();
        expect($codes)->toHaveCount(8);

        $this->post('/logout');
        $this->post('/login', ['username' => 'owner1', 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/two-factor-challenge', ['recovery_code' => $codes[0]])->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);

        $this->withSession(['auth.password_confirmed_at' => time()])->delete('/user/two-factor-authentication')->assertRedirect();
        expect($owner->fresh()->two_factor_secret)->toBeNull();
        expect(auditEvents('auth.two_factor_changed')->pluck('data.change')->all())
            ->toContain('enabled', 'confirmed', 'disabled');
    });
});

describe('FT-AUTH-04 Owner two-step verification (D-10, KASIR_OWNER_2FA)', function () {
    beforeEach(fn () => config(['kasir.flags.KASIR_OWNER_2FA' => 'on']));

    it('keeps an Owner without 2FA on Keamanan until it is turned on, and lets them sign out', function () {
        $owner = userWithRole('owner', [], ['username' => 'owner1']);
        $google = app(Google2FA::class);

        $this->actingAs($owner);
        foreach (['/dashboard', '/products', '/settings/profile', '/admin/users'] as $page) {
            $this->get($page)->assertRedirect('/settings/two-factor');
        }
        $this->getJson('/products')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonPath('error.message', 'Owner wajib memakai verifikasi dua langkah. Aktifkan di halaman Keamanan.');
        $this->post('/products/quick', [])->assertRedirect()->assertSessionHasErrors('form');
        // Keamanan still asks for the password first, then shows that 2FA is required.
        $this->get('/settings/two-factor')->assertRedirect('/user/confirm-password');
        $this->post('/user/confirm-password', ['password' => 'password'])->assertRedirect();
        $this->get('/settings/two-factor')->assertOk()
            ->assertInertia(fn ($p) => $p->component('settings/two-factor')->where('enabled', false)->where('required', true)->where('twoFactorRequired', true));

        // Turning it on is allowed all the way; then every page opens.
        $this->post('/user/two-factor-authentication')->assertRedirect();
        $this->getJson('/user/two-factor-qr-code')->assertOk();
        $secret = decrypt($owner->fresh()->two_factor_secret);
        $this->get('/dashboard')->assertRedirect('/settings/two-factor');
        $this->post('/user/confirmed-two-factor-authentication', ['code' => $google->getCurrentOtp($secret)])->assertRedirect();
        $this->getJson('/user/two-factor-recovery-codes')->assertOk();
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('twoFactorRequired', false));

        $this->post('/logout')->assertRedirect();
        $this->assertGuest();
    });

    it('refuses to turn an Owner\'s 2FA off', function () {
        $owner = userWithRole('owner', [], ['username' => 'owner1']);
        $owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_recovery_codes' => encrypt(json_encode(['a'])), 'two_factor_confirmed_at' => now()])->save();

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->deleteJson('/user/two-factor-authentication')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->from('/settings/two-factor')->delete('/user/two-factor-authentication')->assertRedirect('/settings/two-factor')->assertSessionHasErrors('form');
        expect($owner->fresh()->two_factor_confirmed_at)->not->toBeNull()
            ->and(auditEvents('auth.two_factor_changed'))->toHaveCount(0);
        $this->get('/settings/two-factor')->assertInertia(fn ($p) => $p->where('enabled', true)->where('required', true));
        $this->get('/dashboard')->assertOk();
    });

    it('leaves 2FA optional for other roles and for the Owner when the flag is off', function () {
        $admin = userWithRole('admin', [$this->outlet]);
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('twoFactorRequired', false));
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/settings/two-factor')
            ->assertInertia(fn ($p) => $p->where('required', false)->where('twoFactorRequired', false));

        config(['kasir.flags.KASIR_OWNER_2FA' => 'off']);
        $owner = userWithRole('owner');
        $this->actingAs($owner)->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('twoFactorRequired', false));
        $this->withSession(['auth.password_confirmed_at' => time()])->get('/settings/two-factor')
            ->assertInertia(fn ($p) => $p->where('required', false)->where('twoFactorRequired', false));
    });
});
