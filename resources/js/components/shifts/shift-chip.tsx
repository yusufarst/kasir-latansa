import { Link, usePage } from '@inertiajs/react';
import { Banknote, ChevronDown } from 'lucide-react';

import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useCan } from '@/lib/permissions';
import { openCashMovement } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { show } from '@/routes/shifts';
import { edit as closeEdit } from '@/routes/shifts/close';

type ChipState = {
    label: 'Shift buka' | 'Belum buka shift' | 'Menunggu tutup';
    tone: 'success' | 'neutral' | 'warning';
};

const TONE: Record<ChipState['tone'], string> = {
    success: 'border-transparent bg-success-tint text-success',
    warning: 'border-transparent bg-warning-tint text-warning',
    neutral: 'border-transparent bg-muted text-muted-foreground',
};

/** What the chip shows: always on the Kasir screen (docs/04 §5.2), elsewhere only with an own open or counted shift. */
export function useShiftChip(): { visible: boolean; state: ChipState; shiftId: number | null; open: boolean } {
    const page = usePage();
    const { ownShift, auth } = page.props;
    const can = useCan();
    const onPos = page.url.split('?')[0] === '/pos';
    const allowed = auth.user !== null && can('pos.sell');
    const state: ChipState =
        ownShift === null
            ? { label: 'Belum buka shift', tone: 'neutral' }
            : ownShift.status === 'OPEN'
              ? { label: 'Shift buka', tone: 'success' }
              : { label: 'Menunggu tutup', tone: 'warning' };
    return {
        visible: allowed && (onPos || ownShift !== null),
        state,
        shiftId: ownShift?.id ?? null,
        open: ownShift?.status === 'OPEN',
    };
}

/**
 * SHELL-SHIFT-MENU (docs/04 §5.2): the shift state as a chip; with an own shift it opens Ringkasan shift,
 * Kas masuk, Kas keluar and Tutup shift. "Belum buka shift" is only a status: the open-shift form is the page.
 * `rail` is the icon-only form of the 64 px rail.
 */
export function ShiftChip({ rail = false, className }: { rail?: boolean; className?: string }) {
    const { visible, state, shiftId, open } = useShiftChip();
    if (!visible) return null;

    const pill = cn(
        'inline-flex items-center gap-1.5 rounded-md border px-2.5 text-xs font-medium whitespace-nowrap',
        TONE[state.tone],
    );

    if (shiftId === null) {
        return (
            <span data-testid="shift-chip" className={cn(pill, 'min-h-8', className)}>
                {state.label}
            </span>
        );
    }

    const trigger = rail ? (
        <button
            type="button"
            data-action="SHELL-SHIFT-MENU"
            data-testid="shift-chip"
            aria-label={state.label}
            className={cn(
                'inline-flex size-10 items-center justify-center rounded-md border',
                TONE[state.tone],
                className,
            )}
        >
            <Banknote className="size-4" aria-hidden />
        </button>
    ) : (
        <button
            type="button"
            data-action="SHELL-SHIFT-MENU"
            data-testid="shift-chip"
            className={cn(pill, 'min-h-11 md:min-h-8', className)}
        >
            {state.label}
            <ChevronDown className="size-3.5" aria-hidden />
        </button>
    );

    return (
        <DropdownMenu>
            {rail ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <DropdownMenuTrigger asChild>{trigger}</DropdownMenuTrigger>
                    </TooltipTrigger>
                    <TooltipContent side="right">{state.label}</TooltipContent>
                </Tooltip>
            ) : (
                <DropdownMenuTrigger asChild>{trigger}</DropdownMenuTrigger>
            )}
            <DropdownMenuContent align={rail ? 'start' : 'end'} side={rail ? 'right' : 'bottom'} className="min-w-48">
                <DropdownMenuItem asChild>
                    <Link href={show.url({ shift: shiftId })} data-action="SHELL-SHIFT-SUMMARY">
                        Ringkasan shift
                    </Link>
                </DropdownMenuItem>
                {open && (
                    <>
                        <DropdownMenuItem
                            data-action="SHELL-CASH-IN"
                            onSelect={() => window.setTimeout(() => openCashMovement('in'), 0)}
                        >
                            Kas masuk
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            data-action="SHELL-CASH-OUT"
                            onSelect={() => window.setTimeout(() => openCashMovement('out'), 0)}
                        >
                            Kas keluar
                        </DropdownMenuItem>
                    </>
                )}
                <DropdownMenuSeparator />
                <DropdownMenuItem asChild>
                    <Link href={closeEdit.url({ shift: shiftId })} data-action="SHELL-SHIFT-CLOSE">
                        Tutup shift
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
