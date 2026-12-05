<?php

use App\Models\Outlet;
use App\Support\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * FT-AUDIT-01 (VS1 part): audit_logs is append-only at the database and never stores secrets.
 * The Aktivitas screen (admin.audit.index) adds its filters in VS12.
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
