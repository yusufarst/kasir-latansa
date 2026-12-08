import { Archive, CircleCheck, CircleX, EllipsisVertical, HardDriveUpload } from 'lucide-react';

import type { Busy, Notice } from '@/components/backup/use-copy';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import {
    copyState,
    failureText,
    formatBytes,
    isActive,
    KIND_LABELS,
    type Run,
    runTime,
    STATUS_LABELS,
    stageText,
} from '@/lib/backup';
import type { Progress } from '@/lib/backup-transfer';
import { formatDateCompact, formatDateTimeCompact, formatTimeSeconds } from '@/lib/format';
import { cn } from '@/lib/utils';

/** Column grid shared by the header and the rows from 768 px; phones stack the same facts in two lines. */
export const ROW_GRID = 'md:grid md:grid-cols-[13rem_9rem_6rem_minmax(0,1fr)] md:items-center md:gap-x-4';

function ResultBadge({ run }: { run: Run }) {
    const base = 'border-transparent';
    if (run.status === 'VERIFIED')
        return (
            <Badge className={cn(base, 'bg-success-tint text-success')}>
                <CircleCheck aria-hidden />
                {STATUS_LABELS.VERIFIED}
            </Badge>
        );
    if (run.status === 'FAILED')
        return (
            <Badge className={cn(base, 'bg-destructive-tint text-destructive')}>
                <CircleX aria-hidden />
                {STATUS_LABELS.FAILED}
            </Badge>
        );
    if (run.status === 'PRUNED')
        return (
            <Badge className={cn(base, 'bg-muted text-muted-foreground')}>
                <Archive aria-hidden />
                {STATUS_LABELS.PRUNED}
            </Badge>
        );
    return (
        <Badge className={cn(base, 'bg-warning-tint text-warning')}>
            <Spinner className="size-3" />
            {STATUS_LABELS[run.status]}
        </Badge>
    );
}

function progressText(progress: Progress | null, action: NonNullable<Busy>['action']): string {
    if (action === 'download') return 'Menyiapkan unduhan…';
    if (action === 'confirm') return 'Menyimpan…';
    if (progress === null) return action === 'check' ? 'Memeriksa berkas…' : 'Membuka dialog simpan…';
    const percent = progress.total > 0 ? Math.min(100, Math.floor((progress.done / progress.total) * 100)) : 0;
    const verb = progress.phase === 'saving' ? 'Menyimpan' : 'Memeriksa berkas';
    return `${verb}… ${formatBytes(progress.done)} dari ${formatBytes(progress.total)} (${percent}%)`;
}

export type CopyActions = {
    /** The browser has the save dialog (Chrome and Edge on a computer). */
    fsa: boolean;
    busy: Busy;
    progress: Progress | null;
    notice: Notice | null;
    online: boolean;
    onSave: (run: Run) => void;
    onDownload: (run: Run) => void;
    onCheck: (run: Run) => void;
    onConfirm: (run: Run) => void;
};

/** One backup in the history: when, kind, size, result, the transfer stages and what can be done with the file. */
export function RunRow({
    run,
    no,
    people,
    copy,
}: {
    run: Run;
    no: number;
    people: Record<string, string>;
    copy: CopyActions;
}) {
    const when = runTime(run);
    const state = copyState(run.transfers);
    const here = copy.busy?.uuid === run.uuid;
    const blocked = copy.busy !== null || !copy.online;
    const notice = copy.notice?.uuid === run.uuid ? copy.notice : null;
    const downloadFailed = state.failed && run.transfers[run.transfers.length - 1]?.method === 'DOWNLOAD';

    return (
        <li className="px-4 py-3" data-run={run.uuid}>
            <div className="flex items-start gap-3">
                <span className="tabular w-7 shrink-0 pt-0.5 text-right text-sm text-muted-foreground">{no}.</span>
                <div className={cn('min-w-0 flex-1', ROW_GRID)}>
                    <p className="tabular font-medium">
                        {when ? formatDateCompact(when) : '-'}{' '}
                        <span className="font-normal text-muted-foreground">
                            {when ? `${formatTimeSeconds(when)} WIB` : ''}
                        </span>
                    </p>
                    <div className="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm md:contents">
                        <span className="text-muted-foreground md:text-foreground">{KIND_LABELS[run.kind]}</span>
                        <span className="tabular text-muted-foreground md:text-foreground">
                            {formatBytes(run.size)}
                        </span>
                        <span>
                            <ResultBadge run={run} />
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-2 grid gap-2 pl-10">
                {isActive(run) && (
                    <p role="status" className="text-sm text-muted-foreground">
                        {run.status === 'QUEUED'
                            ? 'Backup menunggu pekerja di server.'
                            : 'Backup sedang dibuat dan diperiksa. Halaman ini diperbarui otomatis.'}
                    </p>
                )}
                {run.status === 'FAILED' && (
                    <p className="text-sm text-destructive">{failureText(run.failure_reason)}</p>
                )}

                {run.transfers.length > 0 && (
                    <ol className="grid gap-0.5 text-sm text-muted-foreground" aria-label="Tahapan salinan">
                        {run.transfers.map((t) => (
                            <li key={t.id} className={cn(t.stage === 'TRANSFER_FAILED' && 'text-destructive')}>
                                <span className="tabular">{t.at ? `${formatDateTimeCompact(t.at)} · ` : ''}</span>
                                {stageText(t, people)}
                            </li>
                        ))}
                    </ol>
                )}

                {here && copy.busy && (
                    <p role="status" aria-live="polite" className="tabular text-sm font-medium">
                        {progressText(copy.progress, copy.busy.action)}
                    </p>
                )}
                {!here && notice && (
                    <p
                        role={notice.tone === 'error' ? 'alert' : 'status'}
                        className={cn(
                            'text-sm',
                            notice.tone === 'error' ? 'text-destructive' : 'text-muted-foreground',
                        )}
                    >
                        {notice.text}
                    </p>
                )}

                {run.status === 'VERIFIED' && (
                    <div className="flex flex-wrap items-center gap-2">
                        {copy.fsa ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="BKP-SAVE"
                                disabled={blocked}
                                onClick={() => copy.onSave(run)}
                                className="max-md:flex-1"
                            >
                                {here && copy.busy?.action === 'save' ? <Spinner /> : <HardDriveUpload aria-hidden />}
                                {state.failed && !downloadFailed ? 'Coba lagi' : 'Simpan ke drive eksternal'}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="BKP-DOWNLOAD"
                                disabled={blocked}
                                onClick={() => copy.onDownload(run)}
                                className="max-md:flex-1"
                            >
                                {here && copy.busy?.action === 'download' && <Spinner />}
                                {downloadFailed ? 'Coba lagi' : 'Unduh berkas'}
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-action="BKP-CHECK"
                            disabled={blocked}
                            onClick={() => copy.onCheck(run)}
                            className="max-md:flex-1"
                        >
                            {here && copy.busy?.action === 'check' && <Spinner />}
                            Periksa berkas di drive
                        </Button>
                        {state.verified && !state.confirmed && (
                            <Button
                                type="button"
                                size="sm"
                                data-action="BKP-CONFIRM-EXT"
                                disabled={blocked}
                                onClick={() => copy.onConfirm(run)}
                                className="max-md:flex-1"
                            >
                                Catat salinan eksternal
                            </Button>
                        )}
                        {copy.fsa && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        data-action="BKP-DOWNLOAD"
                                        disabled={blocked}
                                        aria-label="Aksi lainnya untuk backup ini"
                                    >
                                        <EllipsisVertical aria-hidden />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem data-action="BKP-DOWNLOAD" onSelect={() => copy.onDownload(run)}>
                                        Unduh berkas
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}
                    </div>
                )}
            </div>
        </li>
    );
}
