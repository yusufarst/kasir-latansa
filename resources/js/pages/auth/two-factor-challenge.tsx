import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';

import { Field } from '@/components/app/field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/two-factor/login';

/** SCR-2FA-CHALLENGE (TFA-SUBMIT): a 6-digit code, or a recovery code after "Pakai kode pemulihan". */
export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);
    const form = useForm({ code: '', recovery_code: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => (recovery ? { recovery_code: d.recovery_code } : { code: d.code }));
        form.post(store.url(), { onFinish: () => form.reset() });
    };

    const ready = recovery ? form.data.recovery_code.trim() !== '' : /^\d{6}$/.test(form.data.code);
    const error = form.errors.code ?? form.errors.recovery_code;

    return (
        <>
            <Head title="Verifikasi dua langkah" />
            <form onSubmit={submit} noValidate className="grid gap-4" data-action="TFA-SUBMIT">
                {recovery ? (
                    <Field label="Kode pemulihan" error={error}>
                        <Input
                            name="recovery_code"
                            value={form.data.recovery_code}
                            onChange={(e) => form.setData('recovery_code', e.target.value)}
                            autoComplete="off"
                            autoCapitalize="none"
                            spellCheck={false}
                            autoFocus
                        />
                    </Field>
                ) : (
                    <Field label="Kode dari aplikasi autentikator" error={error}>
                        <Input
                            name="code"
                            value={form.data.code}
                            onChange={(e) => form.setData('code', e.target.value.replace(/\D/g, '').slice(0, 6))}
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            enterKeyHint="go"
                            className="tabular tracking-[0.3em]"
                            autoFocus
                        />
                    </Field>
                )}
                <Button
                    type="submit"
                    size="lg"
                    className="w-full"
                    disabled={!ready || form.processing}
                    data-action="TFA-SUBMIT"
                >
                    {form.processing && <Spinner />}
                    {form.processing ? 'Memeriksa…' : 'Verifikasi'}
                </Button>
                <button
                    type="button"
                    data-action="TFA-SUBMIT"
                    className="justify-self-start text-sm text-primary underline underline-offset-4"
                    onClick={() => {
                        setRecovery((v) => !v);
                        form.clearErrors();
                    }}
                >
                    {recovery ? 'Pakai kode dari aplikasi' : 'Pakai kode pemulihan'}
                </button>
            </form>
        </>
    );
}

TwoFactorChallenge.layout = {
    title: 'Verifikasi dua langkah',
    description: 'Masukkan kode 6 digit dari aplikasi autentikator Anda.',
};
