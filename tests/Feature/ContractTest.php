<?php

use App\Enums\Permission;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/*
 * FT-CONTRACT-01 (docs/06 §4): the running application equals contracts/actions.json and
 * contracts/permissions.json. The "not yet built" lists only shrink: an entry that is built must be
 * removed from its list, and the release gate (G-05) requires every list to be empty except P2 cuts.
 */

const NOT_YET_BUILT_ROUTES = [
    'two-factor.show', 'dashboard', 'outlet.switch', 'catalog.index', 'catalog.lookup', 'pos.index',
    'pos.checkout', 'pos.checkout.status', 'approvals.store', 'shifts.index', 'shifts.store', 'shifts.show',
    'shifts.print', 'shifts.cash-movements.store', 'shifts.close.edit', 'shifts.count', 'shifts.resume',
    'shifts.close', 'sales.index', 'sales.show', 'sales.receipt', 'sales.void', 'sales.returns.create',
    'sales.returns.store', 'returns.receipt', 'stock.index', 'stock.items.show', 'stock.receive.create',
    'stock.receive.store', 'stock.issue.create', 'stock.issue.store', 'stock.documents.index',
    'stock.documents.show', 'stock.counts.index', 'stock.counts.store', 'stock.counts.show',
    'stock.counts.lines.upsert', 'stock.counts.lines.destroy', 'stock.counts.post', 'stock.counts.cancel',
    'stock.corrections.store', 'products.index', 'products.create', 'products.store', 'products.edit',
    'products.update', 'products.toggle', 'products.photo', 'products.labels', 'products.quick-store',
    'products.import.create', 'products.import.template', 'products.import.preview', 'products.import.store',
    'categories.index', 'categories.store', 'categories.update', 'categories.toggle', 'reports.index',
    'reports.export', 'admin.index', 'admin.outlet.edit', 'admin.outlet.update', 'admin.payment-methods.index',
    'admin.payment-methods.store', 'admin.payment-methods.update', 'admin.payment-methods.toggle',
    'admin.units.index', 'admin.units.store', 'admin.units.update', 'admin.users.index', 'admin.users.create',
    'admin.users.store', 'admin.users.edit', 'admin.users.update', 'admin.users.reset-password',
    'admin.users.toggle', 'admin.audit.index', 'pin.edit', 'pin.update', 'device.test', 'device.test-receipt',
];

const NOT_YET_BUILT_SCREENS = [
    'SCR-HOME', 'SCR-POS', 'SCR-POS-PAY', 'SCR-POS-DISCOUNT', 'SCR-CASHMOVE', 'SCR-QREG', 'SCR-APPROVAL',
    'SCR-SHIFT-CLOSE', 'SCR-SHIFTS', 'SCR-SHIFT', 'SCR-SALES', 'SCR-SALE', 'SCR-RETURN', 'SCR-STOCK',
    'SCR-STOCK-ITEM', 'SCR-RECEIVE', 'SCR-ISSUE', 'SCR-COUNTS', 'SCR-COUNT', 'SCR-DOCS', 'SCR-DOC', 'SCR-PRODUCTS',
    'SCR-PRODUCT-FORM', 'SCR-CATEGORIES', 'SCR-IMPORT', 'SCR-REPORTS', 'SCR-ADMIN', 'SCR-ADMIN-OUTLET',
    'SCR-ADMIN-PAY', 'SCR-ADMIN-UNITS', 'SCR-USERS', 'SCR-USER-FORM', 'SCR-AUDIT', 'SCR-DEVICE', 'SCR-PRINT',
];

const NOT_YET_BUILT_TESTS = [
    'E2E-ADMIN-01', 'E2E-AUTH-01', 'E2E-CMDK-01', 'E2E-DEVICE-01', 'E2E-INV-01', 'E2E-INV-02', 'E2E-OPS-01',
    'E2E-POS-01', 'E2E-POS-02', 'E2E-POS-03', 'E2E-POS-04', 'E2E-POS-05', 'E2E-POS-06', 'E2E-PROD-01',
    'E2E-ROLE-01', 'E2E-RPT-01', 'E2E-SALES-01', 'E2E-SHIFT-01', 'FT-ACL-01', 'FT-ACL-02', 'FT-ADMIN-01',
    'FT-APPR-01', 'FT-AUDIT-01', 'FT-AUTH-01', 'FT-AUTH-02', 'FT-AUTH-03', 'FT-EDIT-01', 'FT-IDEM-01',
    'FT-IMPORT-01', 'FT-INV-01', 'FT-INV-02', 'FT-LIST-01', 'FT-PHOTO-01', 'FT-PROD-01', 'FT-PROD-02', 'FT-RET-01',
    'FT-RET-02', 'FT-RPT-01', 'FT-RPT-02', 'FT-SALE-01', 'FT-SALE-02', 'FT-SALE-03', 'FT-SEARCH-01', 'FT-SHIFT-01',
    'FT-SHIFT-02',
];

function contract(string $file): array
{
    return json_decode((string) file_get_contents(base_path("contracts/$file")), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array{m: string, path: string, perm: string}> */
function registeredRoutes(): array
{
    Artisan::call('route:list', ['--json' => true, '-v' => true]);
    $routes = [];
    foreach (json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR) as $r) {
        $name = $r['name'] ?? ($r['uri'] === 'up' ? 'up' : null);
        expect($name)->not->toBeNull("unnamed route {$r['uri']}");
        $middleware = (array) $r['middleware'];
        $perm = collect($middleware)->first(fn ($m) => str_starts_with($m, 'perm:'));
        $routes[$name] = [
            'm' => Str::before($r['method'], '|'),
            'path' => '/'.ltrim($r['uri'], '/'),
            'perm' => $perm ? Str::after($perm, 'perm:')
                : (in_array('auth', $middleware, true) ? 'auth' : (in_array('guest', $middleware, true) ? 'guest' : 'public')),
        ];
    }

    return $routes;
}

function sourceFiles(string $dir, string $pattern): array
{
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS));

    return collect(iterator_to_array($files))->keys()->filter(fn ($f) => preg_match($pattern, $f))->values()->all();
}

it('registers exactly the contract routes with their method, path and permission', function () {
    $expected = contract('actions.json')['routes'];
    $registered = registeredRoutes();

    foreach ($expected as $name => $route) {
        if (in_array($name, NOT_YET_BUILT_ROUTES, true)) {
            expect(array_key_exists($name, $registered))->toBeFalse("$name is built: remove it from NOT_YET_BUILT_ROUTES");

            continue;
        }
        expect(array_key_exists($name, $registered))->toBeTrue("$name is not registered");
        expect($registered[$name])->toBe(['m' => $route['m'], 'path' => $route['path'], 'perm' => $route['perm']], $name);
    }

    expect(array_diff(array_keys($registered), array_keys($expected)))->toBe([], 'routes missing from the contract');
    expect(array_diff(NOT_YET_BUILT_ROUTES, array_keys($expected)))->toBe([], 'stale NOT_YET_BUILT_ROUTES entries');
});

it('has none of the forbidden routes, by path or by name', function () {
    $forbidden = contract('actions.json')['forbidden_routes'];
    $registered = registeredRoutes();
    $byPath = collect($registered)->map(fn ($r) => $r['m'].' '.$r['path'])->all();

    foreach ($forbidden['paths'] as $path) {
        expect($byPath)->not->toContain($path);
    }
    foreach ($forbidden['names'] as $name) {
        expect($registered)->not->toHaveKey($name);
    }
});

it('names only known permission keys in routes and actions', function () {
    $permissions = contract('permissions.json');
    $known = array_merge(array_keys($permissions['permissions']), array_keys($permissions['pseudo']));
    $actions = contract('actions.json');
    $strings = array_merge(array_column($actions['routes'], 'perm'), array_column($actions['actions'], 'perm'));

    foreach ($strings as $expression) {
        foreach (preg_split('/[|+]/', $expression) as $part) {
            if (str_starts_with($part, 'approval:')) {
                expect(array_key_exists(Str::after($part, 'approval:'), $permissions['approvals']['actions']))
                    ->toBeTrue("unknown approval in '$expression'");
            } else {
                expect(in_array($part, $known, true))->toBeTrue("unknown permission in '$expression'");
            }
        }
    }
});

it('mirrors permissions.json in the Permission enum', function () {
    $keys = array_keys(contract('permissions.json')['permissions']);
    $cases = array_map(fn (Permission $p) => $p->value, Permission::cases());

    expect($cases)->toEqualCanonicalizing($keys);
});

it('throws only error codes from the contract catalog', function () {
    $codes = array_keys(contract('actions.json')['errors']);
    $used = [];
    foreach (sourceFiles('app', '/\.php$/') as $file) {
        preg_match_all('/(?:new ApiError\(|envelope\(|\$code = |=> )\'([A-Z][A-Z_]{2,})\'/', (string) file_get_contents($file), $m);
        $used = array_merge($used, $m[1]);
    }

    expect($used)->not->toBeEmpty();
    expect(array_diff(array_unique($used), $codes))->toBe([]);
});

it('has a page or shell component for every built screen', function () {
    $sources = collect(sourceFiles('resources/js', '/\.tsx$/'))->map(fn ($f) => (string) file_get_contents($f))->implode("\n");

    foreach (contract('actions.json')['screens'] as $screen) {
        $present = (bool) preg_match('/'.preg_quote($screen, '/').'(?![A-Z0-9-])/', $sources);
        if (in_array($screen, NOT_YET_BUILT_SCREENS, true)) {
            expect($present)->toBeFalse("$screen is built: remove it from NOT_YET_BUILT_SCREENS");
        } else {
            expect($present)->toBeTrue("$screen has no component");
        }
    }
});

it('has a test for every test ID named in actions.json', function () {
    $ids = [];
    foreach (contract('actions.json')['actions'] as $action) {
        foreach (preg_split('/[,;]\s*/', $action['test']) as $id) {
            if (trim($id) !== '' && trim($id) !== '-') {
                $ids[] = trim($id);
            }
        }
    }
    $ids = array_unique($ids);

    $tests = collect(sourceFiles('tests', '/\.(php|ts)$/'))
        ->reject(fn ($f) => str_ends_with($f, 'ContractTest.php') || str_ends_with($f, 'contract.test.ts'))
        ->map(fn ($f) => (string) file_get_contents($f))->implode("\n");
    $hardware = (string) file_get_contents(base_path('docs/06-TEST-SECURITY.md')).(string) file_get_contents(base_path('COMMON-STANDARD.md'));

    foreach ($ids as $id) {
        // Hardware checks are manual (docs/06 §6, COMMON-STANDARD §8); they must exist in a checklist table.
        $present = str_starts_with($id, 'HW-')
            ? (bool) preg_match('/\|\s*\*{0,2}'.preg_quote($id, '/').'\b/', $hardware)
            : (bool) preg_match('/[\'"`]'.preg_quote($id, '/').'\b/', $tests);
        if (in_array($id, NOT_YET_BUILT_TESTS, true)) {
            expect($present)->toBeFalse("$id exists: remove it from NOT_YET_BUILT_TESTS");
        } else {
            expect($present)->toBeTrue("$id has no test");
        }
    }
});
