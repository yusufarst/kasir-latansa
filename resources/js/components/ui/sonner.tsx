import { useEffect, useState } from 'react';
import { Toaster as Sonner, type ToasterProps } from 'sonner';

const OBSTRUCTIONS = '[data-action-bar], [data-bottom-nav]';

/**
 * Height of whatever is pinned to the bottom edge (a sticky action bar, the phone bottom nav), so a
 * toast rises above it and never covers the primary action (COMMON-STANDARD 1.4.1 §5.4).
 */
function useBottomObstruction(): number {
    const [height, setHeight] = useState(0);

    useEffect(() => {
        const measure = () => {
            let h = 0;
            for (const el of document.querySelectorAll<HTMLElement>(OBSTRUCTIONS)) {
                const r = el.getBoundingClientRect();
                if (r.height > 0 && r.bottom >= window.innerHeight - 1) h = Math.max(h, window.innerHeight - r.top);
            }
            setHeight(Math.round(h));
        };
        const resize = new ResizeObserver(measure);
        const observeAll = () => {
            resize.disconnect();
            document.querySelectorAll<HTMLElement>(OBSTRUCTIONS).forEach((el) => resize.observe(el));
            measure();
        };
        const mutations = new MutationObserver(observeAll);
        mutations.observe(document.body, { childList: true, subtree: true });
        window.addEventListener('resize', measure);
        observeAll();
        return () => {
            resize.disconnect();
            mutations.disconnect();
            window.removeEventListener('resize', measure);
        };
    }, []);

    return height;
}

function Toaster(props: ToasterProps) {
    const bottom = useBottomObstruction();

    return (
        <Sonner
            theme="light"
            position="bottom-right"
            duration={4000}
            closeButton
            offset={{ bottom: 16 + bottom, right: 16 }}
            mobileOffset={{ bottom: 12 + bottom, left: 12, right: 12 }}
            toastOptions={{
                classNames: {
                    toast: 'rounded-[10px] border shadow-overlay font-sans text-sm',
                },
            }}
            style={
                {
                    '--normal-bg': 'var(--popover)',
                    '--normal-text': 'var(--popover-foreground)',
                    '--normal-border': 'var(--border)',
                    // An open modal (the phone cart sheet) sets pointer-events: none on the body; toasts such as
                    // "Dihapus · Urungkan" must stay clickable above it.
                    pointerEvents: 'auto',
                } as React.CSSProperties
            }
            {...props}
        />
    );
}

export { Toaster };
