import { expect, type Locator, type Page, test } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';

import {
    DEMO_PASSWORD,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    hidScan,
    humanType,
    login,
    ROLES,
    rupiah,
} from './helpers';

/*
 * VS4 stock in and views, E2E-INV-01 (receiving part): scan lines (a pack among them), draft survives a reload and
 * can be discarded with undo, inline cost errors, one TB document even when the response is lost, the document
 * list and detail, and the stock card showing the movement. Stock is shared with other specs, so quantities are
 * asserted as differences, never as absolute balances. Admin Operasional (admin1) receives, Kasir has no access.
 */

const PEN = '8991234500031'; // P000003 Pulpen gel hitam 0,5 mm (pcs)
const PEN_DUS = '8991234500093'; // P000003 Dus of 12 pcs
const PENCIL = '8991234500048'; // P000004 Pensil 2B (pcs)
const UNKNOWN = '0000000000017';

const authFile = (project: string) => `test-results/.auth/stock-${project}.json`;
const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ browser }, info) => {
    mkdirSync('test-results/.auth', { recursive: true });
    const context = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
    const page = await context.newPage();
    await login(page, 'admin1', DEMO_PASSWORD);
    await context.storageState({ path: authFile(info.project.name) });
    await context.close();
});

test.beforeEach(async ({ context }, info) => {
    const state = JSON.parse(readFileSync(authFile(info.project.name), 'utf8')) as {
        cookies: Parameters<typeof context.addCookies>[0];
    };
    await context.addCookies(state.cookies);
});

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

const scanField = (page: Page) => page.getByRole('combobox', { name: 'Scan atau cari produk' });
const lines = (page: Page) => page.getByTestId('receive-line');
const line = (page: Page, name: string | RegExp) => lines(page).filter({ hasText: name });
const submit = (page: Page) => page.getByRole('button', { name: 'Simpan penerimaan' });

/** A scan with the scan field focused, as a counter or storeroom device that keeps focus there. */
async function scan(page: Page, code: string): Promise<void> {
    await scanField(page).focus();
    await page.waitForTimeout(300); // a repeat of the same code inside 250 ms is a device double read (IS-18)
    await hidScan(page, code);
}

/** "1.200 pcs" → 1200 */
function qtyOf(text: string | null): number {
    return Number((text ?? '').replace(/[^\d,-]/g, '').replace(',', '.'));
}

async function balance(page: Page): Promise<number> {
    return qtyOf(await page.getByTestId('item-balance').textContent());
}

async function documentCount(page: Page): Promise<number> {
    await page.goto('/stock/documents');
    const text = await page.getByText(/^Menampilkan \d+ dari \d+ dokumen$/).textContent();
    return Number(/dari (\d+)/.exec(text ?? '')![1]);
}

/** Opens the receiving screen and waits until the catalog is loaded and the scan field is usable. */
async function openReceive(page: Page): Promise<void> {
    await page.goto('/stock/receive');
    await expect(page.getByRole('heading', { name: 'Terima barang', level: 1 })).toBeVisible();
    await expect(scanField(page)).toBeEnabled();
}

async function fillCost(row: Locator, cost: string): Promise<void> {
    await row.getByLabel(/^Harga beli per/).fill(cost);
}

test.describe('VS4 stock in and views', () => {
    test('E2E-INV-01 stock hub, scan to the stock card and the Terima link', async ({ page }, info) => {
        const project = info.project.name;
        await page.goto('/stock');
        await expect(page.getByRole('heading', { name: 'Stok', level: 1 })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Terima barang' }).first()).toBeVisible();
        await expect(page.locator('#main').getByRole('link', { name: 'Riwayat dokumen' })).toBeVisible();
        // Issue and count are built (VS8); quick registration belongs to a later slice: absent, not disabled.
        await expect(page.getByRole('link', { name: 'Keluarkan', exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Hitung', exact: true })).toBeVisible();
        await expect(page.locator('[data-action="STOCK-OPEN"]:visible').first()).toBeVisible();
        await checkScreen(page, 'stock-hub', project);

        // Filters and the empty filtered state.
        await page.getByRole('button', { name: /^Minus/ }).click();
        await expect(page).toHaveURL(/filter=negative/);
        await expect(page.getByRole('button', { name: /^Minus/ })).toHaveAttribute('aria-pressed', 'true');
        await page.getByRole('button', { name: 'Semua' }).click();
        await expect(page).not.toHaveURL(/filter=/);

        // A text search narrows the list; no match names the query.
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).fill('kertas');
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/q=kertas/);
        await expect(page.getByText('Kertas HVS A4 70 gsm').filter({ visible: true }).first()).toBeVisible();
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).fill('zzzzzz');
        await page.keyboard.press('Enter');
        await expect(page.getByText('Tidak ada hasil untuk "zzzzzz".')).toBeVisible();
        await page.getByRole('button', { name: 'Hapus pencarian' }).click();

        // An unknown scanned code says so; a known one opens the stock card.
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).focus();
        await hidScan(page, UNKNOWN);
        await expect(page.getByText(`Barcode ${UNKNOWN} tidak ditemukan.`)).toBeVisible();
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).focus();
        await hidScan(page, PEN);
        await page.waitForURL(/\/stock\/items\/\d+$/);
        await expect(page.getByRole('heading', { name: 'Pulpen gel hitam 0,5 mm', level: 1 })).toBeVisible();
        await expect(page.getByTestId('item-balance')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Ubah produk' })).toBeVisible();
        await checkScreen(page, 'stock-card', project);

        // ITEM-RECEIVE opens the receiving screen with this product as the first line.
        await page.getByRole('link', { name: 'Terima', exact: true }).click();
        await page.waitForURL(/\/stock\/receive$/);
        await expect(line(page, 'Pulpen gel hitam')).toHaveCount(1);
        await expect(line(page, 'Pulpen gel hitam').getByLabel(/^Jumlah/)).toHaveValue('1');
        await page.reload();
        await expect(line(page, 'Pulpen gel hitam')).toHaveCount(1);
        await expect(line(page, 'Pulpen gel hitam').getByLabel(/^Jumlah/)).toHaveValue('1');
        // Leave the screen empty for the next test.
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(lines(page)).toHaveCount(0);
    });

    test('E2E-INV-01 receive by scanner with a pack, draft, discard, cost errors and one document', async ({
        page,
    }, info) => {
        test.setTimeout(150_000);
        const project = info.project.name;

        // Balance of the pen before.
        await page.goto('/stock');
        await scanField(page)
            .or(page.getByRole('textbox', { name: 'Scan atau cari produk' }))
            .focus();
        await hidScan(page, PEN);
        await page.waitForURL(/\/stock\/items\/\d+$/);
        const itemUrl = page.url();
        const before = await balance(page);

        await openReceive(page);
        await expect(page.getByText('Scan barang pertama.')).toBeVisible();
        await expect(submit(page)).toBeDisabled();
        await expect(page.getByText('Belum ada produk.')).toBeVisible();
        await checkScreen(page, 'receive-empty', project);

        // Scans: the pen twice (+1 in the line unit), the pack barcode as its own line, a pencil, an unknown code.
        await scan(page, PEN);
        await expect(line(page, 'Pulpen gel hitam')).toHaveCount(1);
        await scan(page, PEN);
        await expect(line(page, 'Pulpen gel hitam').getByLabel(/^Jumlah/)).toHaveValue('2');
        await scan(page, PEN_DUS);
        await expect(lines(page)).toHaveCount(2);
        const dus = lines(page).nth(1);
        await expect(dus.getByLabel(/^Satuan/)).toHaveValue(/\d+/);
        await expect(dus.getByText('= 12 pcs')).toBeVisible();
        await scan(page, PENCIL);
        await expect(lines(page)).toHaveCount(3);
        await scan(page, UNKNOWN);
        await expect(page.getByText(`Barcode ${UNKNOWN} belum terdaftar.`)).toBeVisible();
        await expect(lines(page)).toHaveCount(3);

        // Typing finds a product by name and only adds it once chosen (IS-13).
        await scanField(page).fill('');
        await humanType(page, 'map plastik');
        await expect(page.getByRole('option', { name: /Map plastik kancing/ })).toBeVisible();
        await expect(lines(page)).toHaveCount(3);
        await page.getByRole('option', { name: /Map plastik kancing/ }).click();
        await expect(lines(page)).toHaveCount(4);

        // Remove with undo, then keep three lines.
        await line(page, 'Map plastik')
            .getByRole('button', { name: /^Hapus Map plastik/ })
            .click();
        await expect(lines(page)).toHaveCount(3);
        await page
            .locator('[data-sonner-toast]')
            .filter({ hasText: 'Dihapus' })
            .getByRole('button', { name: 'Urungkan' })
            .click();
        await expect(lines(page)).toHaveCount(4);
        await line(page, 'Map plastik')
            .getByRole('button', { name: /^Hapus Map plastik/ })
            .click();
        await expect(lines(page)).toHaveCount(3);

        // Header fields, with supplier suggestions from the demo opening receipt.
        await page.getByLabel('Pemasok (opsional)').fill('CV Contoh Grosir');
        await page.getByLabel('No. surat jalan (opsional)').fill('SJ-E2E-1');
        await expect(page.getByTestId('draft-status')).toHaveText(/Draf tersimpan/);

        // A line without its cost is flagged inline and nothing is sent.
        await submit(page).click();
        await expect(page.getByText('Harga beli wajib diisi.')).toHaveCount(3);
        await expect(page.getByText('Periksa kembali baris yang ditandai.')).toBeVisible();
        await expect(page.getByLabel('Harga beli per pcs Pulpen gel hitam 0,5 mm')).toBeFocused();
        // A whole unit refuses a fraction; a pack too.
        await line(page, 'Pensil 2B')
            .getByLabel(/^Jumlah/)
            .fill('1,5');
        await expect(line(page, 'Pensil 2B').getByText('Jumlah tidak valid.')).toBeVisible();
        await line(page, 'Pensil 2B')
            .getByLabel(/^Jumlah/)
            .fill('1');

        // Costs per entered unit: 2 pcs × 3.000, 1 Dus × 36.000, 1 pcs × 1.500.
        await fillCost(line(page, 'Pulpen gel hitam').first(), '3000');
        await fillCost(dus, '36000');
        await fillCost(line(page, 'Pensil 2B'), '1500');
        await expect(dus.getByTestId('line-value')).toHaveText(rupiah(36_000));
        await expect(page.getByTestId('receive-summary')).toHaveText(/2 produk · Rp\s*43\.500/);
        await checkScreen(page, 'receive-lines', project);

        // The draft survives a reload, and the scan field works again afterwards.
        await page.reload();
        await expect(lines(page)).toHaveCount(3);
        await expect(page.getByTestId('draft-status')).toHaveText(/Draf dipulihkan/);
        await expect(page.getByLabel('Pemasok (opsional)')).toHaveValue('CV Contoh Grosir');
        await expect(line(page, 'Pensil 2B').getByLabel(/^Harga beli per/)).toHaveValue('1.500');
        await expect(page.getByTestId('receive-summary')).toHaveText(/2 produk · Rp\s*43\.500/);

        // Discard, with undo; then discard for good and the empty form stays empty after a reload.
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(lines(page)).toHaveCount(0);
        await page
            .locator('[data-sonner-toast]')
            .filter({ hasText: 'Draf dihapus' })
            .getByRole('button', { name: 'Urungkan' })
            .click();
        await expect(lines(page)).toHaveCount(3);
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(lines(page)).toHaveCount(0);
        await page.reload();
        await expect(scanField(page)).toBeEnabled();
        await expect(lines(page)).toHaveCount(0);
        await expect(page.getByText('Scan barang pertama.')).toBeVisible();

        // Build it again, and lose the first response: the same key is repeated and one document results.
        const documentsBefore = await documentCount(page);
        await openReceive(page);
        await scan(page, PEN);
        await scan(page, PEN);
        await scan(page, PEN_DUS);
        await scan(page, PENCIL);
        await expect(lines(page)).toHaveCount(3);
        await page.getByLabel('Pemasok (opsional)').fill('CV Contoh Grosir');
        await fillCost(line(page, 'Pulpen gel hitam').first(), '3000');
        await fillCost(lines(page).nth(1), '36000');
        await fillCost(line(page, 'Pensil 2B'), '1500');

        let seen = 0;
        const keys: string[] = [];
        await page.route('**/stock/receive', async (route) => {
            if (route.request().method() !== 'POST') return route.continue();
            seen++;
            keys.push(JSON.parse(route.request().postData() ?? '{}').client_uuid);
            if (seen === 1) {
                await route.fetch(); // the server commits, the answer never arrives
                return route.abort('failed');
            }
            return route.continue();
        });
        await submit(page).click();
        await expect(page.getByTestId('receive-number')).toHaveText(/^TB-LTS1-\d{6}-\d{4}$/);
        expect(keys.length).toBe(2);
        expect(keys[0]).toBe(keys[1]);
        await page.unroute('**/stock/receive');
        const number = (await page.getByTestId('receive-number').textContent())!.trim();
        await expect(page.getByText(`${number} tersimpan. Stok bertambah untuk 2 produk.`)).toBeVisible();
        await checkScreen(page, 'receive-result', project);

        // The draft is cleared: a new receipt starts empty.
        await page.getByRole('button', { name: 'Terima barang lagi' }).click();
        await expect(scanField(page)).toBeEnabled();
        await expect(lines(page)).toHaveCount(0);
        await page.reload();
        await expect(lines(page)).toHaveCount(0);

        // Exactly one document was added for the lost response.
        expect(await documentCount(page)).toBe(documentsBefore + 1);

        // Documents list: the new one first, filter by type, open it.
        await page.goto('/stock/documents');
        await expect(page.getByRole('heading', { name: 'Riwayat dokumen', level: 1 })).toBeVisible();
        await expect(page.locator('[data-action="DOCS-OPEN"]:visible').first()).toContainText(number);
        await checkScreen(page, 'documents', project);
        await page.getByLabel('Jenis').selectOption('TB');
        await expect(page).toHaveURL(/type=TB/);
        await page.getByLabel('Dari tanggal').fill('2099-01-01');
        await expect(page.getByText('Belum ada dokumen pada periode ini.')).toBeVisible();
        await page.getByRole('button', { name: 'Hapus filter' }).click();
        await expect(page).not.toHaveURL(/type=|from=/);
        await page.locator('[data-action="DOCS-OPEN"]:visible').first().click();
        await page.waitForURL(/\/stock\/documents\/.+$/);

        // Document detail: header, lines with the pack, costs and total (costing is on for this role).
        await expect(page.getByRole('heading', { name: number, level: 1 })).toBeVisible();
        await expect(page.getByText('CV Contoh Grosir').first()).toBeVisible();
        await expect(page.getByTestId('doc-total')).toHaveText(rupiah(43_500));
        const docLines = page.locator('[data-action="DOC-ITEM"]:visible');
        await expect(docLines).toHaveCount(3);
        await expect(page.getByText('1 Dus').filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByText('+12 pcs').filter({ visible: true }).first()).toBeVisible();
        await checkScreen(page, 'document', project);

        // The stock card shows the movement and links back to the document; the balance rose by 14 pcs.
        await docLines.first().click();
        await page.waitForURL(/\/stock\/items\/\d+$/);
        expect(page.url()).toBe(itemUrl);
        expect(await balance(page)).toBe(before + 14);
        const row = page.getByTestId('ledger-row').filter({ visible: true }).filter({ hasText: number }).first();
        await expect(row).toBeVisible();
        await expect(row).toContainText('Penerimaan');
        await row.locator('[data-action="ITEM-DOC"]').click();
        await page.waitForURL(new RegExp(`/stock/documents/${number}$`));
        await page.getByRole('link', { name: 'Kembali' }).click();
        await page.waitForURL(/\/stock\/documents$/);
    });

    test('E2E-INV-01 supplier return link and receipt cancellation by the Owner (KASIR-GAP-002)', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;

        // A fresh receipt of one pencil; nothing sells it before it is cancelled (the E2E projects run serially).
        await openReceive(page);
        await scan(page, PENCIL);
        await expect(lines(page)).toHaveCount(1);
        await fillCost(line(page, 'Pensil 2B'), '1500');
        await submit(page).click();
        await expect(page.getByTestId('receive-number')).toHaveText(/^TB-LTS1-\d{6}-\d{4}$/);
        const number = (await page.getByTestId('receive-number').textContent())!.trim();

        await page.goto(`/stock/documents/${number}`);
        await expect(page.getByRole('heading', { name: number, level: 1 })).toBeVisible();
        await checkScreen(page, 'document-receipt-actions', project);

        // DOC-SUPPLIER-RETURN: the issue form opens with the reason and the receipt number set.
        await page.locator('[data-action="DOC-SUPPLIER-RETURN"]').click();
        await page.waitForURL(/\/stock\/issue$/);
        await expect(page.getByLabel('Alasan pengeluaran')).toHaveValue('retur_pemasok');
        await expect(page.getByLabel('No. penerimaan')).toHaveValue(number);
        await expect(page.getByText('Nilai barang mengikuti harga beli di penerimaan ini.')).toBeVisible();
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(page.getByLabel('No. penerimaan')).toHaveCount(0);

        // DOC-CANCEL: an Admin Operasional needs the Owner's PIN, and only the Owner is offered as approver. The PIN
        // itself is covered by the Pest ReceiptCancelTest: the Kasir discount test locks the Owner's PIN earlier in this run.
        await page.goto(`/stock/documents/${number}`);
        await page.locator('[data-action="DOC-CANCEL"]').click();
        const confirm = page.getByRole('dialog', { name: 'Batal penerimaan' });
        await expect(confirm.locator('[data-action="DOC-CANCEL"]')).toHaveCount(1);
        await expect(confirm.getByRole('button', { name: 'Kembali' })).not.toHaveAttribute('data-action', 'DOC-CANCEL');
        await expect(confirm.getByText('Perlu PIN Owner.')).toBeVisible();
        await confirm.getByRole('button', { name: 'Batalkan penerimaan' }).click();
        const approval = page.getByRole('dialog', { name: 'Perlu persetujuan' });
        await expect(approval).toBeVisible();
        await expect(approval.getByText('Perlu persetujuan Owner untuk membatalkan penerimaan barang.')).toBeVisible();
        await expect(approval.getByRole('radio')).toHaveCount(1);
        await expect(approval.getByRole('radio', { name: /Rina Pemilik/ })).toBeVisible();
        await approval.getByRole('button', { name: 'Kembali' }).click();
        await expect(approval).toHaveCount(0);

        // The Owner cancels it directly; a BK reverses the receipt.
        await page.context().clearCookies();
        await login(page, ROLES.owner);
        await page.goto(`/stock/documents/${number}`);
        await page.locator('[data-action="DOC-CANCEL"]').click();
        await expect(confirm.getByText('Perlu PIN Owner.')).toHaveCount(0);
        await confirm.getByRole('button', { name: 'Batalkan penerimaan' }).click();
        await expect(
            page.getByText(new RegExp(`Penerimaan ${number} dibatalkan dengan BK-LTS1-\\d{6}-\\d{4}\\.`)),
        ).toBeVisible();
        await expect(page.getByText('Dibatalkan', { exact: true }).first()).toBeVisible();
        await expect(page.locator('[data-action="DOC-CANCEL"]')).toHaveCount(0);
        await expect(page.locator('[data-action="DOC-SUPPLIER-RETURN"]')).toHaveCount(0);

        // The cancelling BK names its receipt and links back.
        await page.locator('[data-action="DOC-SOURCE"]').first().click();
        await page.waitForURL(/\/stock\/documents\/BK-/);
        await expect(page.getByText('Batal penerimaan').first()).toBeVisible();
        await checkScreen(page, 'document-receipt-cancel', project);
        await page.locator('[data-action="DOC-SOURCE"]').first().click();
        await page.waitForURL(new RegExp(`/stock/documents/${number}$`));
    });

    test('E2E-INV-01 the shell shows Stok for Admin Operasional and not for Kasir', async ({ page, browser }, info) => {
        const project = info.project.name;
        await page.goto('/stock');
        if (project === 'phone') {
            await page.getByRole('button', { name: 'Menu' }).click();
            const drawer = page.getByRole('dialog');
            await drawer.getByRole('button', { name: 'Stok' }).click();
            await expect(drawer.getByRole('link', { name: 'Ringkasan stok' })).toHaveAttribute('aria-current', 'page');
            await expect(drawer.getByRole('link', { name: 'Terima barang' })).toBeVisible();
            await expect(drawer.getByRole('link', { name: 'Riwayat dokumen' })).toBeVisible();
            await expect(drawer.getByRole('link', { name: 'Keluarkan barang' })).toBeVisible();
            await expect(drawer.getByRole('link', { name: 'Hitung stok' })).toBeVisible();
        } else {
            await expect(
                page.getByRole('navigation', { name: 'Menu' }).getByRole('button', { name: 'Stok' }),
            ).toBeVisible();
        }

        const context = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
        const cashier = await context.newPage();
        await login(cashier, project === 'phone' ? 'kasir1' : 'kasir2', DEMO_PASSWORD);
        for (const path of ['/stock', '/stock/receive', '/stock/documents']) {
            const res = await cashier.goto(path);
            expect(res?.status()).toBe(403);
        }
        await context.close();
    });

    test('KASIR-F17-303 and KASIR-F17-304 handle missing PIN approvers and used receipts on SCR-DOC', async ({
        page,
    }) => {
        test.setTimeout(120_000);
        await openReceive(page);
        await scan(page, PENCIL);
        await expect(lines(page)).toHaveCount(1);
        await fillCost(line(page, 'Pensil 2B'), '1500');
        await submit(page).click();
        await expect(page.getByTestId('receive-number')).toHaveText(/^TB-LTS1-\d{6}-\d{4}$/);
        const number = (await page.getByTestId('receive-number').textContent())!.trim();

        // KASIR-F17-304: when !can.cancelDirect and approvers is empty, the dialog warns and blocks submission.
        await page.goto('/stock/documents');
        const docPattern = `**/stock/documents/${number}`;
        await page.route(docPattern, async (route) => {
            if (!route.request().headers()['x-inertia']) {
                await route.continue();
                return;
            }
            const response = await route.fetch();
            const json = (await response.json()) as { props: Record<string, unknown> };
            json.props.approvers = [];
            await route.fulfill({ response, json });
        });
        await page.locator(`a[href="/stock/documents/${number}"]:visible`).first().click();
        await page.waitForURL(`**/stock/documents/${number}`);
        await page.locator('[data-action="DOC-CANCEL"]').click();
        const confirm = page.getByRole('dialog', { name: 'Batal penerimaan' });
        await expect(
            confirm.getByText('Perlu PIN Owner. Minta Owner membuat PIN persetujuan dulu sebelum membatalkan penerimaan.'),
        ).toBeVisible();
        await expect(confirm.getByRole('button', { name: 'Batalkan penerimaan' })).toBeDisabled();
        await confirm.getByRole('button', { name: 'Kembali' }).click();
        await page.unroute(docPattern);

        // Issue 1 pcs of Pensil 2B so the receipt can no longer be cancelled directly (KASIR-F17-303).
        const catalog = (await (await page.request.get('/catalog')).json()) as {
            products: { id: number; name: string }[];
        };
        const pencil = catalog.products.find((p) => p.name.startsWith('Pensil 2B'))!;
        const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
        const issueRes = await page.request.post('/stock/issue', {
            headers: {
                'X-XSRF-TOKEN': decodeURIComponent(xsrf),
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            data: {
                client_uuid: randomUUID(),
                reason: 'rusak',
                lines: [{ product_id: pencil.id, entered_qty_milli: 1000 }],
            },
        });
        expect(issueRes.ok()).toBe(true);

        await page.goto(`/stock/documents/${number}`);
        const cancelBtn = page.getByRole('button', { name: 'Batal penerimaan' });
        await expect(cancelBtn).toBeDisabled();
        await expect(cancelBtn).toHaveAttribute('aria-describedby', 'doc-cancel-reason');
        const reason = page.locator('#doc-cancel-reason');
        await expect(reason).toBeVisible();
        await expect(reason).toContainText('sudah mengalami mutasi keluar');
        await reason.getByRole('link', { name: 'Retur ke pemasok' }).click();
        await page.waitForURL(/\/stock\/issue$/);
        await expect(page.getByLabel('No. penerimaan')).toHaveValue(number);
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(page.getByLabel('No. penerimaan')).toHaveCount(0);
    });
});
