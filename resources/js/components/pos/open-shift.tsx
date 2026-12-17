import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import { MoneyInput } from '@/components/pos/money-input';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { safeSalesReturnPath } from '@/lib/sales';
import { newUuid } from '@/lib/uuid';
import { store } from '@/routes/shifts';

/**
 * POS-OPEN-SHIFT (W-05): the float prefilled with the previous one. The client_uuid is created at the first
 * activation and reused until a definite answer (CS-04); Enter in the field never commits (CS-01).
 */
export function OpenShift({ suggestedFloat }: { suggestedFloat: number }) {
    const online = useOnline();
    const form = useForm({ opening_float: suggestedFloat as number | null, client_uuid: '' });
    const [amount, setAmount] = useState<number | null>(suggestedFloat);
    const uuid = useRef<string | null>(null);
    const box = useRef<HTMLDivElement>(null);
    const formError = (form.errors as Record<string, string | undefined>).form;
    const alreadyOpen = formError?.includes('masih punya shift yang terbuka') ?? false;
    const returnTo = typeof window !== 'undefined' ? safeSalesReturnPath(window.location.search) : null;

    const submit = () => {
        if (form.processing || amount === null || !online) return;
        uuid.current ??= newUuid();
        form.transform(() => ({ opening_float: amount, client_uuid: uuid.current as string }));
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                uuid.current = null;
                if (returnTo) router.visit(returnTo);
            },
            onError: (errors) => {
                // A rejection is definite: the next attempt gets a new key (CS-04). The page reloads to show the shift (RC-02).
                uuid.current = null;
                if ((errors as Record<string, string | undefined>).form?.includes('masih punya shift yang terbuka'))
                    router.reload();
                else focusFirstError(box.current);
            },
        });
    };

    const reason = amount === null ? 'Isi modal awal dulu.' : !online ? 'Menunggu koneksi' : null;

    return (
        <div ref={box} className="mx-auto w-full max-w-[480px] px-4 py-6 md:py-12">
            <section aria-labelledby="open-shift-title" className="rounded-lg border bg-card p-4 md:p-6">
                <h2 id="open-shift-title" className="text-title-section">
                    Buka shift untuk mulai berjualan
                </h2>
                <div className="mt-4 grid gap-4">
                    <Field
                        label="Uang di laci sekarang (modal awal)"
                        error={form.errors.opening_float}
                        helper={suggestedFloat > 0 ? 'Sama dengan modal shift terakhir.' : undefined}
                    >
                        <MoneyInput
                            name="opening_float"
                            data-action="POS-OPEN-SHIFT"
                            amount={amount}
                            onAmount={setAmount}
                            onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                            maxLength={13}
                        />
                    </Field>
                    {formError && !alreadyOpen && (
                        <Alert variant="destructive" className="border-destructive/40 bg-destructive-tint">
                            <span className="col-start-2">{formError}</span>
                        </Alert>
                    )}
                    {alreadyOpen && (
                        <p role="alert" className="text-sm text-destructive">
                            {formError}
                        </p>
                    )}
                    <div className="grid gap-2">
                        <Button
                            type="button"
                            size="lg"
                            data-action="POS-OPEN-SHIFT"
                            disabled={form.processing || reason !== null}
                            onClick={submit}
                            className="w-full"
                        >
                            {form.processing && <Spinner />}
                            {form.processing ? 'Membuka…' : 'Buka shift'}
                        </Button>
                        {reason && <p className="text-caption text-muted-foreground">{reason}</p>}
                    </div>
                </div>
            </section>
        </div>
    );
}
