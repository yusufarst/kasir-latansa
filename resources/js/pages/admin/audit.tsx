import { Head, router, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import { Field } from '@/components/app/field';
import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime } from '@/lib/format';
import { requestJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { index } from '@/routes/admin/audit';

type Entry = {
    id: number;
    at: string;
    event: string;
    label: string;
    user: string | null;
    username: string | null;
    approver: string | null;
    outlet: string | null;
    subject: string | null;
    subjectType: string | null;
    ip: string | null;
    data: Record<string, unknown>;
};
type Filters = { from: string; to: string; user: number | null; event: string | null };
type Props = {
    entries: Entry[];
    nextCursor: number | null;
    filters: Filters;
    users: { id: number; name: string; username: string }[];
    events: { area: string; events: { value: string; label: string }[] }[];
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

const KEY_LABELS: Record<string, string> = {
    name: 'Nama',
    code: 'Kode',
    role: 'Peran',
    outlets: 'Outlet',
    address: 'Alamat',
    phone: 'Telepon',
    receipt_header: 'Teks atas struk',
    receipt_footer: 'Teks bawah struk',
    allow_negative_stock: 'Stok minus diizinkan',
    requires_reference: 'Minta no. referensi',
    sort_order: 'Urutan',
    is_active: 'Aktif',
    allows_decimal: 'Boleh desimal',
    price: 'Harga',
};

function show(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? 'Ya' : 'Tidak';
    if (Array.isArray(value)) return value.map(show).join(' → ');
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

/** An entry's change data: a pair [old, new] reads "old → new"; everything else is shown as stored. */
function Details({ entry }: { entry: Entry }) {
    const rows: [string, ReactNode][] = [
        ['Pengguna', entry.user ? `${entry.user} (@${entry.username})` : 'Tanpa pengguna'],
        ...(entry.approver ? ([['Penyetuju', entry.approver]] as [string, ReactNode][]) : []),
        ['Outlet', entry.outlet ?? '—'],
        ['Objek', entry.subject ? `${entry.subject}${entry.subjectType ? ` (${entry.subjectType})` : ''}` : '—'],
        ['Alamat IP', entry.ip ?? '—'],
        ...Object.entries(entry.data).map(([k, v]): [string, ReactNode] => [KEY_LABELS[k] ?? k, show(v)]),
    ];
    return (
        <dl className="grid gap-x-4 gap-y-1 border-t bg-muted/40 px-4 py-3 text-sm sm:grid-cols-[10rem_minmax(0,1fr)]">
            {rows.map(([k, v], i) => (
                <div key={`${k}-${i}`} className="grid gap-0.5 sm:contents">
                    <dt className="text-muted-foreground">{k}</dt>
                    <dd className="min-w-0 break-words whitespace-pre-line">{v}</dd>
                </div>
            ))}
        </dl>
    );
}

function Row({ entry }: { entry: Entry }) {
    const [open, setOpen] = useState(false);
    return (
        <li>
            <button
                type="button"
                data-action="AUD-FILTER"
                aria-expanded={open}
                onClick={() => setOpen(!open)}
                className="flex min-h-14 w-full items-start gap-3 px-4 py-3 text-left [@media(hover:hover)]:hover:bg-accent/60"
            >
                <span className="min-w-0 flex-1">
                    <span className="block font-medium">{entry.label}</span>
                    <span className="block truncate text-sm text-muted-foreground">
                        {[entry.user ?? 'Tanpa pengguna', entry.subject].filter(Boolean).join(' · ')}
                    </span>
                    <span className="tabular text-caption block text-muted-foreground">
                        {formatDateTime(entry.at, true)}
                    </span>
                </span>
                <ChevronDown
                    className={cn(
                        'mt-1 size-4 shrink-0 text-muted-foreground transition-transform',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </button>
            {open && <Details entry={entry} />}
        </li>
    );
}

/** The loaded rows plus "Muat lebih banyak" (AUD-MORE): the next cursor page is fetched and appended. */
function EntryList({
    first,
    nextCursor,
    query,
}: {
    first: Entry[];
    nextCursor: number | null;
    query: Record<string, string>;
}) {
    const [rows, setRows] = useState(first);
    const [cursor, setCursor] = useState(nextCursor);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);

    const more = async () => {
        if (cursor === null || loading) return;
        setLoading(true);
        setFailed(false);
        try {
            const { data } = await requestJson<{ entries: Entry[]; nextCursor: number | null }>(
                'GET',
                index.url({ query: { ...query, cursor: String(cursor) } }),
            );
            setRows((r) => [...r, ...data.entries.filter((e) => !r.some((x) => x.id === e.id))]);
            setCursor(data.nextCursor);
        } catch {
            setFailed(true);
        } finally {
            setLoading(false);
        }
    };

    if (rows.length === 0) return <ListEmpty message="Tidak ada aktivitas pada periode ini." />;

    return (
        <>
            <ul className="divide-y overflow-hidden rounded-[10px] border bg-background" aria-label="Daftar aktivitas">
                {rows.map((e) => (
                    <Row key={e.id} entry={e} />
                ))}
            </ul>
            <div className="mt-4 flex flex-col items-center gap-2">
                {failed && (
                    <p role="alert" className="text-sm text-destructive">
                        Gagal memuat. Coba lagi.
                    </p>
                )}
                {cursor !== null && (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="AUD-MORE"
                        disabled={loading}
                        onClick={() => void more()}
                        className="w-full sm:w-auto"
                    >
                        {loading && <Spinner />}
                        Muat lebih banyak
                    </Button>
                )}
            </div>
        </>
    );
}

function toQuery(f: Filters): Record<string, string> {
    const out: Record<string, string> = { from: f.from, to: f.to };
    if (f.user) out.user = String(f.user);
    if (f.event) out.event = f.event;
    return out;
}

/** SCR-AUDIT, Log aktivitas: newest first; filters by date range (up to 366 days), user and event type. */
export default function Audit({ entries, nextCursor, filters, users, events }: Props) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [draft, setDraft] = useState({ from: filters.from, to: filters.to });
    const apply = (next: Partial<Filters>) => {
        const q = toQuery({ ...filters, ...draft, ...next });
        if (!q.from || !q.to) return;
        router.get(index.url({ query: q }), {}, { preserveState: true, replace: true });
    };
    const setDate = (key: 'from' | 'to', value: string) => {
        setDraft((d) => ({ ...d, [key]: value }));
        if (value) apply({ [key]: value });
    };

    return (
        <PageBody width="reading">
            <Head title="Log aktivitas" />
            <PageHeader title="Log aktivitas" context="Terbaru di atas. Catatan tidak bisa diubah atau dihapus." />

            <div className="mb-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Field label="Dari tanggal" error={errors.from}>
                    <Input
                        type="date"
                        name="from"
                        data-action="AUD-FILTER"
                        value={draft.from}
                        max={draft.to || undefined}
                        onChange={(e) => setDate('from', e.target.value)}
                    />
                </Field>
                <Field label="Sampai tanggal" error={errors.to}>
                    <Input
                        type="date"
                        name="to"
                        data-action="AUD-FILTER"
                        value={draft.to}
                        min={draft.from || undefined}
                        onChange={(e) => setDate('to', e.target.value)}
                    />
                </Field>
                <Field label="Pengguna" error={errors.user}>
                    <select
                        name="user"
                        data-action="AUD-FILTER"
                        className={selectClass}
                        value={filters.user ?? ''}
                        onChange={(e) => apply({ user: e.target.value ? Number(e.target.value) : null })}
                    >
                        <option value="">Semua pengguna</option>
                        {users.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name} (@{u.username})
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Jenis" error={errors.event}>
                    <select
                        name="event"
                        data-action="AUD-FILTER"
                        className={selectClass}
                        value={filters.event ?? ''}
                        onChange={(e) => apply({ event: e.target.value || null })}
                    >
                        <option value="">Semua jenis</option>
                        {events.map((g) => (
                            <optgroup key={g.area} label={g.area}>
                                {g.events.map((ev) => (
                                    <option key={ev.value} value={ev.value}>
                                        {ev.label}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </select>
                </Field>
            </div>

            <EntryList
                key={`${filters.from}|${filters.to}|${filters.user ?? ''}|${filters.event ?? ''}|${entries[0]?.id ?? 0}`}
                first={entries}
                nextCursor={nextCursor}
                query={toQuery(filters)}
            />
        </PageBody>
    );
}

Audit.layout = { title: 'Log aktivitas' };
