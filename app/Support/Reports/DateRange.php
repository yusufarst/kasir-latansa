<?php

namespace App\Support\Reports;

use Carbon\CarbonImmutable;

/**
 * The reporting period of Beranda and Laporan (VS16-B, REV-12, docs/DASHBOARD-DATA-CONTRACTS.md §2): a
 * preset or a custom range of WIB calendar dates, both ends inclusive, at most MAX_DAYS long and never
 * after today. Queries filter `business_date` BETWEEN from AND to (the WIB date of each transaction, BR-23);
 * instants, where needed, use the half-open UTC interval of BusinessTime::utcRange().
 *
 * The comparison period (baseline) is defined per preset: the same span one period earlier. For a period that
 * is still running (today, this month, this quarter, this year) the baseline covers the same elapsed span;
 * only "today" also cuts the baseline at the same time of day (`until`), as Beranda always did.
 */
final class DateRange
{
    public const MAX_DAYS = 366;

    public const EARLIEST = '2020-01-01';

    /** Preset keys in the order a picker shows them; `custom` takes from and to. */
    public const PRESETS = ['today', 'yesterday', '7d', '30d', 'this_month', 'last_month', 'this_quarter', 'this_year', 'last_year'];

    private function __construct(
        public readonly string $key,
        public readonly string $from,
        public readonly string $to,
        public readonly string $baselineFrom,
        public readonly string $baselineTo,
        public readonly ?string $baselineUntil,
        public readonly string $granularity,
        public readonly bool $partial,
    ) {}

    /**
     * Resolves a request's `period`, `from` and `to`. Returns the range, or an error message in Indonesian
     * and the offending field when the input is not a valid period (the caller falls back to `today`).
     *
     * @return array{0: self, 1: ?array{field: string, message: string}}
     */
    public static function resolve(?string $period, ?string $from, ?string $to, CarbonImmutable $now): array
    {
        $now = $now->setTimezone('Asia/Jakarta');
        $period = $period === null || $period === '' ? (($from !== null && $from !== '') || ($to !== null && $to !== '') ? 'custom' : 'today') : $period;
        if ($period !== 'custom') {
            if (! in_array($period, self::PRESETS, true)) {
                return [self::preset('today', $now), ['field' => 'period', 'message' => 'Periode tidak dikenal.']];
            }

            return [self::preset($period, $now), null];
        }
        $error = self::customError($from, $to, $now);
        if ($error !== null) {
            return [self::preset('today', $now), $error];
        }

        return [self::custom((string) $from, (string) $to, $now), null];
    }

    public static function preset(string $key, CarbonImmutable $now): self
    {
        $now = $now->setTimezone('Asia/Jakarta');
        $today = $now->startOfDay();
        $d = fn (CarbonImmutable $c) => $c->toDateString();

        switch ($key) {
            case 'today':
                $y = $today->subDay();

                return new self('today', $d($today), $d($today), $d($y), $d($y), $now->subDay()->utc()->toIso8601String(), 'hour', true);
            case 'yesterday':
                $y = $today->subDay();

                return new self('yesterday', $d($y), $d($y), $d($y->subDay()), $d($y->subDay()), null, 'hour', false);
            case '7d':
            case '30d':
                $days = $key === '7d' ? 7 : 30;
                $from = $today->subDays($days - 1);

                return new self($key, $d($from), $d($today), $d($from->subDays($days)), $d($from->subDay()), null, 'day', true);
            case 'this_month':
                $start = $today->startOfMonth();
                $prev = $start->subMonthNoOverflow();
                $bTo = $prev->addDays($today->day - 1)->min($prev->endOfMonth()->startOfDay());

                return new self('this_month', $d($start), $d($today), $d($prev), $d($bTo), null, 'day', true);
            case 'last_month':
                $start = $today->startOfMonth()->subMonthNoOverflow();
                $before = $start->subMonthNoOverflow();

                return new self('last_month', $d($start), $d($start->endOfMonth()), $d($before), $d($before->endOfMonth()), null, 'day', false);
            case 'this_quarter':
                $start = $today->firstOfQuarter();
                $prev = $start->subMonthsNoOverflow(3);
                $elapsed = (int) $start->diffInDays($today);
                $bTo = $prev->addDays($elapsed)->min($start->subDay());

                return new self('this_quarter', $d($start), $d($today), $d($prev), $d($bTo), null, 'day', true);
            case 'this_year':
                $start = $today->startOfYear();
                $prev = $start->subYear();
                $bTo = $prev->setDate($prev->year, $today->month, min($today->day, $prev->setDate($prev->year, $today->month, 1)->daysInMonth));

                return new self('this_year', $d($start), $d($today), $d($prev), $d($bTo), null, 'month', true);
            case 'last_year':
                $start = $today->startOfYear()->subYear();
                $before = $start->subYear();

                return new self('last_year', $d($start), $d($start->endOfYear()), $d($before), $d($before->endOfYear()), null, 'month', false);
        }

        throw new \InvalidArgumentException("Unknown period {$key}.");
    }

    /** A valid custom range: the baseline is the preceding range of the same length. */
    public static function custom(string $from, string $to, CarbonImmutable $now): self
    {
        $f = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'Asia/Jakarta');
        $t = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'Asia/Jakarta');
        $days = (int) $f->diffInDays($t) + 1;
        $today = $now->setTimezone('Asia/Jakarta')->toDateString();
        $granularity = $days === 1 ? 'hour' : ($days <= 92 ? 'day' : 'month');

        return new self('custom', $from, $to, $f->subDays($days)->toDateString(), $f->subDay()->toDateString(), null, $granularity, $to === $today);
    }

    /** @return ?array{field: string, message: string} */
    private static function customError(?string $from, ?string $to, CarbonImmutable $now): ?array
    {
        foreach (['from' => $from, 'to' => $to] as $field => $value) {
            if ($value === null || $value === '') {
                return ['field' => $field, 'message' => $field === 'from' ? 'Isi tanggal awal.' : 'Isi tanggal akhir.'];
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($date === false || $date->format('Y-m-d') !== $value) {
                return ['field' => $field, 'message' => 'Tanggal tidak valid. Gunakan format tanggal yang benar.'];
            }
        }
        $today = $now->setTimezone('Asia/Jakarta')->toDateString();
        if ($to < $from) {
            return ['field' => 'to', 'message' => 'Tanggal akhir sebelum tanggal awal.'];
        }
        if ($to > $today) {
            return ['field' => 'to', 'message' => 'Tanggal akhir tidak boleh melewati hari ini.'];
        }
        if ($from < self::EARLIEST) {
            return ['field' => 'from', 'message' => 'Tanggal awal terlalu lama.'];
        }
        $days = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
        if ($days > self::MAX_DAYS) {
            return ['field' => 'to', 'message' => 'Rentang paling lama '.self::MAX_DAYS.' hari.'];
        }

        return null;
    }

    public function days(): int
    {
        return (int) CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to)) + 1;
    }

    /** The query that reproduces this range in a link (preserve the scope while navigating). */
    public function query(): array
    {
        return $this->key === 'custom' ? ['period' => 'custom', 'from' => $this->from, 'to' => $this->to] : ['period' => $this->key];
    }

    /** The props shape of docs/DASHBOARD-DATA-CONTRACTS.md §2. */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'from' => $this->from, 'to' => $this->to, 'days' => $this->days(),
            'baselineFrom' => $this->baselineFrom, 'baselineTo' => $this->baselineTo, 'baselineUntil' => $this->baselineUntil,
            'granularity' => $this->granularity, 'partial' => $this->partial, 'query' => $this->query(),
            'presets' => self::PRESETS, 'maxDays' => self::MAX_DAYS, 'earliest' => self::EARLIEST,
        ];
    }
}
