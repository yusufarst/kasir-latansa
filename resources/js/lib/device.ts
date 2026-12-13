// Per-device settings (docs/04 §9.1 IS-02): localStorage key `kasir.device.v1`, written by Perangkat ini
// (SCR-DEVICE) and read by the scan and print screens. Nothing here is ever sent to the server.

import { BURST_GAP_MS, clampGap } from '@/lib/scanner';

export const DEVICE_KEY = 'kasir.device.v1';

export type DeviceSettings = {
    burstGapMs: number;
    scannerAttached: boolean;
    autoPrint: boolean;
    paperWidth: 58 | 80;
    sound: boolean;
};

export const DEVICE_DEFAULTS: DeviceSettings = {
    burstGapMs: BURST_GAP_MS,
    scannerAttached: false,
    autoPrint: false,
    paperWidth: 58,
    sound: true,
};

export function loadDevice(storage: Pick<Storage, 'getItem'> | null = safeStorage()): DeviceSettings {
    try {
        const raw = storage?.getItem(DEVICE_KEY);
        if (!raw) return DEVICE_DEFAULTS;
        const v = JSON.parse(raw) as Partial<DeviceSettings>;
        return {
            burstGapMs: clampGap(typeof v.burstGapMs === 'number' ? v.burstGapMs : DEVICE_DEFAULTS.burstGapMs),
            scannerAttached: v.scannerAttached === true,
            autoPrint: v.autoPrint === true,
            paperWidth: v.paperWidth === 80 ? 80 : 58,
            sound: v.sound !== false,
        };
    } catch {
        return DEVICE_DEFAULTS;
    }
}

export function safeStorage(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.localStorage;
    } catch {
        return null;
    }
}

/** Merges a change into the stored settings (unknown or missing keys keep their stored value); returns what was saved. */
export function saveDevice(
    patch: Partial<DeviceSettings>,
    storage: Pick<Storage, 'getItem' | 'setItem'> | null = safeStorage(),
): DeviceSettings {
    const next = { ...loadDevice(storage), ...patch };
    next.burstGapMs = clampGap(next.burstGapMs);
    next.paperWidth = next.paperWidth === 80 ? 80 : 58;
    try {
        storage?.setItem(DEVICE_KEY, JSON.stringify(next));
    } catch {
        // Storage refused (private mode, quota): the settings then apply to this page view only.
    }
    return next;
}

/**
 * A print view URL at this device's roll width (KASIR-DEF-002): the server renders receipts, return receipts and
 * shift recaps at `?width=58|80`, so the paper width of Perangkat ini reaches every printout, not only the test.
 */
export function withPaperWidth(url: string, storage: Pick<Storage, 'getItem'> | null = safeStorage()): string {
    return `${url}${url.includes('?') ? '&' : '?'}width=${loadDevice(storage).paperWidth}`;
}
