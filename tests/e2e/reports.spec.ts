import { type Browser, type BrowserContext, expect, type Locator, type Page, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

import { DEMO_PASSWORD, expectAccessible, expectNoDeadControls, expectPhoneLayout, login, ROLES } from './helpers';

/*
 * VS9 E2E-RPT-01 (owner: executive Beranda W-12 and Laporan W-13) and E2E-OPS-01 (Admin Operasional:
 * operational Beranda W-12A). The suite shares one database with the other specs, so every check relates
 * two screens of the same run (Beranda against Laporan, a queue against its list) and never assumes absolute
 * totals. Today's activity is created through the real commit routes (sales, a void, a shift closed 5.000
 * short) by owner1, whose shift no other spec uses. The print and CSV controls of Laporan (RPT-PRINT, RPT-EXPORT, P2) are covered in the Laporan test.
 */

const authFile = (role: string, project: string) => `test-results/.auth/reports-${role}-${project}.json`;
const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

test.describe.configure({ mode: 'serial' });

const int = (text: string | null) => Number((text ?? '').replace(/[^\d-]/g, ''));
const uuid = () => crypto.randomUUID();

/** The Inertia page object of the page that was just loaded with goto. */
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

type PosProps = {
    shift: { id: number } | null;
    paymentMethods: { id: number; name: string; kind: string }[];
};

/**
 * Today's activity for the owner's shift: three sales (cash, QRIS, cash), one of them voided, then the shift
 * is counted 5.000 short and closed; a fresh shift stays open so Shift berjalan has a row.
 */
async function seedActivity(page: Page): Promise<void> {
    await page.goto('/pos');
    const pos = await pageProps<PosProps>(page);
    const cash = pos.paymentMethods.find((m) => m.kind === 'cash')!;
    const qris = pos.paymentMethods.find((m) => m.name === 'QRIS')!;
    if (!pos.shift) await commit(page, '/shifts', { opening_float: 100_000, client_uuid: uuid() });

    const catalog = (await (await page.request.get('/catalog')).json()) as {
        products: { id: number; code: string; price: number }[];
    };
    const product = (code: string) => catalog.products.find((p) => p.code === code)!;
    const sale = async (lines: [string, number][], method: { id: number }, amount: number, cashSale: boolean) =>
        (
            await commit(page, '/pos/checkout', {
                client_uuid: uuid(),
                lines: lines.map(([code, qty]) => ({
                    product_id: product(code).id,
                    qty_milli: qty * 1000,
                    expected_price: product(code).price,
                })),
                payments: [
                    cashSale
                        ? { payment_method_id: method.id, tendered: amount }
                        : { payment_method_id: method.id, amount },
                ],
            })
        ).number as string;

    await sale([['P000003', 2]], cash, 10_000, true); // 9.000 cash
    await sale([['P000001', 1]], qris, 52_000, false); // 52.000 QRIS
    const mistaken = await sale([['P000004', 1]], cash, 3_000, true);
    await commit(page, `/sales/${mistaken}/void`, { client_uuid: uuid(), reason: 'salah_input' });

    await page.goto('/pos');
    const open = (await pageProps<PosProps>(page)).shift!;
    // Kas masuk/keluar (KASIR-GAP-005): one movement each way, the second with a note.
    const move = (direction: 'in' | 'out', amount: number, reason: string, note: string | null) =>
        commit(page, `/shifts/${open.id}/cash-movements`, { client_uuid: uuid(), direction, amount, reason, note });
    await move('in', 20_000, 'tambah_modal', null);
    await move('out', 15_000, 'lainnya', 'Beli galon');
    await countShift(page, open.id, -5_000);
    await commit(page, `/shifts/${open.id}/close`, { client_uuid: uuid(), note: 'Uang di laci kurang' });
    await commit(page, '/shifts', { opening_float: 50_000, client_uuid: uuid() });
}

/**
 * What the payment breakdown of the page must add up to: net sales, or, while shifts are still to be counted
 * (earlier specs leave some open), the sum the server gives, with the note that names how many are left out (BR-09).
 */
async function countedPayments(page: Page, net: number): Promise<number> {
    // Fetched again: after a visit inside the app the document still holds the data of its first page.
    const html = await (await page.request.get(page.url())).text();
    const raw = /<script[^>]*data-page="app"[^>]*>([\s\S]*?)<\/script>/.exec(html)![1];
    const { mix, report } = (
        JSON.parse(raw) as {
            props: {
                mix?: { uncounted: number; payments: { amount: number }[] };
                report?: { uncounted: number; total: number };
            };
        }
    ).props;
    const uncounted = mix?.uncounted ?? report!.uncounted;
    const note = page.getByText(`Belum termasuk ${uncounted} shift yang belum dihitung.`);
    if (uncounted === 0) {
        await expect(page.getByText(/^Belum termasuk \d+ shift/)).toHaveCount(0);
        return net;
    }
    await expect(note).toBeVisible();
    const total = mix ? mix.payments.reduce((sum, m) => sum + m.amount, 0) : report!.total;
    expect(total).toBeLessThanOrEqual(net);
    return total;
}

/** The blind count: a first count reveals the expected cash, then the shift is recounted `offset` away from it. */
async function countShift(page: Page, id: number, offset: number): Promise<void> {
    const probe = await commit(page, `/shifts/${id}/count`, { client_uuid: uuid(), counted_cash: 0 });
    await commit(page, `/shifts/${id}/count`, {
        client_uuid: uuid(),
        counted_cash: (probe.expected_cash as number) + offset,
    });
}

/** Closes what seedActivity left open so later specs start from the state they expect. */
async function closeLeftoverShift(page: Page): Promise<void> {
    await page.goto('/pos');
    const shift = (await pageProps<PosProps>(page)).shift;
    if (!shift) return;
    await countShift(page, shift.id, 0);
    await commit(page, `/shifts/${shift.id}/close`, { client_uuid: uuid() });
}

const landing: Record<string, string> = {};

async function saveState(
    browser: Browser,
    role: keyof typeof ROLES,
    project: string,
    baseURL: string | undefined,
    work?: (page: Page) => Promise<void>,
) {
    mkdirSync('test-results/.auth', { recursive: true });
    const context = await browser.newContext({ baseURL, locale: 'id-ID' });
    const page = await context.newPage();
    await login(page, ROLES[role], DEMO_PASSWORD);
    // UXD-01: the page a fresh sign-in lands on is the role's start page.
    landing[`${role}-${project}`] = new URL(page.url()).pathname;
    await work?.(page);
    await context.storageState({ path: authFile(role, project) });
    await context.close();
}

async function useRole(context: BrowserContext, role: string, project: string) {
    const state = JSON.parse(readFileSync(authFile(role, project), 'utf8')) as {
        cookies: Parameters<typeof context.addCookies>[0];
    };
    await context.addCookies(state.cookies);
}

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

/** The page is at `path` with these query parameters, whatever their order. */
async function expectUrl(page: Page, path: string, params: Record<string, string>): Promise<void> {
    await expect.poll(() => new URL(page.url()).pathname).toBe(path);
    for (const [key, value] of Object.entries(params)) {
        await expect.poll(() => new URL(page.url()).searchParams.get(key)).toBe(value);
    }
}

/** A link goes to `path` with these query parameters, whatever their order. */
async function expectHref(link: Locator, path: string, params: Record<string, string>): Promise<void> {
    const url = new URL((await link.getAttribute('href'))!, 'http://app.test');
    expect(url.pathname).toBe(path);
    for (const [key, value] of Object.entries(params)) expect(url.searchParams.get(key)).toBe(value);
}

/** Opens a Laporan tab from the tab row and waits until the server rendered it. */
async function openTab(page: Page, tabs: Locator, name: string, key: string): Promise<void> {
    await tabs.getByRole('link', { name, exact: true }).click();
    await expect(page.getByTestId('report-body')).toHaveAttribute('data-tab', key);
}

const yesterday = () =>
    new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date(Date.now() - 86_400_000));
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta' }).format(new Date());
const figure = (page: Page, id: string) => page.getByTestId(id);
const dash = (page: Page) => page.locator('main');

async function kpi(page: Page, id: 'net' | 'count' | 'average' | 'cash'): Promise<number> {
    return int(await figure(page, `kpi-${id}-value`).textContent());
}

/** The visible rows of a list or table (the table from 768 px, the list below). */
const rowsOf = (scope: Locator) => scope.locator('tbody tr:visible, ul[aria-label]:visible > li');

test.describe('E2E-RPT-01 Beranda eksekutif dan Laporan', () => {
    test.beforeAll(async ({ browser }, info) => {
        await saveState(browser, 'owner', info.project.name, info.project.use.baseURL, seedActivity);
    });
    test.afterAll(async ({ browser }, info) => {
        const context = await browser.newContext({
            baseURL: info.project.use.baseURL,
            locale: 'id-ID',
            storageState: authFile('owner', info.project.name),
        });
        await closeLeftoverShift(await context.newPage());
        await context.close();
    });
    test.beforeEach(async ({ context }, info) => useRole(context, 'owner', info.project.name));

    test('start page, KPI strip and navigation; every KPI opens its page with the same figure', async ({
        page,
    }, info) => {
        const project = info.project.name;
        // The start page after sign-in is the executive Beranda (UXD-01).
        expect(landing[`owner-${project}`]).toBe('/dashboard');

        await page.goto('/dashboard');
        await expect(page).toHaveTitle('Beranda · Kasir Latansa');
        await expect(page.getByRole('heading', { level: 1, name: 'Beranda' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Hari ini' })).toHaveAttribute('aria-current', 'true');
        await expect(figure(page, 'kpi-strip')).toBeVisible();
        for (const label of ['Penjualan bersih', 'Transaksi', 'Rata-rata per transaksi', 'Selisih kas'])
            await expect(figure(page, 'kpi-strip').getByText(label, { exact: true })).toBeVisible();
        // No sales yesterday in the demo data: the comparison says so instead of inventing one (BR-30).
        await expect(figure(page, 'kpi-net')).toContainText(/vs kemarin|Belum ada pembanding/);

        const net = await kpi(page, 'net');
        const count = await kpi(page, 'count');
        const average = await kpi(page, 'average');
        const cash = await kpi(page, 'cash');
        expect(count).toBeGreaterThanOrEqual(2);
        expect(net).toBeGreaterThan(0);
        expect(cash).toBeLessThanOrEqual(-5_000); // the shift counted 5.000 short

        // Penjualan bersih and Rata-rata open the summary of the same period with the same figures (BR-30).
        await figure(page, 'kpi-net').getByRole('link').click();
        await expectUrl(page, '/reports', { tab: 'summary', from: today(), to: today() });
        expect(int(await figure(page, 'fig-net').locator('dd').textContent())).toBe(net);
        expect(int(await figure(page, 'fig-transactions').locator('dd').textContent())).toBe(count);
        expect(int(await figure(page, 'fig-average').locator('dd').textContent())).toBe(average);
        await page.goBack();
        await figure(page, 'kpi-average').getByRole('link').click();
        await expect(page).toHaveURL(/tab=summary/);
        await page.goBack();

        // Transaksi opens the sales list (the page itself is built with VS7): same period, completed sales only.
        const countLink = figure(page, 'kpi-count').getByRole('link');
        await expectHref(countLink, '/sales', { from: today(), to: today(), status: 'COMPLETED' });

        // Selisih kas opens the closed shifts of the period; their differences add up to the figure (BR-09).
        await figure(page, 'kpi-cash').getByRole('link').click();
        await expectUrl(page, '/shifts', { status: 'CLOSED', from: today(), to: today() });
        await expect(dash(page).locator('ul[aria-label]:visible > li, tbody tr:visible').first()).toBeVisible();
        const rows = (await dash(page).locator('tbody tr:visible, ul[aria-label]:visible > li').allTextContents()).join(
            ' ',
        );
        const differences = [...rows.matchAll(/(Kurang|Lebih)\sRp\s(\d{1,3}(?:\.\d{3})*)/g)].map(
            (m) => (m[1] === 'Kurang' ? -1 : 1) * int(m[2]),
        );
        expect(differences.reduce((a, b) => a + b, 0)).toBe(cash);
        await page.goBack();

        // Navigation: Beranda and Laporan with a sub-item per tab, Beranda marked current.
        if (project === 'phone') {
            const bottom = page.locator('[data-bottom-nav]');
            await expect(bottom.getByRole('link', { name: 'Beranda' })).toHaveAttribute('aria-current', 'page');
            await expect(bottom.getByRole('link', { name: 'Laporan' })).toBeVisible();
        } else {
            const menu = page.getByRole('navigation', { name: 'Menu' });
            await expect(menu.getByRole('link', { name: 'Beranda' })).toHaveAttribute('aria-current', 'page');
            await menu.getByRole('button', { name: 'Laporan' }).click();
            for (const tab of [
                'Ringkasan',
                'Produk',
                'Pembayaran',
                'Kasir & shift',
                'Kas masuk/keluar',
                'Retur & batal',
                'Stok',
                'Laba kotor',
            ])
                await expect(
                    menu
                        .getByRole('link', { name: tab, exact: true })
                        .and(page.locator('[data-action="SHELL-NAV-SUB"]'))
                        .first(),
                ).toBeVisible();
        }
        await checkScreen(page, 'beranda-eksekutif', project);
    });

    test('trend chart: tooltip, table alternative, hatched running hour; periods and loading', async ({
        page,
    }, info) => {
        const project = info.project.name;
        await page.goto('/dashboard');
        const net = await kpi(page, 'net');
        const chart = figure(page, 'trend-chart');
        await expect(chart).toBeVisible();
        await expect(chart.getByText('Jam berjalan, belum final')).toBeVisible();
        await expect(figure(page, 'trend-peak')).toHaveText(/Rp/);

        // Table alternative: 24 hours, today's hourly net adds up to the KPI (no future hours).
        const table = figure(page, 'trend-table');
        await expect(table.locator('tbody tr')).toHaveCount(24);
        const cells = await table.locator('tbody tr td:nth-child(2)').allTextContents();
        expect(cells.filter((c) => /Rp/.test(c)).reduce((sum, c) => sum + int(c), 0)).toBe(net);

        // Tooltip by keyboard (also on touch devices) and by pointer on desktop.
        const plot = chart.getByRole('group', { name: /Grafik penjualan bersih per jam/ });
        await plot.focus();
        await page.keyboard.press('End');
        const tip = figure(page, 'trend-tooltip');
        await expect(tip).toContainText('Pukul 23:00');
        await expect(tip).toContainText('Kemarin');
        await page.keyboard.press('Home');
        await expect(tip).toContainText('Pukul 00:00');
        await page.keyboard.press('Escape');
        await expect(tip).toHaveCount(0);
        if (project === 'desktop') {
            const box = (await plot.boundingBox())!;
            await page.mouse.move(box.x + box.width * 0.5, box.y + box.height / 2);
            await expect(tip).toContainText(/Pukul 1[12]:00/);
            await page.mouse.move(0, 0);
            await expect(tip).toHaveCount(0);
        }
        await checkScreen(page, 'beranda-tren', project);

        // Presets: 7 hari and 30 hari change the figures, the trend (per day) and the URL.
        await page.getByRole('link', { name: '7 hari', exact: true }).click();
        await expect(page).toHaveURL(/period=7d/);
        await expect(page.getByRole('link', { name: '7 hari', exact: true })).toHaveAttribute('aria-current', 'true');
        await expect(table.locator('tbody tr')).toHaveCount(7);
        await expect(page.getByText('Hari berjalan, belum final').first()).toBeVisible();
        const week = await kpi(page, 'net');
        expect(week).toBeGreaterThanOrEqual(net);
        await figure(page, 'kpi-net').getByRole('link').click();
        await expect.poll(() => new URL(page.url()).pathname).toBe('/reports');
        const from7 = new URL(page.url()).searchParams.get('from')!;
        expect(from7 <= today()).toBe(true);
        expect(int(await figure(page, 'fig-net').locator('dd').textContent())).toBe(week);
        await page.goBack();
        await page.getByRole('link', { name: '30 hari', exact: true }).click();
        await expect(table.locator('tbody tr')).toHaveCount(30);

        // Loading: the skeleton shows only after 300 ms of waiting, then the figures replace it.
        await page.route('**/dashboard*', async (route) => {
            if (route.request().headers()['x-inertia']) await new Promise((r) => setTimeout(r, 900));
            await route.continue();
        });
        await page.getByRole('link', { name: 'Hari ini', exact: true }).click();
        await expect(figure(page, 'home-skeleton')).toBeVisible();
        await expect(figure(page, 'kpi-strip')).toBeVisible();
        await expect(figure(page, 'home-skeleton')).toHaveCount(0);
        await page.unroute('**/dashboard*');
    });

    test('empty period says so and offers 7 hari terakhir', async ({ page }, info) => {
        // The demo data always has sales today, so the empty state is shown by zeroing the server payload of one visit.
        await page.route('**/dashboard', async (route) => {
            const res = await route.fetch();
            if (!route.request().headers()['x-inertia'] && res.headers()['content-type']?.includes('text/html')) {
                const html = (await res.text()).replace(
                    /("summary":\{)[^}]*\}/,
                    '$1"gross":0,"discount":0,"returns":0,"net":0,"transactions":0,"average":0,"voided":0,"voidedTotal":0}',
                );
                await route.fulfill({ response: res, body: html });
            } else await route.fulfill({ response: res });
        });
        await page.goto('/dashboard');
        await page.unroute('**/dashboard');
        await expect(figure(page, 'home-empty')).toContainText('Belum ada penjualan hari ini.');
        await expect(figure(page, 'trend-chart')).toHaveCount(0);
        await figure(page, 'home-empty').getByRole('link', { name: 'Lihat 7 hari terakhir' }).click();
        await expect(page).toHaveURL(/period=7d/);
        await page.screenshot(shot('beranda-kosong', info.project.name));
    });

    test('attention items, mix, best sellers, shifts and latest sales open matching pages', async ({ page }, info) => {
        const project = info.project.name;
        await page.goto('/dashboard');
        const items = figure(page, 'attention').getByTestId('queue-item');
        const ids = await items.evaluateAll((els) =>
            els.map((e) => `${e.getAttribute('data-id')}:${e.getAttribute('data-count')}`),
        );
        // Most serious first: cash difference, negative stock, voids, low stock, counts, no price (HOME-ATTN-*).
        expect(ids.some((i) => i.startsWith('HOME-ATTN-CASH'))).toBe(true);
        expect(ids.some((i) => i.startsWith('HOME-ATTN-VOIDS'))).toBe(true);
        expect(ids.some((i) => i.startsWith('HOME-ATTN-LOW'))).toBe(true);
        expect(ids.some((i) => i.startsWith('HOME-ATTN-UNPRICED'))).toBe(true);
        expect(ids.findIndex((i) => i.startsWith('HOME-ATTN-CASH'))).toBeLessThan(
            ids.findIndex((i) => i.startsWith('HOME-ATTN-LOW')),
        );
        await expect(figure(page, 'attention').getByRole('heading', { level: 2 })).toContainText(`${ids.length} hal`);

        const count = (id: string) => Number(ids.find((i) => i.startsWith(id))!.split(':')[1]);
        const item = (id: string) => figure(page, 'attention').locator(`[data-id="${id}"] a`);

        // Backup warnings (HOME-ATTN-BACKUP, KASIR-GAP-001): first when present, and Backup & Pemulihan shows as many.
        const backupWarnings = page.getByRole('list', { name: 'Peringatan backup' }).getByRole('listitem');
        if (ids.some((i) => i.startsWith('HOME-ATTN-BACKUP'))) {
            expect(ids[0]).toMatch(/^HOME-ATTN-BACKUP:/);
            await expect(item('HOME-ATTN-BACKUP')).toContainText(`${count('HOME-ATTN-BACKUP')} peringatan backup`);
            await item('HOME-ATTN-BACKUP').click();
            await expect(page).toHaveURL(/\/admin\/backup$/);
            await expect(backupWarnings).toHaveCount(count('HOME-ATTN-BACKUP'));
            await page.goBack();
        } else {
            await page.goto('/admin/backup');
            await expect(page.getByRole('region', { name: 'Status backup' })).toBeVisible();
            await expect(backupWarnings).toHaveCount(0);
            await page.goBack();
        }

        // Voids: the report lists as many cancelled sales as the item says.
        await expect(item('HOME-ATTN-VOIDS')).toContainText(`${count('HOME-ATTN-VOIDS')} transaksi dibatalkan`);
        await item('HOME-ATTN-VOIDS').click();
        await expect(page).toHaveURL(/tab=returns/);
        await expect(page.getByRole('region', { name: 'Transaksi dibatalkan' }).getByRole('heading')).toContainText(
            String(count('HOME-ATTN-VOIDS')),
        );
        await page.goBack();

        // Cash difference: one shift opens it, several open the shift list of the period.
        await expect(item('HOME-ATTN-CASH')).toContainText(`Selisih kas di ${count('HOME-ATTN-CASH')} shift`);
        await item('HOME-ATTN-CASH').click();
        await expect(page).toHaveURL(count('HOME-ATTN-CASH') === 1 ? /\/shifts\/\d+$/ : /\/shifts\?.*status=CLOSED/);
        await page.goBack();

        // Low stock: the Menipis count of the stock list equals n (the list itself is VS4).
        await expect(item('HOME-ATTN-LOW')).toContainText(`${count('HOME-ATTN-LOW')} produk stok menipis`);
        await item('HOME-ATTN-LOW').click();
        await expect(page).toHaveURL(/\/stock\?filter=low/);
        await expect(
            page
                .getByRole('button', { name: /^Menipis/ })
                .or(page.getByRole('link', { name: /^Menipis/ }))
                .first(),
        ).toContainText(String(count('HOME-ATTN-LOW')));
        await page.goBack();

        // Products without a selling price: the product list total equals n.
        await item('HOME-ATTN-UNPRICED').click();
        await expect(page).toHaveURL(/\/products\?.*noprice=1/);
        await expect(page.getByText(new RegExp(`\\b${count('HOME-ATTN-UNPRICED')} produk\\b`)).first()).toBeVisible();
        await page.goBack();

        // Komposisi: the categories add up to Penjualan bersih; the methods too, once every shift is counted (BR-09).
        const net = await kpi(page, 'net');
        const mix = figure(page, 'mix');
        for (const [tab, name, report] of [
            ['Metode bayar', 'Rincian per metode', 'payments'],
            ['Kategori', 'Rincian per produk', 'products'],
        ] as const) {
            await mix.getByRole('button', { name: tab }).click();
            await expect(mix.getByRole('button', { name: tab })).toHaveAttribute('aria-pressed', 'true');
            const amounts = (await mix.getByTestId('mix-amount').allTextContents()).map(int);
            const total = report === 'payments' ? await countedPayments(page, net) : net;
            expect(amounts.reduce((a, b) => a + b, 0)).toBe(total);
            expect(int(await mix.getByTestId('mix-total').textContent())).toBe(total);
            await mix.getByRole('link', { name }).click();
            await expect(page).toHaveURL(new RegExp(`tab=${report}`));
            const reportTotal =
                report === 'payments'
                    ? page.getByTestId('mix-total').first()
                    : page.getByTestId('report-total').first();
            expect(int(await reportTotal.textContent())).toBe(total);
            await page.goBack();
        }

        // Produk terlaris: five at most, in the order of the products report; a row opens the product.
        const top = figure(page, 'top').getByTestId('top-row');
        await expect(top.first()).toBeVisible(); // count() does not wait for the page left by goBack
        expect(await top.count()).toBeLessThanOrEqual(5);
        const firstName = (await top.first().locator('.font-medium').first().textContent())!.trim();
        await figure(page, 'top').getByRole('link', { name: 'Laporan' }).click();
        await expect(page).toHaveURL(/tab=products/);
        await expect(rowsOf(page.getByRole('region', { name: 'Produk terlaris' })).first()).toContainText(firstName);
        await page.goBack();
        await top.first().getByRole('link').click();
        await expect(page).toHaveURL(/\/products\/\d+\/edit/);
        await page.goBack();

        // Shift berjalan: the Owner's own open shift keeps its expected cash hidden until it is counted (BR-09).
        const own = figure(page, 'open-shifts').getByRole('listitem').filter({ hasText: 'Rina Pemilik' });
        await expect(own.getByTestId('shift-expected')).toContainText('setelah kas shift ini dihitung');
        await expect(own).not.toContainText(/Kas seharusnya Rp/);
        await own.getByRole('link').click();
        await expect(page).toHaveURL(/\/shifts\/\d+$/);
        await expect(page.getByTestId('expected-cash')).toHaveCount(0);
        await page.goBack();

        // Transaksi terakhir: at most five numbered rows; each number opens its sale (the page is VS7).
        const recent = figure(page, 'recent');
        const links = recent.locator('a[data-action="HOME-RECENT-OPEN"]');
        await expect(links.first()).toBeAttached();
        expect(await links.count()).toBeGreaterThan(0);
        expect(await links.count()).toBeLessThanOrEqual(10); // table and list variants
        await expect(links.first()).toHaveAttribute('href', /\/sales\/LTS1-\d{6}-\d{4}$/);
        await expectHref(recent.getByRole('link', { name: 'Penjualan' }), '/sales', { from: today(), to: today() });

        // HPP and laba kotor: the Owner's block equals the Laba kotor report; missing costs are flagged, not guessed.
        const costing = figure(page, 'costing');
        await expect(costing).toBeVisible();
        const cost = int(await figure(page, 'costing-cost').textContent());
        const profit = int(await figure(page, 'costing-profit').textContent());
        expect(profit).toBe(net - cost);
        await page.goto(`/reports?tab=profit&from=${today()}&to=${today()}`);
        expect(int(await figure(page, 'fig-cost').locator('dd').textContent())).toBe(cost);
        expect(int(await figure(page, 'fig-profit').locator('dd').textContent())).toBe(profit);
        await checkScreen(page, 'laporan-laba', project);
    });

    test('Laporan: periods, validation, every tab with its totals and drill-downs', async ({ page }, info) => {
        const project = info.project.name;
        await page.goto('/reports');
        await expect(page).toHaveTitle('Laporan · Kasir Latansa');
        const tabs = page.getByRole('navigation', { name: 'Tab laporan' });
        await expect(tabs.getByRole('link')).toHaveText([
            'Ringkasan',
            'Produk',
            'Pembayaran',
            'Kasir & shift',
            'Kas masuk/keluar',
            'Retur & batal',
            'Stok',
            'Laba kotor',
        ]);
        await expect(page.getByLabel('Periode', { exact: true })).toHaveValue('today');
        await expect(page.getByRole('link', { name: 'Unduh CSV' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Cetak', exact: true })).toBeVisible();

        // Ringkasan: the figures of BR-30, the per-day table and its total (= Penjualan bersih).
        const net = int(await figure(page, 'fig-net').locator('dd').textContent());
        const gross = int(await figure(page, 'fig-gross').locator('dd').textContent());
        const discount = int(await figure(page, 'fig-discount').locator('dd').textContent());
        const returns = int(await figure(page, 'fig-returns').locator('dd').textContent());
        expect(gross - discount - returns).toBe(net);
        expect(int(await page.getByTestId('report-total').textContent())).toBe(net);
        const dayLink = page.locator('a[data-action="RPT-DRILL"]').first();
        await expectHref(dayLink, '/sales', { from: today(), to: today() });
        await expect(page.getByTestId('voided-note')).toContainText('transaksi dibatalkan');
        await checkScreen(page, 'laporan-ringkasan', project);

        // Unduh CSV (RPT-EXPORT): the file of the screen's tab and period, UTF-8 with BOM, ';' separated, same net sales.
        const [download] = await Promise.all([
            page.waitForEvent('download'),
            page.getByRole('link', { name: 'Unduh CSV' }).click(),
        ]);
        expect(download.suggestedFilename()).toBe(`laporan-summary-${today()}_${today()}.csv`);
        const csv = readFileSync((await download.path())!);
        expect([...csv.subarray(0, 3)]).toEqual([0xef, 0xbb, 0xbf]);
        const lines = csv.subarray(3).toString('utf8').split('\r\n');
        expect(lines[1]).toBe(`Periode;${today()};${today()}`);
        expect(lines).toContain(`Penjualan bersih (Rp);${net}`);
        expect(lines).toContain(`Total;${net}`);

        // Cetak (RPT-PRINT): calls the browser print; the print stylesheet keeps the report and drops the chrome.
        await page.evaluate(() => {
            (window as unknown as { printed: number }).printed = 0;
            window.print = () => {
                (window as unknown as { printed: number }).printed++;
            };
        });
        await page.getByRole('button', { name: 'Cetak', exact: true }).click();
        expect(await page.evaluate(() => (window as unknown as { printed: number }).printed)).toBe(1);
        await page.emulateMedia({ media: 'print' });
        await expect(page.getByTestId('report-body')).toBeVisible();
        await expect(page.getByRole('navigation', { name: 'Tab laporan' })).toBeHidden();
        await expect(page.getByRole('link', { name: 'Unduh CSV' })).toBeHidden();
        await expect(page.getByLabel('Periode', { exact: true })).toBeHidden();
        await expect(page.locator('aside')).toBeHidden();
        await page.emulateMedia({ media: 'screen' });

        // Produk: rows add up to the total; the categories add up to it as well.
        await openTab(page, tabs, 'Produk', 'products');
        await expect(page).toHaveURL(/tab=products/);
        const products = page.getByRole('region', { name: 'Produk terlaris' });
        if (project === 'desktop') {
            const lines = (await products.locator('tbody tr td:nth-child(4)').allTextContents()).map(int);
            expect(lines.reduce((a, b) => a + b, 0)).toBe(net);
        }
        expect(int(await products.getByTestId('report-total').textContent())).toBe(net);
        const cats = (await page.getByTestId('category-rows').getByTestId('mix-amount').allTextContents()).map(int);
        expect(cats.reduce((a, b) => a + b, 0)).toBe(net);
        await page.screenshot(shot('laporan-produk', project));

        // Pembayaran: the methods add up to Penjualan bersih, less the shifts not counted yet, which a note names (BR-09).
        await openTab(page, tabs, 'Pembayaran', 'payments');
        const methods = (await page.getByTestId('payment-rows').getByTestId('mix-amount').allTextContents()).map(int);
        const counted = await countedPayments(page, net);
        expect(methods.reduce((a, b) => a + b, 0)).toBe(counted);
        expect(int(await page.getByTestId('mix-total').first().textContent())).toBe(counted);
        await expect(page.getByTestId('payment-rows')).toContainText('QRIS');
        const paymentsCsv = await page.request.get(
            (await page.getByRole('link', { name: 'Unduh CSV' }).getAttribute('href'))!,
        );
        expect((await paymentsCsv.text()).split('\r\n')).toContain(`Total;;${counted}`);

        // Kasir & shift: the shifts of the period; an OPEN shift hides sales & expectedCash (KASIR-F17-103), and a row opens the shift.
        await openTab(page, tabs, 'Kasir & shift', 'shifts');
        await expect(page.getByTestId('report-total')).toContainText('transaksi');
        await expect(page.locator('span:visible', { hasText: 'Kurang Rp 5.000' }).first()).toBeVisible();
        const ownOpenRow = dash(page)
            .locator('tbody tr:visible, ul[aria-label="Kasir dan shift"]:visible > li')
            .filter({ hasText: 'Rina Pemilik' })
            .filter({ hasText: 'Berjalan' })
            .first();
        await expect(ownOpenRow).toBeVisible();
        await expect(ownOpenRow).toContainText('—');
        await expect(ownOpenRow).not.toContainText('Rp');
        await page.locator('a[data-action="RPT-DRILL"]:visible').first().click();
        await expect(page).toHaveURL(/\/shifts\/\d+$/);
        await page.goBack();

        // Kas masuk/keluar (KASIR-GAP-005): Σ per reason, the notes listed, the CSV totals equal the screen; a row opens the shift.
        await openTab(page, tabs, 'Kas masuk/keluar', 'cash');
        const cashIn = int(await page.getByTestId('fig-cash-in').textContent());
        const cashOut = int(await page.getByTestId('fig-cash-out').textContent());
        expect(cashIn).toBeGreaterThanOrEqual(20_000);
        expect(cashOut).toBeGreaterThanOrEqual(15_000);
        await expect(page.getByRole('region', { name: 'Per alasan' })).toContainText('Tambah modal');
        await expect(page.getByRole('region', { name: 'Daftar catatan' })).toContainText('Beli galon');
        const cashCsv = await page.request.get(
            (await page.getByRole('link', { name: 'Unduh CSV' }).getAttribute('href'))!,
        );
        const cashLines = (await cashCsv.text()).split('\r\n');
        expect(cashLines).toContain(`Total kas masuk;;;${cashIn}`);
        expect(cashLines).toContain(`Total kas keluar;;;${cashOut}`);
        await page.screenshot(shot('laporan-kas', project));
        await page.locator('a[data-action="RPT-DRILL"]:visible').first().click();
        await expect(page).toHaveURL(/\/shifts\/\d+$/);
        await page.goBack();

        // Retur & batal: the cancelled sale is listed and not counted (BR-10, BR-30).
        await openTab(page, tabs, 'Retur & batal', 'returns');
        await expect(page.getByRole('region', { name: 'Transaksi dibatalkan' })).toContainText('Salah input');

        // Stok: low products are marked; a row opens the stock card; stock value only with costing.
        await openTab(page, tabs, 'Stok', 'stock');
        await expect(page.getByTestId('fig-low')).toContainText('produk');
        await expect(page.getByTestId('fig-value')).toContainText('Rp');
        await expect(page.locator('span:visible', { hasText: /menipis/i }).first()).toBeVisible();
        await page.locator('a[data-action="RPT-DRILL"]:visible').first().click();
        await expect(page).toHaveURL(/\/stock\/items\/\d+/);
        await page.goBack();

        // Laba kotor: HPP and profit; products without cost are flagged, never estimated.
        await openTab(page, tabs, 'Laba kotor', 'profit');
        await expect(page.getByTestId('fig-profit')).toContainText('Rp');
        await page.screenshot(shot('laporan-laba', project));

        // Period: presets, a custom range and its limits (RC-02).
        const preset = page.getByLabel('Periode', { exact: true });
        await openTab(page, tabs, 'Ringkasan', 'summary');
        await preset.selectOption('yesterday');
        await expectUrl(page, '/reports', { from: yesterday(), to: yesterday() });
        await preset.selectOption('month');
        await expectUrl(page, '/reports', { from: `${today().slice(0, 8)}01` });
        await expect(preset).toHaveValue('month');
        await expect(page.getByTestId('fig-net')).toBeVisible();
        await preset.selectOption('custom');
        const from = page.getByLabel('Dari tanggal');
        const to = page.getByLabel('Sampai tanggal');
        await expect(from).toBeVisible();
        await to.fill('2026-01-01');
        await from.fill('2027-01-01');
        await expect(page.getByRole('alert')).toContainText('Tanggal akhir sebelum tanggal awal.');
        await from.fill('2025-01-01');
        await to.fill('2026-12-31');
        await expect(page.getByRole('alert')).toContainText('Rentang tanggal paling lama 366 hari.');
        // A period before any demo data is empty, whatever the time of day the suite runs at.
        await to.fill('2025-01-31');
        await expectUrl(page, '/reports', { from: '2025-01-01', to: '2025-01-31' });
        await expect(page.getByText('Belum ada data pada periode ini.')).toBeVisible();
        await from.fill('2026-12-01');
        await to.fill('2026-12-05');
        await expectUrl(page, '/reports', { from: '2026-12-01', to: '2026-12-05' });
        await expect(page.getByRole('alert')).toHaveCount(0);
        await checkScreen(page, 'laporan-periode', project);
    });
});

test.describe('E2E-OPS-01 Beranda operasional', () => {
    test.beforeAll(async ({ browser }, info) => {
        await saveState(browser, 'admin', info.project.name, info.project.use.baseURL);
    });
    test.beforeEach(async ({ context }, info) => useRole(context, 'admin', info.project.name));

    test("start page leads with the day's work; each queue count equals its list; no sales analytics", async ({
        page,
    }, info) => {
        const project = info.project.name;
        expect(landing[`admin-${project}`]).toBe('/dashboard');

        await page.goto('/dashboard');
        await expect(page.getByRole('heading', { level: 1, name: 'Beranda' })).toBeVisible();
        // Never the Owner's KPI strip, trend chart or sales mix (COMMON-STANDARD §5.4), and no period toolbar.
        for (const id of ['kpi-strip', 'trend-chart', 'mix', 'costing', 'top'])
            await expect(figure(page, id)).toHaveCount(0);
        await expect(page.getByText(/Penjualan bersih|Laba kotor|HPP/)).toHaveCount(0);
        await expect(page.getByRole('group', { name: 'Periode' })).toHaveCount(0);

        const queues = figure(page, 'queues');
        const items = queues.getByTestId('queue-item');
        const found = await items.evaluateAll((els) =>
            els.map((e) => ({ id: e.getAttribute('data-id')!, n: Number(e.getAttribute('data-count')) })),
        );
        expect(found.length).toBeGreaterThan(0);
        // An empty queue is left out: every queue shown has a count of at least one.
        expect(found.every((q) => q.n >= 1)).toBe(true);
        await expect(queues.getByRole('heading', { level: 2 })).toContainText(`${found.length} hal`);
        await expect(queues.getByTestId('all-done')).toHaveCount(0);
        const row = (id: string) => queues.locator(`[data-id="${id}"] a`);
        const n = (id: string) => found.find((q) => q.id === id)?.n;

        // Today's cash difference and voids (the owner's activity of E2E-RPT-01 may or may not have run yet).
        if (n('HOME-ATTN-VOIDS') !== undefined) {
            await row('HOME-ATTN-VOIDS').click();
            await expect(page).toHaveURL(/tab=returns/);
            await expect(page.getByRole('region', { name: 'Transaksi dibatalkan' }).getByRole('heading')).toContainText(
                String(n('HOME-ATTN-VOIDS')),
            );
            await page.goBack();
        }
        if (n('HOME-ATTN-CASH') !== undefined) {
            await row('HOME-ATTN-CASH').click();
            await expect(page).toHaveURL(n('HOME-ATTN-CASH') === 1 ? /\/shifts\/\d+$/ : /\/shifts\?.*status=CLOSED/);
            await page.goBack();
        }

        // Low stock: the Menipis count of the stock list.
        expect(n('HOME-ATTN-LOW')).toBeGreaterThan(0);
        await expect(row('HOME-ATTN-LOW')).toContainText(`${n('HOME-ATTN-LOW')} produk stok menipis`);
        await row('HOME-ATTN-LOW').click();
        await expect(page).toHaveURL(/\/stock\?filter=low/);
        await expect(
            page
                .getByRole('button', { name: /^Menipis/ })
                .or(page.getByRole('link', { name: /^Menipis/ }))
                .first(),
        ).toContainText(String(n('HOME-ATTN-LOW')));
        await page.goBack();

        // Products without a price or a photo: the product list total equals the count.
        for (const [id, text, param] of [
            ['HOME-ATTN-UNPRICED', 'produk belum ada harga jual', 'noprice=1'],
            ['HOME-OPS-NOPHOTO', 'produk belum ada foto', 'nophoto=1'],
        ] as const) {
            expect(n(id)).toBeGreaterThan(0);
            await expect(row(id)).toContainText(`${n(id)} ${text}`);
            await row(id).click();
            await expect(page).toHaveURL(new RegExp(`/products\\?.*${param}`));
            await expect(page.getByText(new RegExp(`\\b${n(id)} produk\\b`)).first()).toBeVisible();
            await page.goBack();
        }

        // Tindakan cepat: Terima barang is the one filled button; the others are outlined. Pages not built yet are not opened.
        const actions = figure(page, 'quick-actions');
        await expect(actions.getByRole('link')).toHaveText([
            'Terima barang',
            'Keluarkan barang',
            'Hitung stok',
            'Tambah produk',
        ]);
        await expect(actions.getByRole('link', { name: 'Terima barang' })).toHaveClass(/bg-primary/);
        for (const name of ['Keluarkan barang', 'Hitung stok', 'Tambah produk'])
            await expect(actions.getByRole('link', { name })).not.toHaveClass(/bg-primary/);
        await expect(actions.getByRole('link', { name: 'Keluarkan barang' })).toHaveAttribute('href', '/stock/issue');
        await expect(actions.getByRole('link', { name: 'Hitung stok' })).toHaveAttribute('href', '/stock/counts');
        await actions.getByRole('link', { name: 'Tambah produk' }).click();
        await expect(page).toHaveURL(/\/products\/create/);
        await page.goBack();
        await actions.getByRole('link', { name: 'Terima barang' }).click();
        await expect(page).toHaveURL(/\/stock\/receive/);
        await page.goBack();

        // Dokumen stok terakhir: the posted receiving of the demo data opens its document.
        const docs = figure(page, 'documents').getByTestId('document-row');
        await expect(docs.first()).toBeVisible();
        expect(await docs.count()).toBeGreaterThan(0);
        expect(await docs.count()).toBeLessThanOrEqual(5);
        const number = (await docs.first().locator('.font-medium').textContent())!.trim();
        expect(number).toMatch(/^(TB|BK|SO)-/);
        await docs.first().getByRole('link').click();
        await expect(page).toHaveURL(new RegExp(`/stock/documents/${number}`));
        await page.goBack();

        // Shift berjalan: the expected cash of a counted shift opens with the same figure; an open one is blind.
        // Back on Beranda first: count() does not wait, and the previous page has no shift section at all.
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(figure(page, 'shifts')).toBeVisible();
        const shifts = figure(page, 'open-shifts');
        if (await shifts.count()) {
            // Every open shift, the Admin's own (left open by E2E-POS-05) and those of others alike, keeps its
            // expected cash hidden until its cash is counted (blind count).
            const open = shifts.getByRole('listitem').filter({ hasText: 'setelah kas shift ini dihitung' });
            for (const row of await open.all()) await expect(row.getByTestId('shift-expected')).not.toContainText('Rp');
            const counted = shifts.getByRole('listitem').filter({ hasText: /Kas seharusnya Rp/ });
            // Every row is one or the other: no shift shows a figure without the rupiah amount.
            expect((await open.count()) + (await counted.count())).toBe(await shifts.getByRole('listitem').count());
            if (await counted.count()) {
                const first = counted.first();
                const shown = (await first.getByTestId('shift-expected').textContent())!;
                await first.getByRole('link').click();
                await expect(page).toHaveURL(/\/shifts\/\d+$/);
                expect(int(await page.getByTestId('expected-cash').textContent())).toBe(int(shown));
                await page.goBack();
            }
        } else await expect(figure(page, 'shifts')).toContainText('Tidak ada shift berjalan.');
        await expect(figure(page, 'shifts').getByRole('link', { name: 'Shift', exact: true })).toHaveAttribute(
            'href',
            '/shifts',
        );
        await checkScreen(page, 'beranda-operasional', project);
    });

    test('all queues empty shows the done message; the Admin has no costing', async ({ page }, info) => {
        // The demo data always leaves queues (low stock, no price), so the all-done state shows with an emptied payload.
        await page.route('**/dashboard', async (route) => {
            const res = await route.fetch();
            if (!route.request().headers()['x-inertia'] && res.headers()['content-type']?.includes('text/html')) {
                const html = (await res.text()).replace(/"queues":\[.*?\],"openShifts"/, '"queues":[],"openShifts"');
                await route.fulfill({ response: res, body: html });
            } else await route.fulfill({ response: res });
        });
        await page.goto('/dashboard');
        await page.unroute('**/dashboard');
        await expect(figure(page, 'all-done')).toContainText('Semua pekerjaan hari ini beres.');
        await expect(figure(page, 'queues').getByTestId('queue-item')).toHaveCount(0);
        await page.screenshot(shot('beranda-operasional-beres', info.project.name));

        // Operational reports only: no Laba kotor tab, and the profit report refuses (R2).
        await page.goto('/reports');
        await expect(page.getByRole('navigation', { name: 'Tab laporan' }).getByRole('link')).toHaveText([
            'Ringkasan',
            'Produk',
            'Pembayaran',
            'Kasir & shift',
            'Kas masuk/keluar',
            'Retur & batal',
            'Stok',
        ]);
        expect((await page.request.get('/reports?tab=profit')).status()).toBe(403);
        await expect(page.getByText(/HPP|Laba kotor|Nilai stok/)).toHaveCount(0);
        await openTab(page, page.getByRole('navigation', { name: 'Tab laporan' }), 'Stok', 'stock');
        await expect(page.getByTestId('fig-value')).toHaveCount(0);
        await checkScreen(page, 'laporan-admin', info.project.name);
    });
});
