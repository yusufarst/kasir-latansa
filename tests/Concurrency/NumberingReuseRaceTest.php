<?php

use App\Models\Outlet;
use App\Support\BusinessTime;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
use Illuminate\Support\Facades\DB;
use Tests\Support\Race;

/*
 * FT-NUM-REUSE under real contention (docs/03 §7, docs/09 §8). A number is printed with the outlet CODE, so
 * two allocations for one printed prefix must never get the same number, also when they come through two
 * outlet ids: an outlet whose code was given to another outlet while a request still held the old code, or an
 * outlet re-created with a code an earlier one printed. Before VS15 the counter was per outlet id only and
 * both got number 1 (one printed prefix, two documents).
 */

beforeEach(function () {
    Race::freshDatabase();
    $this->ledger = sys_get_temp_dir().'/kasir-numreuse-'.bin2hex(random_bytes(4));
    mkdir($this->ledger, 0700, true);
    config(['backup.ledger_path' => $this->ledger]);
    $this->first = Outlet::factory()->create(['code' => 'LTS7']);
    $this->second = Outlet::factory()->create(['code' => 'LTS9']);
    $this->date = '2026-12-05';
});

afterEach(function () {
    foreach (glob($this->ledger.'/*') ?: [] as $file) {
        unlink($file);
    }
    @rmdir($this->ledger);
});

describe('FT-NUM-REUSE (concurrency)', function () {
    it('gives every allocation of one printed prefix its own number, whichever outlet id it comes through', function () {
        $first = $this->first->id;
        $second = $this->second->id;
        $date = $this->date;
        // Both outlets allocate for the printed prefix LTS9 at once, eight times over.
        $workers = [];
        foreach (range(1, 8) as $i) {
            $outlet = $i % 2 === 0 ? $first : $second;
            $workers[] = fn () => DB::transaction(fn () => Numbering::next($outlet, 'LTS9', 'SALE', $date));
        }
        $results = Race::run($workers);

        expect(collect($results)->every(fn ($r) => $r['ok']))->toBeTrue(json_encode($results));
        $numbers = collect($results)->pluck('value')->sort()->values()->all();
        $prefix = 'LTS9-'.BusinessTime::numberDate($date).'-';
        expect($numbers)->toBe(array_map(fn ($n) => $prefix.str_pad((string) $n, 4, '0', STR_PAD_LEFT), range(1, 8)))
            ->and((int) DB::table('number_floors')->where(['doc_type' => 'SALE', 'outlet_code' => 'LTS9', 'business_date' => $date])->value('last_no'))->toBe(8)
            ->and(IssuanceRegister::read()['codes']["SALE|LTS9|{$date}"])->toBe(8);
    });

    it('never prints a number again when a code moves to another outlet', function () {
        DB::transaction(fn () => Numbering::next($this->second->id, 'LTS9', 'SALE', $this->date));
        DB::transaction(fn () => Numbering::next($this->second->id, 'LTS9', 'SALE', $this->date));
        // LTS9 is renamed, and its old code goes to the other outlet (a new id for the printed prefix).
        DB::table('outlets')->where('id', $this->second->id)->update(['code' => 'LTS8']);
        DB::table('outlets')->where('id', $this->first->id)->update(['code' => 'LTS9']);

        $next = DB::transaction(fn () => Numbering::next($this->first->id, 'LTS9', 'SALE', $this->date));
        $renamed = DB::transaction(fn () => Numbering::next($this->second->id, 'LTS8', 'SALE', $this->date));

        expect($next)->toEndWith('-0003')->and($next)->toStartWith('LTS9-')
            ->and($renamed)->toStartWith('LTS8-');
    });
});
