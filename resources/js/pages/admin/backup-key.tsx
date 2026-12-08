import { Head, useForm } from '@inertiajs/react';
import { CircleAlert, KeyRound } from 'lucide-react';
import { type FormEvent, useState } from 'react';

import { ActionBar } from '@/components/app/action-bar';
import { Field, focusFirstError } from '@/components/app/field';
import { FormAlert } from '@/components/app/form-alert';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime } from '@/lib/format';
import { generateCode, groupMatches, groups, pickPositions, retypedBody } from '@/lib/recovery-code';
import { newUuid } from '@/lib/uuid';
import { store } from '@/routes/admin/backup/key';

type Props = { current: { set: boolean; keyId: string | null; since: string | null; packages: number } };

/**
 * SCR-BACKUP-KEY, Kunci backup (docs/09 §6.2, BKP-KEY-SAVE): the recovery code is made here, shown once, retyped in
 * three groups and sent once. It lives only in this component's state: no form remember key, no storage, no log.
 */
export default function BackupKey({ current }: Props) {
    // A reload makes a new code; a code that was never saved is simply gone.
    const [code] = useState(() => generateCode());
    const [positions] = useState(() => pickPositions());
    const [clientUuid] = useState(() => newUuid());
    const [typed, setTyped] = useState<Record<number, string>>({});
    const [written, setWritten] = useState(false);
    const form = useForm({ client_uuid: clientUuid });
    const errors = form.errors as Record<string, string | undefined>;

    const matches = positions.map((p) => groupMatches(code, p, typed[p] ?? ''));
    const retyped = matches.every(Boolean);
    const ready = retyped && written;
    const reason = !retyped
        ? 'Ketik ulang tiga kelompok yang diminta.'
        : !written
          ? 'Centang pernyataan bahwa Anda sudah menulis kode ini.'
          : null;

    const submit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (!ready || form.processing) return;
        const target = e.currentTarget;
        form.transform(() => ({
            client_uuid: clientUuid,
            recovery_code: code,
            retyped: retypedBody(positions, typed),
            acknowledged: true,
            expected_key_id: current.keyId,
        }));
        form.post(store.url(), { onError: () => focusFirstError(target) });
    };

    const fieldError = (i: number, p: number): string | undefined => {
        const server = errors[`retyped.${i}.text`];
        if (server) return server;
        const text = typed[p] ?? '';
        return text.replace(/[\s-]/g, '').length >= 4 && !matches[i]
            ? `Kelompok ${p} tidak cocok dengan kode.`
            : undefined;
    };

    return (
        <form
            onSubmit={submit}
            noValidate
            autoComplete="off"
            data-action="BKP-KEY-SAVE"
            className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]"
        >
            <Head title="Kunci backup" />
            <PageBody width="form" className="w-full flex-1">
                <PageHeader
                    title="Kunci backup"
                    context="Kode pemulihan dibuat di layar ini dan hanya tampil sekali."
                />

                <Alert role="status" className="mb-4 border-warning/40 bg-warning-tint text-warning">
                    <CircleAlert aria-hidden />
                    <div className="col-start-2 grid gap-1 text-sm font-medium">
                        <p>Tulis kode ini di kertas dan simpan jauh dari server.</p>
                        <p>Tanpa kode ini, tidak ada backup yang bisa dibuka, oleh siapa pun.</p>
                    </div>
                </Alert>

                {current.set && (
                    <p className="mb-4 text-sm text-muted-foreground">
                        Kunci yang aktif sekarang: <span className="font-mono text-foreground">{current.keyId}</span>
                        {current.since && ` (diatur ${formatDateTime(current.since)})`}.{' '}
                        {current.packages > 0 && `${current.packages} backup memakainya. `}
                        Backup lama tetap membutuhkan kode lamanya; simpan kode lama dan kode baru.
                    </p>
                )}

                <section aria-labelledby="code-title" className="mb-6">
                    <h2 id="code-title" className="mb-2 text-base font-medium">
                        Kode pemulihan
                    </h2>
                    <div
                        data-testid="recovery-code"
                        className="grid grid-cols-3 gap-2 rounded-[10px] border bg-muted p-3 sm:grid-cols-6"
                    >
                        {groups(code).map((g, i) => (
                            <div key={i} className="text-center">
                                <span className="text-caption block text-muted-foreground">{i + 1}</span>
                                <span className="block font-mono text-xl font-semibold tracking-wider select-all">
                                    {g}
                                </span>
                            </div>
                        ))}
                    </div>
                </section>

                <section aria-labelledby="retype-title" className="mb-6 grid gap-3">
                    <h2 id="retype-title" className="text-base font-medium">
                        Ketik ulang tiga kelompok
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Lihat kertas Anda, bukan layar ini, lalu ketik kelompok{' '}
                        {positions.join(', ').replace(/, (\d)$/, ' dan $1')}.
                    </p>
                    <div className="grid gap-3 sm:grid-cols-3">
                        {positions.map((p, i) => (
                            <Field key={p} label={`Kelompok ${p}`} error={fieldError(i, p)}>
                                <Input
                                    name={`group-${p}`}
                                    value={typed[p] ?? ''}
                                    onChange={(e) => setTyped((t) => ({ ...t, [p]: e.target.value }))}
                                    maxLength={8}
                                    autoComplete="off"
                                    autoCapitalize="characters"
                                    autoCorrect="off"
                                    spellCheck={false}
                                    className="font-mono uppercase"
                                />
                            </Field>
                        ))}
                    </div>
                    <label data-compact-ok className="flex min-h-11 items-start gap-3 text-sm md:min-h-9">
                        <Checkbox
                            data-action="BKP-KEY-SAVE"
                            checked={written}
                            onCheckedChange={(v) => setWritten(v === true)}
                            className="mt-0.5 size-5"
                        />
                        Saya sudah menulis kode ini
                    </label>
                    {errors.acknowledged && <p className="text-sm text-destructive">{errors.acknowledged}</p>}
                    {errors.recovery_code && <FormAlert message={errors.recovery_code} />}
                    <FormAlert message={errors.form ?? errors.expected_key_id} />
                </section>
            </PageBody>

            <ActionBar>
                <p className="text-caption min-w-0 flex-1 text-muted-foreground">{reason}</p>
                <Button type="submit" size="lg" data-action="BKP-KEY-SAVE" disabled={!ready || form.processing}>
                    {form.processing ? <Spinner /> : <KeyRound aria-hidden />}
                    {form.processing ? 'Menyimpan…' : 'Simpan kunci'}
                </Button>
            </ActionBar>
        </form>
    );
}

BackupKey.layout = { title: 'Kunci backup', task: true };
