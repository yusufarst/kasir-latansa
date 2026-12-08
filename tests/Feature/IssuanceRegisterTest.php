<?php

use App\Models\Outlet;
use App\Support\ApiError;
use App\Support\BusinessTime;
use App\Support\Catalog\ProductWriter;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The issuance register (docs/09 §8), part of FT-RECOVERY-01: every allocated number reaches the
 * register before commit, a failed append fails the allocation, and a damaged register is reported
 * as unreliable rather than read partly.
 */

beforeEach(function () {
    $this->ledger = sys_get_temp_dir().'/ledger-'.bin2hex(random_bytes(5));
    config(['backup.ledger_path' => $this->ledger]);
});

afterEach(function () {
    @unlink($this->ledger.'/'.IssuanceRegister::FILE);
    @rmdir($this->ledger);
});

it('records every document number and product code, including ones a rollback released', function () {
    $outlet = Outlet::factory()->create(['code' => 'TST']);

    DB::transaction(fn () => Numbering::next($outlet->id, 'TST', 'SALE', '2026-12-05'));
    DB::transaction(fn () => Numbering::next($outlet->id, 'TST', 'SALE', '2026-12-05'));
    try {
        DB::transaction(function () use ($outlet) {
            Numbering::next($outlet->id, 'TST', 'SALE', '2026-12-05');
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    DB::transaction(fn () => Numbering::next($outlet->id, 'TST', 'RT', '2026-12-05'));
    IssuanceRegister::productCode(42);

    expect(DB::table('document_sequences')->where(['outlet_id' => $outlet->id, 'doc_type' => 'SALE'])->value('last_no'))->toBe(2)
        ->and(IssuanceRegister::highWaterMarks())->toBe([
            "SALE|{$outlet->id}|2026-12-05" => 3,
            "RT|{$outlet->id}|2026-12-05" => 1,
            'PRODUCT_CODE' => 42,
        ]);
});

it('fails the allocation with BUSY and issues nothing when the register cannot be written', function () {
    $outlet = Outlet::factory()->create(['code' => 'TST']);
    config(['backup.ledger_path' => '/proc/kasir-no-such-dir']);

    expect(fn () => DB::transaction(fn () => Numbering::next($outlet->id, 'TST', 'SALE', '2026-12-05')))
        ->toThrow(fn (ApiError $e) => expect($e->errorCode)->toBe('BUSY'));
    expect(DB::table('document_sequences')->where('outlet_id', $outlet->id)->count())->toBe(0);
});

it('treats a missing or damaged register as unreliable', function () {
    expect(IssuanceRegister::highWaterMarks())->toBeNull();

    IssuanceRegister::productCode(7);
    file_put_contents(IssuanceRegister::path(), '{"t":"SALE","o":1,"d":"2026-12-05","n"', FILE_APPEND);

    expect(IssuanceRegister::highWaterMarks())->toBeNull();
});

it('issues no document number or product code while numbering is blocked after a restore', function () {
    $outlet = Outlet::factory()->create(['code' => 'TST']);
    DB::table('system_identity')->insert(['app' => 'kasir-latansa', 'instance_id' => (string) Str::uuid(), 'environment' => 'disposable']);
    DB::table('system_identity')->update(['numbering_blocked' => true]);

    expect(fn () => DB::transaction(fn () => Numbering::next($outlet->id, 'TST', 'SALE', '2026-12-05')))
        ->toThrow(fn (ApiError $e) => expect($e->errorCode)->toBe('NUMBERING_BLOCKED'));
    expect(fn () => ProductWriter::nextCode())
        ->toThrow(fn (ApiError $e) => expect($e->errorCode)->toBe('NUMBERING_BLOCKED'));
    expect(DB::table('document_sequences')->where('outlet_id', $outlet->id)->count())->toBe(0)
        ->and(IssuanceRegister::highWaterMarks())->toBeNull();

    DB::table('system_identity')->update(['numbering_blocked' => false]);
    expect(DB::transaction(fn () => Numbering::next($outlet->id, 'TST', 'SALE', '2026-12-05')))->toBe('TST-'.BusinessTime::numberDate('2026-12-05').'-0001');
});
