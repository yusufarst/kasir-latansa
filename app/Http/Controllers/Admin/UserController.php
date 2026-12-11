<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Models\Outlet;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\OptimisticLock;
use App\Support\Sessions;
use App\Support\TemporaryPassword;
use App\Support\Tx;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-USERS and SCR-USER-FORM (USR-*): Owner-only account management (R2). R3: nobody demotes,
 * deactivates, resets or removes outlets from their own account, and one active owner always exists.
 * Role or outlet changes, resets and deactivation end that user's sessions (BR-24).
 */
class UserController
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'role' => ['nullable', Rule::in(array_column(Role::cases(), 'value'))],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'nopin' => ['nullable', 'boolean'],
        ]);

        $users = User::query()
            ->with('outlets:id,code')
            ->when($filters['role'] ?? null, fn ($q, $role) => $q->where('role', $role))
            ->when(($filters['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->when($request->boolean('nopin'), fn ($q) => $q->whereIn('role', ['owner', 'admin'])->whereNull('pin_hash'))
            ->orderByDesc('is_active')->orderBy('name')->orderBy('id')
            ->limit(500)
            ->get();

        return Inertia::render('admin/users/index', [
            'users' => [
                'from' => 1,
                'total' => $users->count(),
                'data' => $users->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'username' => $u->username,
                    'role' => $u->role,
                    'roleLabel' => $u->roleEnum()->label(),
                    'isActive' => $u->is_active,
                    'hasPin' => $u->hasPin(),
                    // The role approves with a PIN (owner, admin); hasPin says whether it is set (REV-09).
                    'needsPin' => in_array($u->role, ['owner', 'admin'], true),
                    'outlets' => $u->isOwner() ? ['Semua outlet'] : $u->outlets->pluck('code')->all(),
                    'lastLoginAt' => $u->last_login_at?->toIso8601String(),
                ])->all(),
            ],
            'filters' => ['role' => $filters['role'] ?? null, 'status' => $filters['status'] ?? null, 'nopin' => $request->boolean('nopin')],
            'roles' => self::roles(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/users/form', ['user' => null, 'outlets' => self::outlets(), 'roles' => self::roles()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['username' => Str::lower(trim((string) $request->input('username')))]);
        $data = $request->validate($this->rules() + [
            'username' => ['required', 'string', 'regex:/^[a-z0-9._-]{3,30}$/'],
            'client_uuid' => ['required', 'uuid'],
        ], $this->messages());
        $outletIds = $data['role'] === Role::Owner->value ? [] : array_values(array_unique(array_map('intval', $data['outlet_ids'] ?? [])));
        sort($outletIds);
        $owner = $request->user();
        // Hashing is slow on purpose: done before the transaction, never while holding locks.
        $plain = TemporaryPassword::generate();
        $hash = Hash::make($plain);

        try {
            $result = Commit::run($owner, 'admin.users.store', $data['client_uuid'], [
                'name' => trim($data['name']), 'username' => $data['username'], 'role' => $data['role'], 'outlet_ids' => $outletIds,
            ], fn () => $this->createUser($data, $outletIds, $owner, $hash));
        } catch (UniqueConstraintViolationException) {
            // Two creates of one username with different keys: the unique index decides.
            throw ValidationException::withMessages(['username' => 'Username sudah dipakai.']);
        }

        if ($result->replayed) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'Pengguna ini sudah tersimpan sebelumnya. Kata sandi sementara hanya tampil sekali; pakai Reset kata sandi bila belum tercatat.']);
        } else {
            Inertia::flash('temporaryPassword', ['username' => $data['username'], 'password' => $plain]);
        }

        return redirect()->route('admin.users.edit', $result->resultId);
    }

    /** @param  list<int>  $outletIds */
    private function createUser(array $data, array $outletIds, User $owner, string $hash): CommitResult
    {
        // Checked after the key claim, so a resubmission after a lost response replays instead of
        // failing as a taken username; the unique index still decides a race of different keys.
        if (User::query()->where('username', $data['username'])->exists()) {
            throw ValidationException::withMessages(['username' => 'Username sudah dipakai.']);
        }
        $user = User::query()->create([
            'name' => trim($data['name']),
            'username' => $data['username'],
            'role' => $data['role'],
            'password' => $hash,
            'is_active' => true,
            'must_change_password' => true,
        ]);
        $user->forceFill(['updated_by' => $owner->id])->saveQuietly();
        $user->outlets()->sync($outletIds);
        Audit::record('user.created', $user, [
            'role' => $user->role,
            'outlets' => Outlet::query()->whereIn('id', $outletIds)->orderBy('code')->pluck('code')->all(),
        ], $user->username);

        // The replay response never carries the password (docs/03 §6; shown once).
        return new CommitResult(['user_id' => $user->id], 'user', $user->id);
    }

    public function edit(Request $request, User $user): Response
    {
        $user->load('outlets:id');

        return Inertia::render('admin/users/form', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'username' => $user->username,
                'role' => $user->role,
                'outletIds' => $user->outlets->pluck('id')->all(),
                'isActive' => $user->is_active,
                'hasPin' => $user->hasPin(),
                'isSelf' => $user->id === $request->user()->id,
                'version' => $user->version,
            ],
            'outlets' => self::outlets(),
            'roles' => self::roles(),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate($this->rules() + ['version' => ['required', 'integer', 'min:1']], $this->messages());
        $actor = $request->user();
        $outletIds = $data['role'] === Role::Owner->value ? [] : array_values(array_unique(array_map('intval', $data['outlet_ids'] ?? [])));
        sort($outletIds);

        $endSessions = Tx::run(function () use ($user, $data, $actor, $outletIds): bool {
            $locked = OptimisticLock::check($user, (int) $data['version']);
            $oldOutlets = $locked->outlets()->orderBy('outlets.id')->pluck('outlets.id')->all();
            $this->guardOwnAccount($locked, $actor, $data['role'], $outletIds, $oldOutlets);
            $this->guardLastOwner($locked, $data['role'] === Role::Owner->value && $locked->is_active, 'role');

            $changes = [];
            if ($locked->name !== trim($data['name'])) {
                $changes['name'] = [$locked->name, trim($data['name'])];
            }
            if ($locked->role !== $data['role']) {
                $changes['role'] = [$locked->role, $data['role']];
            }
            if ($oldOutlets !== $outletIds) {
                $codes = fn (array $ids) => Outlet::query()->whereIn('id', $ids)->orderBy('code')->pluck('code')->all();
                $changes['outlets'] = [$codes($oldOutlets), $codes($outletIds)];
            }

            $locked->forceFill(['name' => trim($data['name']), 'role' => $data['role'], 'updated_by' => $actor->id])->save();
            $locked->outlets()->sync($outletIds);
            if ($changes !== []) {
                Audit::record('user.updated', $locked, $changes, $locked->username);
            }

            return isset($changes['role']) || isset($changes['outlets']);
        });

        if ($endSessions) {
            Sessions::endAll($user->fresh());
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $endSessions ? 'Pengguna disimpan. Sesi pengguna ini diakhiri.' : 'Pengguna disimpan.']);

        return redirect()->route('admin.users.edit', $user);
    }

    public function resetPassword(Request $request, User $user): RedirectResponse
    {
        $this->forbidSelf($request, $user);
        $plain = TemporaryPassword::generate();
        $hash = Hash::make($plain); // outside the transaction: no slow work while holding locks

        Tx::run(function () use ($user, $hash, $request): void {
            $locked = User::query()->whereKey($user->id)->lock('for no key update')->firstOrFail();
            $locked->forceFill([
                'password' => $hash,
                'must_change_password' => true,
                'updated_by' => $request->user()->id,
                'version' => $locked->version + 1,
            ])->save();
            Audit::record('user.password_reset', $locked, [], $locked->username);
        });
        Sessions::endAll($user->fresh());

        Inertia::flash('temporaryPassword', ['username' => $user->username, 'password' => $plain]);

        return redirect()->route('admin.users.edit', $user);
    }

    public function toggle(Request $request, User $user): RedirectResponse
    {
        $this->forbidSelf($request, $user);

        $active = Tx::run(function () use ($user, $request): bool {
            $locked = User::query()->whereKey($user->id)->lock('for no key update')->firstOrFail();
            if ($locked->is_active) {
                $this->guardLastOwner($locked, false, 'form');
            }
            $locked->forceFill([
                'is_active' => ! $locked->is_active,
                'updated_by' => $request->user()->id,
                'version' => $locked->version + 1,
            ])->save();
            Audit::record($locked->is_active ? 'user.activated' : 'user.deactivated', $locked, [], $locked->username);

            return $locked->is_active;
        });
        if (! $active) {
            Sessions::endAll($user->fresh());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $active ? 'Pengguna diaktifkan.' : 'Pengguna dinonaktifkan. Semua sesinya berakhir.']);

        return redirect()->route('admin.users.edit', $user);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80', 'regex:/\S/'],
            'role' => ['required', Rule::in(array_column(Role::cases(), 'value'))],
            'outlet_ids' => ['exclude_if:role,owner', 'required', 'array', 'min:1'],
            'outlet_ids.*' => ['integer', Rule::exists('outlets', 'id')->where('is_active', true)],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'username.regex' => 'Username 3–30 karakter: huruf kecil, angka, titik, minus, atau garis bawah.',
            'username.unique' => 'Username sudah dipakai.',
            'outlet_ids.required' => 'Pilih minimal satu outlet.',
            'outlet_ids.min' => 'Pilih minimal satu outlet.',
        ];
    }

    /** R3 on the editor's own account. */
    private function guardOwnAccount(User $target, User $actor, string $role, array $outletIds, array $oldOutlets): void
    {
        if ($target->id !== $actor->id) {
            return;
        }
        if ($role !== $target->role) {
            throw ValidationException::withMessages(['role' => 'Anda tidak bisa mengubah peran akun sendiri.']);
        }
        if (array_diff($oldOutlets, $outletIds) !== []) {
            throw ValidationException::withMessages(['outlet_ids' => 'Anda tidak bisa melepas outlet dari akun sendiri.']);
        }
    }

    /** R3: at least one active owner always remains. */
    private function guardLastOwner(User $target, bool $staysActiveOwner, string $field): void
    {
        if ($staysActiveOwner || $target->role !== Role::Owner->value || ! $target->is_active) {
            return;
        }
        $others = User::query()->where('role', 'owner')->where('is_active', true)->whereKeyNot($target->id)->lock('for no key update')->pluck('id')->count();
        if ($others === 0) {
            throw ValidationException::withMessages([$field => 'Harus ada minimal satu Owner aktif.']);
        }
    }

    private function forbidSelf(Request $request, User $user): void
    {
        if ($user->id === $request->user()->id) {
            throw new ApiError('FORBIDDEN');
        }
    }

    /** @return list<array{value: string, label: string}> */
    private static function roles(): array
    {
        return array_map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label()], Role::cases());
    }

    /** @return list<array{id: int, code: string, name: string}> */
    private static function outlets(): array
    {
        return Outlet::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])
            ->map(fn (Outlet $o) => ['id' => $o->id, 'code' => $o->code, 'name' => $o->name])->all();
    }
}
