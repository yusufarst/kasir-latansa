import { Link } from '@inertiajs/react';
import { CircleAlert, CircleCheck, KeyRound, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';

import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    formatBytes,
    formatPercent,
    KIND_LABELS,
    type Run,
    STATUS_LABELS,
    type Summary,
    warningText,
} from '@/lib/backup';
import { formatDateCompact, formatTimeSeconds } from '@/lib/format';
import { edit as keyEdit } from '@/routes/admin/backup/key';

const stamp = (iso: string | null) => (iso === null ? '-' : `${formatDateCompact(iso)} ${formatTimeSeconds(iso)} WIB`);

/** Failures and overdue copies (docs/09 §6.4): each warning is a sentence with what to do. */
export function Warnings({ summary }: { summary: Summary }) {
    const items = summary.warnings
        .map((code) => ({ code, text: warningText(code, summary) }))
        .filter((w) => w.text !== null);
    if (items.length === 0) return null;
    return (
        <ul className="mb-4 grid gap-2" aria-label="Peringatan backup">
            {items.map((w) => {
                const error = w.code === 'BACKUP_FAILED' || w.code === 'NO_KEY';
                return (
                    <li key={w.code}>
                        <Alert
                            role={error ? 'alert' : 'status'}
                            className={
                                error
                                    ? 'border-destructive/40 bg-destructive-tint text-destructive'
                                    : 'border-warning/40 bg-warning-tint text-warning'
                            }
                        >
                            {error ? <CircleAlert aria-hidden /> : <TriangleAlert aria-hidden />}
                            <div className="col-start-2 text-sm font-medium">{w.text}</div>
                        </Alert>
                    </li>
                );
            })}
        </ul>
    );
}

function Cell({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="grid content-start gap-0.5 bg-background px-4 py-3">
            <h2 className="text-caption font-normal text-muted-foreground">{label}</h2>
            {children}
        </div>
    );
}

const runResult = (run: Omit<Run, 'transfers'>) => `${STATUS_LABELS[run.status]}`;

/** The four status figures of docs/09 §11 as one divided strip, never separate cards. */
export function StatusStrip({ summary }: { summary: Summary }) {
    const attention = summary.warnings.some((w) =>
        ['NO_KEY', 'BACKUP_FAILED', 'BACKUP_OVERDUE', 'WORKER_STALE'].includes(w),
    );
    const external = summary.last_external;
    const verified = summary.last_verified;

    return (
        <section
            aria-label="Status backup"
            className="mb-6 grid gap-px overflow-hidden rounded-[10px] border bg-border md:grid-cols-2 xl:grid-cols-4"
        >
            <Cell label="Backup otomatis terakhir">
                {summary.last_automatic === null ? (
                    <p className="font-medium">Belum ada</p>
                ) : (
                    <>
                        <p className="font-medium">{runResult(summary.last_automatic)}</p>
                        <p className="tabular text-sm text-muted-foreground">
                            {stamp(summary.last_automatic.started_at ?? summary.last_automatic.queued_at)}
                        </p>
                        <p className="text-sm text-muted-foreground">{KIND_LABELS[summary.last_automatic.kind]}</p>
                    </>
                )}
            </Cell>
            <Cell label="Salinan drive eksternal terakhir">
                {external === null ? (
                    <p className="font-medium">Belum pernah</p>
                ) : (
                    <>
                        <p className="font-medium">
                            {external.stage === 'EXTERNAL_CONFIRMED' ? 'Dikonfirmasi pemilik' : 'Berkas cocok'}
                        </p>
                        <p className="tabular text-sm text-muted-foreground">{stamp(external.at)}</p>
                        {external.drive_label && (
                            <p className="text-sm text-muted-foreground">{external.drive_label}</p>
                        )}
                    </>
                )}
            </Cell>
            <Cell label="Kesehatan">
                <p className="flex items-center gap-1.5 font-medium">
                    {attention ? (
                        <TriangleAlert className="size-4 text-warning" aria-hidden />
                    ) : (
                        <CircleCheck className="size-4 text-success" aria-hidden />
                    )}
                    {attention ? 'Perlu perhatian' : 'Sehat'}
                </p>
                <p className="tabular text-sm text-muted-foreground">
                    Terverifikasi:{' '}
                    {verified === null ? 'belum ada' : stamp(verified.finished_at ?? verified.started_at)}
                </p>
                <p className="tabular text-sm text-muted-foreground">
                    Disk: {formatPercent(summary.disk.used_percent)} terpakai
                    {summary.disk.free_bytes !== null && `, sisa ${formatBytes(summary.disk.free_bytes)}`}
                </p>
            </Cell>
            <Cell label="Kunci backup">
                <p className="flex items-center gap-1.5 font-medium">
                    <KeyRound className="size-4 text-muted-foreground" aria-hidden />
                    {summary.key.set ? 'Terpasang' : 'Belum diatur'}
                </p>
                {summary.key.key_id && (
                    <p className="font-mono text-sm break-all text-muted-foreground">{summary.key.key_id}</p>
                )}
                <Button asChild variant="outline" size="sm" className="mt-1.5 w-fit">
                    <Link href={keyEdit.url()} data-action="BKP-KEY">
                        Atur kunci backup
                    </Link>
                </Button>
            </Cell>
        </section>
    );
}
