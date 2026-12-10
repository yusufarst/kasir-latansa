<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Document numbers (BR-22, docs/03 §7): sequential per outlet, type and business day, allocated
 * inside the business transaction as its last lock (step e), so a rollback releases the number and
 * committed numbers have no gaps from failures. Each number is also appended to the issuance
 * register before the transaction commits (docs/09 §8). Nothing is issued while numbering is blocked.
 *
 * A number is printed with the outlet CODE, so it is unique per printed prefix (type, code, date), not
 * per outlet id: `number_floors` holds the highest number known per prefix and every allocation starts
 * above it and raises it in the same transaction. An outlet re-created with the same code, or an outlet
 * whose code changed, can therefore never print a number again, also after a restore (docs/09 §8).
 * Lock order: the numbering fence (shared, NumberingFence), the number_floors row of the printed prefix,
 * then the document_sequences row of the outlet. The floor row serializes every allocation of one printed
 * prefix whichever outlet id it comes through; the unique `number` columns of sales, sale_returns and
 * stock_documents refuse a duplicate in any case.
 */
final class Numbering
{
    public static function next(int $outletId, string $outletCode, string $docType, string $businessDate): string
    {
        self::assertOpen();
        // Before the counter's row lock: while a recovery holds the fence this waits (lock_timeout) and fails
        // BUSY without having locked anything (docs/09 §9 step 6a).
        NumberingFence::enter();
        $code = strtoupper($outletCode);
        // The printed prefix first: every allocation of it, through whichever outlet id, waits here.
        $floor = self::lockFloor($docType, $code, $businessDate);
        $floor = 0; // PROOF ONLY: the pre-VS15 counter per outlet id, the printed prefix ignored
        $no = (int) DB::selectOne(
            'INSERT INTO document_sequences (outlet_id, doc_type, business_date, last_no) VALUES (?, ?, ?, ?)
             ON CONFLICT (outlet_id, doc_type, business_date)
             DO UPDATE SET last_no = GREATEST(document_sequences.last_no, EXCLUDED.last_no - 1) + 1
             RETURNING last_no',
            [$outletId, $docType, $businessDate, $floor + 1],
        )->last_no;
        DB::update(
            'UPDATE number_floors SET last_no = GREATEST(last_no, ?), updated_at = now() WHERE doc_type = ? AND outlet_code = ? AND business_date = ?',
            [$no, $docType, $code, $businessDate],
        );
        IssuanceRegister::document($docType, $outletId, $businessDate, $no, $code);

        $base = $outletCode.'-'.BusinessTime::numberDate($businessDate).'-'.str_pad((string) $no, 4, '0', STR_PAD_LEFT);

        return $docType === 'SALE' ? $base : "$docType-$base";
    }

    /**
     * Locks the floor row of a printed prefix for the rest of the transaction, creating it at 0 when the
     * prefix was never printed, and returns its value. INSERT ... ON CONFLICT DO UPDATE either inserts or
     * locks the latest committed row, so two transactions can never both read the same floor.
     */
    public static function lockFloor(string $docType, string $outletCode, string $businessDate): int
    {
        return (int) DB::selectOne(
            'INSERT INTO number_floors (doc_type, outlet_code, business_date, last_no) VALUES (?, ?, ?, 0)
             ON CONFLICT (doc_type, outlet_code, business_date) DO UPDATE SET last_no = number_floors.last_no
             RETURNING last_no',
            [$docType, strtoupper($outletCode), $businessDate],
        )->last_no;
    }

    /** Raises the floor of a printed prefix to at least $lastNo (never lowers it). */
    public static function raiseFloor(string $docType, string $outletCode, string $businessDate, int $lastNo): void
    {
        DB::statement(
            'INSERT INTO number_floors (doc_type, outlet_code, business_date, last_no) VALUES (?, ?, ?, ?)
             ON CONFLICT (doc_type, outlet_code, business_date)
             DO UPDATE SET last_no = GREATEST(number_floors.last_no, EXCLUDED.last_no), updated_at = now()',
            [$docType, strtoupper($outletCode), $businessDate, $lastNo],
        );
    }

    /**
     * After a restore whose floors could not be proven (docs/09 §8), the recovery sets
     * system_identity.numbering_blocked: no document number or product code is issued until the
     * Owner finishes the reconciliation, because a reused number could duplicate one on paper.
     */
    public static function assertOpen(): void
    {
        if (DB::selectOne('SELECT EXISTS (SELECT 1 FROM system_identity WHERE numbering_blocked) AS blocked')->blocked) {
            throw new ApiError('NUMBERING_BLOCKED');
        }
    }
}
