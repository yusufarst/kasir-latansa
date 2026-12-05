<?php

use App\Models\Outlet;
use App\Models\User;
use App\Support\Audit;
use App\Support\AuditCatalog;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * FT-AUDIT-01 (VS1 part): audit_logs is append-only at the database and never stores secrets.
 * The viewer (SCR-AUDIT, admin.audit.index): audit.view, filters, cursor paging and no secrets.
 */

describe('FT-AUDIT-01', function () {
    beforeEach(function () {
        $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
        $this->user = userWithRole('admin', [$this->outlet], ['username' => 'admin1']);
        $this->actingAs($this->user);
    });

    it('records who, what, where and when for the subject', function () {
        $log = Audit::record('user.updated', $this->user, ['name' => ['A', 'B']], 'admin1', $this->outlet->id);

        expect($log->fresh())
            ->event->toBe('user.updated')
            ->user_id->toBe($this->user->id)
            ->outlet_id->toBe($this->outlet->id)
            ->subject_type->toBe('user')
            ->subject_id->toBe($this->user->id)
            ->subject_label->toBe('admin1')
            ->data->toBe(['name' => ['A', 'B']])
            ->occurred_at->not->toBeNull();
    });

    it('strips secret-looking keys at any depth', function () {
        $log = Audit::record('test.secret', null, [
            'password' => 'x', 'pin' => '482916', 'token' => 't', 'nested' => ['two_factor_secret' => 's', 'keep' => 1], 'qty' => 2,
        ]);

        expect($log->fresh()->data)->toEqual(['nested' => ['keep' => 1], 'qty' => 2]);
    });

    it('refuses UPDATE, DELETE and TRUNCATE on audit_logs', function () {
        $log = Audit::record('test.event');

        foreach ([
            fn () => DB::table('audit_logs')->where('id', $log->id)->update(['event' => 'changed']),
            fn () => DB::table('audit_logs')->where('id', $log->id)->delete(),
            fn () => DB::statement('TRUNCATE audit_logs'),
        ] as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('audit_logs accepted a change');
            } catch (QueryException $e) {
                expect($e->getMessage())->toContain('append-only');
            }
        }

        expect(DB::table('audit_logs')->where('id', $log->id)->value('event'))->toBe('test.event');
    });

    it('audits sign-in events without any credential', function () {
        auth()->logout();
        $this->post('/login', ['username' => 'admin1', 'password' => 'salah-sekali']);
        $this->post('/login', ['username' => 'admin1', 'password' => 'password']);

        $all = DB::table('audit_logs')->pluck('data')->implode(' ');
        expect($all)->not->toContain('salah-sekali')->not->toContain('"password"');
        expect(auditEvents('auth.login_failed'))->toHaveCount(1);
        expect(auditEvents('auth.login'))->toHaveCount(1);
    });
});

/** One audit row at a WIB business date and time (the table is append-only, so rows are inserted, never moved). */
function auditAt(string $date, string $event, ?User $user = null, array $data = [], string $time = '10:00:00'): int
{
    return (int) DB::table('audit_logs')->insertGetId([
        'occurred_at' => CarbonImmutable::createFromFormat('Y-m-d H:i:s', "$date $time", BusinessTime::zone())->utc(),
        'event' => $event,
        'user_id' => $user?->id,
        'subject_label' => 'subjek',
        'data' => json_encode($data),
    ]);
}

describe('FT-AUDIT-01 (viewer)', function () {
    beforeEach(function () {
        $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
        $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik', 'username' => 'owner1']);
        $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Sari Kasir', 'username' => 'sari']);
        $this->today = BusinessTime::date();
    });

    it('needs audit.view: the owner reads, admin and cashier are refused, guests sign in', function () {
        $this->actingAs($this->owner)->get('/admin/audit')->assertOk()->assertInertia(fn ($p) => $p->component('admin/audit'));
        foreach (['admin', 'cashier'] as $role) {
            $user = userWithRole($role, [$this->outlet]);
            $this->actingAs($user)->get('/admin/audit')->assertForbidden();
            $this->actingAs($user)->getJson('/admin/audit')->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        }
        auth()->logout();
        $this->get('/admin/audit')->assertRedirect('/login');
    });

    it('lists the last seven days newest first with who, what and the Indonesian label', function () {
        $old = CarbonImmutable::parse($this->today)->subDays(7)->format('Y-m-d');
        auditAt($old, 'sale.completed', $this->kasir);
        $first = auditAt($this->today, 'shift.opened', $this->kasir, [], '08:00:00');
        $second = auditAt($this->today, 'sale.voided', $this->owner, ['reason' => 'salah scan'], '09:00:00');

        $this->actingAs($this->owner)->get('/admin/audit')->assertInertia(fn ($p) => $p
            ->where('filters.to', $this->today)
            ->where('filters.from', CarbonImmutable::parse($this->today)->subDays(6)->format('Y-m-d'))
            ->where('entries.0.id', $second)->where('entries.0.label', 'Transaksi dibatalkan')->where('entries.0.user', 'Rina Pemilik')
            ->where('entries.1.id', $first)->where('entries.1.user', 'Sari Kasir')
            ->has('entries', 2)->where('nextCursor', null));
    });

    it('filters by user, event type and date range, with an empty result for a quiet period', function () {
        $d1 = CarbonImmutable::parse($this->today)->subDays(3)->format('Y-m-d');
        auditAt($d1, 'sale.completed', $this->kasir);
        auditAt($d1, 'sale.voided', $this->owner);
        auditAt($this->today, 'sale.completed', $this->owner);
        $this->actingAs($this->owner);

        $this->get("/admin/audit?user={$this->kasir->id}")->assertInertia(fn ($p) => $p->has('entries', 1)->where('entries.0.user', 'Sari Kasir')->where('filters.user', $this->kasir->id));
        $this->get('/admin/audit?event=sale.completed')->assertInertia(fn ($p) => $p->has('entries', 2)->where('filters.event', 'sale.completed'));
        $this->get("/admin/audit?from={$d1}&to={$d1}")->assertInertia(fn ($p) => $p->has('entries', 2));
        $this->get("/admin/audit?from={$this->today}&to={$this->today}&user={$this->kasir->id}")->assertInertia(fn ($p) => $p->has('entries', 0));

        $this->from('/admin/audit')->get('/admin/audit?event=bukan.event')->assertSessionHasErrors('event');
        $this->from('/admin/audit')->get('/admin/audit?user=999999')->assertSessionHasErrors('user');
        $this->from('/admin/audit')->get('/admin/audit?from=kemarin')->assertSessionHasErrors('from');
    });

    it('accepts a range of 366 days and refuses 367 or an end before the start', function () {
        $to = '2026-12-05';
        $this->actingAs($this->owner);

        $this->get('/admin/audit?from=2025-12-05&to='.$to)->assertSessionHasNoErrors()->assertOk(); // 366 days inclusive
        $this->from('/admin/audit')->get('/admin/audit?from=2025-12-04&to='.$to)->assertSessionHasErrors(['to' => 'Rentang tanggal maksimal 366 hari.']);
        $this->from('/admin/audit')->get('/admin/audit?from=2026-12-06&to='.$to)->assertSessionHasErrors(['to' => 'Tanggal akhir tidak boleh sebelum tanggal awal.']);
        $this->getJson('/admin/audit?from=2020-01-01&to='.$to)->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION')->assertJsonPath('error.fields.to.0', 'Rentang tanggal maksimal 366 hari.');
    });

    it('pages by cursor without repeats or gaps, and a row added meanwhile never shifts a page', function () {
        $ids = [];
        for ($i = 0; $i < 120; $i++) {
            $ids[] = auditAt($this->today, 'sale.completed', $this->kasir, ['n' => $i], sprintf('%02d:%02d:00', intdiv($i, 60) + 8, $i % 60));
        }
        $this->actingAs($this->owner);

        $page1 = $this->get('/admin/audit')->assertInertia(fn ($p) => $p->has('entries', 50)->whereNot('nextCursor', null))->inertiaProps();
        $c1 = $page1['nextCursor'];
        expect(array_column($page1['entries'], 'id'))->toBe(array_reverse(array_slice($ids, 70)));

        auditAt($this->today, 'shift.opened', $this->kasir); // new row while the viewer is open

        $page2 = $this->getJson('/admin/audit?cursor='.$c1)->assertOk()->json();
        expect($page2['entries'])->toHaveCount(50)->and(array_column($page2['entries'], 'id'))->toBe(array_reverse(array_slice($ids, 20, 50)));
        $page3 = $this->getJson('/admin/audit?cursor='.$page2['nextCursor'])->json();
        expect($page3['entries'])->toHaveCount(20)->and($page3['nextCursor'])->toBeNull();
        expect(array_column($page3['entries'], 'id'))->toBe(array_reverse(array_slice($ids, 0, 20)));
    });

    it('keeps secrets out of what the viewer shows, even in old rows', function () {
        Audit::record('user.created', $this->kasir, ['role' => 'cashier', 'password' => 'rahasia-1', 'pin' => '482916'], 'sari');
        auditAt($this->today, 'user.updated', $this->owner, ['token' => 'abc123', 'nested' => ['two_factor_secret' => 'zzz', 'keep' => 'ok']]);
        $this->actingAs($this->owner);

        $body = $this->get('/admin/audit')->assertOk()->getContent();
        $json = $this->getJson('/admin/audit')->getContent();
        foreach ([$body, $json] as $out) {
            expect($out)->not->toContain('rahasia-1')->not->toContain('482916')->not->toContain('abc123')->not->toContain('zzz');
        }
        $this->getJson('/admin/audit')->assertJsonPath('entries.0.data.nested.keep', 'ok');
    });

    it('has no way to change entries: the viewer answers GET only', function () {
        $id = auditAt($this->today, 'sale.completed', $this->kasir);
        $this->actingAs($this->owner);

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->$method('/admin/audit', [])->assertStatus(405);
            $this->$method("/admin/audit/{$id}", [])->assertNotFound();
        }
    });

    it('offers exactly the events of the docs/03 section 13 catalog as filter types', function () {
        $doc = (string) file_get_contents(base_path('docs/03-DATABASE.md'));
        $section = Str::between($doc, '## 13. Audit event catalog', '## 14.');
        preg_match_all('/`([a-z_]+\.[a-z_]+)`/', $section, $m);

        expect(AuditCatalog::events())->toEqualCanonicalizing(array_unique($m[1]));
        foreach (AuditCatalog::labels() as $event => $label) {
            expect($label)->not->toBe($event)->and($label)->not->toBe('');
        }
    });
});
