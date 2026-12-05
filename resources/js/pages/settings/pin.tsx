import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, useRef } from 'react';

import { AccountTabs } from '@/components/app/account-tabs';
import { Field, focusFirstError } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { update } from '@/routes/pin';

const digits = (value: string) => value.replace(/\D/g, '').slice(0, 6);

/** SCR-ACCOUNT, PIN persetujuan (ACC-PIN): the 6-digit PIN that approves discounts, voids, returns and new items. */
export default function PinPage({ hasPin }: { hasPin: boolean }) {
    const form = useForm({ current_password: '', pin: '', pin_confirmation: '' });
    const ref = useRef<HTMLFormElement>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(update.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
            onError: () => {
                form.reset('pin', 'pin_confirmation');
                focusFirstError(ref.current);
            },
        });
    };

    return (
        <PageBody width="form">
            <Head title="Akun saya" />
            <PageHeader title="Akun saya" />
            <AccountTabs current="pin" />
            <p className="mb-5 text-sm text-muted-foreground">
                {hasPin
                    ? 'PIN dipakai untuk menyetujui diskon, pembatalan, retur, dan pendaftaran barang di Kasir.'
                    : 'Anda belum punya PIN. Buat PIN agar bisa memberi persetujuan.'}
            </p>
            <form ref={ref} onSubmit={submit} noValidate className="grid gap-5" data-action="ACC-PIN">
                <Field label="Kata sandi saat ini" error={form.errors.current_password}>
                    <PasswordInput
                        action="ACC-PIN"
                        name="current_password"
                        value={form.data.current_password}
                        onChange={(e) => form.setData('current_password', e.target.value)}
                        autoComplete="current-password"
                    />
                </Field>
                <Field label="PIN baru" error={form.errors.pin} helper="6 angka. Hindari 123456 atau angka berulang.">
                    <Input
                        type="password"
                        name="pin"
                        data-action="ACC-PIN"
                        inputMode="numeric"
                        maxLength={6}
                        autoComplete="off"
                        value={form.data.pin}
                        onChange={(e) => form.setData('pin', digits(e.target.value))}
                    />
                </Field>
                <Field label="Ulangi PIN baru" error={form.errors.pin_confirmation}>
                    <Input
                        type="password"
                        name="pin_confirmation"
                        data-action="ACC-PIN"
                        inputMode="numeric"
                        maxLength={6}
                        autoComplete="off"
                        value={form.data.pin_confirmation}
                        onChange={(e) => form.setData('pin_confirmation', digits(e.target.value))}
                    />
                </Field>
                <div>
                    <Button type="submit" disabled={form.processing} data-action="ACC-PIN" className="w-full sm:w-auto">
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan PIN'}
                    </Button>
                </div>
            </form>
        </PageBody>
    );
}

PinPage.layout = { title: 'Akun saya' };
