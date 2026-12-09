import { ChevronDown, Plus, Trash2 } from 'lucide-react';
import { type KeyboardEvent, useState } from 'react';

import { Field } from '@/components/app/field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { blankPack, MAX_PACKS, PACK_NAME_MAX, type PackRow, packSummary } from '@/lib/packs';
import { cn } from '@/lib/utils';

/**
 * PF-PACK: the optional "Kemasan" section of the product form. The toggle expands it; the rows (name, size in base
 * units, pack barcode) are held in the form and applied by Simpan, in the product's transaction (BR-02, BR-19).
 */
export function PackField({
    rows,
    unitCode,
    errors,
    onChange,
}: {
    rows: PackRow[];
    unitCode: string;
    errors: Record<string, string | undefined>;
    onChange: (next: (current: PackRow[]) => PackRow[]) => void;
}) {
    const hasError = Object.keys(errors).some((k) => k === 'packs' || k.startsWith('packs.'));
    const [open, setOpen] = useState(rows.length > 0);
    const expanded = open || hasError;

    const patch = (i: number, change: Partial<PackRow>) =>
        onChange((current) => current.map((r, n) => (n === i ? { ...r, ...change } : r)));

    // A scanner ends the barcode with Enter: never submit the product form from here.
    const noSubmit = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Enter') e.preventDefault();
    };

    return (
        <section aria-labelledby="pack-heading" className="grid gap-3">
            <h2 id="pack-heading" className="text-sm font-medium">
                <button
                    type="button"
                    data-action="PF-PACK"
                    aria-expanded={expanded}
                    aria-controls="pack-body"
                    onClick={() => setOpen(!expanded)}
                    className="-ml-1 inline-flex min-h-11 items-center gap-2 rounded-md px-1 [@media(hover:hover)]:hover:text-primary"
                >
                    <ChevronDown
                        className={cn(
                            'size-4 transition-transform duration-[var(--dur-fast)]',
                            !expanded && '-rotate-90',
                        )}
                        aria-hidden
                    />
                    Kemasan (opsional)
                    {rows.length > 0 && <span className="text-muted-foreground">· {rows.length}</span>}
                </button>
            </h2>

            {expanded && (
                <div id="pack-body" className="grid gap-3" data-testid="pack-section">
                    <p className="text-caption text-muted-foreground">
                        Contoh: Dus berisi 12 {unitCode}. Memindai barcode kemasan menambahkan satu kemasan saat Terima
                        dan Keluarkan barang; stok tetap dihitung dalam {unitCode}.
                    </p>
                    {errors.packs && <p className="text-sm text-destructive">{errors.packs}</p>}
                    {rows.map((row, i) => {
                        const summary = packSummary(row, unitCode);
                        return (
                            <div
                                key={row.id ?? `new-${i}`}
                                data-testid="pack-row"
                                className="grid gap-3 rounded-[10px] border bg-background p-3"
                            >
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Field label="Nama kemasan" error={errors[`packs.${i}.name`]}>
                                        <Input
                                            name="pack-name"
                                            data-action="PF-PACK"
                                            value={row.name}
                                            onChange={(e) => patch(i, { name: e.target.value })}
                                            onKeyDown={noSubmit}
                                            maxLength={PACK_NAME_MAX}
                                            placeholder="Dus"
                                            autoComplete="off"
                                        />
                                    </Field>
                                    <Field
                                        label={`Isi (${unitCode})`}
                                        error={errors[`packs.${i}.factor`]}
                                        helper={
                                            row.used
                                                ? 'Isi dikunci karena kemasan ini sudah dipakai dokumen stok.'
                                                : undefined
                                        }
                                    >
                                        <Input
                                            name="pack-factor"
                                            data-action="PF-PACK"
                                            value={row.factor}
                                            disabled={row.used}
                                            onChange={(e) =>
                                                patch(i, { factor: e.target.value.replace(/\D/g, '').slice(0, 7) })
                                            }
                                            onKeyDown={noSubmit}
                                            inputMode="numeric"
                                            placeholder="12"
                                            autoComplete="off"
                                        />
                                    </Field>
                                </div>
                                <Field label="Barcode kemasan (opsional)" error={errors[`packs.${i}.barcode`]}>
                                    <Input
                                        name="pack-barcode"
                                        data-action="PF-PACK"
                                        value={row.barcode}
                                        onChange={(e) => patch(i, { barcode: e.target.value })}
                                        onKeyDown={noSubmit}
                                        maxLength={80}
                                        inputMode="text"
                                        autoComplete="off"
                                        autoCapitalize="none"
                                        spellCheck={false}
                                    />
                                </Field>
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="tabular text-sm text-muted-foreground" aria-live="polite">
                                        {summary}
                                    </p>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        data-action="PF-PACK"
                                        aria-label={`${row.used ? 'Nonaktifkan' : 'Hapus'} kemasan ${row.name || i + 1}`}
                                        onClick={() => onChange((current) => current.filter((_, n) => n !== i))}
                                        className="text-destructive"
                                    >
                                        <Trash2 aria-hidden />
                                        {row.used ? 'Nonaktifkan' : 'Hapus'}
                                    </Button>
                                </div>
                            </div>
                        );
                    })}
                    {rows.length < MAX_PACKS && (
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                data-action="PF-PACK"
                                onClick={() => onChange((current) => [...current, blankPack()])}
                            >
                                <Plus aria-hidden />
                                Tambah kemasan
                            </Button>
                        </div>
                    )}
                    <p className="text-caption text-muted-foreground">
                        Kemasan disimpan setelah Anda menekan Simpan. Kemasan yang sudah dipakai dokumen stok tidak
                        dihapus, hanya dinonaktifkan.
                    </p>
                </div>
            )}
        </section>
    );
}
