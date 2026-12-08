// Presentation and state helpers of SCR-BACKUP (docs/09 §6.4, §7, §11). Pure functions over the props that
// App\Support\Backup\BackupStatus builds, so they can be tested without a page.

export type RunStatus = 'QUEUED' | 'RUNNING' | 'VERIFIED' | 'FAILED' | 'PRUNED';
export type TransferStage = 'STARTED' | 'FILE_VERIFIED' | 'TRANSFER_FAILED' | 'EXTERNAL_CONFIRMED';
export type TransferMethod = 'FSA' | 'DOWNLOAD' | 'CHECK';

export type Transfer = {
    id: number;
    method: TransferMethod;
    stage: TransferStage;
    sha256: string | null;
    drive_label: string | null;
    reason: string | null;
    user_id: number | null;
    at: string | null;
};

export type Run = {
    uuid: string;
    kind: 'daily' | 'manual' | 'pre-migration' | 'pre-recovery';
    status: RunStatus;
    key_id: string | null;
    file_name: string | null;
    size: number | null;
    sha256: string | null;
    failure_reason: string | null;
    queued_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    transfers: Transfer[];
};

export type Summary = {
    key: { set: boolean; key_id: string | null };
    last_automatic: Omit<Run, 'transfers'> | null;
    last_verified: Omit<Run, 'transfers'> | null;
    last_external: {
        stage: TransferStage;
        method: TransferMethod;
        drive_label: string | null;
        at: string | null;
        backup_uuid: string | null;
    } | null;
    disk: { free_bytes: number | null; total_bytes: number | null; used_percent: number | null };
    worker: { last_heartbeat_at: string | null; version: string | null };
    warnings: string[];
};

export type History = {
    data: Run[];
    page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number;
    people: Record<string, string>;
};

export const KIND_LABELS: Record<Run['kind'], string> = {
    daily: 'Harian',
    manual: 'Manual',
    'pre-migration': 'Sebelum migrasi',
    'pre-recovery': 'Sebelum pemulihan',
};

export const STATUS_LABELS: Record<RunStatus, string> = {
    QUEUED: 'Menunggu pekerja',
    RUNNING: 'Sedang dibuat',
    VERIFIED: 'Terverifikasi',
    FAILED: 'Gagal',
    PRUNED: 'Dihapus (retensi)',
};

const FAILURE_LABELS: Record<string, string> = {
    NO_KEY: 'Kunci backup belum diatur.',
    DISK_LOW: 'Ruang disk server tidak cukup.',
    LOCK_TIMEOUT: 'Backup atau pemulihan lain menahan antrean terlalu lama.',
    DUMP_FAILED: 'Database gagal disalin.',
    WRITE_FAILED: 'Berkas backup gagal ditulis.',
    VERIFY_FAILED: 'Pemeriksaan berkas backup gagal.',
    WORKER_RESTART: 'Pekerja berhenti saat backup berjalan.',
    UNEXPECTED: 'Terjadi kesalahan tak terduga di server.',
};

export function failureText(reason: string | null): string {
    return reason === null ? 'Alasan tidak diketahui.' : (FAILURE_LABELS[reason] ?? `Alasan: ${reason}.`);
}

/** Warning texts of docs/09 §6.4 and §11; the thresholds are the ones BackupStatus applies. */
export function warningText(code: string, summary: Summary): string | null {
    switch (code) {
        case 'NO_KEY':
            return 'Kunci backup belum diatur. Atur kunci dulu, baru backup bisa dibuat.';
        case 'BACKUP_FAILED':
            return 'Backup terakhir gagal. Lihat alasannya di riwayat, lalu buat backup lagi.';
        case 'BACKUP_OVERDUE':
            return 'Belum ada backup terverifikasi dalam 26 jam terakhir.';
        case 'EXTERNAL_OVERDUE':
            return summary.last_external === null
                ? 'Belum pernah ada salinan di drive eksternal. Simpan backup terbaru ke drive Anda.'
                : 'Belum ada salinan di drive eksternal dalam 7 hari terakhir. Simpan backup terbaru ke drive Anda.';
        case 'DISK_HIGH':
            return `Ruang disk backup di server terpakai ${formatPercent(summary.disk.used_percent)}.`;
        case 'WORKER_STALE':
            return 'Pekerja backup di server tidak aktif. Backup baru tidak diproses sampai pekerja berjalan lagi.';
        default:
            return null;
    }
}

export function formatPercent(value: number | null): string {
    return value === null ? '-' : `${value.toLocaleString('id-ID', { maximumFractionDigits: 1 })}%`;
}

/** 1024-based sizes with a decimal comma: "812 B", "12,4 MB", "1,5 GB". */
export function formatBytes(bytes: number | null): string {
    if (bytes === null) return '-';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let value = bytes;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    const text =
        unit === 0
            ? String(value)
            : value.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    return `${text} ${units[unit]}`;
}

/** What the owner may do with a package's transfers so far (docs/09 §7). */
export type CopyState = {
    /** A FILE_VERIFIED stage exists: the file on a drive matched the package. */
    verified: boolean;
    /** The owner confirmed the copy after the latest FILE_VERIFIED. */
    confirmed: boolean;
    /** A plain download was started and nothing came after it. */
    awaitingCheck: boolean;
    /** The last attempt failed. */
    failed: boolean;
};

export function copyState(transfers: Transfer[]): CopyState {
    let lastVerified = -1;
    transfers.forEach((t, i) => {
        if (t.stage === 'FILE_VERIFIED') lastVerified = i;
    });
    const last = transfers[transfers.length - 1];
    return {
        verified: lastVerified >= 0,
        confirmed: transfers.some((t, i) => t.stage === 'EXTERNAL_CONFIRMED' && i > lastVerified && lastVerified >= 0),
        awaitingCheck: last?.stage === 'STARTED' && last.method === 'DOWNLOAD',
        failed: last?.stage === 'TRANSFER_FAILED',
    };
}

/** One line of the stage history. The page never says "USB" on its own authority (docs/09 §7). */
export function stageText(t: Transfer, people: Record<string, string>): string {
    switch (t.stage) {
        case 'STARTED':
            return t.method === 'DOWNLOAD' ? 'Unduhan dimulai.' : 'Penyimpanan ke drive dimulai.';
        case 'FILE_VERIFIED':
            return t.method === 'CHECK'
                ? 'Berkas yang dipilih cocok dengan backup ini.'
                : 'Berkas tersimpan dan cocok dengan backup ini.';
        case 'TRANSFER_FAILED':
            return t.reason ? `Gagal: ${t.reason}` : 'Gagal.';
        case 'EXTERNAL_CONFIRMED': {
            const who = t.user_id !== null ? people[String(t.user_id)] : undefined;
            const label = t.drive_label ? ` (${t.drive_label})` : '';
            return `${who ? `${who} mengonfirmasi` : 'Dikonfirmasi'}: tersimpan di drive eksternal${label}.`;
        }
    }
}

/** A backup the ops worker has not finished: queued or running. */
export function isActive(run: Pick<Run, 'status'>): boolean {
    return run.status === 'QUEUED' || run.status === 'RUNNING';
}

/** When the run happened: the start, or the request while it still waits. */
export function runTime(run: Pick<Run, 'queued_at' | 'started_at'>): string | null {
    return run.started_at ?? run.queued_at;
}
