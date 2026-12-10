<?php

namespace App\Support\Backup\Recovery;

use App\Support\IssuanceRegister;
use Illuminate\Database\ConnectionInterface;

/**
 * Numbering after a restore (docs/09 §8). Numbers are printed with the outlet CODE, so floors are worked
 * out per printed prefix "TYPE|CODE|date" and written to `number_floors`, where every allocation starts
 * (Numbering::next); the counters of the outlets the restored database holds are raised too. The floor
 * of a prefix is the highest of:
 *
 *  - the restored database's counters and floors;
 *  - the live database's counters and floors (when it is readable and is the same instance);
 *  - the issuance register: entries since VS15 carry the code; older entries carry only the outlet id,
 *    mapped through the restored or the live outlet list.
 *
 * Counters are only ever raised. An outlet re-created with the same code, or one whose code changed,
 * therefore starts above every number printed before the restore.
 *
 * The register is trusted only when it is present, readable and not older than the restored database
 * (every restored counter and floor is covered by it, because a number is appended to the register
 * before its transaction commits). When it is not trusted, or when it holds an entry without a code for
 * an outlet that neither database knows (its printed prefix cannot be named), the restored database is
 * marked `numbering_blocked`: checkout, returns and stock documents refuse with NUMBERING_BLOCKED until
 * the operator raises the floors from paper and runs `kasir:numbering-floor --unblock`. The floors that
 * can be computed are still applied.
 */
final class NumberingReconciler
{
    public const OK = 'ok';

    public const MISSING = 'missing';

    public const UNREADABLE = 'unreadable';

    public const OLDER = 'older';

    /** Readable and covering, but it names an outlet by id only and no database knows that id. */
    public const UNMAPPED = 'unmapped';

    private const TYPES = ['SALE', 'RT', 'TB', 'BK', 'SO'];

    /**
     * @param  ConnectionInterface  $restored  the temporary database, acting as its owner
     * @param  ConnectionInterface|null  $live  the live database, read-only; null when it cannot be read
     * @return array{blocked: bool, register: string, raised: int, unmapped: int, floors: list<array<string, mixed>>, product_code: ?array{from: int, to: int}, outlet_sequence_raised: bool}
     */
    public function reconcile(ConnectionInterface $restored, ?ConnectionInterface $live, ?string $registerPath = null): array
    {
        $registerPath ??= IssuanceRegister::path();
        $register = IssuanceRegister::read($registerPath);
        $restoredOutlets = $this->outlets($restored);
        $kept = $this->counters($restored, $restoredOutlets);
        $codeNow = $this->productCode($restored);

        $instance = $restored->selectOne('SELECT instance_id FROM system_identity LIMIT 1')->instance_id ?? null;
        $liveOutlets = [];
        $liveCounters = [];
        $liveCode = 0;
        if ($live !== null && $instance !== null) {
            try {
                $liveInstance = $live->selectOne('SELECT instance_id FROM system_identity LIMIT 1')->instance_id ?? null;
                if ($liveInstance !== null && hash_equals((string) $instance, (string) $liveInstance)) {
                    $liveOutlets = $this->outlets($live);
                    $liveCounters = $this->counters($live, $liveOutlets);
                    $liveCode = $this->productCode($live);
                }
            } catch (\Throwable) {
                // An unreadable live database simply adds no floor.
            }
        }

        // The register by printed prefix; an id-only entry is named through the outlet lists.
        $marks = [];
        $unmapped = 0;
        $registerOutletIds = [];
        foreach ($register['codes'] ?? [] as $key => $n) {
            $marks[$key] = max($marks[$key] ?? 0, $n);
        }
        foreach ($register['ids'] ?? [] as $key => $n) {
            [, $outlet] = explode('|', $key, 3);
            if (ctype_digit($outlet)) {
                $registerOutletIds[(int) $outlet] = true;
            }
        }
        foreach ($register['uncoded'] ?? [] as $key => $n) {
            [$type, $outlet, $date] = array_pad(explode('|', $key, 3), 3, '');
            $code = ctype_digit($outlet) ? ($restoredOutlets[(int) $outlet] ?? $liveOutlets[(int) $outlet] ?? null) : null;
            if ($code === null) {
                $unmapped++;

                continue;
            }
            $named = $type.'|'.$code.'|'.$date;
            $marks[$named] = max($marks[$named] ?? 0, $n);
        }

        $status = match (true) {
            $register === null => is_file($registerPath) ? self::UNREADABLE : self::MISSING,
            ! $this->covers($marks, $kept, $register['product_code'], $codeNow) => self::OLDER,
            $unmapped > 0 => self::UNMAPPED,
            default => self::OK,
        };

        $floors = [];
        $codeOutlets = [];
        foreach ($restoredOutlets as $id => $code) {
            $codeOutlets[$code][] = $id;
        }
        $keys = array_unique([...array_keys($kept), ...array_keys($liveCounters), ...array_keys($marks)]);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            [$type, $code, $date] = array_pad(explode('|', $key, 3), 3, '');
            if (! in_array($type, self::TYPES, true) || preg_match('/^[A-Z0-9]{1,16}$/', $code) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                continue;
            }
            $now = $kept[$key] ?? 0;
            $floor = max($now, $liveCounters[$key] ?? 0, $marks[$key] ?? 0);
            if ($floor <= $now) {
                continue;
            }
            $restored->statement(
                'INSERT INTO number_floors (doc_type, outlet_code, business_date, last_no) VALUES (?, ?, ?, ?)
                 ON CONFLICT (doc_type, outlet_code, business_date) DO UPDATE SET last_no = GREATEST(number_floors.last_no, EXCLUDED.last_no), updated_at = now()',
                [$type, $code, $date, $floor],
            );
            foreach ($codeOutlets[$code] ?? [] as $outletId) {
                $restored->statement(
                    'INSERT INTO document_sequences (outlet_id, doc_type, business_date, last_no) VALUES (?, ?, ?, ?)
                     ON CONFLICT (outlet_id, doc_type, business_date) DO UPDATE SET last_no = GREATEST(document_sequences.last_no, EXCLUDED.last_no)',
                    [$outletId, $type, $date, $floor],
                );
            }
            $floors[] = ['type' => $type, 'outlet_code' => $code, 'business_date' => $date, 'from' => $now, 'to' => $floor];
        }

        $productCode = null;
        $codeFloor = max($codeNow, $liveCode, $register['product_code'] ?? 0);
        if ($codeFloor > $codeNow) {
            $restored->selectOne("SELECT setval('product_code_seq', ?, true)", [$codeFloor]);
            $productCode = ['from' => $codeNow, 'to' => $codeFloor];
        }

        // An outlet id the register or the live database knows but the restored database lacks is never handed out again.
        $outletSequence = false;
        $known = [...array_keys($registerOutletIds), ...array_keys($liveOutlets)];
        $maxOutlet = $known === [] ? 0 : max($known);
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

        // What was written is read back: every number known anywhere must now be below the restored floors.
        $after = $this->counters($restored, $restoredOutlets);
        foreach ([$marks, $liveCounters] as $source) {
            foreach ($source as $key => $n) {
                [$type, $code, $date] = array_pad(explode('|', (string) $key, 3), 3, '');
                if (in_array($type, self::TYPES, true) && preg_match('/^[A-Z0-9]{1,16}$/', $code) === 1 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && ($after[$key] ?? 0) < $n) {
                    throw new RecoveryFailure(RecoveryFailure::NUMBERING_FAILED, "the floor of {$type}|{$code}|{$date} was not applied");
                }
            }
        }
        if ($this->productCode($restored) < $codeFloor) {
            throw new RecoveryFailure(RecoveryFailure::NUMBERING_FAILED, 'the product code floor was not applied');
        }

        $blocked = $status !== self::OK;
        if ($blocked) {
            $restored->update('UPDATE system_identity SET numbering_blocked = true');
        }

        return [
            'blocked' => $blocked,
            'register' => $status,
            'raised' => count($floors),
            'unmapped' => $unmapped,
            'floors' => array_slice($floors, 0, 50),
            'product_code' => $productCode,
            'outlet_sequence_raised' => $outletSequence,
        ];
    }

    /**
     * Every restored counter, floor and the product code must be covered by the register.
     *
     * @param  array<string, int>  $marks
     * @param  array<string, int>  $counters
     */
    private function covers(array $marks, array $counters, int $registerCode, int $code): bool
    {
        foreach ($counters as $key => $last) {
            if (($marks[$key] ?? 0) < $last) {
                return false;
            }
        }

        return $code === 0 || $registerCode >= $code;
    }

    /** @return array<int, string> outlet id => upper-case code */
    private function outlets(ConnectionInterface $db): array
    {
        $out = [];
        foreach ($db->select('SELECT id, upper(code) AS code FROM outlets') as $row) {
            $out[(int) $row->id] = (string) $row->code;
        }

        return $out;
    }

    /**
     * "TYPE|CODE|date" => the highest of the outlet counters (named by code) and the floors.
     *
     * @param  array<int, string>  $outlets
     * @return array<string, int>
     */
    private function counters(ConnectionInterface $db, array $outlets): array
    {
        $out = [];
        foreach ($db->select('SELECT outlet_id, doc_type, business_date::text AS business_date, last_no FROM document_sequences') as $row) {
            $code = $outlets[(int) $row->outlet_id] ?? null;
            if ($code !== null) {
                $key = $row->doc_type.'|'.$code.'|'.$row->business_date;
                $out[$key] = max($out[$key] ?? 0, (int) $row->last_no);
            }
        }
        foreach ($db->select('SELECT doc_type, outlet_code, business_date::text AS business_date, last_no FROM number_floors') as $row) {
            $key = $row->doc_type.'|'.$row->outlet_code.'|'.$row->business_date;
            $out[$key] = max($out[$key] ?? 0, (int) $row->last_no);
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
