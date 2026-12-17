import { type BrowserContext, expect, type Locator, type Page, test } from '@playwright/test';
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';

import {
    clearToasts,
    DEMO_PASSWORD,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    ROLES,
} from './helpers';

/*
 * VS12 E2E-BACKUP-01 (docs/09 §12): the Owner sees Backup & pemulihan, sets the backup key, makes a backup that the
 * ops worker processes, and copies it out. Saving through the File System Access API reaches FILE_VERIFIED with
 * Chromium's save picker stubbed to a file of the origin-private file system; a cancelled, full-disk or altered
 * save is never marked valid; without the API the download fallback and "Periksa berkas di drive" are shown.
 *
 * The ops worker is a separate process: `php artisan kasir:ops` must be running against the same database and
 * backups folder as the app (CI starts it next to `artisan serve`). The tests wait for it and say so if it is
 * missing. Phone and desktop runs make their own backups and a new key each, so reruns never collide.
 */

const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

/** Signs in once per project and role, then reuses the session cookies: sign-in is throttled to 5 a minute. */
const sessions = new Map<string, Parameters<BrowserContext['addCookies']>[0]>();
async function signIn(page: Page, project: string, username: string): Promise<void> {
    const key = `${project}:${username}`;
    const cookies = sessions.get(key);
    if (cookies) {
        await page.context().addCookies(cookies);
        return;
    }
    await page.goto('/login');
    const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
    const response = await page.request.post('/login', {
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' },
        data: { username, password: DEMO_PASSWORD },
    });
    expect(response.ok(), `sign-in of ${username}`).toBe(true);
    sessions.set(key, await page.context().cookies());
}

/** Failure toasts stay until closed (so a failed backup is never missed): close them, then wait for the rest. */
async function dismissToasts(page: Page): Promise<void> {
    const close = page.getByRole('button', { name: 'Close toast' });
    for (let i = 0; i < 5 && (await close.count()) > 0; i++)
        await close
            .first()
            .click({ timeout: 3_000 })
            .catch(() => undefined);
    await clearToasts(page);
}

const toast = (page: Page, text: string | RegExp) => page.locator('[data-sonner-toast]').filter({ hasText: text });

/** The newest manual backup of the history: the one these tests make. */
const manualRow = (page: Page): Locator => page.locator('li[data-run]').filter({ hasText: 'Manual' }).first();

/** Installs a stand-in for the browser's save dialog that hands out files of the origin-private file system. */
async function stubSavePicker(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as Record<string, unknown>;
        w.__pickerMode = 'ok';
        w.showSaveFilePicker = async (options: { suggestedName: string }) => {
            const mode = w.__pickerMode;
            if (mode === 'cancel') throw new DOMException('The user aborted a request.', 'AbortError');
            const root = await navigator.storage.getDirectory();
            const handle = await root.getFileHandle(options.suggestedName, { create: true });
            if (mode === 'ok') return handle;
            return {
                getFile: () => handle.getFile(),
                createWritable: async () => {
                    const real = await (
                        handle as unknown as { createWritable: () => Promise<WritableStreamDefaultWriter> }
                    ).createWritable();
                    let first = true;
                    return {
                        write: async (chunk: Uint8Array) => {
                            if (mode === 'full')
                                throw new DOMException('No space left on device.', 'QuotaExceededError');
                            if (mode === 'corrupt' && first) chunk = chunk.map((b, i) => (i === 100 ? b ^ 0xff : b));
                            first = false;
                            await (real as unknown as { write: (c: Uint8Array) => Promise<void> }).write(chunk);
                        },
                        close: () => real.close(),
                        abort: () => real.abort(),
                    };
                },
            };
        };
    });
}

async function setPickerMode(page: Page, mode: 'ok' | 'cancel' | 'full' | 'corrupt'): Promise<void> {
    await page.evaluate((m) => ((window as unknown as Record<string, unknown>).__pickerMode = m), mode);
}

test.describe.configure({ mode: 'serial' });

test.describe('VS12 backup and recovery screen', () => {
    test('E2E-BACKUP-01 the Owner sets the backup key; the Admin Operasional is refused', async ({ page }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        await signIn(page, project, ROLES.owner);
        await page.goto('/admin');
        await page.locator('[data-action="ADM-BACKUP"]:visible').first().click();
        await page.waitForURL(/\/admin\/backup$/);
        await expect(page.getByRole('heading', { name: 'Backup & pemulihan', level: 1 })).toBeVisible();
        await expect(page.getByLabel('Status backup')).toBeVisible();
        await checkScreen(page, 'backup', project);

        // The key page needs a recent password confirmation first.
        await page.locator('[data-action="BKP-KEY"]:visible').first().click();
        await page.waitForURL(/\/user\/confirm-password$/);
        await page.getByLabel('Kata sandi', { exact: true }).fill(DEMO_PASSWORD);
        await page.getByRole('button', { name: 'Konfirmasi kata sandi' }).click();
        await page.waitForURL(/\/admin\/backup\/key$/);
        await expect(page.getByRole('heading', { name: 'Kunci backup', level: 1 })).toBeVisible();
        await expect(
            page.getByText('Tanpa kode ini, tidak ada backup yang bisa dibuka, oleh siapa pun.'),
        ).toBeVisible();
        await checkScreen(page, 'backup-key', project);

        const code = ((await page.getByTestId('recovery-code').innerText()) as string)
            .split(/\s+/)
            .filter((t) => /^[A-Z2-7]{4}$/.test(t));
        expect(code).toHaveLength(6);

        // Nothing can be saved before the three requested groups are retyped and the statement is ticked.
        const save = page.getByRole('button', { name: 'Simpan kunci' });
        await expect(save).toBeDisabled();
        const asked = page.getByLabel(/^Kelompok \d$/);
        await expect(asked).toHaveCount(3);
        const positions = await asked.evaluateAll((els) =>
            els.map((e) => Number((e as HTMLInputElement).name.replace('group-', ''))),
        );
        await asked.nth(0).fill('ZZZZ');
        await expect(page.getByText(`Kelompok ${positions[0]} tidak cocok dengan kode.`)).toBeVisible();
        for (const [i, p] of positions.entries()) await asked.nth(i).fill(code[p - 1].toLowerCase());
        await expect(save).toBeDisabled();
        await page.getByRole('checkbox', { name: 'Saya sudah menulis kode ini' }).check();
        await expect(save).toBeEnabled();
        await save.click();

        await page.waitForURL(/\/admin\/backup$/);
        await expect(toast(page, 'Kunci backup disimpan.')).toBeVisible();
        await expect(page.getByLabel('Status backup').getByText('Terpasang')).toBeVisible();
        // The code is gone from the page, from the history entry and from the next visit to the key page.
        await expect(page.locator('body')).not.toContainText(code.join('-'));
        await dismissToasts(page);

        // Admin Operasional has no backup.manage: every route is refused (FT-BACKUP-01).
        await page.context().clearCookies();
        await signIn(page, project, ROLES.admin);
        for (const path of ['/admin/backup', '/admin/backup/key']) {
            expect((await page.goto(path))?.status(), path).toBe(403);
        }
    });

    test('E2E-BACKUP-01 the ops worker makes and verifies a backup while the page shows its progress', async ({
        page,
    }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;
        await signIn(page, project, ROLES.owner);
        await page.goto('/admin/backup');

        await expect(
            page.getByText('Pekerja backup di server tidak aktif'),
            'the ops worker (php artisan kasir:ops) must be running next to the app',
        ).toHaveCount(0);
        // (The failed daily run the worker made before the key existed stays in the history: only the warning counts.)
        await expect(page.getByText('Atur kunci dulu, baru backup bisa dibuat.')).toHaveCount(0);
        await expect(page.getByLabel('Status backup').getByText('Terpasang')).toBeVisible();

        // PREACC-KSR-02: the dialog's package list before this run exists, taken without a page reload.
        // The footer "Tutup" button (RCV-START) is picked by its data-action: the dialog's own corner
        // close button carries the same accessible name.
        const openRecovery = page.getByRole('button', { name: 'Pulihkan dari backup' });
        const closeRecovery = page.locator('button[data-action="RCV-START"]', { hasText: 'Tutup' });
        const reloadRequest = page.waitForRequest(
            (req) =>
                req.url().includes('/admin/backup') &&
                req.headers()['x-inertia-partial-data'] === 'recovery',
        );
        await openRecovery.click();
        await reloadRequest;
        await expect(page.getByText(/Daftar diperbarui .+ WIB\./)).toBeVisible();
        const sourcesBefore = await page.getByRole('radio', { name: /./ }).count();
        await closeRecovery.click();

        // A daily backup the worker queued on its own may be running; the button waits for it.
        const now = page.getByRole('button', { name: 'Buat backup sekarang' });
        await expect(now).toBeEnabled({ timeout: 120_000 });
        await now.click();
        await expect(toast(page, 'Backup masuk antrean. Tunggu sampai selesai.')).toBeVisible();
        await expect(now).toBeDisabled();
        await expect(page.getByText('Backup sedang berjalan. Tunggu sampai selesai.').first()).toBeVisible();

        // The history row follows the worker without a reload, then the finished toast appears.
        await expect(toast(page, 'Backup selesai dan terverifikasi.')).toBeVisible({ timeout: 150_000 });
        const row = manualRow(page);
        await expect(row.getByText('Terverifikasi')).toBeVisible();
        await expect(row.getByRole('button', { name: 'Simpan ke drive eksternal' })).toBeVisible();
        await expect(now).toBeEnabled();
        await dismissToasts(page);
        await checkScreen(page, 'backup-verified', project);

        // The history is numbered from 1, newest first.
        await expect(page.locator('li[data-run]').first().locator('span.tabular').first()).toHaveText('1.');

        // PREACC-KSR-02: the run just reached VERIFIED through the status poll; the recovery dialog's package
        // list must show it right away, without a full page reload (it previously stayed stale until one).
        await openRecovery.click();
        await expect(page.getByRole('radio', { name: /./ })).toHaveCount(sourcesBefore + 1);
        await closeRecovery.click();
    });

    test('E2E-BACKUP-01 saving through the File System Access API reaches FILE_VERIFIED; a cancelled, full or altered save is never valid', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        await stubSavePicker(page);
        await signIn(page, project, ROLES.owner);
        await page.goto('/admin/backup');
        const row = manualRow(page);
        const save = row.getByRole('button', { name: /^(Simpan ke drive eksternal|Coba lagi)$/ });
        const valid = row.getByText('Berkas tersimpan dan cocok dengan backup ini.');
        // The stage history; the inline notice and the toast repeat the same reason in other words.
        const stages = row.locator('ol[aria-label="Tahapan salinan"]');

        // The Owner closes the save dialog: a failed stage with a retry, and nothing is marked valid.
        await setPickerMode(page, 'cancel');
        await save.click();
        await expect(toast(page, 'Penyimpanan dibatalkan. Coba lagi.')).toBeVisible();
        await expect(stages.getByText('Gagal: Penyimpanan dibatalkan.')).toBeVisible();
        await expect(row.getByRole('button', { name: 'Coba lagi' })).toBeVisible();
        await expect(valid).toHaveCount(0);
        await expect(row.getByRole('button', { name: 'Catat salinan eksternal' })).toHaveCount(0);
        await dismissToasts(page);

        // The drive is full: the write stops and the partial file is not called valid.
        await setPickerMode(page, 'full');
        await save.click();
        await expect(stages.getByText('Gagal: Drive penuh.')).toBeVisible();
        await expect(valid).toHaveCount(0);
        await dismissToasts(page);

        // Every byte arrives but one is wrong: the read-back hash differs and the server records a failure.
        await setPickerMode(page, 'corrupt');
        await save.click();
        await expect(stages.getByText('Gagal: SHA-256 berkas tidak sama dengan backup.')).toBeVisible();
        await expect(valid).toHaveCount(0);
        await dismissToasts(page);

        // A good save: streamed to the file, read back, hashed and recorded; then the Owner's own word.
        await setPickerMode(page, 'ok');
        await save.click();
        await expect(toast(page, 'Berkas tersimpan dan cocok.')).toBeVisible({ timeout: 60_000 });
        await expect(valid).toHaveCount(1);
        const dialog = page.getByRole('dialog', { name: 'Salinan di drive eksternal' });
        await expect(dialog).toBeVisible();
        const confirm = dialog.getByRole('button', { name: 'Catat salinan eksternal' });
        await expect(confirm).toBeDisabled();
        await dialog.getByRole('checkbox', { name: 'Berkas ini tersimpan di drive eksternal' }).check();
        await dialog.getByLabel('Nama drive (opsional)').fill(`Drive uji ${project}`);
        await confirm.click();
        await expect(toast(page, 'Salinan eksternal dicatat.')).toBeVisible();
        await expect(dialog).toHaveCount(0);
        await expect(
            row.getByText(`mengonfirmasi: tersimpan di drive eksternal (Drive uji ${project}).`),
        ).toBeVisible();
        await expect(row.getByRole('button', { name: 'Catat salinan eksternal' })).toHaveCount(0);
        await expect(page.getByLabel('Status backup').getByText('Dikonfirmasi pemilik')).toBeVisible();
        await dismissToasts(page);
        await checkScreen(page, 'backup-copied', project);
    });

    test('E2E-BACKUP-01 without the save dialog the download fallback is shown and the file is checked on the drive', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        await page.addInitScript(() => {
            Object.defineProperty(window, 'showSaveFilePicker', { value: undefined, configurable: true });
        });
        await signIn(page, project, ROLES.owner);
        await page.goto('/admin/backup');
        const row = manualRow(page);

        await expect(row.getByRole('button', { name: 'Simpan ke drive eksternal' })).toHaveCount(0);
        await expect(row.getByRole('button', { name: 'Aksi lainnya untuk backup ini' })).toHaveCount(0);
        await checkScreen(page, 'backup-download', project);

        const [download] = await Promise.all([
            page.waitForEvent('download'),
            row.getByRole('button', { name: 'Unduh berkas' }).click(),
        ]);
        expect(download.suggestedFilename()).toMatch(/^kasir-latansa_.*\.klb$/);
        const path = info.outputPath('package.klb');
        await download.saveAs(path);
        const bytes = readFileSync(path);
        expect(bytes.subarray(0, 4).toString()).toBe('KLB1');
        await expect(
            toast(page, 'Unduhan dimulai. Pindahkan berkas ke drive eksternal, lalu pilih Periksa berkas di drive.'),
        ).toBeVisible();
        // (A CSS locator: while the dialog is open the rest of the page is aria-hidden.)
        const stages = row.locator('ol[aria-label="Tahapan salinan"]');
        await expect(stages.getByText('Unduhan dimulai.')).toBeVisible();
        await dismissToasts(page);

        // A different file of the same size is refused; the real one is accepted.
        const wrong = info.outputPath('wrong.klb');
        const altered = Buffer.from(bytes);
        altered[altered.length - 1] ^= 0xff;
        writeFileSync(wrong, altered);
        const choose = async (file: string) => {
            const [chooser] = await Promise.all([
                page.waitForEvent('filechooser'),
                row.getByRole('button', { name: 'Periksa berkas di drive' }).click(),
            ]);
            await chooser.setFiles(file);
        };
        await choose(wrong);
        await expect(toast(page, 'Berkas tidak cocok. Simpan ulang.')).toBeVisible();
        await dismissToasts(page);

        await choose(path);
        await expect(toast(page, 'Berkas cocok dengan backup ini.')).toBeVisible();
        await expect(stages.getByText('Berkas yang dipilih cocok dengan backup ini.')).toBeVisible();
        expect(createHash('sha256').update(bytes).digest('hex')).toHaveLength(64);

        // The Owner may skip the confirmation now and give it later from the row.
        const dialog = page.getByRole('dialog', { name: 'Salinan di drive eksternal' });
        await dialog.getByRole('button', { name: 'Kembali' }).click();
        await expect(dialog).toHaveCount(0);
        await expect(row.getByRole('button', { name: 'Catat salinan eksternal' })).toBeVisible();
    });
});
