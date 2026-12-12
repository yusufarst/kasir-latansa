<?php

use App\Models\Outlet;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Approvals\Approvals;
use App\Support\Catalog\ReferenceData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * FT-APPR-01 (BR-25, R5, C-17): PIN approvals over HTTP and token consumption inside a commit
 * transaction, against PostgreSQL 18.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->other = Outlet::factory()->create(['code' => 'LTS2']);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Sari Kasir']);
    $this->admin = withPin(userWithRole('admin', [$this->outlet], ['name' => 'Andi Admin']));
    $this->owner = withPin(userWithRole('owner', [], ['name' => 'Bu Owner']));
});

function withPin(User $user, string $pin = '482916'): User
{
    $user->forceFill(['pin_hash' => Hash::make($pin)])->save();

    return $user->fresh();
}

function approve(User $requester, User $approver, string $pin = '482916', string $action = 'sales.void', array $binds = ['sale_id' => 7], ?string $key = null)
{
    return test()->actingAs($requester)->postJson('/approvals', [
        'client_uuid' => $key ?? (string) Str::uuid(), 'action' => $action, 'binds' => $binds, 'approver_id' => $approver->id, 'pin' => $pin,
    ]);
}

/** Consumes a token in a transaction as a later commit would (step d). */
function consume(?string $token, User $requester, int $outletId, string $action = 'sales.void', array $binds = ['sale_id' => 7]): int|string
{
    try {
        return DB::transaction(fn () => Approvals::consume($token, $action, $binds, $requester, $outletId));
    } catch (ApiError $e) {
        return $e->errorCode;
    }
}

describe('FT-APPR-01', function () {
    it('grants a single-use 300 s token bound to action, binds, requester and outlet', function () {
        $r = approve($this->kasir, $this->admin)->assertOk()->assertJson(['approver' => 'Andi Admin', 'replayed' => false]);
        $token = $r->json('token');
        $row = DB::table('approvals')->sole();
        expect($row->token_hash)->toBe(hash('sha256', $token))
            ->and(strtotime($row->expires_at) - strtotime($row->created_at))->toBe(300)
            ->and(json_encode(DB::table('idempotency_keys')->value('response')))->not->toContain($token);

        expect(consume($token, $this->kasir, $this->outlet->id, 'sales.void', ['sale_id' => 8]))->toBe('APPROVAL_INVALID')
            ->and(consume($token, $this->kasir, $this->outlet->id, 'sales.return', ['sale_id' => 7, 'refund_method_id' => 1, 'lines' => []]))->toBe('APPROVAL_INVALID')
            ->and(consume($token, $this->admin, $this->outlet->id))->toBe('APPROVAL_INVALID')
            ->and(consume($token, $this->kasir, $this->other->id))->toBe('APPROVAL_INVALID')
            ->and(consume($token, $this->kasir, $this->outlet->id, 'sales.void', ['sale_id' => '7']))->toBe($this->admin->id)
            ->and(consume($token, $this->kasir, $this->outlet->id))->toBe('APPROVAL_INVALID');

        expect(auditEvents('approval.granted')->sole())->approver_id->toBe($this->admin->id)->user_id->toBe($this->kasir->id);
    });

    it('binds the content of a request: its lines in any order, and nothing else (GAP-004)', function () {
        $binds = ['sale_id' => 7, 'refund_method_id' => 1, 'lines' => [
            ['sale_line_id' => 11, 'qty_milli' => 1000, 'restock' => true],
            ['sale_line_id' => 12, 'qty_milli' => 500, 'restock' => false],
        ]];
        $token = approve($this->kasir, $this->admin, action: 'sales.return', binds: $binds)->assertOk()->json('token');
        $with = fn (array $change) => array_replace($binds, $change);

        foreach ([
            $with(['refund_method_id' => 2]),
            $with(['lines' => [$binds['lines'][0]]]),
            $with(['lines' => [...$binds['lines'], ['sale_line_id' => 13, 'qty_milli' => 1000, 'restock' => true]]]),
            $with(['lines' => [$binds['lines'][0], ['sale_line_id' => 12, 'qty_milli' => 1000, 'restock' => false]]]),
            $with(['lines' => [$binds['lines'][0], ['sale_line_id' => 12, 'qty_milli' => 500, 'restock' => true]]]),
            $with(['lines' => [$binds['lines'][0], $binds['lines'][0]]]),
        ] as $other) {
            expect(consume($token, $this->kasir, $this->outlet->id, 'sales.return', $other))->toBe('APPROVAL_INVALID');
        }
        // The same lines in another order, with numbers sent as text, are the same content.
        $reordered = $with(['lines' => [
            ['restock' => false, 'qty_milli' => '500', 'sale_line_id' => 12],
            ['sale_line_id' => '11', 'qty_milli' => 1000, 'restock' => true],
        ]]);
        expect(consume($token, $this->kasir, $this->outlet->id, 'sales.return', $reordered))->toBe($this->admin->id);
    });

    it('refuses list binds with unknown keys, nested values or too many rows', function () {
        $line = ['sale_line_id' => 11, 'qty_milli' => 1000, 'restock' => true];
        foreach ([
            [$line + ['price' => 1]],
            [['sale_line_id' => [11], 'qty_milli' => 1000, 'restock' => true]],
            ['not-a-row'],
            array_fill(0, Approvals::MAX_LIST_ROWS + 1, $line),
        ] as $lines) {
            approve($this->kasir, $this->admin, action: 'sales.return', binds: ['sale_id' => 7, 'refund_method_id' => 1, 'lines' => $lines])
                ->assertStatus(422);
        }
        approve($this->kasir, $this->admin, action: 'sales.return', binds: ['sale_id' => 7, 'refund_method_id' => 1, 'lines' => 'x'])->assertStatus(422);
        expect(DB::table('approvals')->count())->toBe(0);
    });

    it('refuses a token whose approver was deactivated, lost the permission or the outlet before it was used (NEW-04)', function () {
        $check = function (callable $change, callable $undo) {
            $token = approve($this->kasir, $this->admin)->assertOk()->json('token');
            $change();
            expect(consume($token, $this->kasir, $this->outlet->id))->toBe('APPROVAL_INVALID');
            $undo();
            expect(consume($token, $this->kasir, $this->outlet->id))->toBe($this->admin->id);
        };
        $check(fn () => $this->admin->forceFill(['is_active' => false])->save(), fn () => $this->admin->forceFill(['is_active' => true])->save());
        $check(fn () => $this->admin->forceFill(['role' => 'cashier'])->save(), fn () => $this->admin->forceFill(['role' => 'admin'])->save());
        $check(fn () => $this->admin->outlets()->detach($this->outlet->id), fn () => $this->admin->outlets()->attach($this->outlet->id));
    });

    it('refuses a token whose approver no longer exists with APPROVAL_INVALID, not a server error', function () {
        $token = approve($this->kasir, $this->admin)->assertOk()->json('token');
        // The database keeps an approval's approver (restrict on delete); the row can only go missing outside the app.
        expect(fn () => DB::transaction(fn () => DB::table('users')->where('id', $this->admin->id)->delete()))->toThrow(QueryException::class);
        // Foreign keys off for this session only, to stand for a row lost outside the app.
        DB::statement('SET session_replication_role = replica');
        try {
            DB::table('users')->where('id', $this->admin->id)->delete();
            expect(consume($token, $this->kasir, $this->outlet->id))->toBe('APPROVAL_INVALID')
                ->and(DB::table('approvals')->whereNotNull('used_at')->count())->toBe(0);
        } finally {
            DB::statement('SET session_replication_role = DEFAULT');
        }
    });

    it('refuses an expired token', function () {
        $token = approve($this->kasir, $this->owner)->assertOk()->json('token');
        // Expiry follows the database clock: age the token past its 300 s.
        DB::update("UPDATE approvals SET created_at = now() - interval '301 seconds', expires_at = now() - interval '1 second'");
        expect(consume($token, $this->kasir, $this->outlet->id))->toBe('APPROVAL_INVALID');
    });

    it('counts wrong PINs down, locks on the fifth for 15 minutes and audits every attempt', function () {
        foreach ([4, 3, 2, 1] as $left) {
            approve($this->kasir, $this->admin, '111222')->assertStatus(422)
                ->assertJsonPath('error.code', 'PIN_INVALID')->assertJsonPath('error.message', "PIN salah. Sisa $left percobaan.");
        }
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(14, 32));
        approve($this->kasir, $this->admin, '111222')->assertStatus(423)
            ->assertJsonPath('error.message', 'PIN Andi Admin terkunci sampai 14:47. Pilih penyetuju lain.');
        approve($this->kasir, $this->admin)->assertStatus(423)->assertJsonPath('error.code', 'PIN_LOCKED');
        expect(DB::table('approvals')->count())->toBe(0)->and(auditEvents('approval.failed'))->toHaveCount(5);

        expect(collect(Approvals::approversFor('sales.void', $this->outlet, $this->kasir))->firstWhere('id', $this->admin->id)['lockedUntil'])->not->toBeNull();

        $this->travel(16)->minutes();
        approve($this->kasir, $this->admin)->assertOk();
        expect($this->admin->fresh())->pin_failed_attempts->toBe(0)->pin_locked_until->toBeNull();
    });

    it('resets the countdown after a right PIN', function () {
        approve($this->kasir, $this->admin, '111222')->assertStatus(422);
        approve($this->kasir, $this->admin)->assertOk();
        approve($this->kasir, $this->admin, '111222')->assertJsonPath('error.message', 'PIN salah. Sisa 4 percobaan.');
    });

    it('refuses the requester, an unassigned, unauthorized, inactive or PIN-less approver', function () {
        $elsewhere = withPin(userWithRole('admin', [$this->other]));
        $cashier = withPin(userWithRole('cashier', [$this->outlet]));
        $inactive = withPin(userWithRole('admin', [$this->outlet], ['is_active' => false]));
        $noPin = userWithRole('admin', [$this->outlet]);

        approve($this->admin, $this->admin)->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        foreach ([$elsewhere, $cashier, $inactive, $noPin] as $approver) {
            approve($this->kasir, $approver)->assertForbidden();
        }
        expect(DB::table('approvals')->count())->toBe(0)->and($elsewhere->fresh()->pin_failed_attempts)->toBe(0);

        // An approver needs the action's permissions: products.quick_register needs products.manage and products.price.
        approve($this->kasir, $this->admin, action: 'products.quick_register', binds: ['mode' => 'new', 'code' => '899100', 'product_id' => null])->assertOk();
    });

    it('lists eligible approvers for the dialog, admins first, never the requester', function () {
        withPin(userWithRole('admin', [$this->other]));
        expect(collect(Approvals::approversFor('sales.void', $this->outlet, $this->kasir))->map(fn ($a) => [$a['name'], $a['role'], $a['lockedUntil']])->all())
            ->toBe([['Andi Admin', 'Admin Operasional', null], ['Bu Owner', 'Owner', null]]);
        expect(collect(Approvals::approversFor('sales.void', $this->outlet, $this->admin))->pluck('name')->all())->toBe(['Bu Owner']);
    });

    it('validates PIN format and actions, and needs the requester permission', function () {
        approve($this->kasir, $this->admin, '12345')->assertStatus(422)->assertJsonPath('error.fields.pin', ['PIN harus 6 angka.']);
        approve($this->kasir, $this->admin, action: 'users.manage')->assertStatus(422);
        $owner = $this->owner;
        config(['kasir.flags.KASIR_DISCOUNT' => 'off']);
        approve($this->kasir, $owner, action: 'pos.discount', binds: ['discount_type' => 'amount', 'discount_value' => 1000])->assertForbidden();
    });

    it('replays a resubmitted key with the same token without asking for the PIN again', function () {
        $key = (string) Str::uuid();
        $first = approve($this->kasir, $this->admin, key: $key)->assertOk();
        $again = approve($this->kasir, $this->admin, '000001', key: $key)->assertOk()->assertJson(['replayed' => true]);
        expect($again->json('token'))->toBe($first->json('token'))->and(DB::table('approvals')->count())->toBe(1);

        approve($this->kasir, $this->admin, binds: ['sale_id' => 9], key: $key)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect($this->admin->fresh()->pin_failed_attempts)->toBe(0);
    });

    it('never writes the PIN or the token to the audit log', function () {
        $token = approve($this->kasir, $this->admin)->json('token');
        approve($this->kasir, $this->admin, '111222');
        $log = DB::table('audit_logs')->get()->toJson();
        expect($log)->not->toContain('482916')->not->toContain('111222')->not->toContain($token);
    });
});
