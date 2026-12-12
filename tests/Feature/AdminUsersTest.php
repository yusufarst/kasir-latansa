<?php

use App\Models\Outlet;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Commit;
use App\Support\CommitResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * FT-ADMIN-01 (users), FT-IDEM-01 and FT-EDIT-01 (the user parts), and the approval PIN of SCR-PIN.
 */

beforeEach(function () {
    $this->lts1 = Outlet::factory()->create(['code' => 'LTS1']);
    $this->lts2 = Outlet::factory()->create(['code' => 'LTS2']);
    $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik', 'username' => 'owner1']);
});

function newUserPayload(array $overrides = []): array
{
    return $overrides + [
        'name' => 'Sari Kasir',
        'username' => 'Sari.Kasir',
        'role' => 'cashier',
        'outlet_ids' => [],
        'client_uuid' => (string) Str::uuid(),
    ];
}

describe('FT-ADMIN-01', function () {
    it('creates a user with a temporary password shown once', function () {
        $payload = newUserPayload(['outlet_ids' => [$this->lts1->id]]);

        $response = $this->actingAs($this->owner)->post('/admin/users', $payload);
        $user = User::query()->where('username', 'sari.kasir')->firstOrFail();
        $response->assertRedirect("/admin/users/{$user->id}/edit");

        $this->get("/admin/users/{$user->id}/edit")->assertInertia(fn ($p) => $p
            ->component('admin/users/form')
            ->where('user.username', 'sari.kasir')
            ->where('user.outletIds', [$this->lts1->id])
            ->hasFlash('temporaryPassword.username', 'sari.kasir')
            ->hasFlash('temporaryPassword.password'));
        $this->get("/admin/users/{$user->id}/edit")->assertInertia(fn ($p) => $p->missingFlash('temporaryPassword'));

        expect($user)->must_change_password->toBeTrue()->is_active->toBeTrue()->role->toBe('cashier');
        $audit = auditEvents('user.created')->first();
        expect($audit->data)->toEqual(['role' => 'cashier', 'outlets' => ['LTS1']])
            ->and($audit->user_id)->toBe($this->owner->id)
            ->and(json_encode($audit->data))->not->toContain('password');
    });

    it('validates the form with field messages', function () {
        userWithRole('cashier', [$this->lts1], ['username' => 'dipakai']);
        $this->actingAs($this->owner)->from('/admin/users/create');

        $this->post('/admin/users', newUserPayload(['username' => 'DIPAKAI', 'outlet_ids' => [$this->lts1->id]]))
            ->assertSessionHasErrors(['username' => 'Username sudah dipakai.']);
        $this->post('/admin/users', newUserPayload(['username' => 'a b', 'outlet_ids' => [$this->lts1->id]]))
            ->assertSessionHasErrors('username');
        $this->post('/admin/users', newUserPayload(['outlet_ids' => []]))
            ->assertSessionHasErrors(['outlet_ids' => 'Pilih minimal satu outlet.']);
        $this->post('/admin/users', newUserPayload(['role' => 'manager', 'outlet_ids' => [$this->lts1->id]]))
            ->assertSessionHasErrors('role');
        $this->post('/admin/users', newUserPayload(['name' => '   ', 'outlet_ids' => [$this->lts1->id]]))
            ->assertSessionHasErrors('name');
        expect(User::query()->count())->toBe(2);
    });

    it('creates an owner without outlets, since an owner sees all of them (R1)', function () {
        $this->actingAs($this->owner)->post('/admin/users', newUserPayload(['username' => 'owner2', 'role' => 'owner', 'outlet_ids' => [$this->lts1->id]]))
            ->assertSessionHasNoErrors();
        $owner2 = User::query()->where('username', 'owner2')->firstOrFail();
        expect($owner2->outlets()->count())->toBe(0)
            ->and($owner2->accessibleOutlets()->pluck('code')->sort()->values()->all())->toBe(['LTS1', 'LTS2']);
    });

    it('lists and filters users', function () {
        userWithRole('admin', [$this->lts1], ['username' => 'admin_nopin', 'pin_hash' => null]);
        userWithRole('admin', [$this->lts1], ['username' => 'admin_pin', 'pin_hash' => Hash::make('482916')]);
        userWithRole('cashier', [$this->lts2], ['username' => 'kasir_off', 'is_active' => false]);

        $this->actingAs($this->owner)->get('/admin/users')->assertInertia(fn ($p) => $p
            ->component('admin/users/index')->where('users.total', 4)->where('users.from', 1));
        $this->get('/admin/users?role=admin')->assertInertia(fn ($p) => $p->where('users.total', 2));
        $this->get('/admin/users?status=inactive')->assertInertia(fn ($p) => $p
            ->where('users.total', 1)->where('users.data.0.username', 'kasir_off')->where('users.data.0.outlets', ['LTS2']));
        $this->get('/admin/users?nopin=1')->assertInertia(fn ($p) => $p
            ->where('users.data', fn ($rows) => collect($rows)->pluck('username')->sort()->values()->all() === ['admin_nopin', 'owner1']));
    });

    it('shows the PIN state of each approving role, set or not, and none for a cashier (REV-09)', function () {
        userWithRole('admin', [$this->lts1], ['username' => 'admin_nopin', 'pin_hash' => null]);
        userWithRole('admin', [$this->lts1], ['username' => 'admin_pin', 'pin_hash' => Hash::make('482916')]);
        userWithRole('cashier', [$this->lts1], ['username' => 'kasir1']);

        $rows = collect($this->actingAs($this->owner)->get('/admin/users')->viewData('page')['props']['users']['data'])->keyBy('username');
        expect($rows['admin_pin'])->toMatchArray(['needsPin' => true, 'hasPin' => true])
            ->and($rows['admin_nopin'])->toMatchArray(['needsPin' => true, 'hasPin' => false])
            ->and($rows['kasir1'])->toMatchArray(['needsPin' => false, 'hasPin' => false]);
    });

    it('changes role and outlets, ends that user sessions and audits the change', function () {
        $user = userWithRole('cashier', [$this->lts1], ['username' => 'kasir1']);
        DB::table('sessions')->insert(['id' => 'counter', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($this->owner)->put("/admin/users/{$user->id}", [
            'name' => $user->name, 'role' => 'admin', 'outlet_ids' => [$this->lts2->id], 'version' => $user->version,
        ])->assertRedirect("/admin/users/{$user->id}/edit");

        expect($user->fresh())->role->toBe('admin')->version->toBe($user->version + 1)->updated_by->toBe($this->owner->id);
        expect($user->fresh()->outlets()->pluck('code')->all())->toBe(['LTS2']);
        expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
        expect(auditEvents('user.updated')->first()->data)->toEqual([
            'role' => ['cashier', 'admin'], 'outlets' => [['LTS1'], ['LTS2']],
        ]);
    });

    it('keeps sessions when only the name changes', function () {
        $user = userWithRole('cashier', [$this->lts1]);
        DB::table('sessions')->insert(['id' => 'counter', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($this->owner)->put("/admin/users/{$user->id}", [
            'name' => 'Nama Lain', 'role' => 'cashier', 'outlet_ids' => [$this->lts1->id], 'version' => $user->version,
        ])->assertSessionHasNoErrors();
        expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeTrue();
    });

    it('resets a password once, forcing a change and ending sessions', function () {
        $user = userWithRole('cashier', [$this->lts1], ['username' => 'kasir1']);
        $old = $user->password;

        $this->actingAs($this->owner)->post("/admin/users/{$user->id}/reset-password")->assertRedirect("/admin/users/{$user->id}/edit");
        $this->get("/admin/users/{$user->id}/edit")->assertInertia(fn ($p) => $p->hasFlash('temporaryPassword.username', 'kasir1'));

        expect($user->fresh())->must_change_password->toBeTrue()->password->not->toBe($old);
        expect(auditEvents('user.password_reset'))->toHaveCount(1);
        $this->post('/logout');
        $this->post('/login', ['username' => 'kasir1', 'password' => 'password'])->assertSessionHasErrors('username');
    });

    it('deactivates and reactivates a user', function () {
        $user = userWithRole('cashier', [$this->lts1]);
        DB::table('sessions')->insert(['id' => 'counter', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($this->owner)->post("/admin/users/{$user->id}/toggle")->assertRedirect();
        expect($user->fresh()->is_active)->toBeFalse();
        expect(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();

        $this->post("/admin/users/{$user->id}/toggle")->assertRedirect();
        expect($user->fresh()->is_active)->toBeTrue();
        expect(auditEvents('user.deactivated'))->toHaveCount(1);
        expect(auditEvents('user.activated'))->toHaveCount(1);
    });

    it('answers an unknown user with 404', function () {
        $this->actingAs($this->owner)->get('/admin/users/99999/edit')->assertNotFound();
    });
});

describe('FT-IDEM-01', function () {
    it('replays a repeated create without a second user or a second password', function () {
        $payload = newUserPayload(['outlet_ids' => [$this->lts1->id]]);
        $this->actingAs($this->owner);

        $this->post('/admin/users', $payload)->assertRedirect();
        $id = User::query()->where('username', 'sari.kasir')->value('id');
        $this->get("/admin/users/{$id}/edit");

        $this->post('/admin/users', $payload)->assertRedirect("/admin/users/{$id}/edit");
        $this->get("/admin/users/{$id}/edit")->assertInertia(fn ($p) => $p
            ->missingFlash('temporaryPassword')->hasFlash('toast.type', 'info'));

        expect(User::query()->where('username', 'sari.kasir')->count())->toBe(1);
        expect(auditEvents('user.created'))->toHaveCount(1);
        $stored = DB::table('idempotency_keys')->where('key', $payload['client_uuid'])->first();
        expect($stored->response)->not->toContain('password')->and($stored->result_type)->toBe('user');
    });

    it('refuses a key reused for different data', function () {
        $payload = newUserPayload(['outlet_ids' => [$this->lts1->id]]);
        $this->actingAs($this->owner)->post('/admin/users', $payload);

        $this->from('/admin/users/create')->post('/admin/users', ['username' => 'lain'] + $payload)
            ->assertSessionHasErrors(['form' => 'Permintaan ini sudah dipakai untuk data lain. Muat ulang halaman.']);
        $this->postJson('/admin/users', ['username' => 'lain2'] + $payload)
            ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(User::query()->count())->toBe(2);
    });

    it('refuses a key used by another user or another action', function () {
        $uuid = (string) Str::uuid();
        $other = userWithRole('owner', [], ['username' => 'owner2']);
        $work = fn () => new CommitResult(['ok' => true], 'test', 1);

        Commit::run($this->owner, 'test.one', $uuid, ['a' => 1], $work);
        expect(Commit::run($this->owner, 'test.one', $uuid, ['a' => 1], $work)->replayed)->toBeTrue();
        expect(fn () => Commit::run($other, 'test.one', $uuid, ['a' => 1], $work))->toThrow(ApiError::class);
        expect(fn () => Commit::run($this->owner, 'test.two', $uuid, ['a' => 1], $work))->toThrow(ApiError::class);
    });

    it('stores nothing when the work fails', function () {
        $uuid = (string) Str::uuid();
        expect(fn () => Commit::run($this->owner, 'test.fail', $uuid, [], function () {
            Audit::record('test.event');
            throw new RuntimeException('boom');
        }))->toThrow(RuntimeException::class);

        expect(DB::table('idempotency_keys')->where('key', $uuid)->exists())->toBeFalse();
        expect(auditEvents('test.event'))->toHaveCount(0);
    });
});

describe('FT-EDIT-01', function () {
    it('refuses a stale user edit, naming who changed it, and writes nothing', function () {
        $user = userWithRole('cashier', [$this->lts1], ['name' => 'Asli']);
        $loaded = $user->version;
        $this->actingAs($this->owner)->put("/admin/users/{$user->id}", [
            'name' => 'Pertama', 'role' => 'cashier', 'outlet_ids' => [$this->lts1->id], 'version' => $loaded,
        ])->assertSessionHasNoErrors();

        $this->from("/admin/users/{$user->id}/edit")->put("/admin/users/{$user->id}", [
            'name' => 'Kedua', 'role' => 'admin', 'outlet_ids' => [$this->lts1->id], 'version' => $loaded,
        ])->assertSessionHasErrors(['form' => 'Data ini baru diubah oleh Rina Pemilik. Muat ulang lalu terapkan lagi.']);

        expect($user->fresh())->name->toBe('Pertama')->role->toBe('cashier');
    });

    it('bumps the version on reset and toggle so an open form goes stale', function () {
        $user = userWithRole('cashier', [$this->lts1]);
        $loaded = $user->version;
        $this->actingAs($this->owner)->post("/admin/users/{$user->id}/reset-password");

        $this->put("/admin/users/{$user->id}", ['name' => 'X', 'role' => 'cashier', 'outlet_ids' => [$this->lts1->id], 'version' => $loaded])
            ->assertSessionHasErrors('form');
    });
});

describe('SCR-PIN', function () {
    it('sets an approval PIN after the password and rejects weak or mismatched PINs', function () {
        $admin = userWithRole('admin', [$this->lts1], ['pin_hash' => null, 'pin_failed_attempts' => 3]);
        $this->actingAs($admin)->get('/settings/pin')->assertInertia(fn ($p) => $p->component('settings/pin')->where('hasPin', false));
        $this->from('/settings/pin');

        $this->put('/settings/pin', ['current_password' => 'keliru', 'pin' => '482916', 'pin_confirmation' => '482916'])
            ->assertSessionHasErrors('current_password');
        $this->put('/settings/pin', ['current_password' => 'password', 'pin' => '123456', 'pin_confirmation' => '123456'])
            ->assertSessionHasErrors(['pin' => 'PIN ini terlalu mudah ditebak. Pilih angka lain.']);
        $this->put('/settings/pin', ['current_password' => 'password', 'pin' => '4829', 'pin_confirmation' => '4829'])
            ->assertSessionHasErrors(['pin' => 'PIN harus 6 angka.']);
        $this->put('/settings/pin', ['current_password' => 'password', 'pin' => '482916', 'pin_confirmation' => '482917'])
            ->assertSessionHasErrors('pin');

        $this->put('/settings/pin', ['current_password' => 'password', 'pin' => '482916', 'pin_confirmation' => '482916'])
            ->assertSessionHasNoErrors();
        $admin->refresh();
        expect(Hash::check('482916', $admin->pin_hash))->toBeTrue()->and($admin->pin_failed_attempts)->toBe(0);
        expect(auditEvents('user.pin_changed'))->toHaveCount(1);
        expect(json_encode(auditEvents('user.pin_changed')->first()->data))->not->toContain('482916');
    });

    it('never flashes a PIN or a password back into the session when validation fails (KASIR-DEF-010)', function () {
        $admin = userWithRole('admin', [$this->lts1], ['pin_hash' => null]);
        $this->actingAs($admin)->from('/settings/pin')
            ->put('/settings/pin', ['current_password' => 'password', 'pin' => '482916', 'pin_confirmation' => '482917'])
            ->assertSessionHasErrors('pin');
        $old = (array) session('_old_input', []);
        expect($old)->not->toHaveKeys(['pin', 'pin_confirmation', 'current_password'])
            ->and(json_encode(session()->all()))->not->toContain('482916')->not->toContain('482917');

        // The approval dialog's PIN, a refused grant (BR-25).
        $this->from('/pos')->post('/approvals', ['action' => 'sales.void', 'approver_id' => $admin->id, 'pin' => '935172'])->assertSessionHasErrors();
        expect(json_encode(session()->all()))->not->toContain('935172');

        // Whatever is flashed (a temporary password, shown once) is encrypted in the session store by default.
        expect(config('session.encrypt'))->toBeTrue();
    });

    it('refuses the PIN page to a cashier', function () {
        $this->actingAs(userWithRole('cashier', [$this->lts1]))->get('/settings/pin')->assertForbidden();
    });
});
