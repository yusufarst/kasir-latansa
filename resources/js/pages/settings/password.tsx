import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, useRef } from 'react';

import { AccountTabs } from '@/components/app/account-tabs';
import { Field, focusFirstError } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { update } from '@/routes/user-password';

/** SCR-ACCOUNT, Kata sandi (ACC-PASSWORD): other sessions end after the change. */
export default function PasswordPage() {
    const form = useForm({ current_password: '', password: '', password_confirmation: '' });
    const ref = useRef<HTMLFormElement>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(update.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
            onError: () => {
                form.reset('password', 'password_confirmation');
                focusFirstError(ref.current);
            },
        });
    };

    return (
        <PageBody width="form">
            <Head title="Akun saya" />
            <PageHeader title="Akun saya" />
            <AccountTabs current="password" />
            <form ref={ref} onSubmit={submit} noValidate className="grid gap-5" data-action="ACC-PASSWORD">
                <Field label="Kata sandi saat ini" error={form.errors.current_password}>
                    <PasswordInput
                        action="ACC-PASSWORD"
                        name="current_password"
                        value={form.data.current_password}
                        onChange={(e) => form.setData('current_password', e.target.value)}
                        autoComplete="current-password"
                    />
                </Field>
                <Field label="Kata sandi baru" error={form.errors.password} helper="Minimal 8 karakter.">
                    <PasswordInput
                        action="ACC-PASSWORD"
                        name="password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        autoComplete="new-password"
                    />
                </Field>
                <Field label="Ulangi kata sandi baru" error={form.errors.password_confirmation}>
                    <PasswordInput
                        action="ACC-PASSWORD"
                        name="password_confirmation"
                        value={form.data.password_confirmation}
                        onChange={(e) => form.setData('password_confirmation', e.target.value)}
                        autoComplete="new-password"
                    />
                </Field>
                <p className="text-caption text-muted-foreground">
                    Setelah diganti, perangkat lain yang masuk dengan akun ini akan keluar.
                </p>
                <div>
                    <Button
                        type="submit"
                        disabled={form.processing}
                        data-action="ACC-PASSWORD"
                        className="w-full sm:w-auto"
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Ganti kata sandi'}
                    </Button>
                </div>
            </form>
        </PageBody>
    );
}

PasswordPage.layout = { title: 'Akun saya' };
