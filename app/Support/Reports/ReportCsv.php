<?php

namespace App\Support\Reports;

use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/**
 * reports.export (RPT-EXPORT, CAP-52): the rows of one report tab as CSV for Excel id-ID.
 *
 * Format decisions:
 * - UTF-8 with a BOM and ';' as the separator (Excel id-ID reads ',' as the decimal mark).
 * - Money is an integer in rupiah with no separators and no decimals ("12000"), so Excel never reads it
 *   as a date or a locale-dependent decimal. Column headings say "(Rp)".
 * - Quantities are shown as on screen without thousands separators ("1,5"), never as floating point.
 * - Instants are WIB "Y-m-d H:i"; business dates stay ISO.
 * - Text cells starting with = + - @ (or a tab or carriage return) get a leading apostrophe so a
 *   spreadsheet never evaluates them as formulas (FT-RPT-01). Numbers are written raw and never prefixed.
 *
 * The data are exactly those of reports.index; the file repeats the totals of the screen (BR-30).
 */
final class ReportCsv
{
    private const FORMULA_START = '=+-@'."\t\r";

    /**
     * The rows are produced while the file is written (KASIR-DEF-008): the stock list is read in chunks, so
     * the export holds every row without loading them all at once.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $report
     * @return iterable<list<int|string|Plain|null>>
     */
    public static function rows(string $tab, string $tabLabel, string $outlet, string $from, string $to, array $summary, array $report): iterable
    {
        yield ['Laporan', $tabLabel];
        yield ['Periode', $from, $to];
        yield ['Outlet', $outlet];
        yield [];

        yield from match ($tab) {
            'summary' => self::summary($summary, $report),
            'products' => self::products($summary, $report),
            'payments' => self::payments($report),
            'shifts' => self::shifts($report),
            'cash' => self::cash($report),
            'returns' => self::returns($report),
            'stock' => self::stock($report),
            'profit' => self::profit($summary, $report),
        };
    }

    /** One line of the file: cells joined with ';', quoted per RFC 4180, ended with CRLF. */
    public static function line(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $text = match (true) {
                $cell === null => '',
                $cell instanceof Plain => $cell->text,
                is_int($cell) => (string) $cell,
                default => self::guard((string) $cell),
            };
            $out[] = preg_match('/[;"\r\n]/', $text) === 1 ? '"'.str_replace('"', '""', $text).'"' : $text;
        }

        return implode(';', $out)."\r\n";
    }

    /** Formula-injection guard for text cells. */
    public static function guard(string $text): string
    {
        return $text !== '' && str_contains(self::FORMULA_START, $text[0]) ? "'".$text : $text;
    }

    public static function qty(int $milli): Plain
    {
        $abs = abs($milli);
        $fraction = rtrim(str_pad((string) ($abs % 1000), 3, '0', STR_PAD_LEFT), '0');

        return new Plain(($milli < 0 ? '-' : '').intdiv($abs, 1000).($fraction === '' ? '' : ','.$fraction));
    }

    private static function wib(?string $instant): ?string
    {
        return $instant === null ? null : CarbonImmutable::parse($instant)->setTimezone(BusinessTime::zone())->format('Y-m-d H:i');
    }

    private static function summary(array $s, array $report): array
    {
        $rows = [
            ['Ringkasan', 'Nilai'],
            ['Penjualan kotor (Rp)', $s['gross']],
            ['Diskon (Rp)', $s['discount']],
            ['Retur (Rp)', $s['returns']],
            ['Penjualan bersih (Rp)', $s['net']],
            ['Transaksi', $s['transactions']],
            ['Rata-rata per transaksi (Rp)', $s['average']],
            ['Transaksi dibatalkan', $s['voided']],
            ['Total dibatalkan, tidak dihitung (Rp)', $s['voidedTotal']],
            [],
            ['Tanggal', 'Penjualan bersih (Rp)'],
        ];
        foreach ($report['days'] as $d) {
            $rows[] = [$d['date'], $d['net']];
        }
        $rows[] = ['Total', $s['net']];

        return $rows;
    }

    private static function products(array $s, array $report): array
    {
        $rows = [['Kode', 'Produk', 'Satuan', 'Terjual', 'Penjualan bersih (Rp)']];
        foreach ($report['products'] as $p) {
            $rows[] = [$p['code'], $p['name'], $p['unit'], self::qty($p['qtyMilli']), $p['amount']];
        }
        $rows[] = ['Total', null, null, null, $s['net']];
        $rows[] = [];
        $rows[] = ['Kategori', 'Penjualan bersih (Rp)'];
        foreach ($report['categories'] as $c) {
            $rows[] = [$c['category'], $c['amount']];
        }
        $rows[] = ['Total', $s['net']];

        return $rows;
    }

    private static function payments(array $report): array
    {
        $rows = [['Metode pembayaran', 'Jenis', 'Jumlah setelah retur (Rp)']];
        foreach ($report['methods'] as $m) {
            $rows[] = [$m['method'], $m['kind'] === 'cash' ? 'Tunai' : 'Non-tunai', $m['amount']];
        }
        $rows[] = ['Total', null, $report['total']];

        return [...$rows, ...self::uncounted($report)];
    }

    /** BR-09: the blind count leaves shifts out; the file says how many, as the screen does, and never an amount. */
    private static function uncounted(array $report): array
    {
        return $report['uncounted'] > 0 ? [["Belum termasuk {$report['uncounted']} shift yang belum dihitung"]] : [];
    }

    private static function shifts(array $report): array
    {
        $rows = [['Shift', 'Kasir', 'Status', 'Buka (WIB)', 'Tutup (WIB)', 'Transaksi', 'Penjualan (Rp)', 'Kas seharusnya (Rp)', 'Kas dihitung (Rp)', 'Selisih (Rp)', 'Selisih hitungan pertama (Rp)']];
        $count = $total = 0;
        foreach ($report['shifts'] as $h) {
            $count += $h['sales'];
            $total += $h['total'] ?? 0;
            $rows[] = [$h['id'], $h['cashier'], $h['status'], self::wib($h['openedAt']), self::wib($h['closedAt']), $h['sales'], $h['total'], $h['expectedCash'], $h['countedCash'], $h['difference'], $h['firstDifference']];
        }
        $rows[] = ['Total', null, null, null, null, $count, $total, null, null, null, null];

        return [...$rows, ...self::uncounted($report)];
    }

    /** The labels of resources/js/lib/shift.ts CASH_REASONS. */
    private const CASH_REASON_LABEL = ['tambah_modal' => 'Tambah modal', 'setor_owner' => 'Setor ke Owner', 'beli_keperluan' => 'Beli keperluan toko', 'lainnya' => 'Lainnya'];

    private static function cash(array $report): array
    {
        $direction = fn (string $d): string => $d === 'in' ? 'Kas masuk' : 'Kas keluar';
        $reason = fn (string $r): string => self::CASH_REASON_LABEL[$r] ?? $r;
        $rows = [['Arah', 'Alasan', 'Jumlah catatan', 'Total (Rp)']];
        foreach ($report['reasons'] as $r) {
            $rows[] = [$direction($r['direction']), $reason($r['reason']), $r['count'], $r['amount']];
        }
        $rows[] = ['Total kas masuk', null, null, $report['totalIn']];
        $rows[] = ['Total kas keluar', null, null, $report['totalOut']];
        array_push($rows, ...self::uncounted($report));
        $rows[] = [];
        $rows[] = ['Tanggal', 'Arah', 'Alasan', 'Jumlah catatan', 'Total (Rp)'];
        foreach ($report['days'] as $d) {
            $rows[] = [$d['date'], $direction($d['direction']), $reason($d['reason']), $d['count'], $d['amount']];
        }
        $rows[] = [];
        $rows[] = ['Waktu (WIB)', 'Tanggal', 'Shift', 'Oleh', 'Arah', 'Alasan', 'Keterangan', 'Jumlah (Rp)'];
        foreach ($report['movements'] as $m) {
            $rows[] = [self::wib($m['at']), $m['date'], $m['shift'], $m['user'], $direction($m['direction']), $reason($m['reason']), $m['note'], $m['amount']];
        }

        return $rows;
    }

    private static function returns(array $report): array
    {
        $rows = [['Retur', 'Transaksi', 'Alasan', 'Waktu (WIB)', 'Dikembalikan lewat', 'Oleh', 'Jumlah (Rp)']];
        $refunds = 0;
        foreach ($report['returns'] as $r) {
            $refunds += $r['amount'];
            $rows[] = [$r['number'], $r['sale'], $r['reason'], self::wib($r['at']), $r['method'], $r['user'], $r['amount']];
        }
        $rows[] = ['Total retur', null, null, null, null, null, $refunds];
        $rows[] = [];
        $rows[] = ['Transaksi dibatalkan', 'Alasan', 'Waktu (WIB)', 'Dibatalkan oleh', 'Total (Rp)'];
        $voided = 0;
        foreach ($report['voids'] as $v) {
            $voided += $v['total'];
            $rows[] = [$v['number'], $v['reason'], self::wib($v['at']), $v['user'], $v['total']];
        }
        $rows[] = ['Total dibatalkan', null, null, null, $voided];

        return $rows;
    }

    /** @return \Generator<int, list<int|string|Plain|null>> */
    private static function stock(array $report): \Generator
    {
        $costing = $report['totalValue'] !== null;
        $head = ['Kode', 'Produk', 'Satuan', 'Stok', 'Minimum', 'Status'];
        yield $costing ? [...$head, 'Nilai (Rp)'] : $head;
        foreach ($report['items'] as $i) {
            $line = [$i['code'], $i['name'], $i['unit'], self::qty($i['qtyMilli']), self::qty($i['minMilli']), $i['low'] ? 'Menipis' : null];
            yield $costing ? [...$line, $i['value']] : $line;
        }
        yield ['Produk terlacak', $report['tracked']];
        yield ['Stok menipis', $report['low']];
        if ($costing) {
            yield ['Nilai stok (Rp)', $report['totalValue']];
        }
        if ($report['excluded'] !== []) {
            // KASIR-GAP-014: balances of inactive or untracked products, apart from the stock value.
            yield [];
            $head = ['Kode', 'Produk nonaktif atau tidak dilacak', 'Satuan', 'Stok', 'Keterangan'];
            yield $costing ? [...$head, 'Nilai (Rp)'] : $head;
            foreach ($report['excluded'] as $i) {
                $line = [$i['code'], $i['name'], $i['unit'], self::qty($i['qtyMilli']), $i['reason'] === 'inactive' ? 'Nonaktif' : 'Stok tidak dilacak'];
                yield $costing ? [...$line, $i['value']] : $line;
            }
            if ($costing) {
                yield ['Nilai di luar nilai stok (Rp)', $report['excludedValue']];
            }
        }
    }

    private static function profit(array $s, array $report): array
    {
        $rows = [['Kode', 'Produk', 'Satuan', 'Terjual', 'Penjualan bersih (Rp)', 'HPP (Rp)', 'Laba kotor (Rp)', 'HPP belum lengkap']];
        foreach ($report['products'] as $p) {
            $rows[] = [$p['code'], $p['name'], $p['unit'], self::qty($p['qtyMilli']), $p['amount'], $p['cost'], $p['profit'], $p['costMissing'] ? 'Ya' : null];
        }
        $c = $report['costing'];
        $rows[] = ['Total', null, null, null, $s['net'], $c['cost'], $c['profit'], null];

        return $rows;
    }
}
