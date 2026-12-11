import { type KeyboardEvent, type PointerEvent, useId, useRef, useState } from 'react';

import { formatDate, formatMoney, formatMonth } from '@/lib/format';
import { compactMoney, niceCeil, shortDay } from '@/lib/reports';
import { cn } from '@/lib/utils';

export type TrendPoint = { label: string; value: number | null; baseline: number | null; final: boolean };

/**
 * The one trend chart of the owner's Beranda (COMMON-STANDARD §6.3): net sales as bars with the comparison
 * period as a line, on one axis. Drawn with CSS and one SVG polyline, no chart library. The running hour or
 * day is hatched and explained by a note; the peak is labelled directly; a tooltip follows the pointer, a
 * touch or the arrow keys; a table for screen readers carries every value. Geometry is display only.
 */
export type TrendUnit = 'hour' | 'day' | 'month';

const UNIT_WORDS: Record<TrendUnit, { per: string; each: string; head: string; running: string }> = {
    hour: { per: 'per jam', each: 'jam', head: 'Jam', running: 'Jam berjalan' },
    day: { per: 'per hari', each: 'hari', head: 'Tanggal', running: 'Hari berjalan' },
    month: { per: 'per bulan', each: 'bulan', head: 'Bulan', running: 'Bulan berjalan' },
};

export function TrendChart({
    points,
    unit,
    compareLabel,
}: {
    points: TrendPoint[];
    unit: TrendUnit;
    compareLabel: string;
}) {
    const tableId = useId();
    const plot = useRef<HTMLDivElement>(null);
    const [active, setActive] = useState<number | null>(null);
    const n = points.length;

    const values = points.flatMap((p) => [p.value, p.baseline]).filter((v): v is number => v !== null);
    const lo = Math.min(0, ...values);
    const hi = niceCeil(Math.max(1, ...values));
    const low = lo < 0 ? -niceCeil(-lo) : 0;
    const range = hi - low;
    const pct = (v: number) => ((v - low) / range) * 100;
    const zero = pct(0);

    const withValue = points.map((p, i) => ({ p, i })).filter((x) => x.p.value !== null);
    const peak = withValue.reduce<{ p: TrendPoint; i: number } | null>(
        (best, x) =>
            x.p.value !== null && x.p.value > 0 && (best === null || x.p.value > (best.p.value ?? 0)) ? x : best,
        null,
    );
    const lastWithValue = withValue.length ? withValue[withValue.length - 1].i : 0;

    const words = UNIT_WORDS[unit];
    const name = (p: TrendPoint) =>
        unit === 'hour' ? `Pukul ${p.label}` : unit === 'month' ? formatMonth(p.label) : formatDate(p.label);
    const tick = (p: TrendPoint, i: number) => {
        if (unit === 'hour') return i % 6 === 0 ? p.label.slice(0, 2) : null;
        if (unit === 'month') return n <= 12 || i % 3 === 0 ? formatMonth(p.label).slice(0, 3) : null;
        if (n <= 7) return shortDay(p.label);
        return i % 5 === 0 || i === n - 1 ? shortDay(p.label) : null;
    };

    const indexAt = (e: PointerEvent<HTMLDivElement>) => {
        const rect = plot.current?.getBoundingClientRect();
        if (!rect || rect.width === 0) return null;
        return Math.min(n - 1, Math.max(0, Math.floor(((e.clientX - rect.left) / rect.width) * n)));
    };

    const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
        const at = active ?? lastWithValue;
        const next =
            e.key === 'ArrowRight'
                ? Math.min(n - 1, at + 1)
                : e.key === 'ArrowLeft'
                  ? Math.max(0, at - 1)
                  : e.key === 'Home'
                    ? 0
                    : e.key === 'End'
                      ? n - 1
                      : null;
        if (e.key === 'Escape') {
            setActive(null);
            return;
        }
        if (next === null) return;
        e.preventDefault();
        setActive(next);
    };

    const line = points
        .map((p, i) => (p.baseline === null ? null : `${i + 0.5},${100 - pct(p.baseline)}`))
        .filter((x): x is string => x !== null)
        .join(' ');

    const shown = active === null ? null : points[active];
    const align = active === null ? 'center' : active < n * 0.25 ? 'start' : active > n * 0.75 ? 'end' : 'center';
    const summary = peak
        ? `Penjualan bersih tertinggi ${formatMoney(peak.p.value ?? 0)} pada ${unit === 'hour' ? `pukul ${peak.p.label}` : name(peak.p)}.`
        : 'Belum ada penjualan pada periode ini.';

    return (
        <figure className="m-0" data-testid="trend-chart">
            <div className="mb-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground">
                <span className="inline-flex items-center gap-1.5">
                    <span aria-hidden className="size-2.5 rounded-[2px] bg-chart-1" />
                    Penjualan bersih
                </span>
                <span className="inline-flex items-center gap-1.5">
                    <span aria-hidden className="h-0.5 w-4 rounded-full bg-chart-2" />
                    {compareLabel}
                </span>
                <span className="inline-flex items-center gap-1.5">
                    <span aria-hidden className="size-2.5 rounded-[2px] border border-chart-1" style={HATCH} />
                    {words.running}, belum final
                </span>
            </div>

            <div className="flex gap-2 pt-5">
                <div aria-hidden className="tabular relative h-44 w-12 shrink-0 text-[11px] text-muted-foreground">
                    {[hi, hi / 2].map((v) => (
                        <span key={v} className="absolute right-0 -translate-y-1/2" style={{ top: `${100 - pct(v)}%` }}>
                            {compactMoney(v).replace('Rp ', '')}
                        </span>
                    ))}
                    <span className="absolute right-0 -translate-y-1/2" style={{ top: `${100 - zero}%` }}>
                        0
                    </span>
                </div>

                <div className="min-w-0 flex-1">
                    <div
                        ref={plot}
                        tabIndex={0}
                        role="group"
                        aria-label={`Grafik penjualan bersih ${words.per}. ${summary} Gunakan panah kiri dan kanan untuk membaca tiap ${words.each}; rinciannya ada di tabel.`}
                        aria-describedby={tableId}
                        className="relative h-44 touch-pan-y rounded-sm outline-offset-4"
                        onPointerMove={(e) => setActive(indexAt(e))}
                        onPointerDown={(e) => setActive(indexAt(e))}
                        onPointerLeave={(e) => e.pointerType === 'mouse' && setActive(null)}
                        onBlur={() => setActive(null)}
                        onKeyDown={onKeyDown}
                    >
                        {[0, 50, 100].map((g) => (
                            <div
                                key={g}
                                aria-hidden
                                className={cn(
                                    'absolute inset-x-0 border-t',
                                    g === 0 ? 'border-border' : 'border-dashed border-border/70',
                                )}
                                style={{ top: `${100 - pct(low + (range * g) / 100)}%` }}
                            />
                        ))}
                        {lo < 0 && (
                            <div
                                aria-hidden
                                className="absolute inset-x-0 border-t border-foreground/30"
                                style={{ top: `${100 - zero}%` }}
                            />
                        )}

                        <div aria-hidden className="absolute inset-0 flex">
                            {points.map((p, i) => {
                                const v = p.value;
                                const top = v === null ? 0 : Math.max(v, 0);
                                const bottom = v === null ? 0 : Math.min(v, 0);
                                return (
                                    <div
                                        key={p.label}
                                        className={cn('relative h-full flex-1', active === i && 'bg-accent/70')}
                                    >
                                        {v !== null && v !== 0 && (
                                            <div
                                                className={cn(
                                                    'absolute inset-x-[12%] rounded-t-[2px] bg-chart-1',
                                                    !p.final && 'border border-chart-1 bg-transparent',
                                                )}
                                                style={{
                                                    bottom: `${pct(bottom)}%`,
                                                    height: `${Math.max(((top - bottom) / range) * 100, 0.8)}%`,
                                                    ...(p.final ? null : HATCH),
                                                }}
                                            />
                                        )}
                                    </div>
                                );
                            })}
                        </div>

                        {line && (
                            <svg
                                aria-hidden
                                className="pointer-events-none absolute inset-0 size-full overflow-visible"
                                viewBox={`0 0 ${n} 100`}
                                preserveAspectRatio="none"
                            >
                                <polyline
                                    points={line}
                                    fill="none"
                                    stroke="var(--chart-2)"
                                    strokeWidth={2}
                                    strokeLinejoin="round"
                                    strokeLinecap="round"
                                    vectorEffect="non-scaling-stroke"
                                />
                            </svg>
                        )}

                        {peak && active === null && (
                            <span
                                aria-hidden
                                data-testid="trend-peak"
                                className={cn(
                                    'tabular pointer-events-none absolute text-[11px] leading-4 font-medium whitespace-nowrap text-foreground',
                                    peak.i < n * 0.25
                                        ? 'translate-x-0'
                                        : peak.i > n * 0.75
                                          ? '-translate-x-full'
                                          : '-translate-x-1/2',
                                )}
                                style={{
                                    left: `${((peak.i + (peak.i < n * 0.25 ? 0.1 : peak.i > n * 0.75 ? 0.9 : 0.5)) / n) * 100}%`,
                                    bottom: `calc(${pct(peak.p.value ?? 0)}% + 2px)`,
                                }}
                            >
                                {formatMoney(peak.p.value ?? 0)}
                            </span>
                        )}

                        {shown && (
                            <div
                                role="status"
                                data-testid="trend-tooltip"
                                className={cn(
                                    'pointer-events-none absolute top-0 z-10 min-w-40 rounded-md border bg-background p-2 text-xs shadow-raised',
                                    align === 'center' && '-translate-x-1/2',
                                    align === 'end' && '-translate-x-full',
                                )}
                                style={{
                                    left: `${((active ?? 0) + (align === 'start' ? 0 : align === 'end' ? 1 : 0.5)) * (100 / n)}%`,
                                }}
                            >
                                <div className="font-medium">{name(shown)}</div>
                                <div className="tabular mt-1 flex justify-between gap-3">
                                    <span className="text-muted-foreground">Penjualan bersih</span>
                                    <span className="font-medium">
                                        {shown.value === null ? 'Belum ada' : formatMoney(shown.value)}
                                    </span>
                                </div>
                                <div className="tabular flex justify-between gap-3">
                                    <span className="text-muted-foreground">{compareLabel}</span>
                                    <span>{shown.baseline === null ? '–' : formatMoney(shown.baseline)}</span>
                                </div>
                                {shown.value !== null && !shown.final && (
                                    <div className="mt-1 text-muted-foreground">{words.running}, belum final</div>
                                )}
                            </div>
                        )}
                    </div>

                    <div aria-hidden className="tabular relative mt-1 flex h-4 text-[11px] text-muted-foreground">
                        {points.map((p, i) => (
                            <span key={p.label} className="relative flex-1">
                                {tick(p, i) && (
                                    <span className="absolute left-1/2 -translate-x-1/2 whitespace-nowrap">
                                        {tick(p, i)}
                                    </span>
                                )}
                            </span>
                        ))}
                    </div>
                </div>
            </div>

            <div className="sr-only">
                <table id={tableId} data-testid="trend-table">
                    <caption>
                        Penjualan bersih {words.per} dan pembandingnya ({compareLabel})
                    </caption>
                    <thead>
                        <tr>
                            <th scope="col">{words.head}</th>
                            <th scope="col">Penjualan bersih</th>
                            <th scope="col">{compareLabel}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {points.map((p) => (
                            <tr key={p.label}>
                                <th scope="row">{unit === 'hour' ? p.label : name(p)}</th>
                                <td>
                                    {p.value === null ? 'Belum ada' : formatMoney(p.value)}
                                    {p.value !== null && !p.final ? ' (belum final)' : ''}
                                </td>
                                <td>{p.baseline === null ? '–' : formatMoney(p.baseline)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </figure>
    );
}

/** Hatching of the unfinished hour or day: a lighter tint crossed by diagonal strokes of the series colour. */
const HATCH = {
    backgroundImage:
        'repeating-linear-gradient(135deg, var(--chart-1) 0 1.5px, transparent 1.5px 5px), linear-gradient(color-mix(in oklab, var(--chart-1) 25%, transparent), color-mix(in oklab, var(--chart-1) 25%, transparent))',
} as const;
