<?php

namespace App\Support\Backup\Recovery;

use App\Support\IssuanceRegister;
use Illuminate\Database\ConnectionInterface;

/**
 * Numbering after a restore (docs/09 §8). In the restored database every document counter and
 * product_code_seq is raised to the highest of the restored value, the live database's value (when
 * the live database is readable and is the same instance) and the issuance register's highest
 * number. Counters are only ever raised, so a number that exists on paper or in the register is never
 * issued again.
 *
 * The register is trusted only when it is present, readable and not older than the restored database:
 * every restored counter must be covered by it, because a number is appended to the register before
 * its transaction commits. When it is not trusted the restored database is marked `numbering_blocked`
 * (checkout, returns and stock documents then refuse with NUMBERING_BLOCKED until the operator raises
 * the floors from paper and runs `kasir:numbering-floor --unblock`). The floors that can be computed
 * are still applied.
 */
final class NumberingReconciler
{
    public const OK = 'ok';

    public const MISSING = 'missing';

    public const UNREADABLE = 'unreadable';

    public const OLDER = 'older';

    /**
     * @param  ConnectionInterface  $restored  the temporary database, acting as its owner
     * @param  ConnectionInterface|null  $live  the live database, read-only; null when it cannot be read
     * @return array{blocked: bool, register: string, raised: int, unmapped: int, floors: list<array<string, mixed>>, product_code: ?array{from: int, to: int}, outlet_sequence_raised: bool}
     */
    public function reconcile(ConnectionInterface $restored, ?ConnectionInterface $live, ?string $registerPath = null): array
    {
        $registerPath ??= IssuanceRegister::path();
        $marks = IssuanceRegister::highWaterMarks($registerPath);
        $kept = $this->counters($restored);
        $codeNow = $this->productCode($restored);
        $register = $marks === null ? (is_file($registerPath) ? self::UNREADABLE : self::MISSING) : $this->coverage($marks, $kept, $codeNow);

        $instance = $restored->selectOne('SELECT instance_id FROM system_identity LIMIT 1')->instance_id ?? null;
        $liveCounters = [];
        $liveCode = 0;
        if ($live !== null && $instance !== null) {
            try {
                $liveInstance = $live->selectOne('SELECT instance_id FROM system_identity LIMIT 1')->instance_id ?? null;
                if ($liveInstance !== null && hash_equals((string) $instance, (string) $liveInstance)) {
                    $liveCounters = $this->counters($live);
                    $liveCode = $this->productCode($live);
                }
            } catch (\Throwable) {
                // An unreadable live database simply adds no floor.
            }
        }

        $floors = [];
        $unmapped = 0;
        $outlets = array_flip(array_map(fn ($r) => (int) $r->id, $restored->select('SELECT id FROM outlets')));
        $registerOutlets = [];
        $keys = array_unique([...array_keys($kept), ...array_keys($liveCounters), ...array_keys(array_filter($marks ?? [], fn ($n, $k) => $k !== 'PRODUCT_CODE', ARRAY_FILTER_USE_BOTH))]);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            [$type, $outlet, $date] = array_pad(explode('|', $key, 3), 3, '');
            if (! in_array($type, ['SALE', 'RT', 'TB', 'BK', 'SO'], true) || ! ctype_digit($outlet) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                continue;
            }
            $registerOutlets[(int) $outlet] = true;
            $now = $kept[$key] ?? 0;
            $floor = max($now, $liveCounters[$key] ?? 0, $marks[$key] ?? 0);
            if ($floor <= $now) {
                continue;
            }
            if (! isset($outlets[(int) $outlet])) {
                $unmapped++; // an outlet the restored database does not have: no counter to raise

                continue;
            }
            $restored->statement(
                'INSERT INTO document_sequences (outlet_id, doc_type, business_date, last_no) VALUES (?, ?, ?, ?)
                 ON CONFLICT (outlet_id, doc_type, business_date) DO UPDATE SET last_no = GREATEST(document_sequences.last_no, EXCLUDED.last_no)',
                [(int) $outlet, $type, $date, $floor],
            );
            $floors[] = ['type' => $type, 'outlet_id' => (int) $outlet, 'business_date' => $date, 'from' => $now, 'to' => $floor];
        }

        $productCode = null;
        $codeFloor = max($codeNow, $liveCode, $marks['PRODUCT_CODE'] ?? 0);
        if ($codeFloor > $codeNow) {
            $restored->selectOne("SELECT setval('product_code_seq', ?, true)", [$codeFloor]);
            $productCode = ['from' => $codeNow, 'to' => $codeFloor];
        }

        // An outlet id the register knows but the restored database lacks must not be handed out again.
        $outletSequence = false;
        $maxOutlet = $registerOutlets === [] ? 0 : max(array_keys($registerOutlets));
        if ($maxOutlet > 0) {
            $seq = $restored->selectOne("SELECT pg_get_serial_sequence('outlets', 'id') AS name")->name ?? null;
            if ($seq !== null) {
                $state = $restored->selectOne("SELECT last_value, is_called FROM {$seq}");
                $current = $state->is_called ? (int) $state->last_value : (int) $state->last_value - 1;
                if ($maxOutlet > $current) {
                    $restored->selectOne('SELECT setval(?, ?, true)', [$seq, $maxOutlet]);
                    $outletSequence = true;
                }
            }
        }

        $blocked = $register !== self::OK;
        if ($blocked) {
            $restored->update('UPDATE system_identity SET numbering_blocked = true');
        }

        return [
            'blocked' => $blocked,
            'register' => $register,
            'raised' => count($floors),
            'unmapped' => $unmapped,
            'floors' => array_slice($floors, 0, 50),
            'product_code' => $productCode,
            'outlet_sequence_raised' => $outletSequence,
        ];
    }

    /**
     * Every restored counter and the product code must be covered by the register.
     *
     * @param  array<string, int>  $marks
     * @param  array<string, int>  $counters
     */
    private function coverage(array $marks, array $counters, int $code): string
    {
        foreach ($counters as $key => $last) {
            if (($marks[$key] ?? 0) < $last) {
                return self::OLDER;
            }
        }

        return $code > 0 && ($marks['PRODUCT_CODE'] ?? 0) < $code ? self::OLDER : self::OK;
    }

    /** @return array<string, int> "TYPE|outlet|date" => last number */
    private function counters(ConnectionInterface $db): array
    {
        $out = [];
        foreach ($db->select('SELECT outlet_id, doc_type, business_date::text AS business_date, last_no FROM document_sequences') as $row) {
            $out[$row->doc_type.'|'.$row->outlet_id.'|'.$row->business_date] = (int) $row->last_no;
        }

        return $out;
    }

    /** The last product code value handed out (0 when none). */
    private function productCode(ConnectionInterface $db): int
    {
        $seq = $db->selectOne('SELECT last_value, is_called FROM product_code_seq');

        return $seq->is_called ? (int) $seq->last_value : 0;
    }
}
