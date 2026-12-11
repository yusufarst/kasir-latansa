import { expect, test } from '@playwright/test';

import { login, ROLES } from './helpers';

/*
 * E2E-NAV-01 (REV-10, REV-14; owner reset 2026-12-11): per role, opening every navigation entry by
 * clicking it is an in-app visit. The document is never reloaded, the browser never leaves the app's
 * origin and no page error is raised. A marker on window survives only if no full page load happened.
 */
test.describe('E2E-NAV-01 navigation without a full reload', () => {
    test.skip(({ isMobile }) => isMobile, 'the desktop sidebar holds every entry; the phone drawer is E2E-UI-01');

    for (const [role, username] of Object.entries(ROLES)) {
        test(`every menu entry for ${role}`, async ({ page, baseURL }) => {
            test.setTimeout(120_000); // every entry is visited from the landing page: two visits each
            const errors: string[] = [];
            page.on('pageerror', (e) => errors.push(e.message));
            const origin = new URL(baseURL ?? 'http://127.0.0.1:8000').origin;
            await login(page, username);
            await expect(page.locator('main#main')).toBeVisible();
            const sidebar = page.getByRole('complementary', { name: 'Navigasi utama' });
            const home = new URL(page.url()).pathname;

            // Every entry of the sidebar, including the sub-entries of groups that are closed (clipped and inert).
            const hrefs = await sidebar
                .locator('a[data-action^="SHELL-NAV"]')
                .evaluateAll((els) => [...new Set(els.map((e) => e.getAttribute('href') ?? ''))].filter(Boolean));
            expect(hrefs.length).toBeGreaterThan(0);

            let loads = 0;
            page.on('load', () => loads++);
            await page.evaluate(() => ((window as unknown as { __kasirMarker: number }).__kasirMarker = 1));

            const atPath = (path: string) => (url: URL) => url.pathname === new URL(path, origin).pathname;
            for (const href of hrefs) {
                // Back to the landing page in the app: a full-screen page (the counter) has no sidebar, so
                // back is an in-app history visit; elsewhere the sidebar's own link.
                for (let i = 0; i < 3 && (await sidebar.locator(`a[href="${home}"]`).count()) === 0; i++)
                    await page.goBack();
                if (new URL(page.url()).pathname !== home) {
                    await sidebar.locator(`a[href="${home}"]`).first().click();
                    await page.waitForURL(atPath(home));
                }
                const link = sidebar.locator(`a[data-action^="SHELL-NAV"][href="${href}"]`).first();
                // A sub-entry of a closed group: open the group as a person would.
                if (await link.evaluate((e) => e.closest('[inert]') !== null)) {
                    await link.locator('xpath=ancestor::ul[1]/parent::div/preceding-sibling::button[1]').click();
                    await expect.poll(() => link.evaluate((e) => e.closest('[inert]') === null)).toBe(true);
                }
                await link.click();
                await page.waitForURL(atPath(href));
                expect(new URL(page.url()).origin, href).toBe(origin);
                expect(
                    await page.evaluate(() => (window as unknown as { __kasirMarker?: number }).__kasirMarker),
                    `${href} reloaded the page`,
                ).toBe(1);
            }
            expect(loads).toBe(0);
            // REV-09: Pengguna, reached from Pengaturan by the Owner, lists the accounts.
            if (role === 'owner') {
                await page.goto('/admin');
                await page.locator('a[data-action="ADM-USERS"]:visible').first().click();
                await page.waitForURL('**/admin/users');
                await expect(page.getByText('@owner1').first()).toBeVisible();
                await expect(page.getByText('@kasir1').first()).toBeVisible();
            }
            expect(errors).toEqual([]);
        });
    }
});
