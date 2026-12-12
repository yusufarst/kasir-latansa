import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';

import { cn } from '@/lib/utils';

export type Column<T> = {
    key: string;
    label: string;
    cell: (row: T) => ReactNode;
    align?: 'left' | 'right';
    /** Server sort key from the list's whitelist. */
    sort?: string;
    className?: string;
};

export type SortState = { key: string; dir: 'asc' | 'desc' };

/**
 * Data list (COMMON-STANDARD §5.4): a table from 768 px with a sticky header, right-aligned tabular
 * numbers and the No. column first; two-line rows on phones led by "1.". No. is the paginator's `from`
 * plus the row index, so it follows every filter, sort and page (docs/02 §4).
 */
export function DataList<T>({
    rows,
    from,
    columns,
    rowKey,
    href,
    phoneRow,
    sort,
    onSort,
    caption,
    openAction,
    sortAction,
    rowAction,
}: {
    rows: T[];
    from: number;
    columns: Column<T>[];
    rowKey: (row: T) => string | number;
    href?: (row: T) => string;
    phoneRow: (row: T) => { title: ReactNode; figure?: ReactNode; secondary?: ReactNode; leading?: ReactNode };
    sort?: SortState;
    onSort?: (key: string) => void;
    caption: string;
    openAction?: string;
    sortAction?: string;
    /** A control of the row beside its link (never inside it): the last cell on tablets and desktops, the row end on phones. */
    rowAction?: (row: T) => ReactNode;
}) {
    return (
        <>
            <div className="hidden md:block">
                <table className="w-full border-collapse text-sm">
                    <caption className="sr-only">{caption}</caption>
                    <thead className="sticky top-0 z-10 bg-muted">
                        <tr>
                            <th
                                scope="col"
                                className="h-10 w-12 px-2 text-right text-xs font-medium text-muted-foreground lg:px-3"
                            >
                                No.
                            </th>
                            {columns.map((c) => (
                                <th
                                    key={c.key}
                                    scope="col"
                                    aria-sort={
                                        sort !== undefined && sort.key === c.sort
                                            ? sort?.dir === 'asc'
                                                ? 'ascending'
                                                : 'descending'
                                            : undefined
                                    }
                                    className={cn(
                                        'h-10 px-2 text-xs font-medium whitespace-nowrap text-muted-foreground lg:px-3',
                                        c.align === 'right' ? 'text-right' : 'text-left',
                                        c.className,
                                    )}
                                >
                                    {c.sort && onSort ? (
                                        <button
                                            type="button"
                                            data-action={sortAction}
                                            onClick={() => onSort(c.sort as string)}
                                            className={cn(
                                                'inline-flex items-center gap-1 rounded-sm',
                                                c.align === 'right' && 'flex-row-reverse',
                                            )}
                                        >
                                            {c.label}
                                            {sort?.key === c.sort &&
                                                (sort.dir === 'asc' ? (
                                                    <ArrowUp className="size-3" aria-hidden />
                                                ) : (
                                                    <ArrowDown className="size-3" aria-hidden />
                                                ))}
                                        </button>
                                    ) : (
                                        c.label
                                    )}
                                </th>
                            ))}
                            {rowAction && (
                                <th scope="col" className="w-px px-2 lg:px-3">
                                    <span className="sr-only">Tindakan</span>
                                </th>
                            )}
                            {href && <th scope="col" className="w-8" aria-label="Buka" />}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, i) => (
                            <tr
                                key={rowKey(row)}
                                className="border-b last:border-b-0 [@media(hover:hover)]:hover:bg-accent/60"
                            >
                                <td className="tabular h-10 px-2 text-right text-muted-foreground lg:px-3">
                                    {from + i}
                                </td>
                                {columns.map((c, ci) => (
                                    <td
                                        key={c.key}
                                        className={cn(
                                            'px-2 py-2 lg:px-3',
                                            c.align === 'right' && 'tabular text-right',
                                            c.className,
                                        )}
                                    >
                                        {ci === 0 && href ? (
                                            <Link
                                                href={href(row)}
                                                data-action={openAction}
                                                className="font-medium underline-offset-4 hover:underline"
                                            >
                                                {c.cell(row)}
                                            </Link>
                                        ) : (
                                            c.cell(row)
                                        )}
                                    </td>
                                ))}
                                {rowAction && <td className="px-2 py-1 text-right lg:px-3">{rowAction(row)}</td>}
                                {href && (
                                    <td className="pr-2 text-muted-foreground">
                                        <ChevronRight className="size-4" aria-hidden />
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <ul className="divide-y md:hidden" aria-label={caption}>
                {rows.map((row, i) => {
                    const r = phoneRow(row);
                    const content = (
                        <>
                            <span className="tabular w-7 shrink-0 pt-0.5 text-right text-sm text-muted-foreground">
                                {from + i}.
                            </span>
                            {r.leading}
                            <span className="min-w-0 flex-1">
                                <span className="flex items-baseline justify-between gap-2">
                                    <span className="min-w-0 truncate font-medium">{r.title}</span>
                                    {r.figure && <span className="tabular shrink-0">{r.figure}</span>}
                                </span>
                                {r.secondary && (
                                    <span className="mt-0.5 block truncate text-sm text-muted-foreground">
                                        {r.secondary}
                                    </span>
                                )}
                            </span>
                            {href && (
                                <ChevronRight className="mt-0.5 size-4 shrink-0 text-muted-foreground" aria-hidden />
                            )}
                        </>
                    );
                    return (
                        <li key={rowKey(row)} className={cn(rowAction && 'flex items-center')}>
                            {href ? (
                                <Link
                                    href={href(row)}
                                    data-action={openAction}
                                    className="flex min-h-14 min-w-0 flex-1 items-start gap-3 px-4 py-2.5"
                                >
                                    {content}
                                </Link>
                            ) : (
                                <div className="flex min-h-14 min-w-0 flex-1 items-start gap-3 px-4 py-2.5">
                                    {content}
                                </div>
                            )}
                            {rowAction && <div className="shrink-0 pr-2">{rowAction(row)}</div>}
                        </li>
                    );
                })}
            </ul>
        </>
    );
}
