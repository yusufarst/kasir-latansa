// Recovery (docs/09 §9, §9.1): the shapes the server sends and the small decisions the pages make from them,
// kept as plain functions so they can be tested without a browser.

import { normalizeGroup } from '@/lib/recovery-code';

export const PHRASE = 'PULIHKAN';
export const CODE_LENGTH = 24;

export type Mode = 'drill' | 'restore';

export const MODE_LABELS: Record<Mode, string> = { drill: 'Uji pemulihan', restore: 'Pulihkan data' };

export const MODE_HELP: Record<Mode, string> = {
    drill: 'Memulihkan backup ke database sementara untuk memastikan backup ini bisa dipakai. Data yang dipakai sekarang tidak berubah.',
    restore:
        'Mengganti data yang dipakai sekarang dengan isi backup ini. Backup baru dibuat dulu dan database lama disimpan.',
};

export type RecoverySource = {
    type: 'backup' | 'upload';
    uuid: string;
    kind: string | null;
    label: string;
    size: number | null;
    key_id: string | null;
    created_at: string | null;
    expires_at?: string | null;
};

/** What the start form is given (App\Support\Backup\Recovery\RecoveryView::startForm). */
export type StartForm = {
    sources: RecoverySource[];
    uploads: RecoverySource[];
    active: { uuid: string; mode: Mode; status: Status } | null;
    last_drill_at: string | null;
    worker_ready: boolean;
    password_recent: boolean;
    upload: { max_bytes: number };
};

export type Status =
    'QUEUED' | 'VALIDATING' | 'VALIDATED' | 'CONFIRMED' | 'RUNNING' | 'COMPLETED' | 'FAILED' | 'CANCELLED' | 'EXPIRED';

export type StepView = { key: string; label: string; status: 'pending' | 'running' | 'done' | 'failed' };

export type Check = { id: string; ok: boolean; detail: string };

export type NumberingResult = {
    blocked: boolean;
    register: 'ok' | 'missing' | 'unreadable' | 'older' | 'unmapped';
    raised: number;
};

export type Summary = {
    package: {
        created_at: string;
        kind: string;
        size: number;
        key_id: string;
        app_version: string;
        schema_version: string;
        pg_version: string;
        same_instance: boolean;
        /** KASIR-NEW-08: signed by this installation, or not (older packages, another APP_KEY, or altered). */
        origin?: 'signed' | 'unsigned' | 'invalid';
    };
    counts: Record<string, number>;
    last_numbers: { outlet: string; doc_type: string; business_date: string; last_no: number }[];
    files: { count: number; bytes: number };
    ledger: string;
    plain_bytes: number;
    disk: { needed_bytes: number; free_bytes: number; ok: boolean };
    lost: { since: string } & Record<string, number | string>;
};

/** What SCR-RECOVERY is given (App\Support\Backup\Recovery\RecoveryView::for). */
export type RecoveryRequest = {
    uuid: string;
    mode: Mode;
    status: Status;
    step: string | null;
    steps: StepView[];
    source: { type: 'backup' | 'upload'; label: string; size: number | null; created_at: string | null } | null;
    summary: Summary | null;
    checks: Check[];
    numbering: NumberingResult | null;
    /** The key active before a restore stays active; changed says the package had another one. */
    backup_key: { changed: boolean; active: string | null } | null;
    pre_backup: { file_name: string } | null;
    previous_database: string | null;
    previous_files: string | null;
    failure: { reason: string | null; message: string } | null;
    can_confirm: boolean;
    can_cancel: boolean;
    working: boolean;
    created_at: string | null;
    validated_at: string | null;
    confirmed_at: string | null;
    finished_at: string | null;
    expires_at: string | null;
};

/** What the public progress page is given (RecoveryControl::publicView). */
export type PublicStatus = {
    state: 'idle' | 'running' | 'completed' | 'failed' | 'attention';
    mode: string | null;
    steps: StepView[];
    message: string | null;
    started_at: string | null;
    updated_at: string | null;
    numbering_blocked: boolean;
};

/** The code as the server reads it, grouped in fours for display: "abcd efgh" becomes "ABCD-EFGH". */
export function formatCodeInput(text: string): string {
    const clean = normalizeGroup(text)
        .replace(/[^A-Z2-7]/g, '')
        .slice(0, CODE_LENGTH);
    return clean.match(/.{1,4}/g)?.join('-') ?? '';
}

export const isCompleteCode = (text: string): boolean => formatCodeInput(text).replace(/-/g, '').length === CODE_LENGTH;

export const phraseMatches = (text: string): boolean => text === PHRASE;

/** Why "Periksa backup" cannot be pressed yet, or null. */
export function startBlockedReason(input: {
    online: boolean;
    sourceChosen: boolean;
    code: string;
    processing: boolean;
}): string | null {
    if (!input.online) return 'Menunggu koneksi.';
    if (input.processing) return 'Sedang memeriksa…';
    if (!input.sourceChosen) return 'Pilih backup yang akan dipulihkan.';
    if (!isCompleteCode(input.code)) return 'Isi kode pemulihan lengkap (24 huruf dan angka).';
    return null;
}

/** Why the entry button of SCR-BACKUP is off (RCV-OPEN: no backup or recovery queued or running, online). */
export function openBlockedReason(input: {
    online: boolean;
    blocked?: string | null;
    form: Pick<StartForm, 'active' | 'worker_ready'>;
}): string | null {
    if (!input.online) return 'Menunggu koneksi.';
    if (input.blocked) return input.blocked;
    if (input.form.active) return 'Pemulihan lain sedang berjalan. Tunggu sampai selesai.';
    if (!input.form.worker_ready) return 'Layanan pemulihan di server belum siap.';
    return null;
}

/** An uploaded package as a recovery source, from what the server said about it when it completed. */
export function uploadSource(state: {
    uuid: string;
    name: string;
    size: number;
    expires_at: string;
    package: { key_id?: string; created_at?: string; kind?: string } | null;
}): RecoverySource {
    return {
        type: 'upload',
        uuid: state.uuid,
        kind: state.package?.kind ?? null,
        label: state.name,
        size: state.size,
        key_id: state.package?.key_id ?? null,
        created_at: state.package?.created_at ?? null,
        expires_at: state.expires_at,
    };
}

/** The sources to offer, newest first, without a package listed twice. */
export function allSources(form: Pick<StartForm, 'sources' | 'uploads'>, added: RecoverySource[]): RecoverySource[] {
    const seen = new Set<string>();
    return [...added, ...form.uploads, ...form.sources].filter((s) => {
        const id = `${s.type}:${s.uuid}`;
        if (seen.has(id)) return false;
        seen.add(id);
        return true;
    });
}

export const COUNT_LABELS: Record<string, string> = {
    products: 'Produk',
    sales: 'Penjualan',
    stock_documents: 'Dokumen stok',
    users: 'Pengguna',
};

export const LOST_LABELS: Record<string, string> = {
    sales: 'Penjualan',
    sale_returns: 'Retur',
    stock_documents: 'Dokumen stok',
    cash_movements: 'Kas masuk dan keluar',
    audit_logs: 'Catatan aktivitas',
};

/** What would be lost, as rows to show; only what is not zero. */
/** A package this installation signed restores with the usual confirmation; any other needs the Owner's word. */
export function originSigned(summary: Summary): boolean {
    return summary.package.origin === 'signed';
}

export function lostRows(summary: Summary): { key: string; label: string; count: number }[] {
    return Object.entries(LOST_LABELS)
        .map(([key, label]) => ({ key, label, count: Number(summary.lost[key] ?? 0) }))
        .filter((r) => r.count > 0);
}

export const DOC_TYPE_LABELS: Record<string, string> = {
    SALE: 'Penjualan',
    RT: 'Retur',
    TB: 'Barang masuk',
    BK: 'Barang keluar',
    SO: 'Hitung stok',
};

export const NUMBERING_NOTE: Record<NumberingResult['register'], string> = {
    ok: 'Nomor dokumen aman: tidak ada nomor yang terpakai dua kali.',
    missing:
        'Catatan nomor di server tidak ada, jadi penomoran dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor (wajar pada instalasi yang belum pernah menerbitkan nomor dokumen) lalu menjalankan kasir:numbering-floor --unblock.',
    unreadable:
        'Catatan nomor di server tidak terbaca, jadi penomoran dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor dan menjalankan kasir:numbering-floor --unblock.',
    older: 'Catatan nomor di server lebih lama dari backup, jadi penomoran dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor dan menjalankan kasir:numbering-floor --unblock.',
    unmapped:
        'Catatan nomor menyebut outlet yang tidak ada di backup tanpa kode outletnya, jadi penomoran dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor {kode} --no-outlet dan menjalankan kasir:numbering-floor --unblock.',
};

const DRILL_NUMBERING_NOTE: Record<Exclude<NumberingResult['register'], 'ok'>, string> = {
    missing:
        'Pada uji ini data live tidak dikunci. Catatan nomor di server belum ada — ini wajar pada instalasi yang belum pernah menerbitkan nomor dokumen. Jika pemulihan sungguhan dijalankan pada kondisi yang sama, penomoran di database pulihan akan dikunci sampai operator menyetel lantai nomor dari catatan kertas dengan kasir:numbering-floor lalu menjalankan kasir:numbering-floor --unblock.',
    unreadable:
        'Pada uji ini data live tidak dikunci. Catatan nomor di server tidak terbaca. Jika pemulihan sungguhan dijalankan pada kondisi yang sama, penomoran di database pulihan akan dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor lalu menjalankan kasir:numbering-floor --unblock.',
    older: 'Pada uji ini data live tidak dikunci. Catatan nomor di server lebih lama dari backup. Jika pemulihan sungguhan dijalankan pada kondisi yang sama, penomoran di database pulihan akan dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor lalu menjalankan kasir:numbering-floor --unblock.',
    unmapped:
        'Pada uji ini data live tidak dikunci. Catatan nomor menyebut outlet yang tidak ada di backup tanpa kode outletnya. Jika pemulihan sungguhan dijalankan pada kondisi yang sama, penomoran di database pulihan akan dikunci sampai operator menyetel lantai nomor dengan kasir:numbering-floor {kode} --no-outlet lalu menjalankan kasir:numbering-floor --unblock.',
};

/** Numbering outcome copy distinguished by mode so a drill never implies live numbering was locked (KASIR-F17-005). */
export function numberingNote(register: NumberingResult['register'], mode: Mode): string {
    if (register === 'ok') return NUMBERING_NOTE.ok;
    return mode === 'drill' ? DRILL_NUMBERING_NOTE[register] : NUMBERING_NOTE[register];
}

const LIVE_CREDENTIALS_NOTE =
    'Kata sandi dan status verifikasi dua langkah (2FA) akun kembali mengikuti isi paket cadangan. Tinjau kembali kata sandi, PIN, dan status 2FA apabila ada perubahan kredensial setelah waktu backup dibuat.';

/** Post-recovery credential snapshot notice for live restores (KASIR-F17-101). */
export function recoveryCredentialsNote(drill: boolean): string | null {
    return drill ? null : LIVE_CREDENTIALS_NOTE;
}

/** The one sentence at the top of SCR-RECOVERY for the request's state. */
export function headline(request: Pick<RecoveryRequest, 'mode' | 'status'>): string {
    const drill = request.mode === 'drill';
    switch (request.status) {
        case 'QUEUED':
        case 'VALIDATING':
            return 'Memeriksa paket backup…';
        case 'VALIDATED':
            return drill ? 'Backup siap diuji.' : 'Backup siap dipulihkan.';
        case 'CONFIRMED':
            return drill ? 'Uji pemulihan segera dimulai…' : 'Pemulihan segera dimulai…';
        case 'RUNNING':
            return drill ? 'Uji pemulihan berjalan…' : 'Pemulihan berjalan…';
        case 'COMPLETED':
            return drill ? 'Uji pemulihan lulus.' : 'Pemulihan selesai.';
        case 'FAILED':
            return drill ? 'Uji pemulihan gagal.' : 'Pemulihan gagal. Data lama tetap dipakai.';
        case 'CANCELLED':
            return 'Permintaan dibatalkan.';
        case 'EXPIRED':
            return 'Permintaan kedaluwarsa. Mulai lagi dari Backup & pemulihan.';
    }
}

/** True while the page should keep asking the server for progress. */
export const isWorking = (status: Status): boolean =>
    status === 'QUEUED' || status === 'VALIDATING' || status === 'CONFIRMED' || status === 'RUNNING';

/** Seconds a fresh password confirmation is still good for the confirm step (docs/09 §9 step 4). */
export const PASSWORD_WINDOW_SECONDS = 300;

/** Seconds the public page waits before it sends the visitor back into the app (long enough to read a warning). */
export const LEAVE_SECONDS = 3;
export const LEAVE_SECONDS_WARNING = 20;

/** The public progress page: what it says and when it sends the visitor back into the app (null: it stays). */
export function statusView(status: PublicStatus): { title: string; message: string; leaveAfter: number | null } {
    switch (status.state) {
        case 'running':
            return {
                title: 'Sedang memulihkan data',
                message: status.message ?? 'Aplikasi tidak bisa dipakai sampai selesai. Jangan tutup halaman ini.',
                leaveAfter: null,
            };
        case 'completed':
            return {
                title: 'Pemulihan selesai',
                message: status.message ?? 'Pemulihan selesai. Semua pengguna perlu masuk lagi.',
                leaveAfter: status.numbering_blocked ? LEAVE_SECONDS_WARNING : LEAVE_SECONDS,
            };
        case 'failed':
            return {
                title: 'Pemulihan gagal',
                message: status.message ?? 'Pemulihan gagal. Data lama tetap dipakai.',
                leaveAfter: LEAVE_SECONDS_WARNING,
            };
        case 'attention':
            return {
                title: 'Pemulihan perlu diperiksa',
                message:
                    status.message ??
                    'Pemulihan berhenti sebelum selesai. Hubungi Owner atau operator server; aplikasi belum bisa dipakai.',
                leaveAfter: null,
            };
        case 'idle':
            return {
                title: 'Tidak ada pemulihan',
                message: 'Tidak ada pemulihan yang sedang berjalan.',
                leaveAfter: LEAVE_SECONDS,
            };
    }
}
