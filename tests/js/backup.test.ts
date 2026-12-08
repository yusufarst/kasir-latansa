// Presentation and state helpers of SCR-BACKUP (docs/09 §7, §11).
import { describe, expect, it } from 'vitest';

import { copyState, failureText, formatBytes, stageText, type Summary, type Transfer, warningText } from '@/lib/backup';

const t = (
    id: number,
    stage: Transfer['stage'],
    method: Transfer['method'] = 'FSA',
    extra: Partial<Transfer> = {},
): Transfer => ({
    id,
    method,
    stage,
    sha256: null,
    drive_label: null,
    reason: null,
    user_id: null,
    at: null,
    ...extra,
});

const summary = (over: Partial<Summary> = {}): Summary => ({
    key: { set: true, key_id: 'abcd' },
    last_automatic: null,
    last_verified: null,
    last_external: null,
    disk: { free_bytes: null, total_bytes: null, used_percent: 83.46 },
    worker: { last_heartbeat_at: null, version: null },
    warnings: [],
    ...over,
});

describe('formatBytes', () => {
    it('uses 1024-based units with a decimal comma', () => {
        expect(formatBytes(null)).toBe('-');
        expect(formatBytes(0)).toBe('0 B');
        expect(formatBytes(812)).toBe('812 B');
        expect(formatBytes(1024)).toBe('1,0 KB');
        expect(formatBytes(13_002_342)).toBe('12,4 MB');
        expect(formatBytes(1_610_612_736)).toBe('1,5 GB');
    });
});

describe('copyState', () => {
    it('starts with nothing done', () => {
        expect(copyState([])).toEqual({ verified: false, confirmed: false, awaitingCheck: false, failed: false });
    });

    it('waits for the check after a plain download', () => {
        expect(copyState([t(1, 'STARTED', 'DOWNLOAD')])).toMatchObject({ awaitingCheck: true, verified: false });
        expect(copyState([t(1, 'STARTED', 'DOWNLOAD'), t(2, 'FILE_VERIFIED', 'CHECK')])).toMatchObject({
            awaitingCheck: false,
            verified: true,
            confirmed: false,
        });
    });

    it('never counts a failed attempt as verified, and the owner confirmation needs a verified file before it', () => {
        expect(copyState([t(1, 'STARTED'), t(2, 'TRANSFER_FAILED')])).toMatchObject({ failed: true, verified: false });
        expect(copyState([t(1, 'EXTERNAL_CONFIRMED')]).confirmed).toBe(false);
        expect(copyState([t(1, 'FILE_VERIFIED'), t(2, 'EXTERNAL_CONFIRMED')]).confirmed).toBe(true);
    });

    it('asks again after a newer verified file', () => {
        const state = copyState([t(1, 'FILE_VERIFIED'), t(2, 'EXTERNAL_CONFIRMED'), t(3, 'FILE_VERIFIED', 'CHECK')]);
        expect(state).toMatchObject({ verified: true, confirmed: false });
    });
});

describe('texts', () => {
    it('never claims an external drive on its own authority', () => {
        const verified = stageText(t(1, 'FILE_VERIFIED'), {});
        expect(verified).not.toMatch(/eksternal|USB/i);
        const confirmed = stageText(t(2, 'EXTERNAL_CONFIRMED', 'FSA', { user_id: 7, drive_label: 'WD Merah' }), {
            '7': 'Rina',
        });
        expect(confirmed).toBe('Rina mengonfirmasi: tersimpan di drive eksternal (WD Merah).');
    });

    it('names a failure with its reason', () => {
        expect(stageText(t(1, 'TRANSFER_FAILED', 'FSA', { reason: 'Drive penuh.' }), {})).toBe('Gagal: Drive penuh.');
        expect(stageText(t(1, 'TRANSFER_FAILED'), {})).toBe('Gagal.');
        expect(failureText('DISK_LOW')).toBe('Ruang disk server tidak cukup.');
        expect(failureText('SOMETHING_NEW')).toBe('Alasan: SOMETHING_NEW.');
    });

    it('writes a sentence for every warning the server can raise', () => {
        for (const code of [
            'NO_KEY',
            'BACKUP_FAILED',
            'BACKUP_OVERDUE',
            'EXTERNAL_OVERDUE',
            'DISK_HIGH',
            'WORKER_STALE',
        ]) {
            expect(warningText(code, summary()), code).toBeTruthy();
        }
        expect(warningText('DISK_HIGH', summary())).toBe('Ruang disk backup di server terpakai 83,5%.');
        expect(warningText('EXTERNAL_OVERDUE', summary())).toMatch(/Belum pernah/);
        expect(warningText('SOMETHING_ELSE', summary())).toBeNull();
    });
});
