// Presentation formats (COMMON-STANDARD §5.5, docs/04 §10.4): WIB dates and times whatever the
// device time zone, colon-separated times, Indonesian month names.
import { describe, expect, it } from 'vitest';

import { formatDate, formatDateTime, formatTime, todayWib } from '@/lib/format';

describe('WIB formats', () => {
    it('shows the WIB calendar date for late UTC evenings', () => {
        expect(todayWib(new Date('2026-12-05T18:30:00Z'))).toBe('2026-12-06');
        expect(todayWib(new Date('2026-12-05T16:59:59Z'))).toBe('2026-12-05');
    });

    it('writes times with a colon in WIB', () => {
        expect(formatTime('2026-12-05T07:35:00Z')).toBe('14:35');
    });

    it('writes Indonesian dates', () => {
        expect(formatDate('2026-12-05T07:35:00Z')).toBe('05 Desember 2026');
        expect(formatDate('2026-09-07T20:00:00Z')).toBe('08 September 2026');
        expect(formatDateTime('2026-12-05T07:32:00Z')).toBe('05 Desember 2026, 14:32 WIB');
        expect(formatDateTime('2026-12-05T07:32:07Z', true)).toBe('05 Desember 2026, 14:32:07 WIB');
    });
});
