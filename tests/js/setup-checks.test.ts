// HOME-SETUP (CAP-49): the device-side proof of the checklist's "Tes scanner & printer" step.
import { describe, expect, it } from 'vitest';

import { deviceTestDone, loadSetupChecks, markSetupCheck, SETUP_KEY } from '@/lib/setup-checks';

function memory(initial: Record<string, string> = {}) {
    const data = { ...initial };
    return {
        data,
        getItem: (k: string) => data[k] ?? null,
        setItem: (k: string, v: string) => {
            data[k] = v;
        },
    };
}

describe('setup checks', () => {
    it('starts with nothing tested and ignores corrupt storage', () => {
        expect(loadSetupChecks(memory())).toEqual({ scanner: false, printer: false });
        expect(loadSetupChecks(memory({ [SETUP_KEY]: '{oops' }))).toEqual({ scanner: false, printer: false });
        expect(loadSetupChecks(memory({ [SETUP_KEY]: '{"scanner":"yes","printer":1}' }))).toEqual({
            scanner: false,
            printer: false,
        });
        expect(loadSetupChecks(null)).toEqual({ scanner: false, printer: false });
    });

    it('marks each test separately and the step is done only when both passed', () => {
        const storage = memory();
        expect(deviceTestDone(markSetupCheck('scanner', storage))).toBe(false);
        expect(storage.data[SETUP_KEY]).toBe('{"scanner":true,"printer":false}');
        expect(deviceTestDone(markSetupCheck('printer', storage))).toBe(true);
        expect(deviceTestDone(loadSetupChecks(storage))).toBe(true);
    });

    it('survives a storage that refuses writes', () => {
        const refusing = {
            getItem: () => null,
            setItem: () => {
                throw new Error('quota');
            },
        };
        expect(markSetupCheck('printer', refusing)).toEqual({ scanner: false, printer: true });
    });
});
