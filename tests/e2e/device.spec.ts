import { type BrowserContext, expect, type Page, test } from '@playwright/test';

import {
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    hidScan,
    humanType,
    installPrintStub,
    login,
    printCalls,
    ROLES,
} from './helpers';

/*
 * VS10 SCR-DEVICE, E2E-DEVICE-01: the scanner test box (IS-23), the device settings stored in localStorage
 * `kasir.device.v1`, the paper width and the test receipt, the sound toggle (DEV-SOUND) and the install button
 * (DEV-INSTALL, shown only while the browser offers installation, CAP-58). Nothing from the scanner test reaches the server.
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

const stored = (page: Page) =>
    page.evaluate(() => JSON.parse(window.localStorage.getItem('kasir.device.v1') ?? '{}') as Record<string, unknown>);

/** Signs in once per project and role, then reuses the session cookies: sign-in is throttled to 5 a minute. */
const sessions = new Map<string, Parameters<BrowserContext['addCookies']>[0]>();
async function signIn(page: Page, project: string, username: string): Promise<void> {
    const key = `${project}:${username}`;
    const cookies = sessions.get(key);
    if (cookies) {
        await page.context().addCookies(cookies);
        return;
    }
    await login(page, username);
    sessions.set(key, await page.context().cookies());
}

test.describe.configure({ mode: 'serial' });

test.describe('VS10 device', () => {
    test('E2E-DEVICE-01 scanner diagnostics read speed, suffix and double reads and send nothing', async ({
        page,
    }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        await signIn(page, info.project.name, ROLES.cashier);
        await page.goto('/settings/device');
        await page.evaluate(() => window.localStorage.removeItem('kasir.device.v1'));
        await page.reload();
        const requests: string[] = [];
        page.on('request', (r) => {
            if (r.method() !== 'GET') requests.push(`${r.method()} ${r.url()}`);
        });
        await checkScreen(page, 'device', project);

        const box = page.getByLabel('Scan barcode apa saja di kotak ini');
        const verdict = page.getByTestId('scan-verdict');
        await expect(page.getByText('Belum ada bacaan.')).toBeVisible();

        // A fast read ending with Enter: ready, with the code, length, gaps and suffix.
        await box.focus();
        await hidScan(page, '8991234567890');
        await expect(page.getByTestId('scan-report')).toContainText('8991234567890');
        await expect(page.getByTestId('scan-report')).toContainText('13 karakter');
        await expect(page.getByTestId('scan-suffix')).toHaveText('Enter');
        await expect(page.getByTestId('scan-gap')).toContainText('ms');
        await expect(page.getByTestId('scan-duplicate')).toHaveText('Tidak ada');
        await expect(verdict).toHaveText('Scanner siap dipakai');
        await expect(box).toHaveValue('');
        await expect(page.getByTestId('scan-suggested')).toContainText('ms');

        // The same code again right away is a device double read, counted and dropped.
        await hidScan(page, '5012345678900');
        await hidScan(page, '5012345678900');
        await expect(page.getByTestId('scan-report')).toContainText('5012345678900');
        await expect(page.getByTestId('scan-duplicate')).toHaveText('1 diabaikan');

        // Another suffix key is named and Enter is asked for.
        await hidScan(page, '4006381333931', { suffix: 'Tab' });
        await expect(verdict).toHaveText('Akhiran Tab terdeteksi. Atur scanner ke akhiran Enter.');
        await expect(page.getByTestId('scan-suffix')).toHaveText('Tab');
        await expect(box).toBeFocused();

        // No suffix at all: the run ends on silence.
        await hidScan(page, 'ABC-12345', { suffix: null });
        await expect(verdict).toHaveText('Akhiran tidak terdeteksi. Atur scanner ke akhiran Enter.');

        // Typing at human speed is not a scan.
        await humanType(page, '12345678');
        await page.keyboard.press('Enter');
        await expect(verdict).toHaveText('Terbaca sebagai ketikan. Naikkan kecepatan scanner.');
        await expect(page.getByTestId('scan-suggested')).toHaveText('80 ms');

        // Nothing was stored or sent: no write request, and the stored settings hold no scan data.
        expect(requests).toEqual([]);
        expect(JSON.stringify(await stored(page))).not.toContain('8991234567890');
    });

    test('E2E-DEVICE-01 settings apply at once, persist, and a slower scanner passes after raising the gap', async ({
        page,
    }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        await signIn(page, info.project.name, ROLES.cashier);
        await page.goto('/settings/device');
        await page.evaluate(() => window.localStorage.removeItem('kasir.device.v1'));
        await page.reload();

        // DEV-INSTALL shows only while the browser offers installation: absent here, present after beforeinstallprompt.
        const install = page.getByRole('button', { name: 'Pasang aplikasi' });
        await expect(install).toHaveCount(0);
        await page.evaluate(() => {
            const w = window as unknown as { installPrompts: number };
            w.installPrompts = 0;
            const e = new Event('beforeinstallprompt', { cancelable: true }) as Event & Record<string, unknown>;
            e.prompt = () => {
                w.installPrompts++;
                return Promise.resolve();
            };
            e.userChoice = Promise.resolve({ outcome: 'accepted' });
            window.dispatchEvent(e);
        });
        await expect(install).toBeVisible();
        await install.click();
        await expect(install).toHaveCount(0); // the saved prompt is single-use
        expect(await page.evaluate(() => (window as unknown as { installPrompts: number }).installPrompts)).toBe(1);

        // DEV-SOUND: on by default; switching it on plays the test tone, switching it off stores false.
        const sound = page.getByRole('checkbox', { name: /Bunyi saat scan/ });
        await expect(sound).toBeChecked();
        await sound.uncheck();
        expect(await stored(page)).toMatchObject({ sound: false });
        await page.evaluate(() => {
            const w = window as unknown as { tones: string[] };
            w.tones = [];
            window.addEventListener('kasir:sound', (e) => w.tones.push((e as CustomEvent<string>).detail));
        });
        await sound.check();
        expect(await stored(page)).toMatchObject({ sound: true });
        expect(await page.evaluate(() => (window as unknown as { tones: string[] }).tones)).toEqual(['success']);

        const attached = page.getByRole('checkbox', { name: /Scanner terpasang/ });
        const auto = page.getByRole('checkbox', { name: /Cetak struk otomatis/ });
        await attached.check();
        await auto.check();
        await page.getByRole('radio', { name: '80 mm' }).check();
        expect(await stored(page)).toMatchObject({
            scannerAttached: true,
            autoPrint: true,
            paperWidth: 80,
            burstGapMs: 35,
        });

        // The scanner test box hides the on-screen keyboard while "Scanner terpasang" is on.
        await expect(page.getByLabel('Scan barcode apa saja di kotak ini')).toHaveAttribute('inputmode', 'none');

        // Speed: the value is clamped to 20-80 ms and saved.
        const gap = page.getByLabel('Kecepatan scanner');
        await gap.fill('500');
        await gap.blur();
        await expect(gap).toHaveValue('80');
        await gap.fill('5');
        await gap.blur();
        await expect(gap).toHaveValue('20');
        await gap.fill('80');
        await gap.blur();
        expect(await stored(page)).toMatchObject({ burstGapMs: 80 });

        // A scanner with 50 ms between keys reads as typing at 35 ms but passes at 80 ms.
        const box = page.getByLabel('Scan barcode apa saja di kotak ini');
        await box.focus();
        await hidScan(page, '8991234567890', { gapMs: 50 });
        await expect(page.getByTestId('scan-verdict')).toHaveText('Scanner siap dipakai');

        // Persisted across a reload.
        await page.reload();
        await expect(attached).toBeChecked();
        await expect(auto).toBeChecked();
        await expect(page.getByRole('radio', { name: '80 mm' })).toBeChecked();
        await expect(page.getByLabel('Kecepatan scanner')).toHaveValue('80');
        await checkScreen(page, 'device-settings', project);
    });

    test('E2E-DEVICE-01 test receipt prints at the chosen paper width, reached from the account menu', async ({
        page,
    }, info) => {
        test.setTimeout(90_000);
        await installPrintStub(page);
        await signIn(page, info.project.name, ROLES.cashier);
        await page.goto('/pos');

        // Perangkat ini sits in the account menu (the Menu drawer on phones).
        const drawer = page.locator('[data-action="SHELL-MENU-SHEET"]:visible');
        if (await drawer.count()) await drawer.first().click();
        await page.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first().click();
        await page.getByRole('menuitem', { name: 'Perangkat ini' }).click();
        await page.waitForURL(/\/settings\/device$/);
        await page.evaluate(() => window.localStorage.removeItem('kasir.device.v1'));
        await page.reload();

        await page.getByRole('button', { name: 'Cetak struk uji' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        let calls = await printCalls(page);
        expect(calls[0].url).toBe('/settings/device/test-receipt?width=58');
        expect(calls[0].html).toContain('size: 58mm auto');
        expect(calls[0].html).toContain('STRUK UJI');
        expect(calls[0].html).toContain('sekitar 32 karakter');

        await page.getByRole('radio', { name: '80 mm' }).check();
        await page.getByRole('button', { name: 'Cetak struk uji' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(2);
        calls = await printCalls(page);
        expect(calls[1].url).toBe('/settings/device/test-receipt?width=80');
        expect(calls[1].html).toContain('size: 80mm auto');
        expect(calls[1].html).toContain('sekitar 48 karakter');
        expect(info.project.name).toBeTruthy();
    });
});
