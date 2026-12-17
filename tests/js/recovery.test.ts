// SCR-RECOVERY and SCR-MAINTENANCE decisions (docs/09 §9, §9.1): the code field, what blocks a button, the
// list of sources and what the public page says.
import { describe, expect, it } from 'vitest';

import {
    allSources,
    formatCodeInput,
    headline,
    isCompleteCode,
    isWorking,
    lostRows,
    numberingNote,
    openBlockedReason,
    originSigned,
    phraseMatches,
    type PublicStatus,
    recoveryCredentialsNote,
    type RecoverySource,
    startBlockedReason,
    statusView,
    type Summary,
    uploadSource,
} from '@/lib/recovery';

const source = (type: RecoverySource['type'], uuid: string): RecoverySource => ({
    type,
    uuid,
    kind: 'manual',
    label: `${uuid}.klb`,
    size: 10,
    key_id: 'k',
    created_at: null,
});

describe('recovery code input', () => {
    it('reads the code like the server: capitals, no separators, look-alike digits mapped back, grouped in fours', () => {
        expect(formatCodeInput('abcd efgh-ijkl_mnop.qrst uvwx')).toBe('ABCD-EFGH-IJKL-MNOP-QRST-UVWX');
        expect(formatCodeInput('0123 8')).toBe('OI23-B');
    });

    it('drops characters outside the alphabet and caps the length at 24', () => {
        expect(formatCodeInput('a!b@c#d$')).toBe('ABCD');
        expect(formatCodeInput('A'.repeat(40)).replace(/-/g, '')).toHaveLength(24);
    });

    it('is complete only with all 24 characters', () => {
        expect(isCompleteCode('ABCD-EFGH-IJKL-MNOP-QRST-UVW')).toBe(false);
        expect(isCompleteCode('ABCD-EFGH-IJKL-MNOP-QRST-UVWX')).toBe(true);
        expect(isCompleteCode('')).toBe(false);
    });
});

describe('confirmation phrase', () => {
    it('is exactly PULIHKAN', () => {
        expect(phraseMatches('PULIHKAN')).toBe(true);
        for (const typed of ['pulihkan', 'PULIHKAN ', ' PULIHKAN', 'PULIHKA', ''])
            expect(phraseMatches(typed)).toBe(false);
    });
});

describe('startBlockedReason', () => {
    const ready = { online: true, sourceChosen: true, code: 'ABCD-EFGH-IJKL-MNOP-QRST-UVWX', processing: false };

    it('is null when everything is in place', () => {
        expect(startBlockedReason(ready)).toBeNull();
    });

    it('names the first thing missing', () => {
        expect(startBlockedReason({ ...ready, online: false })).toBe('Menunggu koneksi.');
        expect(startBlockedReason({ ...ready, processing: true })).toBe('Sedang memeriksa…');
        expect(startBlockedReason({ ...ready, sourceChosen: false })).toBe('Pilih backup yang akan dipulihkan.');
        expect(startBlockedReason({ ...ready, code: 'ABCD' })).toBe('Isi kode pemulihan lengkap (24 huruf dan angka).');
    });
});

describe('openBlockedReason', () => {
    const form = { active: null, worker_ready: true };

    it('is open when online, not blocked, nothing active and the worker is ready', () => {
        expect(openBlockedReason({ online: true, form })).toBeNull();
    });

    it('is closed while offline, while the page says so, while a recovery runs and without a worker', () => {
        expect(openBlockedReason({ online: false, form })).toBe('Menunggu koneksi.');
        expect(openBlockedReason({ online: true, blocked: 'Backup sedang berjalan.', form })).toBe(
            'Backup sedang berjalan.',
        );
        expect(
            openBlockedReason({
                online: true,
                form: { ...form, active: { uuid: 'u', mode: 'drill', status: 'RUNNING' } },
            }),
        ).toBe('Pemulihan lain sedang berjalan. Tunggu sampai selesai.');
        expect(openBlockedReason({ online: true, form: { ...form, worker_ready: false } })).toBe(
            'Layanan pemulihan di server belum siap.',
        );
    });
});

describe('allSources', () => {
    it('lists new uploads first, then older uploads, then backups, each once', () => {
        const list = allSources(
            { sources: [source('backup', 'b1'), source('backup', 'b2')], uploads: [source('upload', 'u1')] },
            [source('upload', 'u2'), source('upload', 'u1')],
        );
        expect(list.map((s) => `${s.type}:${s.uuid}`)).toEqual(['upload:u2', 'upload:u1', 'backup:b1', 'backup:b2']);
    });

    it('turns a finished upload into a source', () => {
        const s = uploadSource({
            uuid: 'u',
            name: 'x.klb',
            size: 5,
            expires_at: '2026-12-09T00:00:00Z',
            package: { key_id: 'abcd', created_at: '2026-12-08T01:00:00Z', kind: 'daily' },
        });
        expect(s).toMatchObject({ type: 'upload', uuid: 'u', label: 'x.klb', kind: 'daily', key_id: 'abcd' });
    });
});

describe('lostRows', () => {
    it('lists only what is not zero, in the order of the page', () => {
        const summary = {
            lost: { since: 'x', sales: 3, sale_returns: 0, stock_documents: 2, cash_movements: 0, audit_logs: 9 },
        } as unknown as Summary;
        expect(lostRows(summary).map((r) => [r.label, r.count])).toEqual([
            ['Penjualan', 3],
            ['Dokumen stok', 2],
            ['Catatan aktivitas', 9],
        ]);
    });
});

describe('originSigned (KASIR-NEW-08)', () => {
    it('needs the origin confirmation for any package this installation did not sign', () => {
        const withOrigin = (origin?: string) => ({ package: { origin } }) as unknown as Summary;
        expect(originSigned(withOrigin('signed'))).toBe(true);
        expect(originSigned(withOrigin('unsigned'))).toBe(false);
        expect(originSigned(withOrigin('invalid'))).toBe(false);
        expect(originSigned(withOrigin(undefined))).toBe(false);
    });
});

describe('request state', () => {
    it('says what each state means for a restore and a drill', () => {
        expect(headline({ mode: 'drill', status: 'COMPLETED' })).toBe('Uji pemulihan lulus.');
        expect(headline({ mode: 'restore', status: 'COMPLETED' })).toBe('Pemulihan selesai.');
        expect(headline({ mode: 'restore', status: 'FAILED' })).toBe('Pemulihan gagal. Data lama tetap dipakai.');
        expect(headline({ mode: 'restore', status: 'VALIDATING' })).toBe('Memeriksa paket backup…');
    });

    it('polls only while the worker has the request', () => {
        for (const s of ['QUEUED', 'VALIDATING', 'CONFIRMED', 'RUNNING'] as const) expect(isWorking(s)).toBe(true);
        for (const s of ['VALIDATED', 'COMPLETED', 'FAILED', 'CANCELLED', 'EXPIRED'] as const)
            expect(isWorking(s)).toBe(false);
    });
});

describe('statusView (SCR-MAINTENANCE)', () => {
    const base: PublicStatus = {
        state: 'running',
        mode: 'restore',
        steps: [],
        message: null,
        started_at: null,
        updated_at: null,
        numbering_blocked: false,
    };

    it('stays while the recovery runs or needs an operator', () => {
        expect(statusView(base).leaveAfter).toBeNull();
        expect(statusView({ ...base, state: 'attention' }).leaveAfter).toBeNull();
    });

    it('returns to the app soon after it ended, later when there is a warning to read', () => {
        expect(statusView({ ...base, state: 'completed' }).leaveAfter).toBe(3);
        expect(statusView({ ...base, state: 'completed', numbering_blocked: true }).leaveAfter).toBe(20);
        expect(statusView({ ...base, state: 'failed' }).leaveAfter).toBe(20);
        expect(statusView({ ...base, state: 'idle' }).leaveAfter).toBe(3);
    });

    it('shows the worker message when there is one and a generic one when not', () => {
        expect(statusView({ ...base, message: 'Sedang memulihkan data.' }).message).toBe('Sedang memulihkan data.');
        expect(statusView(base).message).toContain('Aplikasi tidak bisa dipakai');
    });
});

describe('numberingNote (KASIR-F17-005)', () => {
    it('states clearly during drill mode that live data is not locked and explains fresh installs', () => {
        const msg = numberingNote('missing', 'drill');
        expect(msg).toContain('data live tidak dikunci');
        expect(msg).toContain('belum pernah menerbitkan nomor dokumen');
        expect(msg).toContain('kasir:numbering-floor');
    });

    it('keeps fail-closed lock explanation for live restore mode', () => {
        const msg = numberingNote('missing', 'restore');
        expect(msg).toContain('penomoran dikunci');
        expect(msg).toContain('kasir:numbering-floor --unblock');
        expect(msg).not.toContain('data live tidak dikunci');
    });

    it('returns the safe message for ok status in both modes', () => {
        expect(numberingNote('ok', 'drill')).toBe(numberingNote('ok', 'restore'));
    });
});

describe('recoveryCredentialsNote (KASIR-F17-101)', () => {
    it('returns post-recovery credential review guidance only for live restore mode', () => {
        const note = recoveryCredentialsNote(false);
        expect(note).toContain('Kata sandi');
        expect(note).toContain('2FA');
        expect(note).toContain('PIN');
        expect(note).toContain('paket cadangan');
        expect(recoveryCredentialsNote(true)).toBeNull();
    });
});
