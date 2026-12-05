import { Slot } from '@radix-ui/react-slot';
import { cva, type VariantProps } from 'class-variance-authority';
import * as React from 'react';

import { cn } from '@/lib/utils';

// COMMON-STANDARD §6.6/§7: 36 px controls, 44 px on touch; colour over --dur-fast; press scale on buttons only.
const buttonVariants = cva(
    "inline-flex select-none items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium transition-[background-color,border-color,color,transform] duration-[var(--dur-fast)] active:scale-[0.98] disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg:not([class*='size-'])]:size-4 [&_svg]:shrink-0 aria-invalid:border-destructive",
    {
        variants: {
            variant: {
                default: 'bg-primary text-primary-foreground [@media(hover:hover)]:hover:bg-primary-strong',
                destructive:
                    'bg-destructive text-destructive-foreground [@media(hover:hover)]:hover:bg-destructive-strong',
                outline:
                    'border border-input bg-background text-foreground [@media(hover:hover)]:hover:bg-accent',
                secondary:
                    'bg-secondary text-secondary-foreground [@media(hover:hover)]:hover:bg-accent',
                ghost: 'text-foreground [@media(hover:hover)]:hover:bg-accent',
                link: 'text-primary underline underline-offset-4 active:scale-100',
            },
            size: {
                default: 'h-9 px-4 py-2 has-[>svg]:px-3 pointer-coarse:h-11',
                sm: 'h-8 px-3 has-[>svg]:px-2.5 pointer-coarse:h-11',
                lg: 'h-11 px-6 has-[>svg]:px-4 max-md:h-12',
                icon: 'size-9 pointer-coarse:size-11',
                'icon-sm': 'size-8 pointer-coarse:size-11',
            },
        },
        defaultVariants: {
            variant: 'default',
            size: 'default',
        },
    },
);

function Button({
    className,
    variant,
    size,
    asChild = false,
    ...props
}: React.ComponentProps<'button'> &
    VariantProps<typeof buttonVariants> & {
        asChild?: boolean;
    }) {
    const Comp = asChild ? Slot : 'button';

    return <Comp data-slot="button" className={cn(buttonVariants({ variant, size, className }))} {...props} />;
}

export { Button, buttonVariants };
