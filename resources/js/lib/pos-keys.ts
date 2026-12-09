// POS-KEY-F9 (docs/04 §9.1): F9 opens the payment dialog of the Kasir screen. The decision is pure so Vitest covers it.

/** Contract ID of the shortcut (FT-CONTRACT-01 finds the handler by it). */
export const POS_KEY_IDS = { pay: { action: 'POS-KEY-F9' } } as const;

type KeyLike = {
    key: string;
    ctrlKey: boolean;
    metaKey: boolean;
    altKey: boolean;
    shiftKey: boolean;
    repeat: boolean;
};

/** A bare F9 press, once, while no dialog is open (a dialog already open owns the keyboard). */
export function isPayKey(e: KeyLike, dialogOpen: boolean): boolean {
    return e.key === 'F9' && !e.ctrlKey && !e.metaKey && !e.altKey && !e.shiftKey && !e.repeat && !dialogOpen;
}
