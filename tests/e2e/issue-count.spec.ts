import { expect, type Locator, type Page, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

import {
    DEMO_PASSWORD,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    hidScan,
    humanType,
    login,
} from './helpers';

/*
 * VS8 issue and count. E2E-INV-01 (issue part): scan lines with a pack, the reason and its note, the draft kept across
 * a reload, BR-14 with the available stock on the line, one BK document even when the response is lost, the document
 * list and detail. E2E-INV-02: a count by scanning with the system quantity hidden, saved per line (lost response,
 * conflict with another counter), the review with the effect on the current balance after a sale through the API,
 * posting, cancelling and starting from a stock card. Stock is shared with other specs, so quantities are asserted as
 * differences. Admin Operasional (admin1) issues and counts; the Kasir has no access.
 */

const PEN = '8991234500031'; // P000003 Pulpen gel hitam 0,5 mm (pcs)
const PEN_DUS = '8991234500093'; // P000003 Dus of 12 pcs
const PENCIL = '8991234500048'; // P000004 Pensil 2B (pcs)
const UNKNOWN = '0000000000017';
const PEN_NAME = 'Pulpen gel hitam 0,5 mm';

const authFile = (project: string) => `test-results/.auth/issue-count-${project}.json`;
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

async function stockOf(page: Page, code: string): Promise<number> {
    const res = await page.request.get('/catalog');
    const data = (await res.json()) as { products: { code: string; stockMilli: number }[] };
    return data.products.find((p) => p.code === code)!.stockMilli / 1000;
}

type SheetLine = Record<'systemMilli' | 'deltaMilli' | 'currentMilli' | 'afterMilli', number | null>;

/** The data the open count sheet gets from the server, whether or not the screen shows it. */
async function sheetData(page: Page): Promise<{ lines: SheetLine[] }> {
    const html = await (await page.request.get(page.url())).text();
    const raw = /<script[^>]*data-page="app"[^>]*>([\s\S]*?)<\/script>/.exec(html)![1];
    return (JSON.parse(raw) as { props: { lines: SheetLine[] } }).props;
}

async function documentCount(page: Page): Promise<number> {
    await page.goto('/stock/documents');
    const text = await page.getByText(/^Menampilkan \d+ dari \d+ dokumen$/).textContent();
    return Number(/dari (\d+)/.exec(text ?? '')![1]);
}

// ---- Issue ------------------------------------------------------------------------------------------------------

const issueScan = (page: Page) => page.getByRole('combobox', { name: 'Scan atau cari produk' });
const issueLines = (page: Page) => page.getByTestId('issue-line');
const issueLine = (page: Page, name: string | RegExp) => issueLines(page).filter({ hasText: name });
const issueSubmit = (page: Page) => page.getByRole('button', { name: 'Simpan pengeluaran' });

/** A scan with the scan field focused, as a counter or storeroom device that keeps focus there. */
async function scanInto(field: Locator, page: Page, code: string): Promise<void> {
    await field.focus();
    await page.waitForTimeout(300); // a repeat of the same code inside 250 ms is a device double read (IS-18)
    await hidScan(page, code);
}

async function openIssue(page: Page): Promise<void> {
    await page.goto('/stock/issue');
    await expect(page.getByRole('heading', { name: 'Keluarkan barang', level: 1 })).toBeVisible();
    await expect(issueScan(page)).toBeEnabled();
}

test.describe('VS8 issue', () => {
    test('E2E-INV-01 issue with a reason, a pack, BR-14, a lost response and the document', async ({ page }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;

        // The hub links to both new screens; the stock card links to the issue screen with its product.
        await page.goto('/stock');
        await expect(page.getByRole('link', { name: 'Keluarkan', exact: true })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Hitung', exact: true })).toBeVisible();
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).focus();
        await hidScan(page, PEN);
        await page.waitForURL(/\/stock\/items\/\d+$/);
        const before = Number((await page.getByTestId('item-balance').textContent())!.replace(/[^\d]/g, ''));
        await page.getByRole('link', { name: 'Keluarkan', exact: true }).click();
        await page.waitForURL(/\/stock\/issue$/);
        await expect(issueLine(page, 'Pulpen gel hitam')).toHaveCount(1);
        await expect(issueLine(page, 'Pulpen gel hitam').getByLabel(/^Jumlah/)).toHaveValue('1');
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(issueLines(page)).toHaveCount(0);

        await openIssue(page);
        await expect(page.getByText('Scan barang pertama.')).toBeVisible();
        await expect(issueSubmit(page)).toBeDisabled();
        await expect(page.getByText('Belum ada produk.')).toBeVisible();
        await checkScreen(page, 'issue-empty', project);

        // Scans: the pen twice, the pack barcode as its own line, a pencil, an unknown code (no registration here).
        await scanInto(issueScan(page), page, PEN);
        await scanInto(issueScan(page), page, PEN);
        await expect(issueLine(page, 'Pulpen gel hitam').getByLabel(/^Jumlah/)).toHaveValue('2');
        await scanInto(issueScan(page), page, PEN_DUS);
        await expect(issueLines(page)).toHaveCount(2);
        const dus = issueLines(page).nth(1);
        await expect(dus.getByText('= 12 pcs')).toBeVisible();
        await scanInto(issueScan(page), page, PENCIL);
        await expect(issueLines(page)).toHaveCount(3);
        await scanInto(issueScan(page), page, UNKNOWN);
        await expect(page.getByText(`Barcode ${UNKNOWN} belum terdaftar.`)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Daftarkan' })).toHaveCount(0);
        await expect(issueLines(page)).toHaveCount(3);

        // Typing finds a product by name and adds it only once chosen; a line goes with an undo.
        await issueScan(page).fill('');
        await humanType(page, 'map plastik');
        await page.getByRole('option', { name: /Map plastik kancing/ }).click();
        await expect(issueLines(page)).toHaveCount(4);
        await issueLine(page, 'Map plastik')
            .getByRole('button', { name: /^Hapus Map plastik/ })
            .click();
        await expect(issueLines(page)).toHaveCount(3);
        await page
            .locator('[data-sonner-toast]')
            .filter({ hasText: 'Dihapus' })
            .getByRole('button', { name: 'Urungkan' })
            .click();
        await expect(issueLines(page)).toHaveCount(4);
        await issueLine(page, 'Map plastik')
            .getByRole('button', { name: /^Hapus Map plastik/ })
            .click();
        await expect(issueLines(page)).toHaveCount(3);

        // The reason is needed; Lainnya needs its note (BR-18).
        await expect(issueSubmit(page)).toBeDisabled();
        await expect(page.getByText('Pilih alasan pengeluaran.')).toBeVisible();
        await page.getByLabel('Alasan pengeluaran').selectOption('lainnya');
        await expect(issueSubmit(page)).toBeEnabled();
        await issueSubmit(page).click();
        await expect(page.getByText('Tulis alasan pengeluaran.').first()).toBeVisible();
        await page.getByLabel('Catatan', { exact: true }).fill('Dipakai untuk pameran');
        await page.getByLabel('Alasan pengeluaran').selectOption('rusak');
        await page.getByLabel('Catatan (opsional)').fill('Basah kena hujan');
        await expect(page.getByTestId('issue-summary')).toHaveText(/2 produk · Rusak/);

        // A fraction is refused for a whole unit and a pack.
        await issueLine(page, 'Pensil 2B')
            .getByLabel(/^Jumlah/)
            .fill('1,5');
        await issueSubmit(page).click();
        await expect(issueLine(page, 'Pensil 2B').getByText('Jumlah tidak valid.')).toBeVisible();
        await issueLine(page, 'Pensil 2B')
            .getByLabel(/^Jumlah/)
            .fill('1');
        await checkScreen(page, 'issue-lines', project);

        // BR-14: more than the stock shows what is available on the line, before and after the server answers.
        const penLine = issueLine(page, 'Pulpen gel hitam').first();
        await penLine.getByLabel(/^Jumlah/).fill('90000');
        await expect(penLine.getByTestId('issue-short')).toHaveText(
            new RegExp(`^Stok ${PEN_NAME} tidak cukup\\. Tersedia ${new Intl.NumberFormat('id-ID').format(before)}\\s`),
        );
        await issueSubmit(page).click();
        await expect(penLine.getByRole('alert')).toContainText('tidak cukup');
        await penLine.getByLabel(/^Jumlah/).fill('2');
        await expect(penLine.getByTestId('issue-short')).toHaveCount(0);

        // The draft survives a reload and can be discarded with an undo.
        await page.reload();
        await expect(issueLines(page)).toHaveCount(3);
        await expect(page.getByTestId('draft-status')).toHaveText(/Draf dipulihkan/);
        await expect(page.getByLabel('Alasan pengeluaran')).toHaveValue('rusak');
        await expect(page.getByLabel('Catatan (opsional)')).toHaveValue('Basah kena hujan');
        await page.getByRole('button', { name: 'Hapus draf' }).click();
        await expect(issueLines(page)).toHaveCount(0);
        await page
            .locator('[data-sonner-toast]')
            .filter({ hasText: 'Draf dihapus' })
            .getByRole('button', { name: 'Urungkan' })
            .click();
        await expect(issueLines(page)).toHaveCount(3);

        // Lose the first response: the same key is repeated and one document results.
        const documentsBefore = await documentCount(page);
        await page.goto('/stock/issue');
        await expect(issueLines(page)).toHaveCount(3);
        let seen = 0;
        const keys: string[] = [];
        await page.route('**/stock/issue', async (route) => {
            if (route.request().method() !== 'POST') return route.continue();
            seen++;
            keys.push(JSON.parse(route.request().postData() ?? '{}').client_uuid);
            if (seen === 1) {
                await route.fetch(); // the server commits, the answer never arrives
                return route.abort('failed');
            }
            return route.continue();
        });
        await issueSubmit(page).click();
        await expect(page.getByTestId('issue-number')).toHaveText(/^BK-LTS1-\d{6}-\d{4}$/);
        expect(keys.length).toBe(2);
        expect(keys[0]).toBe(keys[1]);
        await page.unroute('**/stock/issue');
        const number = (await page.getByTestId('issue-number').textContent())!.trim();
        await expect(page.getByText(`${number} tersimpan. Stok berkurang untuk 2 produk.`)).toBeVisible();
        await checkScreen(page, 'issue-result', project);

        // The draft is cleared, and exactly one document was added.
        await page.reload();
        await expect(issueLines(page)).toHaveCount(0);
        expect(await documentCount(page)).toBe(documentsBefore + 1);

        // Documents list: Pengeluaran in the type filter, the new document first.
        await page.getByLabel('Jenis').selectOption('BK');
        await expect(page).toHaveURL(/type=BK/);
        await expect(page.locator('[data-action="DOCS-OPEN"]:visible').first()).toContainText(number);
        await page.locator('[data-action="DOCS-OPEN"]:visible').first().click();
        await page.waitForURL(new RegExp(`/stock/documents/${number}$`));

        // Detail: the reason in words and what left the stock (2 pcs and a Dus of 12 pcs on one product).
        await expect(page.getByRole('heading', { name: number, level: 1 })).toBeVisible();
        await expect(page.getByText('Rusak', { exact: true }).first()).toBeVisible();
        await expect(page.getByText('Basah kena hujan').first()).toBeVisible();
        await expect(page.getByText('-12 pcs').filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByText('-2 pcs').filter({ visible: true }).first()).toBeVisible();
        await checkScreen(page, 'issue-document', project);
        expect(await stockOf(page, 'P000003')).toBe(before - 14);

        // The result panel names the document (ISS-VIEW-DOC is on it only right after saving).
        await page.goto('/stock/issue');
        await expect(page.getByTestId('issue-number')).toHaveCount(0);
    });
});

// ---- Count ------------------------------------------------------------------------------------------------------

const countScan = (page: Page) => page.getByRole('combobox', { name: 'Scan barang yang dihitung' });
const countRows = (page: Page) => page.getByTestId('count-line');
const countRow = (page: Page, name: string | RegExp) => countRows(page).filter({ hasText: name });
const qtyField = (row: Locator) => row.getByLabel(/^Dihitung/);
const review = (page: Page) => page.getByRole('button', { name: 'Tinjau selisih' });

/** Starts a count from the list and waits for its sheet. */
async function startCount(page: Page): Promise<string> {
    await page.goto('/stock/counts');
    await expect(page.getByRole('heading', { name: 'Hitung stok', level: 1 })).toBeVisible();
    await page.getByRole('button', { name: 'Mulai hitung' }).click();
    await page.waitForURL(/\/stock\/counts\/\d+$/);
    await expect(countScan(page)).toBeEnabled();
    return page.url();
}

/** The Kasir of this project sells one pen through the API, the way a sale happens during counting. */
async function sellOnePen(page: Page, project: string): Promise<void> {
    const context = await page.context().browser()!.newContext({
        baseURL: test.info().project.use.baseURL,
        locale: 'id-ID',
    });
    const till = await context.newPage();
    await login(till, project === 'phone' ? 'kasir1' : 'kasir2', DEMO_PASSWORD);
    await till.goto('/pos');
    const open = till.getByRole('button', { name: 'Buka shift' });
    await expect(open.or(till.getByRole('combobox', { name: 'Scan barcode atau cari produk' }))).toBeVisible();
    if (await open.isVisible()) {
        await till.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
        await expect(till.getByText('Shift dibuka. Selamat berjualan.').first()).toBeVisible();
    }
    const status = await till.evaluate(async () => {
        const state = JSON.parse(document.querySelector('script[data-page]')!.textContent!) as {
            props: { paymentMethods: { id: number; kind: string }[] };
        };
        const cash = state.props.paymentMethods.find((m) => m.kind === 'cash')!;
        const catalog = (await (await fetch('/catalog', { headers: { Accept: 'application/json' } })).json()) as {
            products: { id: number; code: string; price: number }[];
        };
        const pen = catalog.products.find((p) => p.code === 'P000003')!;
        const xsrf = decodeURIComponent(/XSRF-TOKEN=([^;]+)/.exec(document.cookie)![1]);
        const res = await fetch('/pos/checkout', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify({
                client_uuid: crypto.randomUUID(),
                lines: [{ product_id: pen.id, qty_milli: 1000, expected_price: pen.price }],
                payments: [{ payment_method_id: cash.id, tendered: 100000 }],
            }),
        });
        return res.status;
    });
    expect(status).toBe(200);
    await context.close();
}

test.describe('VS8 count', () => {
    test('E2E-INV-02 count by scanning during a sale, review the effect, post the adjustment', async ({
        page,
        browser,
    }, info) => {
        test.setTimeout(240_000);
        const project = info.project.name;
        const penBefore = await stockOf(page, 'P000003');
        const pencilBefore = await stockOf(page, 'P000004');

        // The list: filters first, then Mulai hitung opens the sheet of a new draft with its reserved number.
        await page.goto('/stock/counts');
        await expect(page.getByRole('heading', { name: 'Hitung stok', level: 1 })).toBeVisible();
        await expect(page.getByLabel('Kategori (opsional)')).toBeVisible();
        await checkScreen(page, 'counts-list', project);
        await page.getByRole('button', { name: 'Draf', exact: true }).click();
        await expect(page).toHaveURL(/status=DRAFT/);
        await expect(page.getByRole('button', { name: 'Draf', exact: true })).toHaveAttribute('aria-pressed', 'true');
        await page.getByRole('button', { name: 'Semua', exact: true }).click();
        await expect(page).not.toHaveURL(/status=/);

        const countUrl = await startCount(page);
        const number = (await page.getByRole('heading', { level: 1 }).textContent())!.trim();
        expect(number).toMatch(/^SO-LTS1-\d{6}-\d{4}$/);
        await expect(page.getByText('Scan barang pertama.')).toBeVisible();
        await expect(review(page)).toBeDisabled();
        await expect(page.getByTestId('review-blocked')).toHaveText('Belum ada barang yang dihitung.');
        await checkScreen(page, 'count-empty', project);

        // Scanning adds the line with one counted and puts the cursor in the quantity; the system quantity stays hidden.
        await scanInto(countScan(page), page, PEN);
        await expect(countRows(page)).toHaveCount(1);
        await expect(qtyField(countRow(page, 'Pulpen gel hitam'))).toHaveValue('1');
        await expect(qtyField(countRow(page, 'Pulpen gel hitam'))).toBeFocused();
        await expect(countRow(page, 'Pulpen gel hitam').getByTestId('count-line-status')).toHaveText(
            /Tersimpan \d{2}:\d{2}/,
        );
        await expect(page.getByText('Sistem')).toHaveCount(0);
        await expect(page.getByTestId('save-status')).toHaveText(/Tersimpan \d{2}:\d{2}/);

        // A pack barcode adds the pack quantity; a fraction is refused for a whole unit.
        await qtyField(countRow(page, 'Pulpen gel hitam')).fill('5');
        await qtyField(countRow(page, 'Pulpen gel hitam')).press('Enter');
        await scanInto(countScan(page), page, PEN_DUS);
        await expect(qtyField(countRow(page, 'Pulpen gel hitam'))).toHaveValue('17');
        await qtyField(countRow(page, 'Pulpen gel hitam')).fill('1,5');
        await expect(countRow(page, 'Pulpen gel hitam').getByText('Jumlah tidak valid.')).toBeVisible();
        await scanInto(countScan(page), page, UNKNOWN);
        await expect(page.getByText(`Barcode ${UNKNOWN} belum terdaftar.`)).toBeVisible();

        // The pencil is counted at exactly what the system holds: no difference. Typing finds it by name too.
        await countScan(page).fill('');
        await humanType(page, 'pensil 2b');
        await page.getByRole('option', { name: /Pensil 2B/ }).click();
        await expect(countRows(page)).toHaveCount(2);
        await expect(page.getByRole('option')).toHaveCount(0);
        await qtyField(countRow(page, 'Pensil 2B')).fill(String(pencilBefore));
        await qtyField(countRow(page, 'Pensil 2B')).press('Enter');
        await expect(countRow(page, 'Pensil 2B').getByTestId('count-line-status')).toHaveText(/Tersimpan/);

        // A line goes with an undo that saves it again.
        await countRow(page, 'Pensil 2B')
            .getByRole('button', { name: /^Hapus Pensil/ })
            .click();
        await expect(countRows(page)).toHaveCount(1);
        await page
            .locator('[data-sonner-toast]')
            .filter({ hasText: 'Dihapus' })
            .getByRole('button', { name: 'Urungkan' })
            .click();
        await expect(countRows(page)).toHaveCount(2);
        await expect(countRow(page, 'Pensil 2B').getByTestId('count-line-status')).toHaveText(/Tersimpan/);

        // The list of what is not counted yet (COUNT-UNCOUNTED) is read only.
        await page.getByRole('button', { name: /belum dihitung$/ }).click();
        const uncountedDialog = page.getByRole('dialog', { name: 'Belum dihitung' });
        await expect(uncountedDialog.getByTestId('uncounted-list')).toBeVisible();
        await expect(uncountedDialog.getByText('Pulpen gel hitam')).toHaveCount(0);
        await page.keyboard.press('Escape');
        await expect(uncountedDialog).toHaveCount(0);

        // Saving without an answer: the same request is repeated, never a second copy of it (retry queue).
        let seen = 0;
        const keys: string[] = [];
        await page.route('**/stock/counts/*/lines', async (route) => {
            if (route.request().method() !== 'PUT') return route.continue();
            seen++;
            keys.push(JSON.parse(route.request().postData() ?? '{}').client_uuid);
            if (seen === 1) {
                await route.fetch(); // the server commits, the answer never arrives
                return route.abort('failed');
            }
            return route.continue();
        });
        await qtyField(countRow(page, 'Pulpen gel hitam')).fill(String(penBefore + 3));
        await expect(page.getByText('Belum tersimpan. Mencoba lagi.').first()).toBeVisible();
        await expect(countRow(page, 'Pulpen gel hitam').getByTestId('count-line-status')).toHaveText(/Tersimpan/, {
            timeout: 15_000,
        });
        expect(keys.length).toBe(2);
        expect(keys[0]).toBe(keys[1]);
        await page.unroute('**/stock/counts/*/lines');
        await expect(page.getByText('Belum tersimpan. Mencoba lagi.')).toHaveCount(0);

        // Another counter changes the same line: nothing is written here and the message names them (FT-EDIT-01).
        const other = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
        const second = await other.newPage();
        await login(second, 'owner1', DEMO_PASSWORD);
        await second.goto(countUrl);
        await expect(qtyField(countRow(second, 'Pulpen gel hitam'))).toHaveValue(String(penBefore + 3));
        await qtyField(countRow(second, 'Pulpen gel hitam')).fill(String(penBefore + 4));
        await expect(countRow(second, 'Pulpen gel hitam').getByTestId('count-line-status')).toHaveText(/Tersimpan/);
        await qtyField(countRow(page, 'Pulpen gel hitam')).fill(String(penBefore + 5));
        const conflict = 'Data ini baru diubah oleh Rina Pemilik. Muat ulang lalu terapkan lagi.';
        await expect(page.getByText(conflict).first()).toBeVisible();
        await expect(review(page)).toBeDisabled();
        await page.getByRole('button', { name: 'Muat ulang' }).click();
        await expect(qtyField(countRow(page, 'Pulpen gel hitam'))).toHaveValue(String(penBefore + 4));
        await expect(page.getByText(conflict)).toHaveCount(0);
        await qtyField(countRow(page, 'Pulpen gel hitam')).fill(String(penBefore + 3));
        await qtyField(countRow(page, 'Pulpen gel hitam')).press('Enter');
        await expect(countRow(page, 'Pulpen gel hitam').getByTestId('count-line-status')).toHaveText(
            /Tersimpan \d{2}:\d{2} oleh|Tersimpan \d{2}:\d{2}$/,
        );
        await expect(review(page)).toBeEnabled();
        await other.close();

        // Until the review nothing on the sheet or in its data names the system quantity (blind count, BR-16).
        const blind = await sheetData(page);
        expect(blind.lines.map((l) => [l.systemMilli, l.deltaMilli, l.currentMilli, l.afterMilli])).toEqual([
            [null, null, null, null],
            [null, null, null, null],
        ]);
        await expect(page.getByTestId('reviewed-note')).toHaveCount(0);
        await checkScreen(page, 'count-lines', project);

        // A sale after the count: the review shows the effect on today's balance (BR-16).
        await sellOnePen(page, project);
        await review(page).click();
        await expect(page.getByTestId('review-summary')).toHaveText(
            '1 produk berubah. Produk yang tidak dihitung tidak diubah.',
        );
        await expect(page.getByText('Sistem').filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByText('+3').filter({ visible: true }).first()).toBeVisible();
        const effect = new RegExp(`${penBefore - 1}[^→]*→[^\\d]*${penBefore + 2}`);
        await expect(page.getByText(effect).filter({ visible: true }).first()).toBeVisible();
        await checkScreen(page, 'count-review', project);

        // Back to counting, which now says later changes are recorded, and on to the review again, then post.
        await page.getByRole('button', { name: 'Kembali' }).click();
        await expect(countScan(page)).toBeVisible();
        await expect(page.getByTestId('reviewed-note')).toHaveText(
            'Selisih sudah ditinjau. Perubahan jumlah tercatat di log aktivitas.',
        );
        await review(page).click();
        await expect(page.getByTestId('review-summary')).toBeVisible();
        await page.getByRole('button', { name: 'Posting penyesuaian' }).click();
        await expect(page.getByText(`${number} diposting. 1 produk disesuaikan.`)).toBeVisible();
        await expect(page.getByTestId('posted-summary')).toHaveText(
            '1 produk disesuaikan. Produk yang tidak dihitung tidak diubah.',
        );
        await expect(page.getByRole('button', { name: 'Posting penyesuaian' })).toHaveCount(0);
        await checkScreen(page, 'count-posted', project);

        // Stock = counted - sold since counting, and the document is in the history.
        expect(await stockOf(page, 'P000003')).toBe(penBefore + 2);
        expect(await stockOf(page, 'P000004')).toBe(pencilBefore);
        await page.goto('/stock/documents');
        await page.getByLabel('Jenis').selectOption('SO');
        await expect(page).toHaveURL(/type=SO/);
        await expect(page.locator('[data-action="DOCS-OPEN"]:visible').first()).toContainText(number);
        await page.locator('[data-action="DOCS-OPEN"]:visible').first().click();
        await page.waitForURL(new RegExp(`/stock/documents/${number}$`));
        await expect(page.getByRole('heading', { name: number, level: 1 })).toBeVisible();
        await expect(page.getByText('Diposting').first()).toBeVisible();
        await expect(page.locator('[data-action="DOC-ITEM"]:visible')).toHaveCount(2);
        await expect(page.getByText('+3').filter({ visible: true }).first()).toBeVisible();
        await checkScreen(page, 'count-document', project);

        // A posted count cannot be edited: its sheet is read only.
        await page.goto(countUrl);
        await expect(page.getByTestId('posted-summary')).toBeVisible();
        await expect(countScan(page)).toHaveCount(0);
    });

    test('E2E-INV-02 cancel a count and start one from the stock card', async ({ page }, info) => {
        test.setTimeout(150_000);
        const project = info.project.name;
        await startCount(page);
        const number = (await page.getByRole('heading', { level: 1 }).textContent())!.trim();
        await scanInto(countScan(page), page, PENCIL);
        await qtyField(countRow(page, 'Pensil 2B')).fill('2');
        await qtyField(countRow(page, 'Pensil 2B')).press('Enter');
        await expect(countRow(page, 'Pensil 2B').getByTestId('count-line-status')).toHaveText(/Tersimpan/);

        // The dialog says what cancelling does; Kembali keeps the sheet.
        await page.getByRole('button', { name: 'Batalkan hitungan' }).click();
        const dialog = page.getByRole('dialog', { name: 'Batalkan hitungan?' });
        await expect(dialog.getByText('Hasil hitung di lembar ini tidak dipakai.')).toBeVisible();
        await dialog.getByRole('button', { name: 'Kembali' }).click();
        await expect(dialog).toHaveCount(0);
        await expect(countRows(page)).toHaveCount(1);
        await page.getByRole('button', { name: 'Batalkan hitungan' }).click();
        await page
            .getByRole('dialog', { name: 'Batalkan hitungan?' })
            .getByRole('button', { name: 'Batalkan hitungan' })
            .click();
        await page.waitForURL(/\/stock\/counts$/);
        await expect(page.getByText(`${number} dibatalkan.`)).toBeVisible();
        await page.getByRole('button', { name: 'Dibatalkan', exact: true }).click();
        await expect(page).toHaveURL(/status=CANCELLED/);
        await expect(page.locator('[data-action="COUNTS-OPEN"]:visible').first()).toContainText(number);
        await checkScreen(page, 'counts-cancelled', project);

        // A cancelled count opens read only and never changed any stock.
        await page.locator('[data-action="COUNTS-OPEN"]:visible').first().click();
        await expect(page.getByText('Hasil hitung di lembar ini tidak dipakai.')).toBeVisible();
        await expect(countScan(page)).toHaveCount(0);
        // It lists what was counted, never what the system held.
        await expect(page.getByText('Pensil 2B').filter({ visible: true }).first()).toBeVisible();
        await expect(page.getByText(/Sistem/)).toHaveCount(0);
        expect((await sheetData(page)).lines[0].systemMilli).toBeNull();

        // ITEM-COUNT: the stock card starts a draft whose sheet waits for this product's quantity.
        await page.goto('/stock');
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).focus();
        await hidScan(page, PEN);
        await page.waitForURL(/\/stock\/items\/\d+$/);
        await page.getByRole('button', { name: 'Hitung produk ini' }).click();
        await page.waitForURL(/\/stock\/counts\/\d+$/);
        await expect(page).not.toHaveURL(/product=/);
        await expect(countRows(page)).toHaveCount(1);
        await expect(qtyField(countRow(page, 'Pulpen gel hitam'))).toHaveValue('');
        await expect(qtyField(countRow(page, 'Pulpen gel hitam'))).toBeFocused();
        await expect(page.getByTestId('review-blocked')).toHaveText('Lengkapi jumlah yang ditandai.');
        await page.getByRole('button', { name: 'Batalkan hitungan' }).click();
        await page
            .getByRole('dialog', { name: 'Batalkan hitungan?' })
            .getByRole('button', { name: 'Batalkan hitungan' })
            .click();
        await page.waitForURL(/\/stock\/counts$/);
    });

    test('E2E-INV-02 the shell lists Keluarkan barang and Hitung stok; the Kasir has no access', async ({
        page,
        browser,
    }, info) => {
        const project = info.project.name;
        await page.goto('/stock/counts');
        if (project === 'phone') {
            await page.getByRole('button', { name: 'Menu' }).click();
            const drawer = page.getByRole('dialog');
            await drawer.getByRole('button', { name: 'Stok' }).click();
            await expect(drawer.getByRole('link', { name: 'Hitung stok' })).toHaveAttribute('aria-current', 'page');
            await expect(drawer.getByRole('link', { name: 'Keluarkan barang' })).toBeVisible();
            await expect(drawer.getByRole('link', { name: 'Ringkasan stok' })).not.toHaveAttribute('aria-current');
        } else {
            await expect(
                page.getByRole('navigation', { name: 'Menu' }).getByRole('button', { name: 'Stok' }),
            ).toBeVisible();
        }

        const context = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
        const cashier = await context.newPage();
        await login(cashier, project === 'phone' ? 'kasir1' : 'kasir2', DEMO_PASSWORD);
        for (const path of ['/stock/issue', '/stock/counts', '/stock/counts/1']) {
            const res = await cashier.goto(path);
            expect(res?.status()).toBe(403);
        }
        await context.close();
    });
});
