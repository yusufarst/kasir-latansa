import { Package } from 'lucide-react';
import { useState } from 'react';

import { cn } from '@/lib/utils';

/**
 * Product photo per COMMON-STANDARD §3.7: a square with object-fit cover, 6 px radius and a 1 px border,
 * lazy loaded with a fixed size; a `--muted` square with the Package icon when there is no photo or it fails.
 * `size` is the pixel size (32 table, 40 phone row, 48 cart line, 96 detail).
 */
export function ProductThumb({
    src,
    size,
    className,
    alt = '',
}: {
    src: string | null;
    size: 32 | 40 | 48 | 96;
    className?: string;
    alt?: string;
}) {
    const [failed, setFailed] = useState(false);
    const box = cn(
        'shrink-0 overflow-hidden rounded-[6px] border bg-muted',
        size === 32 && 'size-8',
        size === 40 && 'size-10',
        size === 48 && 'size-12',
        size === 96 && 'size-24',
        className,
    );

    if (!src || failed) {
        return (
            <span className={cn(box, 'inline-flex items-center justify-center text-muted-foreground')} aria-hidden>
                <Package className={size === 96 ? 'size-8' : 'size-4'} />
            </span>
        );
    }

    return (
        <img
            src={src}
            alt={alt}
            width={size}
            height={size}
            loading="lazy"
            decoding="async"
            onError={() => setFailed(true)}
            className={cn(box, 'object-cover')}
        />
    );
}
