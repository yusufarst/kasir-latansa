<?php

namespace App\Console\Commands;

use App\Support\Catalog\ProductPhotos;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * kasir:integrity (docs/03 §11, FT-OPS-01): read-only checks in one REPEATABLE READ snapshot, a
 * pass or fail line each, exit code 1 on any failure. The checks follow the data that exists:
 * Every invariant of docs/03 §10 that kasir:integrity lists is checked.
 */
class KasirIntegrity extends Command
{
    protected $signature = 'kasir:integrity
        {--json : Machine-readable output}
        {--snapshot : Add row counts and money and quantity totals per table}
        {--db-url= : Check another database (restore drills)}
        {--files= : Check photo files in another folder (restore drills)}';

    protected $description = 'Check ledger, sales, numbering and photo files for consistency (read-only)';

    private const SAMPLES = 5;

    public function handle(): int
    {
        $db = $this->connection();
        $results = [];
        $snapshot = null;

        $check = function () use ($db, &$results, &$snapshot) {
            foreach ($this->checks() as [$id, $name, $sql]) {
                $rows = $db->select($sql);
                $results[] = ['id' => $id, 'name' => $name, 'ok' => $rows === [], 'count' => count($rows), 'samples' => array_slice(array_map(fn ($r) => (array) $r, $rows), 0, self::SAMPLES)];
            }
            $missing = $this->missingPhotos($db);
            $results[] = ['id' => 'FILES', 'name' => 'Every product photo has its three files', 'ok' => $missing === [], 'count' => count($missing), 'samples' => array_slice($missing, 0, self::SAMPLES)];
            if ($this->option('snapshot')) {
                $snapshot = $this->snapshot($db);
            }
        };
        if ($db->transactionLevel() > 0) {
            $check(); // already inside a transaction (tests): its snapshot is the one checked
        } else {
            $db->transaction(function () use ($db, $check) {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $check();
            });
        }

        $ok = collect($results)->every('ok');
        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $ok, 'checks' => $results] + ($snapshot !== null ? ['snapshot' => $snapshot] : []), JSON_UNESCAPED_SLASHES));
        } else {
            foreach ($results as $r) {
                $this->line(sprintf('%s %s %s%s', $r['ok'] ? 'PASS' : 'FAIL', $r['id'], $r['name'], $r['ok'] ? '' : " ({$r['count']}: ".json_encode($r['samples'], JSON_UNESCAPED_SLASHES).')'));
            }
            foreach ($snapshot ?? [] as $table => $totals) {
                $this->line("SNAPSHOT $table ".json_encode($totals));
            }
            $this->line($ok ? 'Integrity: PASS' : 'Integrity: FAIL');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array{0: string, 1: string, 2: string}> each query returns the offending rows */
    private function checks(): array
    {
        return [
            ['INV-01', 'Balance equals the sum of its movements and the latest movement', <<<'SQL'
                SELECT b.outlet_id, b.product_id, b.qty_milli, b.value, coalesce(m.q, 0) AS movement_qty, coalesce(m.v, 0) AS movement_value
                FROM stock_balances b
                LEFT JOIN (SELECT outlet_id, product_id, sum(qty_milli) AS q, sum(value) AS v FROM stock_movements GROUP BY outlet_id, product_id) m
                    ON m.outlet_id = b.outlet_id AND m.product_id = b.product_id
                LEFT JOIN LATERAL (SELECT qty_after_milli, value_after FROM stock_movements x
                    WHERE x.outlet_id = b.outlet_id AND x.product_id = b.product_id ORDER BY x.id DESC LIMIT 1) l ON true
                WHERE coalesce(m.q, 0) <> b.qty_milli OR coalesce(m.v, 0) <> b.value
                   OR (l.qty_after_milli IS NOT NULL AND (l.qty_after_milli <> b.qty_milli OR l.value_after <> b.value))
                UNION ALL
                SELECT DISTINCT m.outlet_id, m.product_id, NULL::bigint, NULL::bigint, NULL::bigint, NULL::bigint FROM stock_movements m
                WHERE NOT EXISTS (SELECT 1 FROM stock_balances b WHERE b.outlet_id = m.outlet_id AND b.product_id = m.product_id)
                SQL],
            ['COST-01', 'No positive balance carries a negative value, no cost is negative (KASIR-DEF-005)', <<<'SQL'
                SELECT 'balance' AS kind, b.outlet_id, b.product_id FROM stock_balances b WHERE b.qty_milli > 0 AND b.value < 0
                UNION ALL
                SELECT 'sale_line', NULL, l.product_id FROM sale_lines l WHERE l.cost_amount < 0
                SQL],
            ['INV-02', 'Sale totals equal their lines and payments, change equals tendered minus cash', <<<'SQL'
                SELECT s.number FROM sales s
                LEFT JOIN (SELECT sale_id, sum(line_amount) AS a, sum(discount_amount) AS d, sum(net_amount) AS n FROM sale_lines GROUP BY sale_id) l ON l.sale_id = s.id
                LEFT JOIN (SELECT sale_id, sum(amount) AS p, sum(amount) FILTER (WHERE kind = 'cash') AS c FROM sale_payments GROUP BY sale_id) p ON p.sale_id = s.id
                WHERE l.sale_id IS NULL OR l.a <> s.subtotal OR l.d <> s.discount_amount OR l.n <> s.grand_total
                   OR coalesce(p.p, 0) <> s.grand_total
                   OR (s.cash_tendered IS NULL AND (s.change_amount <> 0 OR p.c IS NOT NULL))
                   OR (s.cash_tendered IS NOT NULL AND s.change_amount <> s.cash_tendered - coalesce(p.c, 0))
                SQL],
            ['INV-03', 'Returned quantities and amounts equal their return lines and never exceed the sale line', <<<'SQL'
                SELECT s.number, l.line_no FROM sale_lines l JOIN sales s ON s.id = l.sale_id
                LEFT JOIN (SELECT sale_line_id, sum(qty_milli) AS q, sum(amount) AS a, sum(cost_amount) AS c FROM sale_return_lines GROUP BY sale_line_id) r ON r.sale_line_id = l.id
                WHERE coalesce(r.q, 0) <> l.returned_qty_milli OR l.returned_qty_milli > l.qty_milli
                   OR coalesce(r.a, 0) > l.net_amount OR coalesce(r.c, 0) > l.cost_amount
                   OR (l.returned_qty_milli = l.qty_milli AND (coalesce(r.a, 0) <> l.net_amount OR coalesce(r.c, 0) <> l.cost_amount))
                UNION ALL
                SELECT t.number, NULL FROM sale_returns t
                WHERE t.refund_amount <> (SELECT coalesce(sum(amount), 0) FROM sale_return_lines WHERE sale_return_id = t.id)
                SQL],
            ['INV-04', 'Each tracked sale line has one SALE movement (and one SALE_VOID when voided)', <<<'SQL'
                SELECT s.number, l.line_no FROM sale_lines l JOIN sales s ON s.id = l.sale_id
                LEFT JOIN (SELECT source_id, count(*) FILTER (WHERE type = 'SALE') AS sold, count(*) FILTER (WHERE type = 'SALE_VOID') AS voided,
                                  sum(qty_milli) FILTER (WHERE type = 'SALE') AS q
                           FROM stock_movements WHERE source_type = 'sale_line' GROUP BY source_id) m ON m.source_id = l.id
                WHERE (l.track_stock AND (coalesce(m.sold, 0) <> 1 OR m.q <> -l.qty_milli))
                   OR (NOT l.track_stock AND m.source_id IS NOT NULL)
                   OR (l.track_stock AND coalesce(m.voided, 0) <> CASE WHEN s.status = 'VOIDED' THEN 1 ELSE 0 END)
                SQL],
            ['INV-06', 'Closed shift totals equal their recomputation (BR-09)', <<<'SQL'
                SELECT h.id FROM shifts h
                WHERE h.status = 'CLOSED' AND (
                    h.counted_cash IS NULL OR h.expected_cash IS NULL
                    OR h.cash_sales <> (SELECT coalesce(sum(p.amount), 0) FROM sale_payments p JOIN sales x ON x.id = p.sale_id
                                        WHERE x.shift_id = h.id AND x.status = 'COMPLETED' AND p.kind = 'cash')
                    OR h.cash_refunds <> (SELECT coalesce(sum(refund_amount), 0) FROM sale_returns WHERE shift_id = h.id AND refund_kind = 'cash')
                    OR h.cash_in <> (SELECT coalesce(sum(amount), 0) FROM cash_movements WHERE shift_id = h.id AND direction = 'in')
                    OR h.cash_out <> (SELECT coalesce(sum(amount), 0) FROM cash_movements WHERE shift_id = h.id AND direction = 'out')
                    OR h.expected_cash <> h.opening_float + h.cash_sales - h.cash_refunds + h.cash_in - h.cash_out
                    OR h.difference <> h.counted_cash - h.expected_cash)
                SQL],
            ['INV-07', 'Each sale belongs to an open shift of its outlet and cashier', <<<'SQL'
                SELECT s.number FROM sales s JOIN shifts h ON h.id = s.shift_id
                WHERE h.outlet_id <> s.outlet_id OR h.user_id <> s.user_id OR s.created_at < h.opened_at
                   OR (h.closed_at IS NOT NULL AND s.created_at > h.closed_at)
                SQL],
            ['NUMBERING', 'Each sequence is at least the highest number used', <<<'SQL'
                SELECT u.outlet_id, u.doc_type, u.business_date, u.used, q.last_no FROM (
                    SELECT outlet_id, 'SALE' AS doc_type, business_date, max((regexp_match(number, '-(\d+)$'))[1]::int) AS used FROM sales GROUP BY 1, 2, 3
                    UNION ALL
                    SELECT outlet_id, type, business_date, max((regexp_match(number, '-(\d+)$'))[1]::int) FROM stock_documents GROUP BY 1, 2, 3
                    UNION ALL
                    SELECT outlet_id, 'RT', business_date, max((regexp_match(number, '-(\d+)$'))[1]::int) FROM sale_returns GROUP BY 1, 2, 3
                ) u
                LEFT JOIN document_sequences q ON q.outlet_id = u.outlet_id AND q.doc_type = u.doc_type AND q.business_date = u.business_date
                WHERE q.last_no IS NULL OR q.last_no < u.used
                SQL],
            ['OUTLET-CODE', 'Document numbers carry their outlet code', <<<'SQL'
                SELECT s.number FROM sales s JOIN outlets o ON o.id = s.outlet_id WHERE left(s.number, length(o.code) + 1) <> o.code || '-'
                UNION ALL
                SELECT d.number FROM stock_documents d JOIN outlets o ON o.id = d.outlet_id
                WHERE left(d.number, length(d.type) + length(o.code) + 2) <> d.type || '-' || o.code || '-'
                UNION ALL
                SELECT r.number FROM sale_returns r JOIN outlets o ON o.id = r.outlet_id WHERE left(r.number, length(o.code) + 4) <> 'RT-' || o.code || '-'
                SQL],
        ];
    }

    /** @return list<string> photo hashes with a missing file */
    private function missingPhotos(ConnectionInterface $db): array
    {
        $root = $this->option('files');
        $exists = $root
            ? fn (string $path) => is_file(rtrim((string) $root, '/').'/'.$path)
            : fn (string $path) => Storage::disk('local')->exists($path);

        $missing = [];
        foreach ($db->table('products')->whereNotNull('photo_sha256')->distinct()->pluck('photo_sha256') as $sha) {
            foreach ([null, 'thumb', 'card'] as $variant) {
                if (! $exists(ProductPhotos::path($sha, $variant))) {
                    $missing[] = $sha;

                    break;
                }
            }
        }

        return $missing;
    }

    /** @return array<string, array<string, int>> */
    private function snapshot(ConnectionInterface $db): array
    {
        $totals = [
            'sales' => 'count(*) AS rows, coalesce(sum(grand_total), 0) AS grand_total',
            'sale_lines' => 'count(*) AS rows, coalesce(sum(qty_milli), 0) AS qty_milli, coalesce(sum(net_amount), 0) AS net_amount, coalesce(sum(cost_amount), 0) AS cost_amount',
            'sale_payments' => 'count(*) AS rows, coalesce(sum(amount), 0) AS amount',
            'sale_returns' => 'count(*) AS rows, coalesce(sum(refund_amount), 0) AS refund_amount',
            'sale_return_lines' => 'count(*) AS rows, coalesce(sum(qty_milli), 0) AS qty_milli, coalesce(sum(amount), 0) AS amount, coalesce(sum(cost_amount), 0) AS cost_amount',
            'cash_movements' => 'count(*) AS rows, coalesce(sum(amount), 0) AS amount',
            'stock_movements' => 'count(*) AS rows, coalesce(sum(qty_milli), 0) AS qty_milli, coalesce(sum(value), 0) AS value',
            'stock_balances' => 'count(*) AS rows, coalesce(sum(qty_milli), 0) AS qty_milli, coalesce(sum(value), 0) AS value',
            'stock_documents' => 'count(*) AS rows',
            'stock_document_lines' => 'count(*) AS rows, coalesce(sum(qty_milli), 0) AS qty_milli, coalesce(sum(value), 0) AS value',
            'shifts' => 'count(*) AS rows, coalesce(sum(opening_float), 0) AS opening_float',
            'products' => 'count(*) AS rows',
            'users' => 'count(*) AS rows',
            'idempotency_keys' => 'count(*) AS rows',
            'audit_logs' => 'count(*) AS rows',
        ];

        return collect($totals)->map(fn (string $select, string $table) => array_map('intval', (array) $db->selectOne("SELECT $select FROM $table")))->all();
    }

    private function connection(): ConnectionInterface
    {
        $url = $this->option('db-url');
        if (! $url) {
            return DB::connection();
        }
        config(['database.connections.integrity' => ['url' => $url] + config('database.connections.pgsql')]);

        return DB::connection('integrity');
    }
}
