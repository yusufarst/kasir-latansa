// Small shared shell state outside React: commits in flight block navigation shortcuts
// (COMMON-STANDARD §5.4: Pencarian Cepat does not open while a commit is in flight).

let inFlight = 0;

export function beginCommit(): void {
    inFlight++;
}

export function endCommit(): void {
    inFlight = Math.max(0, inFlight - 1);
}

export function isCommitInFlight(): boolean {
    return inFlight > 0;
}

export function isDialogOpen(): boolean {
    return (
        document.querySelector('[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]') !== null
    );
}

/** Scan fields carry data-scan-field; a focused one keeps Ctrl+K from opening the palette. */
export function isScanFieldFocused(): boolean {
    const el = document.activeElement;
    return el instanceof HTMLElement && el.dataset.scanField !== undefined;
}

export const OPEN_PALETTE_EVENT = 'kasir:open-palette';

export function openPalette(): void {
    window.dispatchEvent(new CustomEvent(OPEN_PALETTE_EVENT));
}
