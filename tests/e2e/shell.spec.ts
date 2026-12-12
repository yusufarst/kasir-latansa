import { expect, test } from '@playwright/test';

import { expectAccessible, expectNoDeadControls, expectPhoneLayout, login, ROLES } from './helpers';

/*
 * E2E-UI-01 (docs/06 §5), the VS0 shell part, in both projects: per role, every navigation entry the
 * shell offers is reachable, every visible control maps to a contract action, the phone layout rules
 * hold and axe finds no serious or critical violation. Screens grow the crawl as slices land.
 */

const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

test.describe('E2E-UI-01 shell', () => {
    test('sign-in page', async ({ page }, info) => {
        await page.goto('/login');
        await expect(page).toHaveTitle('Masuk · Kasir Latansa');
        await expect(page.getByRole('heading', { name: 'Masuk ke Kasir Latansa' })).toBeVisible();
        // FT-BRAND-01 (D-10): no logo is provisioned in CI, so the sign-in page shows the wordmark.
        await expect(page.locator('img[src*="/media/brand/"]')).toHaveCount(0);
        await expect(page.getByText('Kasir Latansa', { exact: true }).filter({ visible: true }).first()).toBeVisible();
        await expectNoDeadControls(page);
        await expectAccessible(page);
        if (info.project.name === 'phone') await expectPhoneLayout(page);
        await page.screenshot(shot('login', info.project.name));
    });

    test('wrong password shows the generic message and keeps the username', async ({ page }) => {
        await page.goto('/login');
        await page.getByLabel('Username').fill('tamu.salah');
        await page.getByLabel('Kata sandi', { exact: true }).fill('salah-sekali');
        await page.getByRole('button', { name: 'Masuk' }).click();
        await expect(page.getByText('Username atau kata sandi salah.')).toBeVisible();
        await expect(page.getByLabel('Username')).toHaveValue('tamu.salah');
    });

    for (const [role, username] of Object.entries(ROLES)) {
        test(`shell for ${role}`, async ({ page }, info) => {
            await login(page, username);
            await expect(page.locator('main#main')).toBeVisible();

            // Skip link, then the account page as the landing fallback until start pages exist.
            await expect(page).toHaveTitle(/ · Kasir Latansa$/);
            // FT-BRAND-01: without a provisioned logo the brand is the wordmark, or the "K" mark on the collapsed
            // rail, never an image. The Kasir lands on the POS, whose phone top bar shows the screen title: there
            // the wordmark is checked in the menu drawer.
            await expect(page.locator('img[src*="/media/brand/"]')).toHaveCount(0);
            if (role === 'cashier' && info.project.name === 'phone') {
                await page.locator('[data-action="SHELL-MENU-SHEET"]:visible').first().click();
                await expect(page.getByRole('dialog').getByText('Kasir Latansa', { exact: true })).toBeVisible();
                await page.keyboard.press('Escape');
                await expect(page.getByRole('dialog')).toHaveCount(0);
            } else {
                await expect(
                    page
                        .getByText('Kasir Latansa', { exact: true })
                        .or(page.locator('[aria-label="Kasir Latansa"]'))
                        .filter({ visible: true })
                        .first(),
                ).toBeVisible();
            }
            await expectNoDeadControls(page);
            await expectAccessible(page);
            if (info.project.name === 'phone') await expectPhoneLayout(page);
            await page.screenshot(shot(`shell-${role}`, info.project.name));

            // Reachability: every navigation entry the shell offers opens without an error.
            if (info.project.name === 'phone') {
                await page
                    .locator('[data-action="SHELL-MENU-SHEET"]:visible, [data-bottom-nav] button:visible')
                    .first()
                    .click();
            }
            const hrefs = await page
                .locator(
                    'a[data-action^="SHELL-NAV"], a[data-action="SHELL-BOTTOM-NAV"], a[data-action="SHELL-PROFILE"]',
                )
                .evaluateAll((els) => [
                    ...new Set(els.map((e) => (e as HTMLAnchorElement).getAttribute('href') ?? '')),
                ]);
            if (info.project.name === 'phone') await page.keyboard.press('Escape');
            for (const href of hrefs.filter(Boolean)) {
                const response = await page.goto(href);
                expect(response?.status(), href).toBeLessThan(400);
                await expectNoDeadControls(page);
            }

            // Pencarian Cepat opens from its trigger and from Ctrl K, and closes with Esc.
            await page.locator('[data-action="CMDK-OPEN"]:visible').first().click();
            await expect(page.getByRole('dialog', { name: 'Pencarian Cepat' })).toBeVisible();
            await expectNoDeadControls(page);
            await page.keyboard.press('Escape');
            await expect(page.getByRole('dialog', { name: 'Pencarian Cepat' })).toBeHidden();
            if (info.project.name === 'desktop') {
                await page.keyboard.press('Control+k');
                await expect(page.getByRole('dialog', { name: 'Pencarian Cepat' })).toBeVisible();
                await page.getByRole('combobox').fill('akun');
                await expect(page.getByRole('option', { name: /Akun saya/ })).toBeVisible();
                await page.keyboard.press('Escape');
            }

            // Account menu signs out.
            if (info.project.name === 'desktop') {
                await page.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first().click();
                await page.getByRole('menuitem', { name: 'Keluar' }).click();
                await page.waitForURL(/\/login$/);
            }
        });
    }

    test('error page offers the next step', async ({ page }, info) => {
        await login(page, 'kasir2');
        const response = await page.goto('/halaman-yang-tidak-ada');
        expect(response?.status()).toBe(404);
        await expect(page.getByRole('heading', { name: 'Halaman atau data tidak ditemukan.' })).toBeVisible();
        await expect(page.locator('[data-action="ERR-HOME"]')).toBeVisible();
        await expectNoDeadControls(page);
        await expectAccessible(page);
        if (info.project.name === 'phone') await expectPhoneLayout(page);
        await page.screenshot(shot('error-404', info.project.name));
    });
});
