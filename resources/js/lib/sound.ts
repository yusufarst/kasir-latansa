// Scan sounds generated with the Web Audio API (docs/04 §9.7): success one short high tone, error two low
// tones, warning one mid tone. Sounds never replace visible feedback; the per-device toggle can turn them off.

import { loadDevice } from '@/lib/device';

export type SoundKind = 'success' | 'error' | 'warning';

export const SOUND_EVENT = 'kasir:sound';

const TONES: Record<SoundKind, { freq: number; at: number }[]> = {
    success: [{ freq: 1175, at: 0 }],
    error: [
        { freq: 220, at: 0 },
        { freq: 196, at: 0.16 },
    ],
    warning: [{ freq: 587, at: 0 }],
};

let context: AudioContext | null = null;

/** Announces the sound on `window` (so tests and diagnostics can observe it) and plays it when the device allows. */
export function playSound(kind: SoundKind): void {
    window.dispatchEvent(new CustomEvent(SOUND_EVENT, { detail: kind }));
    if (!loadDevice().sound) return;
    try {
        const Ctx =
            window.AudioContext ??
            (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
        if (!Ctx) return;
        context ??= new Ctx();
        const ctx = context;
        if (ctx.state === 'suspended') void ctx.resume();
        for (const tone of TONES[kind]) {
            const start = ctx.currentTime + tone.at;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.frequency.value = tone.freq;
            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime(0.18, start + 0.01);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.12);
            osc.connect(gain).connect(ctx.destination);
            osc.start(start);
            osc.stop(start + 0.14);
        }
    } catch {
        // Sound is a bonus; a blocked AudioContext must never affect selling.
    }
}
