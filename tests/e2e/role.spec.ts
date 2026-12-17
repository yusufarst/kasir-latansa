import { type BrowserContext, expect, type Page, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

import { DEMO_PASSWORD, expectAccessible, expectNoDeadControls, expectPhoneLayout, login } from './helpers';

/*
 * E2E-ROLE-01 (docs/06 §5, docs/04 §5.1–§5.2), both projects: each role sees only its menu, sub-items and start page;
 * the canvas frame with the rail from 768 px and the sidebar from 1280 px, the top app bar and drawer below 768 px,
 * the bottom navigation per role on phones and hidden on task screens; the skip link and keyboard-only use; the
 * account menu; the shift chip rule; the error pages. Phone uses kasir1, desktop kasir2 for the Kasir role. The shift
 * chip rule is checked with kasir_lts2, whom no other spec uses, so its shift state is under this spec's control.
 */

const cashier = (project: string) => (project === 'phone' ? 'kasir1' : 'kasir2');
const authFile = (role: string, project: string) => `test-results/.auth/role-${role}-${project}.json`;

test.describe.configure({ mode: 'serial' });

type Role = 'owner' | 'admin' | 'cashier';

const SUBS_TRANSAKSI = ['Penjualan', 'Shift'];
const SUBS_STOK = ['Ringkasan stok', 'Terima barang', 'Keluarkan barang', 'Hitung stok', 'Riwayat dokumen'];
const SUBS_PRODUK = ['Produk', 'Kategori', 'Impor produk'];
const SUBS_LAPORAN = [
    'Ringkasan',
    'Produk',
    'Pembayaran',
    'Kasir & shift',
    'Kas masuk/keluar',
    'Retur & batal',
    'Stok',
];
const SUBS_PENGATURAN = [
    'Outlet & struk',
    'Metode pembayaran',
    'Satuan',
    'Pengguna',
    'Log aktivitas',
    'Backup & pemulihan',
];

const ROLES: Record<
    Role,
    {
        user: (project: string) => string;
        start: string;
        top: string[];
        subs: string[];
        bottom: string[];
        account: string[];
    }
> = {
    owner: {
        user: () => 'owner1',
        start: '/dashboard',
        top: ['Beranda', 'Kasir', 'Transaksi', 'Stok', 'Produk', 'Laporan', 'Pengaturan'],
        subs: [...SUBS_TRANSAKSI, ...SUBS_STOK, ...SUBS_PRODUK, ...SUBS_LAPORAN, 'Laba kotor', ...SUBS_PENGATURAN],
        bottom: ['Beranda', 'Transaksi', 'Stok', 'Laporan', 'Menu'],
        account: ['Akun saya', 'PIN persetujuan', 'Perangkat ini', 'Keluar'],
    },
    admin: {
        user: () => 'admin1',
        start: '/dashboard',
        top: ['Beranda', 'Kasir', 'Transaksi', 'Stok', 'Produk', 'Laporan'],
        subs: [...SUBS_TRANSAKSI, ...SUBS_STOK, ...SUBS_PRODUK, ...SUBS_LAPORAN],
        bottom: ['Beranda', 'Stok', 'Produk', 'Transaksi', 'Menu'],
        account: ['Akun saya', 'PIN persetujuan', 'Perangkat ini', 'Keluar'],
    },
    cashier: {
        user: cashier,
        start: '/pos',
        top: ['Kasir', 'Transaksi'],
        subs: SUBS_TRANSAKSI,
        bottom: [],
        account: ['Akun saya', 'Perangkat ini', 'Keluar'],
    },
};
const ROLE_NAMES = Object.keys(ROLES) as Role[];

const uuid = () => crypto.randomUUID();
const text = (els: Element[]) => els.map((e) => (e.textContent ?? '').replace(/\s+/g, ' ').trim());

async function use(context: BrowserContext, role: Role | 'lts2', project: string): Promise<void> {
    const state = JSON.parse(readFileSync(authFile(role, project), 'utf8')) as {
        cookies: Parameters<typeof context.addCookies>[0];
    };
    await context.clearCookies();
    await context.addCookies(state.cookies);
}

async function pageProps<T>(page: Page): Promise<T> {
    const raw = await page.locator('script[data-page="app"]').textContent();
    return (JSON.parse(raw ?? '{}') as { props: T }).props;
}

async function commit(page: Page, url: string, data: Record<string, unknown>): Promise<Record<string, unknown>> {
    const token = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN');
    const res = await page.request.post(url, {
        data,
        maxRedirects: 0,
        headers: {
            'X-XSRF-TOKEN': decodeURIComponent(token?.value ?? ''),
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });
    if (res.status() >= 400) throw new Error(`${url} → ${res.status()} ${await res.text()}`);
    return res.status() === 302 ? {} : ((await res.json()) as Record<string, unknown>);
}

/** The navigation drawer of a phone, opened from the top bar's menu button or the bottom bar's Menu. */
async function openDrawer(page: Page) {
    const bar = page.locator('[data-bottom-nav] button[data-action="SHELL-BOTTOM-NAV"]');
    if (await bar.count()) await bar.click();
    else await page.locator('[data-action="SHELL-MENU-SHEET"]:visible').click();
    const drawer = page.getByRole('dialog', { name: 'Menu' });
    await expect(drawer).toBeVisible();
    return drawer;
}

/** The menu of the project: the sidebar from 768 px, the drawer on phones. */
async function openMenu(page: Page, project: string) {
    if (project === 'phone') return openDrawer(page);
    const aside = page.getByRole('complementary', { name: 'Navigasi utama' });
    await expect(aside).toBeVisible();
    return aside;
}

const topLevel = '[data-action^="SHELL-NAV-"]:not([data-action="SHELL-NAV-SUB"])';

test.beforeAll(() => {
    mkdirSync('test-results/.auth', { recursive: true });
});

test.describe('E2E-ROLE-01 roles and shell', () => {
    test('each role lands on its start page', async ({ context, page }, info) => {
        const project = info.project.name;
        for (const role of ROLE_NAMES) {
            await context.clearCookies();
            await login(page, ROLES[role].user(project), DEMO_PASSWORD);
            await expect(page.locator('main#main')).toBeVisible();
            expect(new URL(page.url()).pathname, role).toBe(ROLES[role].start);
            await context.storageState({ path: authFile(role, project) });

            // The logo-less entry point `/` leads to the same page.
            await page.goto('/');
            expect(new URL(page.url()).pathname, `${role} via /`).toBe(ROLES[role].start);

            if (role === 'owner') {
                await expect(page.getByTestId('trend')).toBeVisible(); // the executive composition
                await expect(page.getByTestId('quick-actions')).toHaveCount(0);
            } else if (role === 'admin') {
                await expect(page.getByTestId('quick-actions')).toBeVisible(); // the operational composition
                await expect(page.getByTestId('trend')).toHaveCount(0);
            } else {
                await expect(
                    page
                        .getByRole('combobox', { name: 'Scan barcode atau cari produk' })
                        .or(page.getByRole('heading', { name: 'Buka shift untuk mulai berjualan' })),
                ).toBeVisible();
            }
            await expectNoDeadControls(page);
            await expectAccessible(page);
            if (project === 'phone') await expectPhoneLayout(page);
        }

        // kasir_lts2 for the shift chip test: sign in once and keep the session.
        await context.clearCookies();
        await login(page, 'kasir_lts2', DEMO_PASSWORD);
        await context.storageState({ path: authFile('lts2', project) });
    });

    for (const role of ROLE_NAMES) {
        test(`${role} sees only its menu and sub-items`, async ({ context, page }, info) => {
            const project = info.project.name;
            await use(context, role, project);
            await page.goto(ROLES[role].start);
            await expect(page.locator('main#main')).toBeVisible();
            if (role === 'cashier' && project === 'desktop') {
                // The Kasir screen opens with the 64 px rail; the other pages show the labelled sidebar.
                const rail = page.getByRole('complementary', { name: 'Navigasi utama' });
                await expect.poll(async () => (await rail.boundingBox())!.width).toBe(64);
                await page.goto('/sales');
                await expect(page.locator('main#main')).toBeVisible();
            }

            const menu = await openMenu(page, project);
            const top = await menu.locator(topLevel).evaluateAll(text);
            expect(top).toEqual(ROLES[role].top);
            const subs = await menu.locator('[data-action="SHELL-NAV-SUB"]').evaluateAll(text);
            expect(subs).toEqual(ROLES[role].subs);
            await expectNoDeadControls(page);
            await expectAccessible(page);
            if (project === 'phone') {
                // The drawer carries the account block at its foot.
                await expect(menu.locator('[data-action="SHELL-ACCOUNT-MENU"]')).toBeVisible();
                await page.keyboard.press('Escape');
                await expect(menu).toBeHidden();
            }
        });
    }

    test('the phone top bar and bottom navigation follow the role and the screen', async ({ context, page }, info) => {
        test.skip(info.project.name !== 'phone', 'phone layout');
        const topBar = page.locator('header', { has: page.locator('[data-action="CMDK-OPEN"]') });
        const bottom = page.locator('[data-bottom-nav]');

        // Kasir: no bottom navigation, so the menu button is in the top bar.
        await use(context, 'cashier', 'phone');
        await page.goto('/sales');
        await expect(topBar).toBeVisible();
        await expect(bottom).toHaveCount(0);
        await expect(topBar.locator('[data-action="SHELL-MENU-SHEET"]')).toBeVisible();
        await expect(topBar.locator('[data-action="CMDK-OPEN"]')).toBeVisible();
        await expect(topBar).toContainText('Transaksi');

        for (const role of ['admin', 'owner'] as const) {
            await use(context, role, 'phone');
            await page.goto('/dashboard');
            await expect(bottom).toBeVisible();
            expect(await bottom.locator('[data-action="SHELL-BOTTOM-NAV"]').evaluateAll(text), role).toEqual(
                ROLES[role].bottom,
            );
            // On a destination the logo replaces the title and there is no menu button; the bottom Menu opens the drawer.
            await expect(topBar).toContainText('Kasir Latansa');
            await expect(topBar.locator('[data-action="SHELL-MENU-SHEET"]')).toHaveCount(0);
            await expect(bottom.locator('[aria-current="page"]')).toHaveText('Beranda');
            await expectPhoneLayout(page);

            // Off a destination the title shows, still without a menu button.
            await page.goto('/categories');
            await expect(bottom).toBeVisible();
            await expect(topBar).toContainText('Kategori');
            await expect(topBar.locator('[data-action="SHELL-MENU-SHEET"]')).toHaveCount(0);

            // A task screen shows its own action bar instead: no bottom navigation, the menu button returns.
            await page.goto('/stock/receive');
            await expect(topBar).toBeVisible();
            await expect(bottom).toHaveCount(0);
            await expect(topBar.locator('[data-action="SHELL-MENU-SHEET"]')).toBeVisible();
        }

        // The Kasir screen is a task screen for every role.
        await use(context, 'admin', 'phone');
        await page.goto('/pos');
        await expect(topBar).toBeVisible();
        await expect(bottom).toHaveCount(0);
    });

    test('the canvas frame: rail from 768 px, sidebar from 1280 px, top app bar and drawer below 768 px', async ({
        context,
        page,
    }, info) => {
        await use(context, 'admin', info.project.name);
        const aside = page.getByRole('complementary', { name: 'Navigasi utama' });
        const topBar = page.locator('header', { has: page.locator('[data-action="CMDK-OPEN"]') });
        const radius = () => page.locator('main#main').evaluate((m) => getComputedStyle(m).borderTopLeftRadius);

        await page.setViewportSize({ width: 1280, height: 800 });
        await page.goto('/dashboard');
        await expect(page.locator('main#main')).toBeVisible();
        expect((await aside.boundingBox())!.width).toBe(240);
        await expect(topBar).toBeHidden();
        await expect.poll(radius).not.toBe('0px'); // the page sits in the inset panel of the canvas
        await expect(aside.getByText('Penjualan', { exact: true }).first()).toBeAttached();

        // The sidebar collapses to the rail and remembers it (cookie), then expands again.
        await page.locator('[data-action="SHELL-SIDEBAR"]:visible').click();
        await expect.poll(async () => (await aside.boundingBox())!.width).toBe(64);
        await page.reload();
        await expect(page.locator('main#main')).toBeVisible();
        expect((await aside.boundingBox())!.width).toBe(64);
        await page.locator('[data-action="SHELL-SIDEBAR"]:visible').click();
        await expect.poll(async () => (await aside.boundingBox())!.width).toBe(240);

        // 768 to 1279 px: the 64 px rail with named icon buttons.
        await page.setViewportSize({ width: 1000, height: 800 });
        await expect.poll(async () => (await aside.boundingBox())!.width).toBe(64);
        await expect(topBar).toBeHidden();
        await expect(aside.getByRole('link', { name: 'Beranda' })).toBeVisible();
        await expect(aside.getByRole('button', { name: 'Transaksi' })).toBeVisible();
        await expectNoDeadControls(page);
        await expectAccessible(page);

        // Below 768 px: no sidebar, a top app bar, no inset panel.
        await page.setViewportSize({ width: 767, height: 800 });
        await expect(aside).toBeHidden();
        await expect(topBar).toBeVisible();
        await expect.poll(radius).toBe('0px');
        await page.setViewportSize({ width: 360, height: 800 });
        await expect(topBar).toBeVisible();
        await expectPhoneLayout(page);
    });

    for (const role of ROLE_NAMES) {
        test(`${role}: skip link, keyboard-only navigation and the account menu`, async ({ context, page }, info) => {
            const project = info.project.name;
            await use(context, role, project);
            // The Kasir's own start page and Transaksi focus a scan field, so its skip link is checked on Shift.
            await page.goto(ROLES[role].start === '/pos' ? '/shifts' : ROLES[role].start);
            await expect(page.locator('main#main')).toBeVisible();

            // The first Tab stop is the skip link; Enter puts the focus on the main landmark.
            await page.keyboard.press('Tab');
            const skip = page.locator('[data-action="SHELL-SKIP"]');
            await expect(skip).toBeFocused();
            await expect(skip).toBeVisible();
            await expect(skip).toHaveText('Lewati ke konten');
            await page.keyboard.press('Enter');
            await expect(page.locator('main#main')).toBeFocused();
            await page.keyboard.press('Tab');
            expect(await page.evaluate(() => document.getElementById('main')!.contains(document.activeElement))).toBe(
                true,
            );

            // The account menu opens from the keyboard and lists what the role may open.
            const menu = project === 'phone' ? await openDrawer(page) : page;
            const trigger = menu.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first();
            // Keyboard only: a pointer left over a spot where a menu item opens would move the focus to it.
            await page.mouse.move(0, 0);
            await trigger.focus();
            await page.keyboard.press('Enter');
            const items = page.getByRole('menuitem');
            await expect(items.first()).toBeVisible();
            expect(await items.evaluateAll(text)).toEqual(ROLES[role].account);
            await expectNoDeadControls(page);
            // Opened from the keyboard, the menu focuses its first item. Radix moves the focus of an arrow key
            // in a later task (setTimeout), so a key pressed right after an arrow can still act on the item
            // before it: each step waits for the focus to land (KSR-07).
            await expect(items.first()).toBeFocused();
            await page.keyboard.press('ArrowDown');
            await expect(items.nth(1)).toBeFocused();
            await page.keyboard.press('ArrowUp');
            await expect(items.first()).toBeFocused();
            await page.keyboard.press('Enter');
            await page.waitForURL(/\/settings\/profile$/);
            await expect(page.getByRole('heading', { name: 'Akun saya' })).toBeVisible();

            // Esc closes the menu and the focus returns to its trigger.
            const again = project === 'phone' ? await openDrawer(page) : page;
            const button = again.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first();
            await button.click();
            await expect(page.getByRole('menuitem').first()).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(page.getByRole('menuitem')).toHaveCount(0);
            await expect(button).toBeFocused();
        });
    }

    test('the shift chip shows on the Kasir screen, elsewhere only with an own open shift', async ({
        context,
        page,
    }, info) => {
        const project = info.project.name;
        const chip = page.locator('[data-testid="shift-chip"]:visible');
        const settled = async (path: string) => {
            await page.goto(path);
            await expect(page.locator('main#main')).toBeVisible();
            return (await pageProps<{ ownShift: { id: number; status: string } | null }>(page)).ownShift;
        };

        // Owner and Admin Operasional pages stay free of the chip unless they have an own shift open.
        for (const role of ['owner', 'admin'] as const) {
            await use(context, role, project);
            for (const path of ['/dashboard', '/sales', '/reports']) {
                const own = await settled(path);
                await expect(chip, `${role} ${path}`).toHaveCount(own ? 1 : 0);
            }
        }

        // kasir_lts2 starts without a shift: the chip is a status on the Kasir screen only.
        await use(context, 'lts2', project);
        let own = await settled('/pos');
        if (own !== null) {
            // A leftover from an interrupted run: count and close it so the check starts clean.
            await closeShift(page, own.id);
            own = await settled('/pos');
        }
        expect(own).toBeNull();
        await expect(chip).toHaveText('Belum buka shift');
        await settled('/sales');
        await expect(chip).toHaveCount(0);
        await settled('/shifts');
        await expect(chip).toHaveCount(0);

        // With an own open shift it shows on every page of the shell.
        await commit(page, '/shifts', { opening_float: 50_000, client_uuid: uuid() });
        own = await settled('/pos');
        expect(own?.status).toBe('OPEN');
        await expect(chip).toHaveText('Shift buka');
        for (const path of ['/sales', '/shifts']) {
            await settled(path);
            await expect(chip, path).toHaveText('Shift buka');
        }

        // Closed again, the chip leaves the other pages.
        await closeShift(page, own!.id);
        await settled('/sales');
        await expect(chip).toHaveCount(0);
    });

    test('error pages offer the way back to the role start page', async ({ context, page }, info) => {
        const project = info.project.name;
        const denied: Record<Role, string[]> = {
            owner: [],
            admin: ['/admin', '/admin/users', '/admin/audit'],
            cashier: ['/dashboard', '/stock', '/products', '/reports', '/admin'],
        };
        for (const role of ROLE_NAMES) {
            await use(context, role, project);
            for (const path of denied[role]) {
                const response = await page.goto(path);
                expect(response?.status(), `${role} ${path}`).toBe(403);
                await expect(
                    page.getByRole('heading', { name: 'Anda tidak punya akses ke halaman ini.' }),
                ).toBeVisible();
            }
            // Owner reaches every page the others are refused.
            if (role === 'owner') {
                for (const path of ['/admin', '/admin/users', '/admin/audit', '/products', '/stock']) {
                    expect((await page.goto(path))?.status(), `owner ${path}`).toBe(200);
                }
            }

            const response = await page.goto('/halaman-yang-tidak-ada');
            expect(response?.status()).toBe(404);
            await expect(page.getByRole('heading', { name: 'Halaman atau data tidak ditemukan.' })).toBeVisible();
            await expectNoDeadControls(page);
            await expectAccessible(page);
            if (project === 'phone') await expectPhoneLayout(page);
            await page.locator('[data-action="ERR-HOME"]').click();
            await page.waitForURL((url) => url.pathname === ROLES[role].start);
        }
    });

    test('KASIR-F17-302 locks non-security navigation and quick search when twoFactorRequired is true', async ({
        context,
        page,
    }, info) => {
        const project = info.project.name;
        await use(context, 'owner', project);
        await page.goto('/dashboard');

        const profilePattern = '**/settings/profile';
        await page.route(profilePattern, async (route) => {
            if (!route.request().headers()['x-inertia']) {
                await route.continue();
                return;
            }
            const response = await route.fetch();
            const json = (await response.json()) as { props: Record<string, unknown> };
            json.props.twoFactorRequired = true;
            await route.fulfill({ response, json });
        });

        try {
            const firstMenu = await openMenu(page, project);
            const firstAccount = firstMenu.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first();
            await firstAccount.click();
            await page.locator('a[data-action="SHELL-PROFILE"]').click();
            await page.waitForURL('**/settings/profile');
            await expect(page.getByRole('heading', { name: 'Akun saya' })).toBeVisible();

            // Quick search trigger and Ctrl+K stay disabled.
            await expect(page.locator('[data-action="CMDK-OPEN"]:visible').first()).toBeDisabled();
            await page.keyboard.press('Control+k');
            await expect(page.getByRole('dialog')).toHaveCount(0);

            // Account tabs keep only Keamanan enabled.
            const tabs = page.locator('nav[aria-label="Bagian akun"]');
            await expect(tabs.locator('button[data-action="SHELL-PROFILE"]')).toBeDisabled();
            await expect(tabs.locator('button[data-action="ACC-NAV-PASSWORD"]')).toBeDisabled();
            await expect(tabs.locator('a[data-action="ACC-NAV-2FA"]')).toBeVisible();

            if (project === 'phone') {
                await expect(page.locator('[data-bottom-nav] a[data-action="SHELL-BOTTOM-NAV"]')).toHaveCount(0);
            }

            // Navigation links are disabled and account menu keeps Keamanan + Keluar active.
            const lockedMenu = await (async () => {
                if (project !== 'phone') return openMenu(page, project);
                await page.locator('[data-bottom-nav] button', { hasText: 'Menu' }).click();
                const drawer = page.getByRole('dialog', { name: 'Menu' });
                await expect(drawer).toBeVisible();
                return drawer;
            })();
            await expect(lockedMenu.locator('button[data-action="SHELL-NAV-HOME"]')).toBeDisabled();
            await lockedMenu.locator('[data-action="SHELL-ACCOUNT-MENU"]:visible').first().click();
            await expect(page.getByRole('menuitem', { name: 'Keamanan' })).toBeVisible();
            await expect(page.getByRole('menuitem', { name: 'Keluar' })).toBeEnabled();
            await expect(page.getByRole('menuitem', { name: 'Akun saya' })).toHaveAttribute('aria-disabled', 'true');
            await page.keyboard.press('Escape');
        } finally {
            await page.unroute(profilePattern);
        }
    });
});

/** Counts the shift blind (a first count reveals the expected cash), recounts it exactly and closes it. */
async function closeShift(page: Page, id: number): Promise<void> {
    const probe = await commit(page, `/shifts/${id}/count`, { client_uuid: uuid(), counted_cash: 0 });
    await commit(page, `/shifts/${id}/count`, { client_uuid: uuid(), counted_cash: probe.expected_cash as number });
    await commit(page, `/shifts/${id}/close`, { client_uuid: uuid() });
}
