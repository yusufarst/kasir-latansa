import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

import { Field } from '@/components/app/field';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/password/confirm';

/** Password confirmation before 2FA changes (ACC-CONFIRM-PASSWORD); valid for 3 hours. */
export default function ConfirmPassword() {
    const form = useForm({ password: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(store.url(), { onFinish: () => form.reset('password') });
    };

    return (
        <>
            <Head title="Konfirmasi kata sandi" />
            <form onSubmit={submit} noValidate className="grid gap-4" data-action="ACC-CONFIRM-PASSWORD">
                <Field label="Kata sandi" error={form.errors.password}>
                    <PasswordInput
                        action="ACC-CONFIRM-PASSWORD"
                        name="password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        autoComplete="current-password"
                        autoFocus
                    />
                </Field>
                <Button
                    type="submit"
                    size="lg"
                    className="w-full"
                    disabled={form.data.password === '' || form.processing}
                    data-action="ACC-CONFIRM-PASSWORD"
                >
                    {form.processing && <Spinner />}
                    {form.processing ? 'Memeriksa…' : 'Konfirmasi kata sandi'}
                </Button>
            </form>
        </>
    );
}

ConfirmPassword.layout = {
    title: 'Konfirmasi kata sandi',
    description: 'Untuk mengubah keamanan akun, masukkan kata sandi Anda.',
};
