<?php

namespace App\Console\Commands;

use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * kasir:numbering-floor (docs/03 §7, docs/07 §6): after a database restore, raises a document
 * counter to at least the last number found on paper, or moves product_code_seq forward by 1,000.
 * It never lowers anything; every change is audited as numbering.raised.
 */
class KasirNumberingFloor extends Command
{
    public const TYPES = ['SALE', 'RT', 'TB', 'BK', 'SO'];

    public const PRODUCT_CODE_STEP = 1000;

    protected $signature = 'kasir:numbering-floor
        {target : Outlet code, or product-code}
        {type? : SALE, RT, TB, BK or SO}
        {date? : Business date, YYYY-MM-DD}
        {last_no? : Last number issued that day, from paper}';

    protected $description = 'Raise a document counter or the product code sequence after a restore (never lowers)';

    public function handle(): int
    {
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
        $outlet = DB::table('outlets')->whereRaw('upper(code) = ?', [strtoupper((string) $this->argument('target'))])->first(['id', 'code']);
        if ($outlet === null) {
            $this->error('Outlet not found.');

            return self::INVALID;
        }

        [$from, $to] = DB::transaction(function () use ($outlet, $type, $date, $lastNo) {
            $current = DB::selectOne('SELECT last_no FROM document_sequences WHERE outlet_id = ? AND doc_type = ? AND business_date = ? FOR UPDATE', [$outlet->id, $type, $date]);
            $from = $current === null ? 0 : (int) $current->last_no;
            if ($from >= (int) $lastNo) {
                return [$from, $from];
            }
            DB::statement(
                'INSERT INTO document_sequences (outlet_id, doc_type, business_date, last_no) VALUES (?, ?, ?, ?)
                 ON CONFLICT (outlet_id, doc_type, business_date) DO UPDATE SET last_no = GREATEST(document_sequences.last_no, EXCLUDED.last_no)',
                [$outlet->id, $type, $date, (int) $lastNo],
            );
            Audit::record('numbering.raised', null, ['type' => $type, 'business_date' => $date, 'from' => $from, 'to' => (int) $lastNo], "{$outlet->code} {$type} {$date}", $outlet->id);

            return [$from, (int) $lastNo];
        });

        $this->line($from === $to
            ? "Unchanged: {$outlet->code} {$type} {$date} is already at {$from}."
            : "Raised: {$outlet->code} {$type} {$date} from {$from} to {$to}.");

        return self::SUCCESS;
    }

    private function productCode(): int
    {
        if ($this->argument('type') !== null) {
            $this->error('Usage: kasir:numbering-floor product-code');

            return self::INVALID;
        }

        [$from, $to] = DB::transaction(function () {
            // setval is not transactional; the advisory lock keeps two runs from reading the same value.
            DB::statement("SELECT pg_advisory_xact_lock(hashtext('kasir:numbering-floor:product-code'))");
            $seq = DB::selectOne('SELECT last_value, is_called FROM product_code_seq');
            $from = $seq->is_called ? (int) $seq->last_value : (int) $seq->last_value - 1;
            $to = $from + self::PRODUCT_CODE_STEP;
            DB::selectOne('SELECT setval(?, ?, true)', ['product_code_seq', $to]);
            Audit::record('numbering.raised', null, ['type' => 'product_code_seq', 'from' => $from, 'to' => $to], 'product_code_seq');

            return [$from, $to];
        });

        $this->line("Raised: product_code_seq from {$from} to {$to}.");

        return self::SUCCESS;
    }
}
