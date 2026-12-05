<?php

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Catalog\ReferenceData;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Database\PostgresConcurrencyErrorDetector;
use App\Support\ErrorRenderer;
use App\Support\Tx;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-TX-01 (docs/03 §5): the transaction helper under real PostgreSQL contention. Deadlocks are retried
 * as whole transactions, timeouts become BUSY, business failures are never retried, edits lock with
 * FOR NO KEY UPDATE, and an injected failure leaves nothing behind.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Dimas Operasional']);
    $this->a = Category::factory()->create(['name' => 'Kertas'])->fresh();
    $this->b = Category::factory()->create(['name' => 'Alat Tulis'])->fresh();
});

/** Locks two rows in the given order with a pause between, so two workers in opposite order deadlock. */
function lockBoth(int $first, int $second, string $tag): Closure
{
    return function () use ($first, $second, $tag): array {
        $attempts = 0;
        try {
            Tx::run(function () use (&$attempts, $first, $second, $tag): void {
                $attempts++;
                DB::select('SELECT id FROM categories WHERE id = ? FOR NO KEY UPDATE', [$first]);
                DB::select('SELECT pg_sleep(0.3)');
                DB::select('SELECT id FROM categories WHERE id = ? FOR NO KEY UPDATE', [$second]);
                DB::update('UPDATE categories SET name = name || ? WHERE id IN (?, ?)', [" $tag", $first, $second]);
            });

            return ['attempts' => $attempts, 'busy' => false];
        } catch (Throwable $e) {
            return ['attempts' => $attempts, 'busy' => ErrorRenderer::isBusy($e), 'state' => PostgresConcurrencyErrorDetector::sqlState($e->getPrevious() ?? $e) ?? PostgresConcurrencyErrorDetector::sqlState($e)];
        }
    };
}

/** A connection outside the workers that holds a row lock until released. */
function holdLock(string $sql): PDO
{
    $pdo = Race::pdo();
    $pdo->beginTransaction();
    $pdo->query($sql);

    return $pdo;
}

describe('FT-TX-01', function () {
    it('retries the whole transaction of a deadlock victim, so both workers commit', function () {
        [$x, $y] = Race::run([lockBoth($this->a->id, $this->b->id, 'x'), lockBoth($this->b->id, $this->a->id, 'y')]);

        expect($x['ok'] && $y['ok'])->toBeTrue(json_encode([$x, $y]))
            ->and($x['value']['busy'] || $y['value']['busy'])->toBeFalse()
            ->and($x['value']['attempts'] + $y['value']['attempts'])->toBe(3); // one victim, retried once
        foreach ([$this->a, $this->b] as $category) {
            expect($category->fresh()->name)->toContain(' x')->toContain(' y');
        }
    });

    it('reports a deadlock that outlives its attempts as BUSY, never as a success', function () {
        config(['kasir.tx_attempts' => 1]);
        [$x, $y] = Race::run([lockBoth($this->a->id, $this->b->id, 'x'), lockBoth($this->b->id, $this->a->id, 'y')]);

        $values = [$x['value'], $y['value']];
        expect(collect($values)->where('busy', true))->toHaveCount(1, json_encode($values))
            ->and(collect($values)->firstWhere('busy', true)['state'])->toBe('40P01')
            ->and(collect($values)->sum('attempts'))->toBe(2);
    });

    it('turns a held lock into BUSY after lock_timeout, keeping the form and writing nothing', function () {
        $product = Product::factory()->create(['name' => 'Pensil 2B', 'unit_id' => DB::table('units')->where('code', 'pcs')->value('id')])->fresh();
        $checkout = holdLock("SELECT id FROM products WHERE id = {$product->id} FOR SHARE"); // as checkout holds it
        $edit = productPayload(['name' => 'Pensil 2B baru', 'version' => $product->version, 'code' => $product->code]);
        unset($edit['client_uuid']);

        $started = microtime(true);
        [$form, $json] = Race::run([
            function () use ($product, $edit) {
                $r = $this->actingAs($this->admin)->from("/products/{$product->id}/edit")->put("/products/{$product->id}", $edit);

                $r->assertRedirect("/products/{$product->id}/edit")->assertSessionHasErrors(['form' => ApiError::message('BUSY')]);

                return 'form kept, BUSY shown';
            },
            fn () => ['status' => ($r = $this->actingAs($this->admin)->putJson("/products/{$product->id}", $edit))->status(), 'code' => json_decode((string) $r->getContent(), true)['error']['code'] ?? null],
        ]);
        $elapsed = microtime(true) - $started;
        $checkout->rollBack();

        // lock_timeout applies to each lock wait: a request queued behind another waits for the
        // tuple lock and then for the holder, so the bound is statement_timeout, not 5 s.
        expect($form['value'])->toBe('form kept, BUSY shown', json_encode([$form, $json]))
            ->and($json['value'])->toBe(['status' => 503, 'code' => 'BUSY'])
            ->and($elapsed)->toBeGreaterThan(4.5)->toBeLessThan(16.0);
        expect($product->fresh()->name)->toBe('Pensil 2B');
    });

    it('lets an edit lock coexist with foreign-key inserts but not with checkout\'s FOR SHARE', function () {
        $product = Product::factory()->create(['name' => 'Spidol', 'unit_id' => DB::table('units')->where('code', 'pcs')->value('id')])->fresh();
        $edit = holdLock("SELECT id FROM products WHERE id = {$product->id} FOR NO KEY UPDATE");

        [$fk, $share] = Race::run([
            function () use ($product) {
                $t = microtime(true);
                Tx::run(fn () => DB::table('product_barcodes')->insert(['product_id' => $product->id, 'code' => '8991234500055', 'created_by' => $this->admin->id, 'created_at' => now()]));

                return microtime(true) - $t;
            },
            function () use ($product) {
                try {
                    Tx::run(fn () => DB::select('SELECT id FROM products WHERE id = ? FOR SHARE', [$product->id]));

                    return 'locked';
                } catch (Throwable $e) {
                    return ErrorRenderer::isBusy($e) ? 'BUSY' : $e->getMessage();
                }
            },
        ]);
        $edit->rollBack();

        expect($fk['ok'])->toBeTrue(json_encode($fk))->and($fk['value'])->toBeLessThan(2.0)
            ->and($share['value'])->toBe('BUSY');
    });

    it('saves one of two edits that loaded the same version and refuses the other with STALE_VERSION', function () {
        $results = Race::run(array_map(fn ($name) => fn () => ($r = $this->actingAs($this->admin)->putJson("/categories/{$this->a->id}", ['name' => $name, 'version' => $this->a->version]))->status().' '.(json_decode((string) $r->getContent(), true)['error']['code'] ?? ''), ['Kertas A', 'Kertas B']));

        $outcomes = collect($results)->pluck('value')->map(fn ($v) => trim((string) $v))->sort()->values()->all();
        expect($outcomes)->toBe(['302', '409 STALE_VERSION'], json_encode($results));
        expect($this->a->fresh()->version)->toBe($this->a->version + 1);
    });
});

describe('FT-TX-01 (single connection)', function () {
    it('never retries a business-rule failure', function () {
        $attempts = 0;
        $run = function () use (&$attempts) {
            Tx::run(function () use (&$attempts) {
                $attempts++;
                throw new ApiError('STALE_VERSION', ['nama' => 'Rina']);
            });
        };
        expect($run)->toThrow(ApiError::class);
        expect($attempts)->toBe(1);
    });

    it('detects 40001 and 40P01 by SQLSTATE through wrapped exceptions, and not timeouts', function () {
        $query = function (string $state): QueryException {
            $pdo = new PDOException("SQLSTATE[$state]: localised message");
            $pdo->errorInfo = [$state, 7, 'pesan lokal'];

            return new QueryException('pgsql', 'SELECT 1', [], $pdo);
        };
        $detector = app(ConcurrencyErrorDetector::class);

        expect($detector)->toBeInstanceOf(PostgresConcurrencyErrorDetector::class)
            ->and($detector->causedByConcurrencyError($query('40P01')))->toBeTrue()
            ->and($detector->causedByConcurrencyError($query('40001')))->toBeTrue()
            ->and($detector->causedByConcurrencyError(new RuntimeException('wrapped', 0, $query('40P01'))))->toBeTrue()
            ->and($detector->causedByConcurrencyError(new DeadlockException('x')))->toBeTrue()
            ->and($detector->causedByConcurrencyError($query('55P03')))->toBeFalse()
            ->and($detector->causedByConcurrencyError($query('23505')))->toBeFalse()
            ->and(ErrorRenderer::isBusy($query('55P03')))->toBeTrue()
            ->and(ErrorRenderer::isBusy($query('57014')))->toBeTrue()
            ->and(ErrorRenderer::isBusy($query('23505')))->toBeFalse();
    });

    it('rolls an injected failure back completely: no row, key or audit entry, and the key stays usable', function () {
        $key = (string) Str::uuid();
        $work = fn (bool $fail) => fn () => Commit::run($this->admin, 'categories.store', $key, ['name' => 'Map'], function () use ($fail): CommitResult {
            $category = Category::query()->create(['name' => 'Map', 'updated_by' => $this->admin->id]);
            Audit::record('category.created', $category, ['name' => 'Map'], 'Map', user: $this->admin);
            if ($fail) {
                throw new RuntimeException('injected failure after the writes');
            }

            return new CommitResult(['category_id' => $category->id], 'category', $category->id);
        });

        expect($work(true))->toThrow(RuntimeException::class);
        expect(Category::query()->where('name', 'Map')->exists())->toBeFalse()
            ->and(DB::table('idempotency_keys')->where('key', $key)->exists())->toBeFalse()
            ->and(auditEvents('category.created'))->toHaveCount(0);

        $result = $work(false)();
        expect($result->replayed)->toBeFalse()->and(Category::query()->where('name', 'Map')->count())->toBe(1);
    });
});
