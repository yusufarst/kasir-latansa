import type { ReactNode } from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useIsPhone } from '@/hooks/use-media-query';
import { cn } from '@/lib/utils';

/**
 * Responsive dialog (COMMON-STANDARD §5.4): a centered 480–560 px dialog from 768 px, a bottom sheet up to
 * 90 % height with internal scroll and a sticky action row below 768 px. Esc closes, except while a
 * commit is in flight (pass busy).
 */
export function ResponsiveDialog({
    open,
    onOpenChange,
    title,
    description,
    children,
    footer,
    busy = false,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    title: string;
    description?: ReactNode;
    children: ReactNode;
    footer?: ReactNode;
    busy?: boolean;
}) {
    const isPhone = useIsPhone();
    const guard = (next: boolean) => {
        if (!next && busy) return;
        onOpenChange(next);
    };

    if (isPhone) {
        return (
            <Sheet open={open} onOpenChange={guard}>
                <SheetContent side="bottom" hideClose={busy} className="flex max-h-[90dvh] flex-col">
                    <SheetHeader>
                        <SheetTitle>{title}</SheetTitle>
                        {description ? (
                            <SheetDescription>{description}</SheetDescription>
                        ) : (
                            <SheetDescription className="sr-only">{title}</SheetDescription>
                        )}
                    </SheetHeader>
                    <div className="flex-1 overflow-y-auto px-4 pb-4">{children}</div>
                    {footer && (
                        <div className="pb-safe sticky bottom-0 flex flex-col-reverse gap-2 border-t bg-background p-4">
                            {footer}
                        </div>
                    )}
                </SheetContent>
            </Sheet>
        );
    }

    return (
        <Dialog open={open} onOpenChange={guard}>
            <DialogContent
                hideClose={busy}
                onEscapeKeyDown={(e) => busy && e.preventDefault()}
                onPointerDownOutside={(e) => busy && e.preventDefault()}
                // A tall body (a split payment with several rows) scrolls inside the dialog; the header and the actions stay.
                className={cn(
                    'max-h-[calc(100dvh-2rem)]',
                    footer ? 'grid-rows-[auto_minmax(0,1fr)_auto]' : 'grid-rows-[auto_minmax(0,1fr)]',
                )}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    {description ? (
                        <DialogDescription>{description}</DialogDescription>
                    ) : (
                        <DialogDescription className="sr-only">{title}</DialogDescription>
                    )}
                </DialogHeader>
                <div className="-mx-1 min-h-0 overflow-y-auto px-1">{children}</div>
                {footer && <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">{footer}</div>}
            </DialogContent>
        </Dialog>
    );
}
