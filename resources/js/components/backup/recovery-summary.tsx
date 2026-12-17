import { CircleCheck, CircleX, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';

import { Alert } from '@/components/ui/alert';
import { formatBytes, KIND_LABELS, type Run } from '@/lib/backup';
import { formatDateCompact, formatTimeSeconds } from '@/lib/format';
import {
    COUNT_LABELS,
    DOC_TYPE_LABELS,
    lostRows,
    numberingNote,
    type RecoveryRequest,
    type Summary,
} from '@/lib/recovery';

const stamp = (iso: string | null | undefined) =>
    iso ? `${formatDateCompact(iso)} ${formatTimeSeconds(iso)} WIB` : '-';

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section aria-label={title} className="rounded-[10px] border bg-background">
            <h2 className="border-b px-4 py-3 text-base font-medium">{title}</h2>
            <div className="px-4 py-3">{children}</div>
        </section>
    );
}

function Facts({ rows }: { rows: [string, ReactNode][] }) {
    return (
        <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
            {rows.map(([label, value]) => (
                <div key={label} className="grid content-start gap-0.5">
                    <dt className="text-caption text-muted-foreground">{label}</dt>
                    <dd className="tabular break-words">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

/** What the package holds (docs/09 §9 step 3): its time, size, counts and the last number per outlet. */
export function PackageSummary({ summary }: { summary: Summary }) {
    const pkg = summary.package;
    return (
        <Card title="Isi backup">
            <Facts
                rows={[
                    ['Waktu backup', stamp(pkg.created_at)],
                    ['Jenis', KIND_LABELS[pkg.kind as Run['kind']] ?? pkg.kind],
                    ['Ukuran paket', formatBytes(pkg.size)],
                    ['Versi aplikasi', pkg.app_version || '-'],
                    ...Object.entries(COUNT_LABELS).map(
                        ([key, label]) =>
                            [label, (summary.counts[key] ?? 0).toLocaleString('id-ID')] as [string, ReactNode],
                    ),
                    [
                        'Berkas foto',
                        `${summary.files.count.toLocaleString('id-ID')} berkas, ${formatBytes(summary.files.bytes)}`,
                    ],
                ]}
            />
            {summary.last_numbers.length > 0 && (
                <div className="mt-4">
                    <h3 className="mb-1 text-sm font-medium">Nomor terakhir per outlet</h3>
                    <ul className="grid gap-1 text-sm">
                        {summary.last_numbers.map((n) => (
                            <li
                                key={`${n.outlet}-${n.doc_type}`}
                                className="tabular flex flex-wrap justify-between gap-x-4 border-b py-1 last:border-b-0"
                            >
                                <span>
                                    {n.outlet} · {DOC_TYPE_LABELS[n.doc_type] ?? n.doc_type}
                                </span>
                                <span className="text-muted-foreground">
                                    {formatDateCompact(n.business_date)} · nomor {n.last_no}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {!pkg.same_instance && (
                <p className="text-caption mt-3 text-muted-foreground">
                    Backup ini berasal dari server lain. Ini wajar untuk memulihkan ke server yang baru.
                </p>
            )}
            {summary.ledger !== 'included' && (
                <p className="text-caption mt-2 text-warning">
                    Paket ini tidak memuat catatan nomor, jadi penomoran akan dikunci setelah pemulihan sampai
                    rekonsiliasi nomor selesai.
                </p>
            )}
        </Card>
    );
}

/** What a recovery would throw away: whatever the live data holds after the package's time (docs/09 §9 step 3). */
export function LostSummary({ summary, restore }: { summary: Summary; restore: boolean }) {
    const rows = lostRows(summary);
    const title = restore ? 'Yang akan hilang' : 'Yang tidak ada di backup ini';
    return (
        <Card title={title}>
            <p className="text-caption mb-2 text-muted-foreground">
                Dicatat setelah {stamp(summary.package.created_at)}.
                {restore
                    ? ' Semua ini tidak ikut dipulihkan; database lama tetap disimpan.'
                    : ' Uji pemulihan tidak mengubahnya.'}
            </p>
            {rows.length === 0 ? (
                <p className="text-sm">Tidak ada transaksi atau perubahan setelah waktu backup ini.</p>
            ) : (
                <ul className="grid gap-1 text-sm">
                    {rows.map((r) => (
                        <li key={r.key} className="tabular flex justify-between gap-4 border-b py-1 last:border-b-0">
                            <span>{r.label}</span>
                            <span className="font-medium">{r.count.toLocaleString('id-ID')}</span>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

const CHECK_LABELS: Record<string, string> = {
    INTEGRITY: 'Saldo stok, biaya, dokumen dan shift cocok',
    IDENTITY: 'Identitas aplikasi cocok',
    SCHEMA: 'Struktur database sesuai rilis ini',
    GRANTS: 'Hak akses database terjaga',
    LIVE_IDENTITY: 'Database yang dipakai sekarang adalah hasil pemulihan',
    LIVE_SCHEMA: 'Struktur database yang dipakai sesuai rilis ini',
};

/** The result of a finished recovery or drill: the checks, the numbering, and where the old data went. */
export function ResultSummary({ request }: { request: RecoveryRequest }) {
    const drill = request.mode === 'drill';
    return (
        <div className="grid gap-4">
            {request.checks.length > 0 && (
                <Card title="Pemeriksaan hasil">
                    <ul className="grid gap-1.5 text-sm">
                        {request.checks.map((c) => (
                            <li key={c.id} className="flex items-start gap-2">
                                {c.ok ? (
                                    <CircleCheck aria-hidden className="mt-0.5 size-4 shrink-0 text-success" />
                                ) : (
                                    <CircleX aria-hidden className="mt-0.5 size-4 shrink-0 text-destructive" />
                                )}
                                <span>{CHECK_LABELS[c.id] ?? c.id}</span>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            {request.numbering && (
                <Alert
                    role="status"
                    className={
                        request.numbering.blocked
                            ? 'border-warning/40 bg-warning-tint text-warning'
                            : 'border-success/30 bg-success-tint text-success'
                    }
                >
                    {request.numbering.blocked ? <TriangleAlert aria-hidden /> : <CircleCheck aria-hidden />}
                    <div className="col-start-2 text-sm font-medium">
                        {numberingNote(request.numbering.register, request.mode)}
                        {request.numbering.raised > 0 && ` Nomor yang dinaikkan: ${request.numbering.raised}.`}
                    </div>
                </Alert>
            )}
            {request.backup_key?.changed && (
                <Alert
                    role="status"
                    data-testid="recovery-key-kept"
                    className="border-warning/40 bg-warning-tint text-warning"
                >
                    <TriangleAlert aria-hidden />
                    <div className="col-start-2 text-sm font-medium">
                        {request.backup_key.active
                            ? `Paket memakai kunci backup lain. Kunci yang aktif sebelum pemulihan tetap dipakai (${request.backup_key.active}).`
                            : 'Paket memakai kunci backup lain. Belum ada kunci backup aktif: atur kunci di Backup & Pemulihan.'}
                    </div>
                </Alert>
            )}
            {!drill && (
                <>
                    <Alert
                        role="status"
                        data-testid="recovery-credentials-note"
                        className="border-warning/40 bg-warning-tint text-warning"
                    >
                        <TriangleAlert aria-hidden />
                        <div className="col-start-2 text-sm font-medium">
                            Kata sandi dan status verifikasi dua langkah (2FA) akun kembali mengikuti isi paket
                            cadangan. Tinjau kembali kata sandi, PIN, dan status 2FA apabila ada perubahan kredensial
                            setelah waktu backup dibuat.
                        </div>
                    </Alert>
                    <Card title="Data lama">
                        <Facts
                            rows={[
                                ['Database lama (disimpan)', request.previous_database ?? '-'],
                                ['Folder berkas lama (disimpan)', request.previous_files ?? '-'],
                                ['Backup sebelum pemulihan', request.pre_backup?.file_name ?? '-'],
                            ]}
                        />
                        <p className="text-caption mt-3 text-muted-foreground">
                            Data lama tidak dihapus. Semua pengguna perlu masuk lagi.
                        </p>
                    </Card>
                </>
            )}
        </div>
    );
}
