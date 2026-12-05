import { expect, type Page, test } from '@playwright/test';

import { expectAccessible, expectNoDeadControls, expectPhoneLayout, login, ROLES } from './helpers';

/*
 * VS1 Access: E2E-ADMIN-01 (an Owner manages an account end to end) and E2E-AUTH-01 (the new user signs in
 * with the temporary password, must replace it, signs out, and an expired session returns to sign-in).
 * Each project creates its own synthetic user so phone and desktop runs never share state.
 */

const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

async function logout(page: Page): Promise<void> {
    // Phones reach the account menu through the Menu drawer.
    const drawer = page.locator('[data-action="SHELL-MENU-SHEET"]:visible');
    if (await drawer.count()) await drawer.first().click();
    await page.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first().click();
    await page.getByRole('menuitem', { name: 'Keluar' }).click();
    await page.waitForURL(/\/login$/);
}

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

test.describe.configure({ mode: 'serial' });

test.describe('VS1 access', () => {
    const suffix = `${Date.now() % 100000}`;
    let username = '';
    let temporary = '';

    test('E2E-ADMIN-01 owner creates, resets, deactivates and reactivates a user', async ({ page, context }, info) => {
        test.setTimeout(90_000);
        username = `e2e.${info.project.name}.${suffix}`;
        await context.grantPermissions(['clipboard-read', 'clipboard-write']);
        await login(page, ROLES.owner);

        await page.goto('/admin');
        await checkScreen(page, 'admin', info.project.name);
        await page.locator('[data-action="ADM-USERS"]').first().click();
        await page.waitForURL(/\/admin\/users$/);
        await expect(page.getByText('@admin1').filter({ visible: true }).first()).toBeVisible();
        await checkScreen(page, 'users', info.project.name);

        await page.locator('[data-action="USR-ADD"]:visible').first().click();
        await page.waitForURL(/\/admin\/users\/create$/);
        await checkScreen(page, 'user-create', info.project.name);

        // Validation keeps the input and marks the fields (RC-02).
        await page.getByLabel('Nama').fill('Kasir Uji');
        await page.getByLabel('Username').fill(username);
        await page.getByRole('radio', { name: /^Kasir/ }).check();
        await page.getByRole('button', { name: 'Simpan' }).click();
        await expect(page.getByText('Pilih minimal satu outlet.')).toBeVisible();
        await expect(page.getByLabel('Username')).toHaveValue(username);

        await page.getByRole('checkbox', { name: /^LTS1/ }).click();
        await page.getByRole('button', { name: 'Simpan' }).click();
        await page.waitForURL(/\/admin\/users\/\d+\/edit$/);
        const panel = page.getByRole('region', { name: 'Kata sandi sementara' });
        await expect(panel).toBeVisible();
        temporary = (await panel.locator('.font-mono').innerText()).trim();
        expect(temporary).toMatch(/^\S{10}$/);
        await panel.getByRole('button', { name: 'Salin' }).click();
        await expect(panel.getByText('Disalin.')).toBeVisible();
        expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(temporary);
        await checkScreen(page, 'user-created', info.project.name);

        // Reset: a new temporary password replaces the first.
        await page.getByRole('button', { name: 'Reset kata sandi' }).click();
        await expect(page.getByRole('dialog', { name: 'Reset kata sandi?' })).toBeVisible();
        await page.getByRole('dialog').getByRole('button', { name: 'Reset kata sandi' }).click();
        await expect(page.getByRole('dialog')).toBeHidden();
        await expect(panel.locator('.font-mono')).not.toHaveText(temporary);
        temporary = (await panel.locator('.font-mono').innerText()).trim();

        // Deactivate with confirmation, then reactivate.
        await page.getByRole('button', { name: 'Nonaktifkan pengguna' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Nonaktifkan pengguna' }).click();
        await expect(page.getByText('Pengguna dinonaktifkan. Semua sesinya berakhir.')).toBeVisible();
        // On a phone the toast sits over the bottom of the page until it times out; the pointer left on the
        // bottom sheet's button would hover it and pause that timer.
        await page.mouse.move(0, 0);
        await expect(page.locator('[data-sonner-toast]')).toHaveCount(0, { timeout: 10_000 });
        await page.getByRole('button', { name: 'Aktifkan pengguna' }).click();
        await expect(page.getByText('Pengguna diaktifkan.')).toBeVisible();

        // Back to the list; the filter finds the new account.
        await page.locator('[data-action="USR-BACK"]:visible').first().click();
        await page.waitForURL(/\/admin\/users/);
        await expect(page.getByText(username).filter({ visible: true }).first()).toBeVisible();
    });

    test('E2E-AUTH-01 temporary password, forced change, sign-out and expired session', async ({
        page,
        context,
    }, info) => {
        test.skip(!username || !temporary, 'needs the user from E2E-ADMIN-01');
        await page.goto('/login');
        await page.getByLabel('Username').fill(username.toUpperCase());
        await page.getByLabel('Kata sandi', { exact: true }).fill(temporary);
        await page.getByRole('button', { name: 'Masuk' }).click();

        await page.waitForURL(/\/password\/required$/);
        await checkScreen(page, 'password-required', info.project.name);
        await page.goto('/settings/profile');
        await page.waitForURL(/\/password\/required$/);

        await page.getByLabel('Kata sandi baru', { exact: true }).fill('rahasia-baru-e2e');
        await page.getByLabel('Ulangi kata sandi baru').fill('beda-sekali-e2e');
        await page.getByRole('button', { name: 'Simpan kata sandi' }).click();
        await expect(page.getByText('Konfirmasi kata sandi tidak cocok.')).toBeVisible();

        // Password fields are cleared after a refusal; both are typed again.
        await page.getByLabel('Kata sandi baru', { exact: true }).fill('rahasia-baru-e2e');
        await page.getByLabel('Ulangi kata sandi baru').fill('rahasia-baru-e2e');
        await page.getByRole('button', { name: 'Simpan kata sandi' }).click();
        await page.waitForURL((url) => !url.pathname.startsWith('/password/required'));
        await expect(page.getByText('Kata sandi diperbarui.')).toBeVisible();

        // A cashier has no Keamanan or PIN tab (D-10, approvals.give).
        await page.goto('/settings/profile');
        await expect(page.locator('[data-action="ACC-NAV-2FA"]')).toHaveCount(0);
        await expect(page.locator('[data-action="SHELL-PIN"]')).toHaveCount(0);

        await logout(page);
        await login(page, username, 'rahasia-baru-e2e');

        // Expired session: the next visit lands on sign-in.
        await context.clearCookies();
        await page.goto('/settings/profile');
        await page.waitForURL(/\/login$/);
        await expect(page.getByRole('heading', { name: 'Masuk ke Kasir Latansa' })).toBeVisible();
    });

    // admin_nopin, not admin1: sign-in is throttled to five attempts a minute per username (FT-AUTH-01).
    test('security and PIN pages for an admin', async ({ page }, info) => {
        await login(page, 'admin_nopin');
        await page.goto('/settings/profile');
        await expect(page.locator('[data-action="ACC-NAV-2FA"]').first()).toBeVisible();
        await page.locator('[data-action="SHELL-PIN"]:visible').first().click();
        await page.waitForURL(/\/settings\/pin$/);
        await checkScreen(page, 'pin', info.project.name);

        await page.goto('/settings/two-factor');
        await page.waitForURL(/\/user\/confirm-password$/);
        await page.getByLabel('Kata sandi', { exact: true }).fill(process.env.DEMO_PASSWORD ?? 'demo-kasir');
        await page.getByRole('button', { name: /Konfirmasi|Lanjut/ }).click();
        await page.waitForURL(/\/settings\/two-factor$/);
        await checkScreen(page, 'two-factor', info.project.name);
    });

    test('admin is refused account management (R2)', async ({ page }) => {
        await login(page, 'admin_nopin');
        const response = await page.goto('/admin/users');
        expect(response?.status()).toBe(403);
        await expect(page.getByText('Anda tidak punya akses ke halaman ini.')).toBeVisible();
    });
});
