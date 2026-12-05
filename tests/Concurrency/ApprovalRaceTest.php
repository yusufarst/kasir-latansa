<?php

use App\Models\Outlet;
use App\Support\ApiError;
use App\Support\Approvals\Approvals;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\Race;

/*
 * FT-APPR-01 under real contention: one token consumed by parallel commits is used once; parallel
 * wrong PINs are each counted once and lock exactly at the limit.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->admin->forceFill(['pin_hash' => Hash::make('482916')])->save();
});

describe('FT-APPR-01 (concurrency)', function () {
    it('lets exactly one of several parallel commits consume a token', function () {
        $token = $this->actingAs($this->kasir)->postJson('/approvals', [
            'client_uuid' => (string) Str::uuid(), 'action' => 'sales.void', 'binds' => ['sale_id' => 7], 'approver_id' => $this->admin->id, 'pin' => '482916',
        ])->assertOk()->json('token');

        $results = Race::run(array_fill(0, 4, function () use ($token) {
            try {
                return DB::transaction(fn () => Approvals::consume($token, 'sales.void', ['sale_id' => 7], $this->kasir, $this->outlet->id));
            } catch (ApiError $e) {
                return $e->errorCode;
            }
        }));

        $counts = collect($results)->pluck('value')->countBy();
        expect($counts->get($this->admin->id))->toBe(1)->and($counts->get('APPROVAL_INVALID'))->toBe(3)->and($counts)->toHaveCount(2);
        expect(DB::table('approvals')->whereNotNull('used_at')->count())->toBe(1);
    });

    it('counts parallel wrong PINs once each and locks at the fifth', function () {
        $results = Race::run(array_fill(0, 6, fn () => $this->actingAs($this->kasir)->postJson('/approvals', [
            'client_uuid' => (string) Str::uuid(), 'action' => 'sales.void', 'binds' => ['sale_id' => 7], 'approver_id' => $this->admin->id, 'pin' => '111222',
        ])->json('error.code')));

        $codes = collect($results)->pluck('value')->countBy()->all();
        expect($codes['PIN_INVALID'] ?? 0)->toBe(4, json_encode($results))->and($codes['PIN_LOCKED'] ?? 0)->toBe(2);
        expect($this->admin->fresh())->pin_locked_until->not->toBeNull()->pin_failed_attempts->toBe(0);
        expect(DB::table('audit_logs')->where('event', 'approval.failed')->count())->toBe(5);
    });
});
