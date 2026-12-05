// Per-device settings (docs/04 §9.1 IS-02): localStorage key `kasir.device.v1`. The settings page arrives
// later; until then the defaults apply and the stored values are only read.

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
