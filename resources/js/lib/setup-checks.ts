// Device-side proof for the setup checklist (HOME-SETUP, CAP-49): whether the scanner test and the test receipt were
// run in this browser. Perangkat ini writes the flags, Beranda reads them; nothing is sent to the server.

import { safeStorage } from '@/lib/device';

export const SETUP_KEY = 'kasir.setup.v1';

export type SetupChecks = { scanner: boolean; printer: boolean };

type ReadStorage = Pick<Storage, 'getItem'>;
type WriteStorage = Pick<Storage, 'getItem' | 'setItem'>;

export function loadSetupChecks(storage: ReadStorage | null = safeStorage()): SetupChecks {
    try {
        const v = JSON.parse(storage?.getItem(SETUP_KEY) ?? '{}') as Partial<SetupChecks>;
        return { scanner: v.scanner === true, printer: v.printer === true };
    } catch {
        return { scanner: false, printer: false };
    }
}

/** Remembers that a device test passed (scanner read ok, or the test receipt reached the print dialog). */
export function markSetupCheck(kind: keyof SetupChecks, storage: WriteStorage | null = safeStorage()): SetupChecks {
    const next = { ...loadSetupChecks(storage), [kind]: true };
    try {
        storage?.setItem(SETUP_KEY, JSON.stringify(next));
    } catch {
        // Storage refused (private mode, quota): the checklist simply keeps asking for the test.
    }
    return next;
}

/** The "Tes scanner & printer" step is done once both tests passed on this device. */
export const deviceTestDone = (c: SetupChecks): boolean => c.scanner && c.printer;
