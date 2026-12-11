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
            const errors: string[] = [];
            page.on('pageerror', (e) => errors.push(e.message));
            const origin = new URL(baseURL ?? 'http://127.0.0.1:8000').origin;
            await login(page, username);
            await expect(page.locator('main#main')).toBeVisible();

            const hrefs = await page
                .locator('a[data-action^="SHELL-NAV"]:visible')
                .evaluateAll((els) => [...new Set(els.map((e) => e.getAttribute('href') ?? ''))].filter(Boolean));
            expect(hrefs.length).toBeGreaterThan(0);

            let loads = 0;
            page.on('load', () => loads++);
            await page.evaluate(() => ((window as unknown as { __kasirMarker: number }).__kasirMarker = 1));

            for (const href of hrefs) {
                const link = page.locator(`a[data-action^="SHELL-NAV"][href="${href}"]:visible`).first();
                // A full-screen page (the counter) has no sidebar: back is an in-app history visit too.
                if ((await link.count()) === 0) await page.goBack();
                await link.click();
                await page.waitForURL((url) => url.pathname === new URL(href, origin).pathname);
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
