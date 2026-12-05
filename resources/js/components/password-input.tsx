import type { ComponentProps, Ref } from 'react';
import { useState } from 'react';

import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

/** Password field with one show toggle (Tampilkan / Sembunyikan, docs/04 W-16). */
export default function PasswordInput({
    className,
    ref,
    action,
    ...props
}: Omit<ComponentProps<'input'>, 'type'> & { ref?: Ref<HTMLInputElement>; action: string }) {
    const [show, setShow] = useState(false);

    return (
        <div className="relative">
            <Input type={show ? 'text' : 'password'} className={cn('pr-28', className)} ref={ref} {...props} />
            <button
                type="button"
                data-action={action}
                onClick={() => setShow((v) => !v)}
                aria-pressed={show}
                className="absolute inset-y-0 right-0 rounded-md px-3 text-sm font-medium text-primary [@media(hover:hover)]:hover:bg-accent"
            >
                {show ? 'Sembunyikan' : 'Tampilkan'}
            </button>
        </div>
    );
}
