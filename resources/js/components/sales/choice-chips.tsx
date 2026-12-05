import { cn } from '@/lib/utils';

/** A radio group drawn as chips (44 px targets on touch), the same pattern as the payment methods and cash reasons. */
export function ChoiceChips<T extends string | number>({
    label,
    options,
    value,
    onChange,
    action,
    disabled = false,
    error,
}: {
    label: string;
    options: readonly { value: T; label: string }[];
    value: T | null;
    onChange: (value: T) => void;
    /** data-action ID of the form the chips belong to. */
    action: string;
    disabled?: boolean;
    error?: string;
}) {
    return (
        <div role="radiogroup" aria-label={label} className="grid gap-2">
            <span className="text-sm font-medium">{label}</span>
            <div className="flex flex-wrap gap-2">
                {options.map((o) => (
                    <button
                        key={o.value}
                        type="button"
                        role="radio"
                        aria-checked={o.value === value}
                        data-action={action}
                        disabled={disabled}
                        onClick={() => onChange(o.value)}
                        className={cn(
                            'inline-flex min-h-11 items-center rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-50 md:min-h-9',
                            o.value === value
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-input bg-background [@media(hover:hover)]:enabled:hover:bg-accent',
                        )}
                    >
                        {o.label}
                    </button>
                ))}
            </div>
            {error && (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            )}
        </div>
    );
}
