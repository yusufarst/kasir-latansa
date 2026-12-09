import { expect, type Page, test } from '@playwright/test';

import { DEMO_PASSWORD, hidScan, login } from './helpers';

/*
 * E2E-POS-02 (P2 part): F2 focuses the scan field (SHELL-KEY-F2) except while a dialog is open, and Ctrl+Enter runs
 * the commit button of the open dialog (SHELL-KEY-CTRL-ENTER) exactly once. The register is the stage: the cashier
 * is the project's (phone kasir1, desktop kasir2) and sells one cheap pen (never asserting absolute stock).
 */

const PEN = '8991234500031'; // P000003 Pulpen gel hitam 0,5 mm, Rp 4.500
const cashier = (project: string) => (project === 'phone' ? 'kasir1' : 'kasir2');
const scanField = (page: Page) => page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });

// One sign-in per project for the whole file (as pos.spec.ts does): the login limiter allows five a minute.
const sessions = new Map<string, Awaited<ReturnType<ReturnType<Page['context']>['cookies']>>>();
async function signIn(page: Page, project: string): Promise<void> {
    const saved = sessions.get(project);
    if (saved) {
        await page.context().addCookies(saved);
        return;
    }
    await login(page, cashier(project), DEMO_PASSWORD);
    sessions.set(project, await page.context().cookies());
}

test('E2E-POS-02 F2 focuses the scan field and Ctrl+Enter presses the commit button of the dialog', async ({
    page,
}, info) => {
    test.setTimeout(90_000);
    await signIn(page, info.project.name);
    await page.goto('/pos');
    const open = page.getByRole('button', { name: 'Buka shift' });
    await expect(scanField(page).or(open)).toBeVisible();
    if (await open.isVisible()) {
        await page.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
    }
    await expect(scanField(page)).toBeVisible();
    await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();

    // F2 moves focus to the scan field from anywhere on the page.
    await page.locator('body').click({ position: { x: 1, y: 1 } });
    await expect(scanField(page)).not.toBeFocused();
    await page.keyboard.press('F2');
    await expect(scanField(page)).toBeFocused();

    // Ctrl+Enter with nothing to commit does nothing (no dialog, no commit button on the register).
    await hidScan(page, PEN);
    await expect(page.locator('[data-testid=cart-total]:visible').first()).toContainText('4.500');
    await page.keyboard.press('Control+Enter');
    await expect(page.getByRole('dialog', { name: 'Pembayaran' })).toHaveCount(0);

    // While the payment dialog is open F2 leaves focus alone; Ctrl+Enter presses "Selesaikan pembayaran" (once).
    await page.getByRole('button', { name: 'Bayar', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Uang pas', exact: true }).click();
    await page.keyboard.press('F2');
    await expect(page.locator('[data-scan-field]').first()).not.toBeFocused(); // hidden from the role tree by the modal
    await page.keyboard.press('Control+Enter');
    await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
});

/** The register of the project's cashier with the catalog loaded; opens a shift only when none is open. */
async function openRegister(page: Page, project: string): Promise<void> {
    await signIn(page, project);
    await page.goto('/pos');
    const open = page.getByRole('button', { name: 'Buka shift' });
    await expect(scanField(page).or(open)).toBeVisible();
    if (await open.isVisible()) {
        await page.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
    }
    await expect(scanField(page)).toBeVisible();
    await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();
    // Start from an empty cart: an earlier run may have left lines behind.
    const clear = page.locator('[data-action="POS-CLEAR"]:visible').first();
    if ((await clear.isVisible()) && (await clear.isEnabled())) await clear.click();
}

const cartTotal = (page: Page) => page.locator('[data-testid=cart-total]:visible').first();

test('E2E-POS-02 n* sets the quantity of the next add, chip, Esc, tap, invalid and decimal refusals', async ({
    page,
}, info) => {
    test.setTimeout(90_000);
    await openRegister(page, info.project.name);
    const chip = page.getByTestId('multiplier-chip');
    const scan = scanField(page);

    // "3*" typed in the field becomes the chip and leaves the field empty; the next scan adds three at once.
    await scan.click();
    await scan.pressSequentially('3*', { delay: 120 });
    await expect(chip).toHaveText('x3');
    await expect(scan).toHaveValue('');
    await hidScan(page, PEN);
    await expect(cartTotal(page)).toContainText('13.500'); // 3 x Rp 4.500
    await expect(chip).toHaveCount(0); // used once

    // A plain scan afterwards adds one (after the double-read guard of the scanner has passed).
    await page.waitForTimeout(600);
    await hidScan(page, PEN);
    await expect(cartTotal(page)).toContainText('18.000');

    // Esc clears a pending multiplier without adding anything; the chip itself also clears it on a tap.
    await scan.click();
    await scan.pressSequentially('5*', { delay: 120 });
    await expect(chip).toHaveText('x5');
    await scan.press('Escape');
    await expect(chip).toHaveCount(0);
    await scan.pressSequentially('7*', { delay: 120 });
    await expect(chip).toHaveText('x7');
    await chip.click();
    await expect(chip).toHaveCount(0);
    await expect(cartTotal(page)).toContainText('18.000');

    // Out of range, and a decimal on a unit that has none: 'Jumlah tidak valid.' and nothing is added.
    await scan.pressSequentially('0*', { delay: 120 });
    await expect(page.getByText('Jumlah tidak valid.')).toBeVisible();
    await expect(chip).toHaveCount(0);
    await scan.pressSequentially('1,5*', { delay: 120 });
    await expect(chip).toHaveText('x1,5');
    await hidScan(page, PEN);
    await expect(page.getByText('Jumlah tidak valid.')).toBeVisible();
    await expect(chip).toHaveCount(0);
    await expect(cartTotal(page)).toContainText('18.000');
});

test('E2E-POS-02 the scan router announces bursts as SHELL-HID-SCAN', async ({ page }, info) => {
    test.setTimeout(90_000);
    await openRegister(page, info.project.name);
    await page.evaluate(() => {
        const w = window as unknown as { routes: { action: string; route: string }[] };
        w.routes = [];
        window.addEventListener('kasir:scan-route', (e) =>
            w.routes.push((e as CustomEvent<{ action: string; route: string }>).detail),
        );
    });
    await scanField(page).focus();
    await hidScan(page, PEN);
    await expect(cartTotal(page)).toContainText('4.500');
    const routes = await page.evaluate(
        () => (window as unknown as { routes: { action: string; route: string }[] }).routes,
    );
    expect(routes.map((r) => [r.action, r.route])).toEqual([['SHELL-HID-SCAN', 'handled']]);
});

test('E2E-POS-01 F9 opens the payment dialog like Bayar, and says why it cannot with an empty cart', async ({
    page,
}, info) => {
    test.setTimeout(90_000);
    await openRegister(page, info.project.name);

    // Empty cart: Bayar is disabled with its reason, F9 repeats the reason and opens nothing.
    await page.locator('body').click({ position: { x: 1, y: 1 } });
    await page.keyboard.press('F9');
    await expect(page.getByRole('dialog', { name: 'Pembayaran' })).toHaveCount(0);
    await expect(page.getByText('Keranjang masih kosong').first()).toBeVisible();

    // With an item F9 opens the dialog; while it is open a second F9 does nothing more.
    await hidScan(page, PEN);
    await expect(cartTotal(page)).toContainText('4.500');
    await page.keyboard.press('F9');
    const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
    await expect(dialog).toBeVisible();
    await page.keyboard.press('F9');
    await expect(dialog).toHaveCount(1);
    await dialog.getByRole('button', { name: 'Kembali' }).click();
    await expect(dialog).toHaveCount(0);

    // Offline is one of Bayar's own conditions: F9 refuses for the same reason.
    await page.context().setOffline(true);
    await page.keyboard.press('F9');
    await expect(dialog).toHaveCount(0);
    await expect(page.getByText('Menunggu koneksi').first()).toBeVisible();
    await page.context().setOffline(false);
});
