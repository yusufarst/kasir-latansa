import type { ReactNode } from 'react';

import { BrandLockup } from '@/components/app/brand';
import { StationeryIllustration } from '@/components/app/stationery-illustration';
import { Toaster } from '@/components/ui/sonner';
import { useFlashToast } from '@/hooks/use-flash-toast';

/**
 * Sign-in layout (COMMON-STANDARD §5.4, docs/04 W-16): from 1024 px a split screen with the form on a
 * white panel and the app's restrained stationery imagery, without text, on the other side; phones and
 * tablets show the form only.
 */
export default function AuthLayout({
    children,
    title,
    description,
}: {
    children?: ReactNode;
    title?: string;
    description?: string;
}) {
    useFlashToast();
    return (
        <div className="min-h-dvh bg-background lg:grid lg:grid-cols-[minmax(440px,1fr)_1.1fr]">
            <main id="main" className="flex min-h-dvh flex-col px-6 py-8 sm:px-10 lg:px-16">
                <div className="mb-auto">
                    <BrandLockup height={40} />
                </div>
                <div className="mx-auto w-full max-w-[400px] py-10">
                    {title && <h1 className="text-title-page">{title}</h1>}
                    {description && <p className="mt-1 text-sm text-muted-foreground">{description}</p>}
                    <div className="mt-6">{children}</div>
                </div>
                <div className="mt-auto" />
            </main>
            <div className="hidden bg-secondary lg:block" aria-hidden>
                <StationeryIllustration />
            </div>
            <Toaster />
        </div>
    );
}
