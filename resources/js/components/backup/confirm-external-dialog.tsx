import { type FormEvent, useState } from 'react';

import { Field } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

export const DRIVE_LABEL_MAX = 60;

/**
 * BKP-CONFIRM-EXT (docs/09 §7): the browser cannot tell whether a location is an external drive, so the copy
 * counts as external only when the Owner says so. The drive name is optional.
 */
export function ConfirmExternalDialog({
    onConfirm,
    onClose,
    busy,
}: {
    onConfirm: (driveLabel: string) => void;
    onClose: () => void;
    busy: boolean;
}) {
    const [ticked, setTicked] = useState(false);
    const [label, setLabel] = useState('');
    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (ticked && !busy) onConfirm(label);
    };

    return (
        <ResponsiveDialog
            open
            onOpenChange={(open) => !open && onClose()}
            title="Salinan di drive eksternal"
            description="Browser tidak bisa memastikan lokasi berkas adalah drive eksternal. Centang hanya bila Anda sudah memeriksanya sendiri."
            busy={busy}
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        data-action="BKP-CONFIRM-EXT"
                        disabled={busy}
                        onClick={onClose}
                    >
                        Kembali
                    </Button>
                    <Button
                        type="submit"
                        form="backup-confirm-external"
                        data-action="BKP-CONFIRM-EXT"
                        disabled={!ticked || busy}
                    >
                        {busy && <Spinner />}
                        {busy ? 'Menyimpan…' : 'Catat salinan eksternal'}
                    </Button>
                </>
            }
        >
            <form id="backup-confirm-external" onSubmit={submit} noValidate className="grid gap-4">
                <label data-compact-ok className="flex min-h-11 items-start gap-3 text-sm md:min-h-9">
                    <Checkbox
                        data-action="BKP-CONFIRM-EXT"
                        checked={ticked}
                        onCheckedChange={(v) => setTicked(v === true)}
                        className="mt-0.5 size-5"
                    />
                    Berkas ini tersimpan di drive eksternal
                </label>
                <Field label="Nama drive (opsional)" helper="Misalnya nama atau merek drive, agar mudah dicari.">
                    <Input
                        name="drive_label"
                        data-action="BKP-CONFIRM-EXT"
                        value={label}
                        onChange={(e) => setLabel(e.target.value)}
                        maxLength={DRIVE_LABEL_MAX}
                        autoComplete="off"
                    />
                </Field>
                {!ticked && <p className="text-caption text-muted-foreground">Centang pernyataan di atas dulu.</p>}
            </form>
        </ResponsiveDialog>
    );
}
