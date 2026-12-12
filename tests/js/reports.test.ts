// Beranda and Laporan helpers (BR-30 presentation): WIB period presets, the 366-day limit, comparison labels.
import { describe, expect, it } from 'vitest';

import { formatMonth } from '@/lib/format';
import {
    addDays,
    BASELINE_LABEL,
    PERIOD_LABEL,
    periodHeading,
    compactMoney,
    detectPreset,
    inclusiveDays,
    niceCeil,
    percentChange,
    presetRange,
    backupWarningText,
    queueText,
    shortDay,
    signedCount,
} from '@/lib/reports';

describe('report periods', () => {
    const today = '2026-12-05';

    it('builds the contract presets in WIB calendar dates', () => {
        expect(presetRange('today', today)).toEqual({ from: '2026-12-05', to: '2026-12-05' });
        expect(presetRange('yesterday', today)).toEqual({ from: '2026-12-04', to: '2026-12-04' });
        expect(presetRange('7d', today)).toEqual({ from: '2026-11-29', to: '2026-12-05' });
        expect(presetRange('month', today)).toEqual({ from: '2026-12-01', to: '2026-12-31' });
        expect(presetRange('lastMonth', today)).toEqual({ from: '2026-11-01', to: '2026-11-30' });
    });

    it('crosses year ends and leap days', () => {
        expect(presetRange('lastMonth', '2027-01-10')).toEqual({ from: '2026-12-01', to: '2026-12-31' });
        expect(presetRange('lastMonth', '2028-03-01')).toEqual({ from: '2028-02-01', to: '2028-02-29' });
        expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
    });

    it('recognizes a preset from the server period, otherwise a custom range', () => {
        expect(detectPreset('2026-12-01', '2026-12-31', today)).toBe('month');
        expect(detectPreset('2026-12-05', '2026-12-05', today)).toBe('today');
        expect(detectPreset('2026-12-02', '2026-12-03', today)).toBe('custom');
    });

    it('counts days inclusively for the 366-day limit', () => {
        expect(inclusiveDays('2026-12-05', '2026-12-05')).toBe(1);
        expect(inclusiveDays('2026-01-01', '2026-12-31')).toBe(365);
        expect(inclusiveDays('2028-01-01', '2028-12-31')).toBe(366);
    });
});

describe('comparison labels', () => {
    it('writes the percentage with a decimal comma and an explicit sign', () => {
        expect(percentChange(105_200, 100_000)).toBe('+5,2%');
        expect(percentChange(99_600, 100_000)).toBe('-0,4%');
        expect(percentChange(100_000, 100_000)).toBe('0%');
    });

    it('gives no percentage without a usable baseline', () => {
        expect(percentChange(5_000, null)).toBeNull();
        expect(percentChange(5_000, 0)).toBeNull();
    });

    it('writes count differences', () => {
        expect(signedCount(52, 49)).toBe('+3');
        expect(signedCount(4, 6)).toBe('-2');
        expect(signedCount(4, 4)).toBe('0');
    });
});

describe('chart helpers', () => {
    it('rounds the axis maximum up to 1, 2 or 5 times a power of ten', () => {
        expect(niceCeil(0)).toBe(1);
        expect(niceCeil(730_000)).toBe(1_000_000);
        expect(niceCeil(1_050_000)).toBe(2_000_000);
        expect(niceCeil(3_075_500)).toBe(5_000_000);
        expect(niceCeil(5_000_000)).toBe(5_000_000);
    });

    it('abbreviates gridline values', () => {
        expect(compactMoney(1_200_000)).toBe('Rp 1,2 jt');
        expect(compactMoney(600_000)).toBe('Rp 600 rb');
        expect(compactMoney(-5_000)).toBe('-Rp 5 rb');
        expect(shortDay('2026-11-30')).toBe('30 Nov');
    });
});

describe('queue labels (contract wording)', () => {
    it('names the outlet only when the server sends one', () => {
        expect(
            queueText({ id: 'HOME-ATTN-LOW', count: 3, route: 'stock.index', params: {}, outlet: 'Toko Pusat' }),
        ).toEqual({
            before: 'Toko Pusat: ',
            n: 3,
            after: ' produk stok menipis',
        });
        expect(queueText({ id: 'HOME-ATTN-NEG', count: 2, route: 'stock.index', params: {} })).toEqual({
            before: '',
            n: 2,
            after: ' produk stok minus',
        });
        expect(queueText({ id: 'HOME-ATTN-COUNT', count: 1, route: 'stock.counts.show', params: {} }).before).toBe(
            'Hitung stok menunggu posting',
        );
    });

    it('counts the backup warnings and names each one (HOME-ATTN-BACKUP)', () => {
        const q = { id: 'HOME-ATTN-BACKUP', count: 2, route: 'admin.backup.index', params: {}, warnings: ['BACKUP_FAILED', 'NO_KEY'] };
        expect(queueText(q)).toEqual({ before: '', n: 2, after: ' peringatan backup' });
        expect(q.warnings.map(backupWarningText)).toEqual(['Backup terakhir gagal', 'Kunci backup belum diatur']);
        for (const code of ['BACKUP_OVERDUE', 'EXTERNAL_OVERDUE', 'DISK_HIGH', 'WORKER_STALE']) {
            expect(backupWarningText(code)).not.toBe(code);
        }
    });
});

describe('Beranda periods (VS16-B)', () => {
    it('names every server preset and its comparison', () => {
        const keys = [
            'today',
            'yesterday',
            '7d',
            '30d',
            'this_month',
            'last_month',
            'this_quarter',
            'this_year',
            'last_year',
            'custom',
        ] as const;
        for (const key of keys) {
            expect(PERIOD_LABEL[key]).toMatch(/\S/);
            expect(BASELINE_LABEL[key]).toMatch(/\S/);
        }
    });

    it('writes the context line without "terakhir" for calendar periods', () => {
        expect(periodHeading('7d', '2026-12-05', '2026-12-11')).toMatch(/^7 hari terakhir · /);
        expect(periodHeading('this_month', '2026-12-01', '2026-12-11')).toMatch(/^Bulan ini · /);
        expect(periodHeading('custom', '2026-11-01', '2026-11-30')).toMatch(/^Rentang tanggal · /);
    });

    it('names a monthly trend bucket', () => {
        expect(formatMonth('2026-12')).toBe('Desember 2026');
        expect(formatMonth('2025-01')).toBe('Januari 2025');
    });
});
