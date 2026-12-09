// Installable web app (CAP-58, DEV-INSTALL): the browser's `beforeinstallprompt` is captured once at start-up
// (it fires early, often before Perangkat ini is opened) and kept until the user installs or dismisses.
// There is no service worker and no offline mode: installing only adds the home-screen icon.

import { useSyncExternalStore } from 'react';

type InstallEvent = Event & {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>;
};

type Target = Pick<EventTarget, 'addEventListener' | 'removeEventListener'>;

let deferred: InstallEvent | null = null;
const listeners = new Set<() => void>();

const notify = () => listeners.forEach((l) => l());

/** Starts listening; returns the function that stops it. Safe to call once from the app entry. */
export function listenForInstallPrompt(target: Target = window): () => void {
    const onPrompt = (e: Event) => {
        // Keep the browser's own mini-infobar away: the install button lives on Perangkat ini.
        e.preventDefault();
        deferred = e as InstallEvent;
        notify();
    };
    const onInstalled = () => {
        deferred = null;
        notify();
    };
    target.addEventListener('beforeinstallprompt', onPrompt);
    target.addEventListener('appinstalled', onInstalled);
    return () => {
        target.removeEventListener('beforeinstallprompt', onPrompt);
        target.removeEventListener('appinstalled', onInstalled);
        deferred = null;
    };
}

export const canInstall = (): boolean => deferred !== null;

/** Shows the browser's install prompt; the saved event is single-use, so the button goes away either way. */
export async function promptInstall(): Promise<'accepted' | 'dismissed' | 'unavailable'> {
    const event = deferred;
    if (!event) return 'unavailable';
    deferred = null;
    notify();
    try {
        await event.prompt();
        return (await event.userChoice).outcome;
    } catch {
        return 'dismissed';
    }
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);
    return () => listeners.delete(listener);
}

/** True while the browser offers installation (DEV-INSTALL shows only then). */
export function useCanInstall(): boolean {
    return useSyncExternalStore(subscribe, canInstall, () => false);
}
