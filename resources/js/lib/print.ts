// Hidden-iframe printing (docs/04 PR-03): the print view loads in an iframe and calls print(); `afterprint`
// (or a safety timeout) removes it. When the iframe cannot print, the caller offers "Buka struk".

const CLEANUP_MS = 60_000;

/** Prints a view URL through a hidden iframe. Resolves 'printed' when print() ran, 'failed' otherwise. */
export function printUrl(url: string, onAfterPrint?: () => void): Promise<'printed' | 'failed'> {
    return new Promise((resolve) => {
        const frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.tabIndex = -1;
        frame.style.cssText =
            'position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0;pointer-events:none';
        let settled = false;
        const done = (result: 'printed' | 'failed') => {
            if (settled) return;
            settled = true;
            resolve(result);
        };
        const remove = () => {
            frame.remove();
            onAfterPrint?.();
        };

        frame.addEventListener('load', () => {
            const win = frame.contentWindow;
            if (!win || (win.document.title === '' && win.document.body?.childElementCount === 0)) {
                frame.remove();
                done('failed');
                return;
            }
            try {
                win.addEventListener('afterprint', remove, { once: true });
                win.focus();
                win.print();
                done('printed');
                window.setTimeout(() => frame.isConnected && frame.remove(), CLEANUP_MS);
            } catch {
                frame.remove();
                done('failed');
            }
        });
        frame.addEventListener('error', () => {
            frame.remove();
            done('failed');
        });
        frame.src = url;
        document.body.appendChild(frame);
    });
}
