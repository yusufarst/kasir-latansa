import { type BrowserContext, expect, type Page, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

import { DEMO_PASSWORD, expectAccessible, expectNoDeadControls, expectPhoneLayout, login } from './helpers';

/*
 * E2E-CMDK-01 (docs/06 §5, docs/04 §5.3), both projects: the shortcuts and triggers, the full-screen sheet on phones,
 * keyboard use, the groups per role (Kasir sees no products and no stock documents), a record opening its page,
 * "Lihat semua" with the query, the no-result and failure texts, and that nothing in the palette commits. The suite
 * shares one database, so the palette is exercised on data every run has (the seeded products, the seeded stock
 * document) plus one receipt this spec sells itself with the project's cashier. Phone uses kasir1, desktop kasir2.
 */

const cashier = (project: string) => (project === 'phone' ? 'kasir1' : 'kasir2');
const authFile = (user: string, project: string) => `test-results/.auth/cmdk-${user}-${project}.json`;

test.describe.configure({ mode: 'serial' });

const uuid = () => crypto.randomUUID();
let saleNumber = '';

type PosProps = { shift: { id: number } | null; paymentMethods: { id: number; kind: string }[] };

async function pageProps<T>(page: Page): Promise<T> {
    const raw = await page.locator('script[data-page="app"]').textContent();
    return (JSON.parse(raw ?? '{}') as { props: T }).props;
}

/** A commit route as the app calls it: JSON with the XSRF token of the session. */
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

test.beforeAll(async ({ browser }, info) => {
    mkdirSync('test-results/.auth', { recursive: true });
    const project = info.project.name;
    for (const user of ['admin1', cashier(project)]) {
        const context = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
        const page = await context.newPage();
        await login(page, user, DEMO_PASSWORD);
        if (user === cashier(project)) {
            // One receipt of this cashier for the Penjualan group: an own shift (kept if open; opened with the 200.000 float
            // pos.spec.ts and shift.spec.ts expect), then one cash sale.
            await page.goto('/pos');
            const pos = await pageProps<PosProps>(page);
            if (!pos.shift) await commit(page, '/shifts', { opening_float: 200_000, client_uuid: uuid() });
            const catalog = (await (await page.request.get('/catalog')).json()) as {
                products: { id: number; code: string; price: number }[];
            };
            const pen = catalog.products.find((p) => p.code === 'P000003')!;
            const cash = pos.paymentMethods.find((m) => m.kind === 'cash')!;
            saleNumber = (
                await commit(page, '/pos/checkout', {
                    client_uuid: uuid(),
                    lines: [{ product_id: pen.id, qty_milli: 1000, expected_price: pen.price }],
                    payments: [{ payment_method_id: cash.id, tendered: pen.price }],
                })
            ).number as string;
        }
        await context.storageState({ path: authFile(user, project) });
        await context.close();
    }
});

async function as(context: BrowserContext, user: string, project: string): Promise<void> {
    const state = JSON.parse(readFileSync(authFile(user, project), 'utf8')) as {
        cookies: Parameters<typeof context.addCookies>[0];
    };
    await context.addCookies(state.cookies);
}

const palette = (page: Page) => page.getByRole('dialog', { name: 'Pencarian Cepat' });
const trigger = (page: Page) => page.locator('[data-action="CMDK-OPEN"]:visible').first();
const heading = (page: Page, name: string) => palette(page).locator('[cmdk-group-heading]', { hasText: name });
const option = (page: Page, name: string | RegExp) => palette(page).getByRole('option', { name });

/** Opens the palette from its trigger (after the page rendered) and returns the query field. */
async function openPalette(page: Page) {
    await trigger(page).click();
    await expect(palette(page)).toBeVisible();
    return palette(page).getByRole('combobox');
}

async function typeQuery(page: Page, text: string) {
    await palette(page).getByRole('combobox').fill(text);
}

test.describe('E2E-CMDK-01 Pencarian Cepat', () => {
    test('opens from the trigger, Ctrl K and ⌘K; Esc returns focus; a full-screen sheet on phones', async ({
        context,
        page,
    }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/dashboard');
        await expect(trigger(page)).toBeVisible();

        const field = await openPalette(page);
        await expect(field).toBeFocused();
        await page.waitForFunction(() => document.getAnimations().every((a) => a.playState !== 'running'));
        const box = (await palette(page).boundingBox())!;
        if (info.project.name === 'phone') {
            expect(box.width).toBeGreaterThanOrEqual(359);
            expect(box.height).toBeGreaterThanOrEqual(799);
            await expectPhoneLayout(page);
            await expect(palette(page).locator('[data-action="CMDK-CLOSE"]')).toBeVisible();
        } else {
            expect(box.width).toBeLessThanOrEqual(640);
            expect(box.height).toBeLessThan(800);
            await expect(trigger(page)).toContainText('Cari…');
        }
        await expectNoDeadControls(page);
        await expectAccessible(page);

        await page.keyboard.press('Escape');
        await expect(palette(page)).toBeHidden();
        await expect(trigger(page)).toBeFocused();

        for (const combo of ['Control+k', 'Meta+k']) {
            await page.keyboard.press(combo);
            await expect(palette(page)).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(palette(page)).toBeHidden();
        }

        // The phone's close button (CMDK-CLOSE) closes it too.
        if (info.project.name === 'phone') {
            await openPalette(page);
            await palette(page).locator('[data-action="CMDK-CLOSE"]').click();
            await expect(palette(page)).toBeHidden();
        }
    });

    test('does not open inside a dialog or from a focused scan field; Esc returns focus to the scan field', async ({
        context,
        page,
    }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/categories');
        await page
            .getByRole('button', { name: /^Ubah / })
            .first()
            .click();
        const rename = page.getByRole('dialog');
        await expect(rename).toBeVisible();
        await page.keyboard.press('Control+k');
        await page.waitForTimeout(300);
        await expect(palette(page)).toHaveCount(0);
        await page.keyboard.press('Escape');
        await expect(rename).toBeHidden();
        await page.keyboard.press('Control+k');
        await expect(palette(page)).toBeVisible();
        await page.keyboard.press('Escape');

        // The Kasir screen: a focused scan field keeps the shortcut, so a scanner burst is never lost.
        await context.clearCookies();
        await as(context, cashier(info.project.name), info.project.name);
        await page.goto('/pos');
        const scan = page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });
        await expect(scan).toBeVisible();
        await scan.click();
        await expect(scan).toBeFocused();
        await page.keyboard.press('Control+k');
        await page.waitForTimeout(300);
        await expect(palette(page)).toHaveCount(0);

        // Opened by the trigger's event while the scan field has focus, Esc gives the focus back to it.
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('kasir:open-palette')));
        await expect(palette(page)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(palette(page)).toBeHidden();
        await expect(scan).toBeFocused();
    });

    test('arrow keys move the selection, Enter opens the page, Esc closes', async ({ context, page }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/dashboard');
        await expect(trigger(page)).toBeVisible();
        await openPalette(page);

        const selected = palette(page).locator('[role="option"][aria-selected="true"]');
        await expect(selected).toContainText('Beranda');
        await page.keyboard.press('ArrowDown');
        await expect(selected).toContainText('Kasir');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowUp');
        await expect(selected).toContainText('Kasir');

        await typeQuery(page, 'Kategori');
        await expect(option(page, /Kategori/)).toBeVisible();
        await page.keyboard.press('Enter');
        await page.waitForURL(/\/categories$/);
        await expect(palette(page)).toBeHidden();
    });

    test('Kasir sees only Penjualan records: own receipt opens its sale, no products, no stock documents', async ({
        context,
        page,
    }, info) => {
        await as(context, cashier(info.project.name), info.project.name);
        await page.goto('/sales');
        await expect(trigger(page)).toBeVisible();
        await openPalette(page);

        // Before typing: the Kasir's pages and the one action it may use.
        await expect(heading(page, 'Tindakan')).toBeVisible();
        await expect(option(page, 'Cetak ulang struk')).toBeVisible();
        await expect(option(page, 'Tambah produk')).toHaveCount(0);
        await expect(option(page, /^Stok/)).toHaveCount(0);
        await expect(option(page, /^Laporan/)).toHaveCount(0);

        await typeQuery(page, saleNumber);
        await expect(heading(page, 'Penjualan')).toBeVisible();
        await expect(option(page, new RegExp(saleNumber))).toBeVisible();

        // Products and stock documents are not offered, even for queries that match them.
        for (const q of ['P0000', 'TB-LTS1']) {
            await typeQuery(page, q);
            await expect(palette(page).getByText(`Tidak ada hasil untuk "${q}"`)).toBeVisible();
            await expect(heading(page, 'Produk')).toHaveCount(0);
            await expect(heading(page, 'Dokumen stok')).toHaveCount(0);
        }

        await typeQuery(page, saleNumber.replaceAll('-', ''));
        await option(page, new RegExp(saleNumber)).click();
        await page.waitForURL(new RegExp(`/sales/${saleNumber}$`));
        await expect(palette(page)).toBeHidden();
        await expect(page.getByText(saleNumber).first()).toBeVisible();
    });

    test('Admin Operasional finds sales, stock documents and products; a record opens its page', async ({
        context,
        page,
    }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/dashboard');
        await expect(trigger(page)).toBeVisible();
        await openPalette(page);

        // Penjualan: any sale of the outlet by its number, with or without dashes.
        await typeQuery(page, saleNumber.replaceAll('-', '').toLowerCase());
        await expect(heading(page, 'Penjualan')).toBeVisible();
        await option(page, new RegExp(saleNumber)).click();
        await page.waitForURL(new RegExp(`/sales/${saleNumber}$`));
        await expect(palette(page)).toBeHidden();

        // Dokumen stok: the seeded receiving document.
        await openPalette(page);
        await typeQuery(page, 'TB-LTS1');
        await expect(heading(page, 'Dokumen stok')).toBeVisible();
        await option(page, /^TB-LTS1-/)
            .first()
            .click();
        await page.waitForURL(/\/stock\/documents\/TB-LTS1-/);

        // Produk: a record opens Ubah produk (products.manage).
        await openPalette(page);
        await typeQuery(page, 'P000004');
        await expect(heading(page, 'Produk')).toBeVisible();
        await palette(page).locator('[data-action="CMDK-RECORD"]').first().click();
        await page.waitForURL(/\/products\/\d+\/edit$/);
        await expect(palette(page)).toBeHidden();
    });

    test('at most 5 results per group, then "Lihat semua" opens the list with the query', async ({
        context,
        page,
    }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/dashboard');
        await expect(trigger(page)).toBeVisible();
        await openPalette(page);

        await typeQuery(page, 'P0000');
        const more = option(page, /^Lihat semua di Produk \(\d+\)/);
        await expect(more).toBeVisible();
        expect(Number((await more.textContent())!.match(/\((\d+)\)/)![1])).toBeGreaterThan(5);
        await expect(palette(page).locator('[data-action="CMDK-RECORD"]')).toHaveCount(5);

        await more.click();
        await page.waitForURL(/\/products\?q=P0000/);
        await expect(palette(page)).toBeHidden();
        await expect(page.getByLabel('Scan atau cari produk')).toHaveValue('P0000');
    });

    test('shows the no-result text and the failure messages of the records group', async ({ context, page }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/dashboard');
        await expect(trigger(page)).toBeVisible();
        await openPalette(page);

        await typeQuery(page, 'zzqqxx');
        await expect(palette(page).getByText('Tidak ada hasil untuk "zzqqxx"')).toBeVisible();

        // E429 states the wait; any other failure says to try again.
        await page.route('**/search?q=*', async (route) => {
            const q = new URL(route.request().url()).searchParams.get('q');
            if (q === 'tunggu') {
                await route.fulfill({
                    status: 429,
                    contentType: 'application/json',
                    headers: { 'Retry-After': '12' },
                    body: JSON.stringify({
                        error: { code: 'RATE_LIMITED', message: 'Terlalu banyak percobaan. Coba lagi dalam 12 detik.' },
                    }),
                });
            } else if (q === 'rusak') {
                await route.fulfill({ status: 500, contentType: 'application/json', body: '{}' });
            } else {
                await route.continue();
            }
        });
        await typeQuery(page, 'tunggu');
        await expect(palette(page).getByRole('alert')).toHaveText(
            'Terlalu banyak percobaan. Coba lagi dalam 12 detik.',
        );
        await typeQuery(page, 'rusak');
        await expect(palette(page).getByRole('alert')).toHaveText('Pencarian gagal. Coba lagi.');
    });

    test('nothing in the palette commits: actions only open pages and no write request is sent', async ({
        context,
        page,
    }, info) => {
        await as(context, 'admin1', info.project.name);
        await page.goto('/dashboard');
        await expect(trigger(page)).toBeVisible();

        const writes: string[] = [];
        page.on('request', (r) => {
            if (!['GET', 'HEAD', 'OPTIONS'].includes(r.method())) writes.push(`${r.method()} ${r.url()}`);
        });
        await openPalette(page);
        // The actions of Admin Operasional, and not the Owner's Tambah pengguna.
        for (const label of ['Tambah produk', 'Terima barang baru', 'Mulai hitung stok', 'Cetak ulang struk']) {
            await expect(option(page, label)).toBeVisible();
        }
        await expect(option(page, 'Tambah pengguna')).toHaveCount(0);
        await expect(palette(page).locator('[role="option"]:not([data-action^="CMDK-"])')).toHaveCount(0);

        await typeQuery(page, 'Tambah produk');
        await option(page, 'Tambah produk').click();
        await page.waitForURL(/\/products\/create$/);
        await expect(palette(page)).toBeHidden();
        expect(writes).toEqual([]);
    });
});
