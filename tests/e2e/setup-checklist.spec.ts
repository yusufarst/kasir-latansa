import { expect, type Page, test } from '@playwright/test';

import { expectAccessible, expectNoDeadControls, expectPhoneLayout, login, ROLES } from './helpers';

/*
 * E2E-ADMIN-01 (P2 part): the setup checklist of Beranda (HOME-SETUP, CAP-49) shows only the steps the role can do,
 * ticks the data-driven ones from the real data and the device test from this browser, and the attention item
 * HOME-ATTN-NOPIN opens the users list filtered to approvers without a PIN. The checklist is hidden once every
 * step is done, so the test checks the steps (never "all incomplete"): the device test is always open in a fresh
 * browser context.
 */

const stepKeys = (page: Page) =>
    page.getByTestId('setup-item').evaluateAll((els) => els.map((e) => e.getAttribute('data-key')));

async function signIn(page: Page, username: string): Promise<void> {
    await login(page, username);
    await page.goto('/dashboard');
}

test('E2E-ADMIN-01 owner: every step, device test ticked from this browser, no-PIN approvers item', async ({
    page,
}, info) => {
    await signIn(page, ROLES.owner);
    const checklist = page.getByTestId('setup-checklist');
    await expect(checklist).toBeVisible();
    await expect(checklist.getByRole('heading', { name: /Persiapan outlet/ })).toBeVisible();
    expect(await stepKeys(page)).toEqual(['outlet', 'users', 'products', 'stock', 'device']);
    for (const [key, label] of [
        ['outlet', 'Outlet & struk'],
        ['users', 'Pengguna'],
        ['products', 'Produk'],
        ['stock', 'Stok awal'],
        ['device', 'Tes scanner & printer'],
    ])
        await expect(checklist.locator(`[data-key="${key}"]`)).toContainText(label);
    // The demo has cashiers, products and a posted receipt: those steps are ticked from the real data.
    for (const key of ['users', 'products', 'stock'])
        await expect(checklist.locator(`[data-key="${key}"]`)).toHaveAttribute('data-done', 'true');
    await expect(checklist.locator('[data-key="device"]')).toHaveAttribute('data-done', 'false');
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (info.project.name === 'phone') await expectPhoneLayout(page);
    await page.screenshot({ path: `test-results/screens/${info.project.name}-beranda-setup.png`, fullPage: true });

    // Each step opens its page.
    await checklist.locator('[data-key="device"] a').click();
    await expect(page).toHaveURL(/\/settings\/device$/);
    await page.goBack();
    await checklist.locator('[data-key="outlet"] a').first().click();
    await expect(page).toHaveURL(/\/admin\/outlet$/);

    // The device tests done in this browser tick the last step; with everything done the panel goes away.
    await page.evaluate(() => window.localStorage.setItem('kasir.setup.v1', '{"scanner":true,"printer":true}'));
    await page.goto('/dashboard');
    const device = page.locator('[data-testid="setup-item"][data-key="device"]');
    const outletDone = await page
        .locator('[data-testid="setup-item"][data-key="outlet"]')
        .getAttribute('data-done')
        .catch(() => null);
    if (outletDone === 'true' || (await page.getByTestId('setup-item').count()) === 0) {
        await expect(checklist).toHaveCount(0);
    } else {
        await expect(device).toHaveAttribute('data-done', 'true');
    }

    // HOME-ATTN-NOPIN: the demo has an approver without a PIN (admin_nopin).
    const item = page.locator('[data-testid="queue-item"][data-id="HOME-ATTN-NOPIN"]');
    await expect(item).toBeVisible();
    const n = Number(await item.getAttribute('data-count'));
    expect(n).toBeGreaterThanOrEqual(1);
    await expect(item.getByRole('link')).toContainText(`${n} penyetuju belum membuat PIN`);
    await item.getByRole('link').click();
    await expect(page).toHaveURL(/\/admin\/users\?nopin=1/);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    const rows = page.locator('tbody tr:visible, ul[aria-label]:visible > li');
    await expect(rows.filter({ hasText: 'Tari Operasional' })).toHaveCount(1);
});

test('E2E-ADMIN-01 admin: only the steps Admin Operasional can do, no users item', async ({ page }) => {
    await signIn(page, ROLES.admin);
    await expect(page.getByTestId('setup-checklist')).toBeVisible();
    expect(await stepKeys(page)).toEqual(['products', 'stock', 'device']);
    await expect(page.getByRole('link', { name: /penyetuju belum membuat PIN/ })).toHaveCount(0);
});
