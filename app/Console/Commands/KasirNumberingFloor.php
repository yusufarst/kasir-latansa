<?php

namespace App\Console\Commands;

use App\Support\ApiError;
use App\Support\Audit;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
use App\Support\NumberingFence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * kasir:numbering-floor (docs/03 §7, docs/07 §6): after a database restore, raises a document
 * counter to at least the last number found on paper, or moves product_code_seq forward by 1,000.
 * It never lowers anything; every change is audited as numbering.raised and appended to the issuance
 * register, so a later restore sees it. `--unblock` ends the numbering block a recovery set when it
 * could not prove the floors (docs/09 §8): it first writes every counter the register does not cover
 * into the register, so the register is whole again, then clears the block (audited numbering.unblocked).
 */
class KasirNumberingFloor extends Command
{
    public const TYPES = ['SALE', 'RT', 'TB', 'BK', 'SO'];

    public const PRODUCT_CODE_STEP = 1000;

    protected $signature = 'kasir:numbering-floor
        {target? : Outlet code, or product-code}
        {type? : SALE, RT, TB, BK or SO}
        {date? : Business date, YYYY-MM-DD}
        {last_no? : Last number issued that day, from paper}
        {--unblock : Clear numbering_blocked after the floors were set from paper (no other argument)}
        {--no-outlet : The outlet code has no row (a restore removed it): raise the floor of the code only}';

    protected $description = 'Raise a document counter or the product code sequence after a restore (never lowers)';

    public function handle(): int
    {
        if ($this->option('unblock')) {
            return $this->argument('target') === null ? $this->unblock() : $this->usage('Usage: kasir:numbering-floor --unblock (no other argument)');
        }
        if ($this->argument('target') === null) {
            return $this->usage('Usage: kasir:numbering-floor {outlet} {SALE|RT|TB|BK|SO} {YYYY-MM-DD} {last_no 1-9999} | product-code | --unblock');
        }
        if ($this->argument('target') === 'product-code') {
            return $this->productCode();
        }

        $type = strtoupper((string) $this->argument('type'));
        $date = (string) $this->argument('date');
        $lastNo = (string) $this->argument('last_no');
        $validDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) === 1 && checkdate((int) $d[2], (int) $d[3], (int) $d[1]);
        if (! in_array($type, self::TYPES, true) || ! $validDate || ! ctype_digit($lastNo) || (int) $lastNo < 1 || (int) $lastNo > 9999) {
            $this->error('Usage: kasir:numbering-floor {outlet} {SALE|RT|TB|BK|SO} {YYYY-MM-DD} {last_no 1-9999}');

            return self::INVALID;
        }
        $code = strtoupper((string) $this->argument('target'));
        if (preg_match('/^[A-Z0-9]{2,6}$/', $code) !== 1) {
            $this->error('Outlet code: 2–6 capital letters or digits.');

            return self::INVALID;
        }
        // An outlet that no longer has a row (a restore removed it) still has its printed numbers: the
        // floor of its code is raised, so an outlet re-created with this code continues above it.
        $outlet = DB::table('outlets')->whereRaw('upper(code) = ?', [$code])->first(['id', 'code']);
        if ($outlet === null && ! $this->option('no-outlet')) {
            $this->error('Outlet not found. For the code of an outlet that a restore removed, add --no-outlet.');

            return self::INVALID;
        }
        $outlet ??= (object) ['id' => null, 'code' => $code];

        try {
            [$from, $to] = $this->raise($outlet, $type, $date, (int) $lastNo);
        } catch (ApiError $e) {
            $this->error('The issuance register cannot be written; nothing was changed. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line($from === $to
            ? "Unchanged: {$outlet->code} {$type} {$date} is already at {$from}."
            : "Raised: {$outlet->code} {$type} {$date} from {$from} to {$to}.");

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int} */
    private function raise(object $outlet, string $type, string $date, int $lastNo): array
    {
        return DB::transaction(function () use ($outlet, $type, $date, $lastNo) {
            // Lock order of Numbering::next: the fence, the floor of the printed code, then the outlet's counter row.
            NumberingFence::enter();
            $floor = Numbering::lockFloor($type, $outlet->code, $date);
            $current = $outlet->id === null ? null : DB::selectOne('SELECT last_no FROM document_sequences WHERE outlet_id = ? AND doc_type = ? AND business_date = ? FOR UPDATE', [$outlet->id, $type, $date]);
            $from = max($current === null ? 0 : (int) $current->last_no, $floor);
            if ($from >= $lastNo) {
                return [$from, $from];
            }
            // Register first, as the web app does: a number the register does not hold is never issued.
            IssuanceRegister::document($type, $outlet->id === null ? null : (int) $outlet->id, $date, $lastNo, $outlet->code);
            if ($outlet->id !== null) {
                DB::statement(
                    'INSERT INTO document_sequences (outlet_id, doc_type, business_date, last_no) VALUES (?, ?, ?, ?)
                     ON CONFLICT (outlet_id, doc_type, business_date) DO UPDATE SET last_no = GREATEST(document_sequences.last_no, EXCLUDED.last_no)',
                    [$outlet->id, $type, $date, $lastNo],
                );
            }
            Numbering::raiseFloor($type, $outlet->code, $date, $lastNo);
            Audit::record('numbering.raised', null, ['type' => $type, 'business_date' => $date, 'from' => $from, 'to' => $lastNo], "{$outlet->code} {$type} {$date}", $outlet->id === null ? null : (int) $outlet->id);

            return [$from, $lastNo];
        });
    }

    private function productCode(): int
    {
        if ($this->argument('type') !== null) {
            return $this->usage('Usage: kasir:numbering-floor product-code');
        }

        try {
            [$from, $to] = DB::transaction(function () {
                // setval is not transactional; the advisory lock keeps two runs from reading the same value.
                DB::statement("SELECT pg_advisory_xact_lock(hashtext('kasir:numbering-floor:product-code'))");
                $seq = DB::selectOne('SELECT last_value, is_called FROM product_code_seq');
                $from = $seq->is_called ? (int) $seq->last_value : (int) $seq->last_value - 1;
                $to = $from + self::PRODUCT_CODE_STEP;
                IssuanceRegister::productCode($to);
                DB::selectOne('SELECT setval(?, ?, true)', ['product_code_seq', $to]);
                Audit::record('numbering.raised', null, ['type' => 'product_code_seq', 'from' => $from, 'to' => $to], 'product_code_seq');

                return [$from, $to];
            });
        } catch (ApiError $e) {
            $this->error('The issuance register cannot be written; nothing was changed. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line("Raised: product_code_seq from {$from} to {$to}.");

        return self::SUCCESS;
    }

    /**
     * Ends the numbering block (docs/09 §8). Every counter and the product code that the register does not
     * cover are appended to it first, so after this the register holds every number the database knows and
     * a later restore can trust it. A register that exists but cannot be read is not repaired here: the
     * operator moves the damaged file away first, because its missing part is unknown.
     */
    private function unblock(): int
    {
        $blocked = DB::selectOne('SELECT numbering_blocked FROM system_identity LIMIT 1');
        if ($blocked === null || ! $blocked->numbering_blocked) {
            $this->line('Numbering is not blocked.');

            return self::SUCCESS;
        }
        $path = IssuanceRegister::path();
        $marks = IssuanceRegister::highWaterMarks($path);
        if ($marks === null && is_file($path)) {
            $this->error("The issuance register at {$path} cannot be read. Move it away, then run this again; the counters are written into a new one.");

            return self::FAILURE;
        }
        $marks ??= [];

        try {
            $written = DB::transaction(function () use ($marks, $path) {
                DB::statement("SELECT pg_advisory_xact_lock(hashtext('kasir:numbering-floor:unblock'))");
                $written = 0;
                // Counters by outlet (with the printed code) and the floors of every code, so the register
                // also covers a code whose outlet row is gone.
                $codes = $marks === [] ? [] : (IssuanceRegister::read($path)['codes'] ?? []);
                foreach (DB::select('SELECT s.outlet_id, upper(o.code) AS code, s.doc_type, s.business_date::text AS business_date, s.last_no FROM document_sequences s JOIN outlets o ON o.id = s.outlet_id ORDER BY s.business_date, s.outlet_id, s.doc_type') as $row) {
                    $key = $row->doc_type.'|'.$row->code.'|'.$row->business_date;
                    if (max($codes[$key] ?? 0, $marks[$row->doc_type.'|'.$row->outlet_id.'|'.$row->business_date] ?? 0) < (int) $row->last_no) {
                        IssuanceRegister::document($row->doc_type, (int) $row->outlet_id, $row->business_date, (int) $row->last_no, $row->code);
                        $written++;
                    }
                    $codes[$key] = max($codes[$key] ?? 0, (int) $row->last_no);
                }
                foreach (DB::select('SELECT doc_type, outlet_code, business_date::text AS business_date, last_no FROM number_floors ORDER BY business_date, outlet_code, doc_type') as $row) {
                    if (($codes[$row->doc_type.'|'.$row->outlet_code.'|'.$row->business_date] ?? 0) < (int) $row->last_no) {
                        $id = DB::table('outlets')->whereRaw('upper(code) = ?', [$row->outlet_code])->value('id');
                        IssuanceRegister::document($row->doc_type, $id === null ? null : (int) $id, $row->business_date, (int) $row->last_no, $row->outlet_code);
                        $written++;
                    }
                }
                $seq = DB::selectOne('SELECT last_value, is_called FROM product_code_seq');
                $code = $seq->is_called ? (int) $seq->last_value : 0;
                if ($code > 0 && ($marks['PRODUCT_CODE'] ?? 0) < $code) {
                    IssuanceRegister::productCode($code);
                    $written++;
                }
                DB::update('UPDATE system_identity SET numbering_blocked = false');
                Audit::record('numbering.unblocked', null, ['register_entries_written' => $written, 'register_present' => $marks !== []], 'numbering');

                return $written;
            });
        } catch (ApiError $e) {
            $this->error('The issuance register cannot be written; numbering stays blocked. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->line("Numbering unblocked. Register entries written: {$written}.");

        return self::SUCCESS;
    }

    private function usage(string $text): int
    {
        $this->error($text);

        return self::INVALID;
    }
}
