import { Head } from '@inertiajs/react';
import { CircleAlert, CircleCheck, Download, Printer } from 'lucide-react';
import { type KeyboardEvent, useEffect, useRef, useState } from 'react';

import { Field } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { type DeviceSettings, loadDevice, saveDevice } from '@/lib/device';
import { printUrl } from '@/lib/print';
import { promptInstall, useCanInstall } from '@/lib/pwa-install';
import { IDLE_END_MS, type ScanReport, ScanDiagnostics } from '@/lib/scan-diagnostics';
import { BURST_GAP_MAX_MS, BURST_GAP_MIN_MS, clampGap, MAX_CODE_LENGTH } from '@/lib/scanner';
import { markSetupCheck } from '@/lib/setup-checks';
import { playSound } from '@/lib/sound';
import { cn } from '@/lib/utils';
import { testReceipt } from '@/routes/device';

const WIDTHS = [58, 80] as const;

/** The report of the scanner test (DEV-SCAN-TEST, IS-23): measured on this device, never stored or sent. */
function Report({ report }: { report: ScanReport }) {
    const gap =
        report.minGapMs === null || report.maxGapMs === null
            ? '—'
            : report.minGapMs === report.maxGapMs
              ? `${report.maxGapMs} ms`
              : `${report.minGapMs}–${report.maxGapMs} ms`;
    const ok = report.verdict === 'ready';
    const code = report.code.length > MAX_CODE_LENGTH ? `${report.code.slice(0, MAX_CODE_LENGTH)}…` : report.code;

    return (
        <div className="grid gap-2" data-testid="scan-report">
            <p className="text-sm">
                Terbaca <span className="tabular font-semibold break-all">{code}</span> ·{' '}
                <span className="tabular">{report.length} karakter</span>
            </p>
            <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1 text-sm">
                <dt className="text-muted-foreground">Jeda antar tombol</dt>
                <dd className="tabular" data-testid="scan-gap">
                    {gap}
                </dd>
                <dt className="text-muted-foreground">Akhiran</dt>
                <dd data-testid="scan-suffix">{report.suffix ?? 'Tidak ada'}</dd>
                <dt className="text-muted-foreground">Baca ganda</dt>
                <dd data-testid="scan-duplicate">
                    {report.duplicates > 0 ? `${report.duplicates} diabaikan` : 'Tidak ada'}
                </dd>
                <dt className="text-muted-foreground">Saran kecepatan</dt>
                <dd className="tabular" data-testid="scan-suggested">
                    {report.suggestedGapMs === null ? '—' : `${report.suggestedGapMs} ms`}
                </dd>
            </dl>
            <p
                className={cn('flex items-start gap-2 text-sm font-medium', ok ? 'text-success' : 'text-destructive')}
                data-testid="scan-verdict"
            >
                {ok ? (
                    <CircleCheck className="mt-0.5 size-4 shrink-0" aria-hidden />
                ) : (
                    <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                )}
                {report.message}
            </p>
        </div>
    );
}

/** DEV-SCAN-TEST: a field that measures a key stream like the scan listener (IS-05) and reports it. */
function ScanTest({ gapMs, attached }: { gapMs: number; attached: boolean }) {
    const [report, setReport] = useState<ScanReport | null>(null);
    const diag = useRef<ScanDiagnostics | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const timer = useRef<number | undefined>(undefined);
    if (diag.current === null) diag.current = new ScanDiagnostics(gapMs);

    useEffect(() => {
        diag.current?.setGap(gapMs);
    }, [gapMs]);
    useEffect(() => () => window.clearTimeout(timer.current), []);

    const publish = (next: ScanReport | null) => {
        if (!next) return;
        if (diag.current?.isDoubleRead(next, performance.now())) {
            setReport((r) => (r ? { ...r, duplicates: r.duplicates + 1 } : r));
            return;
        }
        setReport(next);
        if (next.verdict === 'ready') markSetupCheck('scanner'); // HOME-SETUP: the scanner test passed on this device
        if (input.current) input.current.value = '';
    };

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.nativeEvent.isComposing) return;
        const d = diag.current;
        if (!d) return;
        const suffixKey =
            e.key.length > 1 && !['Shift', 'Control', 'Alt', 'Meta', 'CapsLock', 'AltGraph'].includes(e.key);
        // Right after characters, a suffix key (Enter, Tab, ...) must stay in the box so it can be named;
        // with nothing pending Tab still moves on, so the box is never a keyboard trap.
        if (d.pending() && suffixKey) e.preventDefault();
        window.clearTimeout(timer.current);
        publish(
            d.key(e.key, e.timeStamp > 0 ? e.timeStamp : performance.now(), {
                ctrl: e.ctrlKey,
                alt: e.altKey,
                meta: e.metaKey,
            }),
        );
        if (d.pending()) {
            timer.current = window.setTimeout(() => publish(d.idle()), IDLE_END_MS);
        }
    };

    return (
        <section aria-labelledby="scan-test" className="grid gap-3" data-action="DEV-SCAN-TEST">
            <h2 id="scan-test" className="text-title-section">
                Kotak uji scanner
            </h2>
            <Field label="Scan barcode apa saja di kotak ini">
                <Input
                    ref={input}
                    name="scan-test"
                    data-scan-field
                    data-testid="scan-test"
                    data-action="DEV-SCAN-TEST"
                    inputMode={attached ? 'none' : 'text'}
                    autoComplete="off"
                    autoCapitalize="off"
                    spellCheck={false}
                    onKeyDown={onKeyDown}
                />
            </Field>
            <div aria-live="polite" className="min-h-6">
                {report ? (
                    <Report report={report} />
                ) : (
                    <p className="text-sm text-muted-foreground">Belum ada bacaan.</p>
                )}
            </div>
            <p className="text-caption text-muted-foreground">Atur scanner: akhiran Enter, tanpa awalan.</p>
        </section>
    );
}

/** SCR-DEVICE, Perangkat ini: scanner and printer settings of this browser (localStorage kasir.device.v1) and their tests. */
export default function DevicePage() {
    const [settings, setSettings] = useState<DeviceSettings>(() => loadDevice());
    const [gapText, setGapText] = useState(String(settings.burstGapMs));
    const [printing, setPrinting] = useState(false);
    const [printFailed, setPrintFailed] = useState(false);
    const receiptUrl = testReceipt.url({ query: { width: settings.paperWidth } });
    const installable = useCanInstall();

    const change = (patch: Partial<DeviceSettings>) => setSettings(saveDevice(patch));

    const onGap = (value: string) => {
        const text = value.replace(/\D/g, '').slice(0, 3);
        setGapText(text);
        const n = Number(text);
        if (text !== '' && n >= BURST_GAP_MIN_MS && n <= BURST_GAP_MAX_MS) change({ burstGapMs: n });
    };
    const settleGap = () => {
        const n = clampGap(Number(gapText) || settings.burstGapMs);
        setGapText(String(n));
        change({ burstGapMs: n });
    };

    const printTest = async () => {
        setPrinting(true);
        const result = await printUrl(receiptUrl);
        setPrintFailed(result === 'failed');
        if (result === 'printed') markSetupCheck('printer'); // HOME-SETUP: the test receipt reached the print dialog
        setPrinting(false);
    };

    return (
        <PageBody width="form">
            <Head title="Perangkat ini" />
            <PageHeader title="Perangkat ini" context="Pengaturan ini hanya berlaku di browser ini." />

            <div className="grid gap-8">
                <ScanTest gapMs={settings.burstGapMs} attached={settings.scannerAttached} />

                <section aria-labelledby="device-settings" className="grid gap-4" data-action="DEV-SETTINGS">
                    <h2 id="device-settings" className="text-title-section">
                        Pengaturan
                    </h2>

                    <label data-compact-ok className="flex min-h-11 items-start gap-3 text-sm">
                        <Checkbox
                            data-action="DEV-SETTINGS"
                            checked={settings.scannerAttached}
                            onCheckedChange={(v) => change({ scannerAttached: v === true })}
                            className="mt-0.5 size-5"
                        />
                        <span>
                            <span className="block font-medium">Scanner terpasang</span>
                            <span className="text-caption block text-muted-foreground">
                                Sembunyikan keyboard layar di kolom scan.
                            </span>
                        </span>
                    </label>

                    <Field
                        label="Kecepatan scanner"
                        helper={`Jeda terpanjang antar tombol yang masih dianggap scanner, ${BURST_GAP_MIN_MS}–${BURST_GAP_MAX_MS} ms. Naikkan bila scanner terbaca sebagai ketikan.`}
                    >
                        <Input
                            name="burst-gap"
                            data-action="DEV-SETTINGS"
                            inputMode="numeric"
                            value={gapText}
                            onChange={(e) => onGap(e.target.value)}
                            onBlur={settleGap}
                            className="max-w-32"
                            autoComplete="off"
                        />
                    </Field>

                    <fieldset className="grid gap-2">
                        <legend className="mb-1 text-sm font-medium">Lebar kertas</legend>
                        <div className="flex gap-2">
                            {WIDTHS.map((w) => {
                                const checked = settings.paperWidth === w;
                                return (
                                    <label
                                        key={w}
                                        data-compact-ok
                                        className={cn(
                                            'flex min-h-11 flex-1 cursor-pointer items-center gap-3 rounded-[10px] border bg-background px-3 transition-colors duration-[var(--dur-fast)] sm:flex-none sm:px-5',
                                            checked && 'border-primary bg-secondary',
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="paper-width"
                                            data-action="DEV-SETTINGS"
                                            checked={checked}
                                            onChange={() => change({ paperWidth: w })}
                                            className="size-5 shrink-0 accent-primary"
                                        />
                                        <span className="text-sm font-medium">{w} mm</span>
                                    </label>
                                );
                            })}
                        </div>
                    </fieldset>

                    <label data-compact-ok className="flex min-h-11 items-start gap-3 text-sm">
                        <Checkbox
                            data-action="DEV-SETTINGS"
                            checked={settings.autoPrint}
                            onCheckedChange={(v) => change({ autoPrint: v === true })}
                            className="mt-0.5 size-5"
                        />
                        <span>
                            <span className="block font-medium">Cetak struk otomatis</span>
                            <span className="text-caption block text-muted-foreground">
                                Struk langsung dicetak setelah penjualan selesai.
                            </span>
                        </span>
                    </label>

                    <label data-compact-ok className="flex min-h-11 items-start gap-3 text-sm">
                        <Checkbox
                            data-action="DEV-SOUND"
                            checked={settings.sound}
                            onCheckedChange={(v) => {
                                const on = v === true;
                                change({ sound: on });
                                if (on) playSound('success'); // the test tone: switching on proves the speaker works
                            }}
                            className="mt-0.5 size-5"
                        />
                        <span>
                            <span className="block font-medium">Bunyi saat scan</span>
                            <span className="text-caption block text-muted-foreground">
                                Nada singkat setiap scan berhasil atau gagal.
                            </span>
                        </span>
                    </label>
                </section>

                <section aria-labelledby="test-receipt" className="grid gap-2">
                    <h2 id="test-receipt" className="text-title-section">
                        Printer
                    </h2>
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <Button
                            type="button"
                            variant="outline"
                            data-action="DEV-TEST-RECEIPT"
                            disabled={printing}
                            onClick={() => void printTest()}
                            className="w-full sm:w-auto"
                        >
                            {printing ? <Spinner /> : <Printer aria-hidden />}
                            Cetak struk uji
                        </Button>
                        {printFailed && (
                            <p className="text-sm text-destructive">
                                Struk belum tercetak.{' '}
                                <a
                                    href={receiptUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                    data-action="DEV-TEST-RECEIPT"
                                    className="inline-flex min-h-11 items-center font-medium underline underline-offset-4 md:min-h-0"
                                >
                                    Buka struk
                                </a>
                            </p>
                        )}
                    </div>
                    <p className="text-caption text-muted-foreground">
                        Browser: margin tidak ada, skala 100%, header dan footer mati, printer thermal sebagai printer
                        utama.
                    </p>
                </section>

                {installable && (
                    <section aria-labelledby="install-app" className="grid gap-2">
                        <h2 id="install-app" className="text-title-section">
                            Aplikasi
                        </h2>
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                data-action="DEV-INSTALL"
                                onClick={() => void promptInstall()}
                                className="w-full sm:w-auto"
                            >
                                <Download aria-hidden />
                                Pasang aplikasi
                            </Button>
                        </div>
                        <p className="text-caption text-muted-foreground">
                            Menambahkan ikon di layar utama. Aplikasi tetap butuh koneksi internet.
                        </p>
                    </section>
                )}
            </div>
        </PageBody>
    );
}

DevicePage.layout = { title: 'Perangkat ini' };
