import { Head, router, useForm } from '@inertiajs/react';
import { type FormEvent, useRef } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { update } from '@/routes/password/required';

/** SCR-PWD-REQUIRED (PWD-REQ-SUBMIT, PWD-REQ-LOGOUT): replaces the temporary password. */
export default function RequiredPassword() {
    const form = useForm({ password: '', password_confirmation: '' });
    const ref = useRef<HTMLFormElement>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(update.url(), {
            onError: () => focusFirstError(ref.current),
            onFinish: () => form.reset(),
        });
    };

    return (
        <>
            <Head title="Buat kata sandi baru" />
            <form ref={ref} onSubmit={submit} noValidate className="grid gap-4" data-action="PWD-REQ-SUBMIT">
                <Field
                    label="Kata sandi baru"
                    error={form.errors.password}
                    helper="Minimal 8 karakter, berbeda dari kata sandi sementara."
                >
                    <PasswordInput
                        action="PWD-REQ-SUBMIT"
                        name="password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        autoComplete="new-password"
                        autoFocus
                    />
                </Field>
                <Field label="Ulangi kata sandi baru" error={form.errors.password_confirmation}>
                    <PasswordInput
                        action="PWD-REQ-SUBMIT"
                        name="password_confirmation"
                        value={form.data.password_confirmation}
                        onChange={(e) => form.setData('password_confirmation', e.target.value)}
                        autoComplete="new-password"
                    />
                </Field>
                <Button
                    type="submit"
                    size="lg"
                    className="w-full"
                    disabled={form.processing}
                    data-action="PWD-REQ-SUBMIT"
                >
                    {form.processing && <Spinner />}
                    {form.processing ? 'Menyimpan…' : 'Simpan kata sandi'}
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    data-action="PWD-REQ-LOGOUT"
                    onClick={() => router.post(logout.url())}
                >
                    Keluar
                </Button>
            </form>
        </>
    );
}

RequiredPassword.layout = {
    title: 'Buat kata sandi baru',
    description: 'Kata sandi Anda masih sementara. Buat kata sandi baru untuk melanjutkan.',
};
