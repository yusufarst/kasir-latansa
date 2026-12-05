import { usePage } from '@inertiajs/react';
import { useState } from 'react';

import { cn } from '@/lib/utils';
import { logo } from '@/routes/brand';

/**
 * Product identity (docs/04 §10.1, D-10): the owner's private logo served by brand.logo when it is
 * provisioned on the files volume, otherwise the text wordmark "Kasir Latansa" in --foreground.
 */
export function BrandLockup({ className, height = 28 }: { className?: string; height?: number }) {
    const { brand } = usePage<{ brand: { lockup: boolean } }>().props;
    const [failed, setFailed] = useState(false);

    if (brand?.lockup && !failed) {
        return (
            <img
                src={logo.url('lockup')}
                alt="Kasir Latansa"
                style={{ height }}
                className={cn('w-auto max-w-[180px] object-contain', className)}
                onError={() => setFailed(true)}
            />
        );
    }

    return <Wordmark className={className} />;
}

export function Wordmark({ className }: { className?: string }) {
    return (
        <span className={cn('text-[15px] leading-5 font-semibold tracking-[-0.01em] text-foreground', className)}>
            Kasir Latansa
        </span>
    );
}

/** The 64 px rail shows the logo mark when provisioned, otherwise the K letter mark (COMMON-STANDARD §6.2). */
export function BrandMark({ className }: { className?: string }) {
    const { brand } = usePage<{ brand: { mark: boolean } }>().props;
    const [failed, setFailed] = useState(false);

    if (brand?.mark && !failed) {
        return (
            <img
                src={logo.url('mark')}
                alt="Kasir Latansa"
                className={cn('size-8 object-contain', className)}
                onError={() => setFailed(true)}
            />
        );
    }

    return (
        <span
            aria-label="Kasir Latansa"
            role="img"
            className={cn(
                'inline-flex size-8 items-center justify-center rounded-md bg-primary text-[15px] font-bold text-primary-foreground',
                className,
            )}
        >
            K
        </span>
    );
}
