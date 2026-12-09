// CAP-58 / DEV-INSTALL: the install prompt is captured once, offered while available and consumed by use.
import { afterEach, describe, expect, it } from 'vitest';

import { canInstall, listenForInstallPrompt, promptInstall } from '@/lib/pwa-install';

function installEvent(outcome: 'accepted' | 'dismissed', calls: string[]) {
    const e = new Event('beforeinstallprompt', { cancelable: true }) as Event & Record<string, unknown>;
    e.prompt = () => {
        calls.push('prompt');
        return Promise.resolve();
    };
    e.userChoice = Promise.resolve({ outcome });
    return e;
}

let stop: (() => void) | null = null;
afterEach(() => stop?.());

describe('pwa install', () => {
    it('offers nothing until the browser fires beforeinstallprompt', async () => {
        const target = new EventTarget();
        stop = listenForInstallPrompt(target);
        expect(canInstall()).toBe(false);
        expect(await promptInstall()).toBe('unavailable');
    });

    it('keeps the event, suppresses the mini-infobar and prompts once', async () => {
        const target = new EventTarget();
        stop = listenForInstallPrompt(target);
        const calls: string[] = [];
        const e = installEvent('accepted', calls);
        target.dispatchEvent(e);
        expect(e.defaultPrevented).toBe(true);
        expect(canInstall()).toBe(true);
        expect(await promptInstall()).toBe('accepted');
        expect(calls).toEqual(['prompt']);
        expect(canInstall()).toBe(false); // the saved event is single-use
        expect(await promptInstall()).toBe('unavailable');
    });

    it('reports a dismissed prompt and clears the offer once the app is installed', async () => {
        const target = new EventTarget();
        stop = listenForInstallPrompt(target);
        target.dispatchEvent(installEvent('dismissed', []));
        expect(await promptInstall()).toBe('dismissed');
        target.dispatchEvent(installEvent('accepted', []));
        expect(canInstall()).toBe(true);
        target.dispatchEvent(new Event('appinstalled'));
        expect(canInstall()).toBe(false);
    });
});
