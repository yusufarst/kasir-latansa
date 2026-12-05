<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Document numbers (BR-22, docs/03 §7): sequential per outlet, type and business day, allocated
 * inside the business transaction as its last lock (step e), so a rollback releases the number and
 * committed numbers have no gaps from failures.
 */
final class Numbering
{
    public static function next(int $outletId, string $outletCode, string $docType, string $businessDate): string
    {
        $no = (int) DB::selectOne(
            'INSERT INTO document_sequences (outlet_id, doc_type, business_date, last_no) VALUES (?, ?, ?, 1)
             ON CONFLICT (outlet_id, doc_type, business_date) DO UPDATE SET last_no = document_sequences.last_no + 1
             RETURNING last_no',
            [$outletId, $docType, $businessDate],
        )->last_no;

        $base = $outletCode.'-'.BusinessTime::numberDate($businessDate).'-'.str_pad((string) $no, 4, '0', STR_PAD_LEFT);

        return $docType === 'SALE' ? $base : "$docType-$base";
    }
}
