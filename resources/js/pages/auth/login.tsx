import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, useRef } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/login';

/** SCR-LOGIN (docs/04 W-16, LOGIN-SUBMIT). */
export default function Login() {
    const form = useForm({ username: '', password: '', remember: false });
    const ref = useRef<HTMLFormElement>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(store.url(), {
            onError: () => focusFirstError(ref.current),
            onFinish: () => form.reset('password'),
        });
    };

    return (
        <>
            <Head title="Masuk" />
            <form ref={ref} onSubmit={submit} noValidate className="grid gap-4" data-action="LOGIN-SUBMIT">
                <Field label="Username" error={form.errors.username}>
                    <Input
                        name="username"
                        value={form.data.username}
                        onChange={(e) => form.setData('username', e.target.value)}
                        autoComplete="username"
                        autoCapitalize="none"
                        autoCorrect="off"
                        spellCheck={false}
                        enterKeyHint="next"
                        required
                        autoFocus
                    />
                </Field>
                <Field label="Kata sandi" error={form.errors.password}>
                    <PasswordInput
                        action="LOGIN-SUBMIT"
                        name="password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        autoComplete="current-password"
                        enterKeyHint="go"
                        required
                    />
                </Field>
                <label className="flex min-h-11 items-center gap-3 text-sm">
                    <input
                        type="checkbox"
                        data-action="LOGIN-SUBMIT"
                        className="size-4 accent-[var(--primary)]"
                        checked={form.data.remember}
                        onChange={(e) => form.setData('remember', e.target.checked)}
                    />
                    Ingat saya di perangkat ini
                </label>
                <Button
                    type="submit"
                    size="lg"
                    className="w-full"
                    disabled={form.processing}
                    data-action="LOGIN-SUBMIT"
                >
                    {form.processing && <Spinner />}
                    {form.processing ? 'Memeriksa…' : 'Masuk'}
                </Button>
                <p className="text-sm text-muted-foreground">
                    Lupa kata sandi? Minta Owner membuat kata sandi sementara.
                </p>
            </form>
        </>
    );
}

Login.layout = { title: 'Masuk ke Kasir Latansa', description: 'Gunakan akun yang dibuat Owner untuk Anda.' };
