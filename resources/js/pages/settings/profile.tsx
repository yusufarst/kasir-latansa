import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, useRef } from 'react';

import { AccountTabs } from '@/components/app/account-tabs';
import { Field, focusFirstError } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { update } from '@/routes/profile';

type Profile = { name: string; username: string; roleLabel: string; version: number };

/** SCR-ACCOUNT, Profil (ACC-PROFILE): name only; username and role are read-only. */
export default function ProfilePage({ profile }: { profile: Profile }) {
    const form = useForm({ name: profile.name, version: profile.version });
    const ref = useRef<HTMLFormElement>(null);
    const changed = form.data.name.trim() !== profile.name;
    const formError = (form.errors as Record<string, string | undefined>).form;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.patch(update.url(), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
            onError: () => focusFirstError(ref.current),
        });
    };

    return (
        <PageBody width="form">
            <Head title="Akun saya" />
            <PageHeader title="Akun saya" />
            <AccountTabs current="profile" />
            <form ref={ref} onSubmit={submit} noValidate className="grid gap-5" data-action="ACC-PROFILE">
                <Field label="Nama" error={form.errors.name}>
                    <Input
                        name="name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={80}
                        autoComplete="name"
                    />
                </Field>
                <dl className="grid gap-4 rounded-[10px] border bg-muted/40 p-4 text-sm sm:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground">Username</dt>
                        <dd className="mt-0.5 font-medium">{profile.username}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">Peran</dt>
                        <dd className="mt-0.5 font-medium">{profile.roleLabel}</dd>
                    </div>
                </dl>
                <p className="text-caption -mt-3 text-muted-foreground">Username dan peran diatur oleh Owner.</p>
                <InputError message={formError ?? form.errors.version} />
                <div>
                    <Button
                        type="submit"
                        disabled={!changed || form.processing}
                        data-action="ACC-PROFILE"
                        className="w-full sm:w-auto"
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>
            </form>
        </PageBody>
    );
}

ProfilePage.layout = { title: 'Akun saya' };
