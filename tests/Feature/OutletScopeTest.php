<?php

use App\Models\User;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\PreviewSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * FT-ACL-02 R1 across outlets (KASIR-GAP-022): one dataset (the preview data of LTS1 at a fixed time) and the
 * Admin Operasional and Kasir of another outlet. Every contract route that names an outlet-owned record (a shift,
 * a sale or return number, a stock document, a stock count and its lines, a checkout key) answers them 404 when
 * their role may use the route and 403 when it may not, for each kind of record and state the dataset holds, and
 * none of those requests changes a row anywhere.
 */

/** The outlet-owned route parameters. */
const R1_PARAMS = ['shift', 'number', 'count', 'line', 'clientUuid'];

/** A digest of every table but the session and cache ones: any write shows. */
function r1Snapshot(): array
{
    $tables = DB::table('pg_tables')->where('schemaname', 'public')
        ->whereNotIn('tablename', ['sessions', 'cache', 'cache_locks', 'migrations'])->orderBy('tablename')->pluck('tablename');

    return $tables->mapWithKeys(fn (string $t) => [$t => DB::selectOne("SELECT count(*) AS n, md5(coalesce(string_agg(t::text, '|' ORDER BY t::text), '')) AS h FROM \"{$t}\" t")])
        ->map(fn ($r) => "{$r->n}:{$r->h}")->all();
}

describe('FT-ACL-02 R1 across outlets (KASIR-GAP-022)', function () {
    it('answers another outlet\'s Admin Operasional and Kasir 404 or 403 on every outlet-owned record, and changes nothing', function () {
        $this->withoutVite();
        Storage::fake('local');
        config(['kasir.showcase_days' => 7, 'kasir.flags.KASIR_DISCOUNT' => 'on']);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 15:30:00', 'Asia/Jakarta'));
        $this->seed(PreviewSeeder::class);
        DB::statement('ANALYZE');

        $a = DB::table('outlets')->where('code', 'LTS1')->value('id');
        $b = DB::table('outlets')->where('code', 'LTS2')->value('id');
        $admin = userWithRole('admin', [$b], ['username' => 'admin_b']);
        $cashier = userWithRole('cashier', [$b], ['username' => 'kasir_b']);
        // Kasir B works a shift of its own, so a refusal is never "open a shift first".
        $this->actingAs($cashier)->post('/shifts', ['opening_float' => 100_000, 'client_uuid' => (string) Str::uuid()])->assertRedirect();

        // Every kind of record of outlet A, in every state the dataset holds.
        $shifts = DB::table('shifts')->where('outlet_id', $a)->selectRaw('min(id) AS id')->groupBy('status')->pluck('id')->all();
        $sales = DB::table('sales')->where('outlet_id', $a)->selectRaw('min(number) AS number')->groupBy('status')->pluck('number')->all();
        $returns = DB::table('sale_returns')->where('outlet_id', $a)->orderBy('id')->limit(1)->pluck('number')->all();
        $documents = DB::table('stock_documents')->where('outlet_id', $a)->where('type', '!=', 'SO')->selectRaw('min(number) AS number')->groupBy('type', 'status')->pluck('number')->all();
        $counts = DB::table('stock_documents')->where('outlet_id', $a)->where('type', 'SO')->selectRaw('min(id) AS id')->groupBy('status')->pluck('id')->all();
        $line = DB::table('stock_count_lines')->whereIn('stock_document_id', $counts)->orderBy('id')->value('id');
        $checkout = DB::table('idempotency_keys')->where('action', 'pos.checkout')->where('outlet_id', $a)->value('key');
        expect(count($shifts))->toBeGreaterThanOrEqual(2)->and(count($sales))->toBe(2)->and($returns)->toHaveCount(1)
            ->and(count($documents))->toBeGreaterThanOrEqual(2)->and($counts)->not->toBeEmpty()->and($line)->not->toBeNull()->and($checkout)->not->toBeNull();

        $saleLine = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.number', min($sales))->value('sale_lines.id');
        $product = DB::table('products')->orderBy('id')->value('id');
        $cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
        $bodies = [
            'shifts.cash-movements.store' => ['direction' => 'out', 'amount' => 1_000, 'reason' => 'lainnya', 'note' => 'R1'],
            'shifts.count' => ['counted_cash' => 0],
            'sales.void' => ['reason' => 'lainnya', 'note' => 'R1'],
            'sales.returns.store' => ['lines' => [['sale_line_id' => $saleLine, 'qty_milli' => 1_000, 'restock' => true]], 'reason' => 'lainnya', 'refund_method_id' => $cash],
            'stock.counts.lines.upsert' => ['product_id' => $product, 'counted_qty_milli' => 1_000],
        ];
        $values = ['shift' => $shifts, 'number' => [], 'count' => $counts, 'line' => [$line], 'clientUuid' => [$checkout]];

        $contract = json_decode((string) file_get_contents(base_path('contracts/actions.json')), true)['routes'];
        // Each user's first request remembers its outlet (users.last_outlet_id): done before the snapshot.
        foreach ([$admin, $cashier] as $user) {
            $this->actingAs($user)->get('/settings/profile')->assertOk();
        }
        $before = r1Snapshot();
        $checked = [];
        foreach ($contract as $name => $route) {
            preg_match_all('/\{(\w+)\}/', $route['path'], $m);
            if (array_intersect($m[1], R1_PARAMS) === [] || ! Route::has($name)) {
                continue;
            }
            // The numbers a route takes: returns name a return, stock documents a stock document, sales a sale.
            $numbers = str_starts_with($name, 'returns.') ? $returns : (str_starts_with($name, 'stock.documents.') ? $documents : $sales);
            $sets = [[]];
            foreach ($m[1] as $param) {
                $options = $param === 'number' ? $numbers : $values[$param];
                $sets = array_merge(...array_map(fn ($set) => array_map(fn ($v) => $set + [$param => $v], $options), $sets));
            }
            foreach ($sets as $params) {
                foreach (['admin' => $admin, 'cashier' => $cashier] as $role => $user) {
                    $this->flushSession();
                    $body = ($bodies[$name] ?? []) + ['client_uuid' => (string) Str::uuid()];
                    $response = $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
                        ->json($route['m'], route($name, $params), $route['m'] === 'GET' ? [] : $body);
                    $expected = Permissions::allows($user, $route['perm']) ? 404 : 403;
                    expect($response->getStatusCode())->toBe($expected, "{$role} of LTS2 on {$name} ".json_encode($params).': '.substr((string) $response->getContent(), 0, 300));
                    $checked[$name] = true;
                }
            }
        }

        expect(array_keys($checked))->toHaveCount(21)
            ->and(r1Snapshot())->toBe($before);
    });
});
