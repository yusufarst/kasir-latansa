import { type ReactElement, type ReactNode, cloneElement, useId } from 'react';

import InputError from '@/components/input-error';
import { cn } from '@/lib/utils';

/**
 * A labelled field (COMMON-STANDARD §5.4, A11Y-04/05): label above, helper below, the error bound with
 * aria-invalid and aria-describedby.
 */
export function Field({
    label,
    error,
    helper,
    children,
    className,
}: {
    label: ReactNode;
    error?: string;
    helper?: ReactNode;
    children: ReactElement<{ id?: string; 'aria-invalid'?: boolean; 'aria-describedby'?: string }>;
    className?: string;
}) {
    const id = useId();
    const inputId = children.props.id ?? `f${id}`;
    const describedBy =
        [helper ? `${inputId}-help` : null, error ? `${inputId}-err` : null].filter(Boolean).join(' ') || undefined;

    return (
        <div className={cn('grid gap-1.5', className)}>
            <label htmlFor={inputId} className="text-sm font-medium">
                {label}
            </label>
            {cloneElement(children, {
                id: inputId,
                'aria-invalid': error ? true : undefined,
                'aria-describedby': describedBy,
            })}
            {helper && (
                <p id={`${inputId}-help`} className="text-caption text-muted-foreground">
                    {helper}
                </p>
            )}
            <InputError id={`${inputId}-err`} message={error} />
        </div>
    );
}

/** Focus the first invalid field after a failed submit (A11Y-05). */
export function focusFirstError(form: HTMLElement | null): void {
    window.requestAnimationFrame(() => {
        const el = form?.querySelector<HTMLElement>('[aria-invalid="true"]');
        el?.focus();
    });
}
