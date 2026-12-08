import { useCallback, useRef, useState } from 'react';
import { toast } from 'sonner';

import { fetchPackage, transferApi, triggerDownload } from '@/lib/backup-api';
import {
    checkFile,
    type CopyOutcome,
    findSavePicker,
    type Progress,
    saveToDrive,
    startDownload,
} from '@/lib/backup-transfer';
import type { Run } from '@/lib/backup';

export type CopyAction = 'save' | 'download' | 'check' | 'confirm';
export type Busy = { uuid: string; action: CopyAction } | null;
export type Notice = { uuid: string; tone: 'success' | 'error' | 'info'; text: string };

const UNRECORDED = 'Hasilnya belum tercatat. Periksa koneksi, lalu coba lagi.';

/** Shows a toast; an error stays until it is dismissed (COMMON-STANDARD §5.4). */
function announce(tone: Notice['tone'], text: string): void {
    if (tone === 'error') toast.error(text, { duration: Infinity });
    else if (tone === 'success') toast.success(text);
    else toast.info(text);
}

/**
 * The external-copy actions of SCR-BACKUP (BKP-SAVE, BKP-DOWNLOAD, BKP-CHECK, BKP-CONFIRM-EXT). One transfer runs
 * at a time (CS-03); after each one the page reloads its history so the stages show.
 */
export function useCopy(onChanged: () => void) {
    const [busy, setBusy] = useState<Busy>(null);
    const [progress, setProgress] = useState<Progress | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [confirming, setConfirming] = useState<string | null>(null);
    const running = useRef(false);
    const lastTick = useRef(0);

    const tick = useCallback((p: Progress) => {
        const now = performance.now();
        if (now - lastTick.current < 120 && p.done < p.total) return;
        lastTick.current = now;
        setProgress(p);
    }, []);

    const work = useCallback(
        async (run: Run, action: CopyAction, job: () => Promise<void>) => {
            if (running.current) return;
            running.current = true;
            setBusy({ uuid: run.uuid, action });
            setNotice(null);
            setProgress(null);
            try {
                await job();
            } catch {
                setNotice({ uuid: run.uuid, tone: 'error', text: UNRECORDED });
                announce('error', UNRECORDED);
            } finally {
                running.current = false;
                setBusy(null);
                setProgress(null);
                onChanged();
            }
        },
        [onChanged],
    );

    const report = useCallback((run: Run, outcome: CopyOutcome, ok: string, failed: (reason: string) => string) => {
        if (outcome.kind === 'verified') {
            setNotice({ uuid: run.uuid, tone: 'success', text: ok });
            announce('success', ok);
        } else {
            const text = outcome.kind === 'cancelled' ? 'Penyimpanan dibatalkan. Coba lagi.' : failed(outcome.reason);
            setNotice({ uuid: run.uuid, tone: 'error', text });
            announce('error', text);
        }
    }, []);

    /** BKP-SAVE. The save dialog must open from the click itself, so nothing is awaited before it. */
    const save = (run: Run) => {
        const picker = findSavePicker();
        if (picker === null || run.file_name === null) return;
        void work(run, 'save', async () => {
            const outcome = await saveToDrive({
                api: transferApi(run.uuid),
                picker,
                fetchPackage,
                suggestedName: run.file_name as string,
                onProgress: tick,
            });
            report(run, outcome, 'Berkas tersimpan dan cocok.', (reason) => `Penyimpanan gagal: ${reason} Coba lagi.`);
            if (outcome.kind === 'verified') setConfirming(run.uuid);
        });
    };

    /** BKP-DOWNLOAD: the browser downloads the package; the file must then be moved to the drive and checked. */
    const download = (run: Run) =>
        void work(run, 'download', async () => {
            await startDownload({ api: transferApi(run.uuid), trigger: triggerDownload });
            const text = 'Unduhan dimulai. Pindahkan berkas ke drive eksternal, lalu pilih Periksa berkas di drive.';
            setNotice({ uuid: run.uuid, tone: 'info', text });
            announce('info', text);
        });

    /** BKP-CHECK: the owner picked a file on the drive; it is hashed here and compared with the package. */
    const check = (run: Run, file: File) =>
        void work(run, 'check', async () => {
            const outcome = await checkFile({
                api: transferApi(run.uuid),
                file,
                expected: { size: run.size ?? -1, sha256: run.sha256 ?? '' },
                onProgress: tick,
            });
            report(run, outcome, 'Berkas cocok dengan backup ini.', () => 'Berkas tidak cocok. Simpan ulang.');
            if (outcome.kind === 'verified') setConfirming(run.uuid);
        });

    /** BKP-CONFIRM-EXT: the owner's word that the file is on an external drive. */
    const confirm = (run: Run, driveLabel: string) =>
        void work(run, 'confirm', async () => {
            await transferApi(run.uuid).record({
                stage: 'EXTERNAL_CONFIRMED',
                ...(driveLabel.trim() !== '' ? { drive_label: driveLabel.trim() } : {}),
            });
            setConfirming(null);
            setNotice({ uuid: run.uuid, tone: 'success', text: 'Salinan eksternal dicatat.' });
            announce('success', 'Salinan eksternal dicatat.');
        });

    return { busy, progress, notice, confirming, setConfirming, save, download, check, confirm };
}
