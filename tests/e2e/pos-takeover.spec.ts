import { expect, type Page, test } from '@playwright/test';

import { DEMO_PASSWORD, expectAccessible, expectNoDeadControls, hidScan, login } from './helpers';

/*
 * E2E-POS-04 (P2 part, RC-09 / POS-TAKEOVER): a second Kasir tab of the same user and outlet is blocked with
 * "Kasir sudah terbuka di tab lain."; "Pakai tab ini" makes it the active tab with the cart loaded there and turns
 * the first tab read-only. Both tabs share one browser context, like two tabs of one browser. The cashier is the
 * project's (phone kasir1, desktop kasir2); the shift is opened only when none is open.
 */

const PEN = '8991234500031'; // P000003 Pulpen gel hitam 0,5 mm, Rp 4.500
const cashier = (project: string) => (project === 'phone' ? 'kasir1' : 'kasir2');
const scanField = (page: Page) => page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });
const blocked = (page: Page) => page.getByTestId('tab-blocked');
const total = (page: Page) => page.locator('[data-testid=cart-total]:visible').first();

test.describe.configure({ mode: 'serial' });

test('E2E-POS-04 second Kasir tab is blocked until Pakai tab ini, and the cart follows', async ({ browser }, info) => {
    test.setTimeout(120_000);
    const project = info.project.name;
    const context = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
    const first = await context.newPage();
    await login(first, cashier(project), DEMO_PASSWORD);

    // First tab: open the register (a shift only when none is open) and put one pen in the cart.
    await first.goto('/pos');
    const open = first.getByRole('button', { name: 'Buka shift' });
    await expect(scanField(first).or(open)).toBeVisible();
    if (await open.isVisible()) {
        await first.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
    }
    await expect(scanField(first)).toBeVisible();
    await expect(first.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible(); // catalog loaded
    await hidScan(first, PEN);
    await expect(total(first)).toContainText('4.500');
    await expect(blocked(first)).toHaveCount(0);

    // Second tab: the notice replaces the register; nothing can be scanned or edited there.
    const second = await context.newPage();
    await second.goto('/pos');
    await expect(blocked(second)).toContainText('Kasir sudah terbuka di tab lain.');
    await expect(scanField(second)).toHaveCount(0);
    await expectNoDeadControls(second);
    await expectAccessible(second);
    await second.screenshot({ path: `test-results/screens/${project}-pos-tab-blocked.png`, fullPage: true });

    // Pakai tab ini: the cart of the first tab is loaded here and the first tab turns read-only.
    await second.getByRole('button', { name: 'Pakai tab ini' }).click();
    await expect(scanField(second)).toBeVisible();
    await expect(blocked(second)).toHaveCount(0);
    await expect(total(second)).toContainText('4.500');
    await expect(blocked(first)).toContainText('Kasir sudah terbuka di tab lain.');
    await expect(scanField(first)).toHaveCount(0);

    // The new active tab changes the cart; handing it back loads that cart in the first tab.
    await hidScan(second, PEN);
    await expect(total(second)).toContainText('9.000');
    await first.getByRole('button', { name: 'Pakai tab ini' }).click();
    await expect(scanField(first)).toBeVisible();
    await expect(total(first)).toContainText('9.000');
    await expect(blocked(second)).toBeVisible();

    // Leave a clean cart behind for the other specs of this cashier.
    const clear = first.locator('[data-action="POS-CLEAR"]:visible').first();
    if (await clear.isVisible()) await clear.click();
    await context.close();
});
