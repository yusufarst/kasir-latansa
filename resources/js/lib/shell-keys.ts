// Global shortcuts of the shell (docs/04 §9.1): F2 focuses the scan field (SHELL-KEY-F2) and Ctrl+Enter runs the
// commit button of the open dialog or entry form (SHELL-KEY-CTRL-ENTER). Esc is handled by each dialog (SHELL-KEY-ESC).
// The decision is a pure function so Vitest covers it; the DOM binding below only finds the elements.

import { isCommitInFlight, isDialogOpen } from '@/lib/shell';

/** The commit buttons Ctrl+Enter may press (their data-action IDs); a button disabled for its own reason stays unpressed. */
export const COMMIT_ACTIONS = [
    'PAY-SUBMIT',
    'DISC-APPLY',
    'APPR-SUBMIT',
    'CASH-SUBMIT',
    'RCV-SUBMIT',
    'ISS-SUBMIT',
    'COUNT-POST',
    'CLOSE-COUNT',
    'CLOSE-SUBMIT',
    'RET-SUBMIT',
    'PF-SAVE',
    'OUT-SAVE',
] as const;

export type KeyLike = {
    key: string;
    ctrlKey: boolean;
    metaKey: boolean;
    altKey: boolean;
    shiftKey: boolean;
    repeat: boolean;
    isComposing?: boolean;
};

/** Contract IDs of the two shortcuts (FT-CONTRACT-01 finds the handlers by them). */
export const SHELL_KEY_IDS = {
    'focus-scan': { action: 'SHELL-KEY-F2' },
    commit: { action: 'SHELL-KEY-CTRL-ENTER' },
} as const;

export type ShellKey = 'focus-scan' | 'commit' | null;

/** F2 only when no dialog is open; Ctrl+Enter (Cmd+Enter on a Mac) once per key press and never while a commit is running. */
export function shellKey(e: KeyLike, state: { dialogOpen: boolean; commitInFlight: boolean }): ShellKey {
    if (e.isComposing) return null;
    if (e.key === 'F2' && !e.ctrlKey && !e.metaKey && !e.altKey && !e.shiftKey) {
        return state.dialogOpen ? null : 'focus-scan';
    }
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey) {
        return e.repeat || state.commitInFlight ? null : 'commit';
    }
    return null;
}

const visible = (el: HTMLElement) => el.getClientRects().length > 0;

/** The first commit button of the topmost open dialog, else of the page; null when there is none or it is disabled. */
export function findCommitButton(root: ParentNode = document): HTMLButtonElement | null {
    const dialogs = [
        ...root.querySelectorAll<HTMLElement>(
            '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]',
        ),
    ];
    const scope: ParentNode = dialogs.length > 0 ? dialogs[dialogs.length - 1] : root;
    const buttons = [...scope.querySelectorAll<HTMLButtonElement>('button[data-action]')].filter(
        (b) => (COMMIT_ACTIONS as readonly string[]).includes(b.dataset.action ?? '') && visible(b),
    );
    const enabled = buttons.find((b) => !b.disabled && b.getAttribute('aria-disabled') !== 'true');
    return buttons.length > 0 ? (enabled ?? null) : null;
}

/** Installs the shortcuts once for the page's lifetime; returns the function that removes them. */
export function listenForShellKeys(target: Window = window): () => void {
    const onKeyDown = (e: KeyboardEvent) => {
        const action = shellKey(e, { dialogOpen: isDialogOpen(), commitInFlight: isCommitInFlight() });
        if (action === 'focus-scan') {
            const field = [...document.querySelectorAll<HTMLElement>('[data-scan-field]')].find(visible);
            if (!field) return; // the screen has no scan field: leave F2 to the browser
            e.preventDefault();
            field.focus();
        } else if (action === 'commit') {
            const button = findCommitButton();
            if (!button) return;
            e.preventDefault();
            button.click();
        }
    };
    // Capture phase: a focused button must not also receive Enter as its own click.
    target.addEventListener('keydown', onKeyDown, true);
    return () => target.removeEventListener('keydown', onKeyDown, true);
}
