<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\ResolveOutlet;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Permissions;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

/*
 * FT-ACL-01 (grows each slice): every built contract route answers each role by permissions.json;
 * start pages, owner-only permissions and feature flags. FT-ACL-02: R2 and R3.
 */

const OWNER_ONLY = ['users.manage', 'settings.manage', 'audit.view', 'reports.costing', 'stock.receive_cancel'];

beforeEach(function () {
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->users = [
        'owner' => userWithRole('owner'),
        'admin' => userWithRole('admin', [$this->outlet]),
        'cashier' => userWithRole('cashier', [$this->outlet]),
    ];
    $this->target = userWithRole('cashier', [$this->outlet], ['username' => 'target']);
    ReferenceData::install();
    $this->product = Product::factory()->create();
    $this->category = Category::factory()->create();
    $this->payMethod = PaymentMethod::query()->where('kind', 'noncash')->firstOrFail();
    $this->unitRow = Unit::query()->where('code', 'pcs')->firstOrFail();
});

/** Values for route parameters; a slice that adds a parameter adds its value here. */
function aclParams(object $test): array
{
    return [
        'user' => $test->target->id,
        'variant' => 'mark',
        'product' => $test->product->id,
        'category' => $test->category->id,
        'method' => $test->payMethod->id,
        'unit' => $test->unitRow->id,
        'file' => str_repeat('a', 64).'.webp',
        'clientUuid' => '00000000-0000-4000-8000-000000000000',
        'number' => 'LTS1-261205-0001',
        'shift' => 1,
        'count' => 1,
        'line' => 1,
        'run' => '00000000-0000-4000-8000-000000000001', // a backup that does not exist: the Owner passes the gate and meets 404
        'upload' => '00000000-0000-4000-8000-000000000002', // an upload and a recovery request that do not exist: 404 for the Owner
        'index' => 0,
        'request' => '00000000-0000-4000-8000-000000000003',
    ];
}

/** @return list<array{name: string, method: string, path: string, perm: string}> */
function builtPermissionRoutes(): array
{
    $contract = json_decode(file_get_contents(base_path('contracts/actions.json')), true);
    $out = [];
    foreach ($contract['routes'] as $name => $route) {
        if (in_array($route['perm'], ['guest', 'auth', 'public'], true) || ! Route::has($name)) {
            continue;
        }
        $out[] = ['name' => $name, 'method' => $route['m'], 'path' => $route['path'], 'perm' => $route['perm']];
    }

    return $out;
}

describe('FT-ACL-01', function () {
    it('answers every built permission route per role exactly as permissions.json grants', function () {
        $routes = builtPermissionRoutes();
        expect(count($routes))->toBeGreaterThan(5);

        foreach ($routes as $route) {
            $params = array_intersect_key(aclParams($this), array_flip(Route::getRoutes()->getByName($route['name'])->parameterNames()));
            $missing = array_diff(Route::getRoutes()->getByName($route['name'])->parameterNames(), array_keys($params));
            expect($missing)->toBe([], "add a value for {$route['name']} parameters to aclParams()");
            // A signed route (the backup download) is called with a valid signature made for the caller, so only the
            // permission decides between 403 and anything else.
            $signed = in_array('signed:relative', Route::getRoutes()->getByName($route['name'])->gatherMiddleware(), true);

            foreach ($this->users as $role => $user) {
                $this->flushSession();
                $allowed = Permissions::allows($user, $route['perm']);
                $url = $signed
                    ? URL::signedRoute($route['name'], $params + ['u' => $user->id], absolute: false)
                    : route($route['name'], $params);
                $response = $this->actingAs($user)
                    ->withSession(['auth.password_confirmed_at' => time()])
                    ->json($route['method'], $url, []);
                $status = $response->getStatusCode();

                if ($allowed) {
                    expect($status !== 403 && $status < 500)->toBeTrue("{$role} should reach {$route['name']} ({$route['perm']}), got {$status}");
                } else {
                    expect($status)->toBe(403, "{$role} must be refused {$route['name']} ({$route['perm']})");
                    expect($response->json('error.code'))->toBe('FORBIDDEN');
                }
            }
        }
    });

    it('checks sign-in and permission before it looks a record up: a missing id answers like an existing one (KASIR-DEF-011)', function () {
        $bound = 0;
        foreach (builtPermissionRoutes() as $route) {
            $definition = Route::getRoutes()->getByName($route['name']);
            $models = array_map(fn ($p) => $p->getName(), $definition->signatureParameters(['subClass' => Model::class]));
            $models = array_values(array_intersect($models, $definition->parameterNames()));
            if ($models === [] || in_array('signed:relative', $definition->gatherMiddleware(), true)) {
                continue;
            }
            $bound++;
            $params = array_intersect_key(aclParams($this), array_flip($definition->parameterNames()));
            $absent = array_replace($params, array_fill_keys($models, 999999999));

            // A guest is sent to sign in, whether the record exists or not.
            foreach ([$params, $absent] as $values) {
                $this->flushSession();
                auth()->forgetGuards();
                $response = $this->call($route['method'], route($route['name'], $values));
                expect([$response->getStatusCode(), $response->headers->get('Location')])->toBe([302, route('login')], "guest on {$route['name']}");
            }
            foreach ($this->users as $role => $user) {
                if (Permissions::allows($user, $route['perm'])) {
                    continue;
                }
                $this->flushSession();
                $answers = array_map(fn ($values) => $this->actingAs($user)->json($route['method'], route($route['name'], $values), [])->getStatusCode(), [$params, $absent]);
                expect($answers)->toBe([403, 403], "{$role} on {$route['name']}: existing and missing records must both be 403");
            }
        }
        expect($bound)->toBeGreaterThan(5);

        // The priority list keeps Laravel's own order and puts ours between authentication and the throttle, so before binding.
        $priority = app(Router::class)->middlewarePriority;
        $at = fn (string $class) => array_search($class, $priority, true);
        $order = [StartSession::class, AuthenticatesRequests::class,
            EnsureActiveUser::class, EnsurePasswordChanged::class, ResolveOutlet::class,
            RequirePermission::class, SubstituteBindings::class, Authorize::class];
        $positions = array_map($at, $order);
        expect($positions)->not->toContain(false);
        $sorted = $positions;
        sort($sorted);
        expect($positions)->toBe($sorted);
    });

    it('opens each role start page after sign-in, or Akun saya until that page is built', function () {
        foreach ($this->users as $role => $user) {
            $start = Permissions::startRoute($role);
            $expected = Route::has($start) ? route($start) : route('profile.edit');
            $this->actingAs($user)->get('/')->assertRedirect($expected);
        }
    });

    it('keeps owner-only permissions with the owner role alone (R2)', function () {
        foreach (OWNER_ONLY as $permission) {
            expect(Permissions::forRole('owner'))->toContain($permission);
            expect(in_array($permission, Permissions::forRole('admin'), true))->toBeFalse("admin holds {$permission}");
            expect(in_array($permission, Permissions::forRole('cashier'), true))->toBeFalse("cashier holds {$permission}");
        }
        expect(Permissions::contract()['roles'])->toHaveKeys(['owner', 'admin', 'cashier'])->toHaveCount(3);
    });

    it('grants pos.discount and reports.costing to nobody when their flags are off', function () {
        config(['kasir.flags.KASIR_DISCOUNT' => 'off', 'kasir.flags.KASIR_COSTING' => 'off']);
        foreach (['owner', 'admin', 'cashier'] as $role) {
            expect(Permissions::forRole($role))->not->toContain('pos.discount')->not->toContain('reports.costing');
        }

        config(['kasir.flags.KASIR_DISCOUNT' => 'on', 'kasir.flags.KASIR_COSTING' => 'on']);
        expect(Permissions::forRole('owner'))->toContain('pos.discount', 'reports.costing');
    });

    it('shares only the signed-in user permissions with the page', function () {
        $this->actingAs($this->users['cashier'])->get('/settings/profile')
            ->assertInertia(fn ($p) => $p->where('auth.permissions', Permissions::forRole('cashier')));
    });

    it('treats an inactive user as holding no permission', function () {
        $user = $this->users['admin'];
        $user->is_active = false;
        expect(Permissions::forUser($user))->toBe([]);
    });
});

describe('FT-ACL-02', function () {
    it('refuses account management to admin and cashier (R2)', function () {
        foreach (['admin', 'cashier'] as $role) {
            $this->actingAs($this->users[$role]);
            $this->get('/admin/users')->assertForbidden();
            $this->post('/admin/users', ['name' => 'X', 'username' => 'xyz', 'role' => 'owner', 'client_uuid' => fake()->uuid()])->assertForbidden();
            $this->post("/admin/users/{$this->target->id}/reset-password")->assertForbidden();
            $this->post("/admin/users/{$this->target->id}/toggle")->assertForbidden();
        }
        expect(User::query()->where('username', 'xyz')->exists())->toBeFalse();
        expect($this->target->fresh()->is_active)->toBeTrue();
    });

    it('stops an owner demoting, resetting or deactivating their own account (R3)', function () {
        $owner = $this->users['owner'];
        $this->actingAs($owner);

        $this->from("/admin/users/{$owner->id}/edit")->put("/admin/users/{$owner->id}", [
            'name' => $owner->name, 'role' => 'admin', 'outlet_ids' => [$this->outlet->id], 'version' => $owner->version,
        ])->assertSessionHasErrors(['role' => 'Anda tidak bisa mengubah peran akun sendiri.']);
        $this->post("/admin/users/{$owner->id}/reset-password")->assertForbidden();
        $this->post("/admin/users/{$owner->id}/toggle")->assertForbidden();

        expect($owner->fresh())->role->toBe('owner')->is_active->toBeTrue()->must_change_password->toBeFalse();
    });

    it('lets an owner rename their own account', function () {
        $owner = $this->users['owner'];
        $this->actingAs($owner)->put("/admin/users/{$owner->id}", ['name' => 'Pemilik Baru', 'role' => 'owner', 'version' => $owner->version])
            ->assertSessionHasNoErrors();
        expect($owner->fresh()->name)->toBe('Pemilik Baru');
    });

    it('always keeps one active owner', function () {
        $second = userWithRole('owner', [], ['username' => 'owner2']);
        $this->actingAs($this->users['owner'])->post("/admin/users/{$second->id}/toggle")->assertRedirect()->assertSessionHasNoErrors();
        expect($second->fresh()->is_active)->toBeFalse();

        // The remaining owner can neither deactivate nor demote themselves.
        $owner = $this->users['owner']->fresh();
        $this->post("/admin/users/{$owner->id}/toggle")->assertForbidden();
        expect(User::query()->where('role', 'owner')->where('is_active', true)->count())->toBe(1);
    });
});
