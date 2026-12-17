import { expect, type Page, test, type TestInfo } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { mkdirSync, readFileSync } from 'node:fs';

import {
    DEMO_PASSWORD,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    hidScan,
    installPrintStub,
    login,
    printCalls,
    ROLES,
    rupiah,
} from './helpers';

/*
 * E2E-SALES-01 (VS7): the sale list and lookup (R-VIEW), the detail with Cetak ulang (SALINAN), a partial return
 * approved by an approver's PIN with its receipt, a void in an open shift, and the Penjualan / Shift tabs.
 * Shifts persist across runs and pos.spec.ts shares the demo cashiers, so each run sells its own two receipts
 * and asserts relative figures only. Phone uses kasir1, desktop kasir2; the approver is admin1 (PIN of the seed).
 */

const PIN = process.env.DEMO_PIN ?? '246810';
const PEN = '8991234500031'; // P000003 Pulpen gel hitam 0,5 mm, Rp 4.500
const PENCIL = '8991234500048'; // P000004 Pensil 2B, Rp 3.000
const FOLDER = '8991234500079'; // P000008 Map plastik kancing, Rp 3.500

const authFile = (project: string) => `test-results/.auth/sales-${project}.json`;
const cashier = (project: string) => (project === 'phone' ? 'kasir1' : 'kasir2');
const otherCashier = (project: string) => (project === 'phone' ? 'kasir2' : 'kasir1');
const cashierName = (project: string) => (project === 'phone' ? 'Sari Kasir' : 'Bayu Kasir');
const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

test.describe.configure({ mode: 'serial' });

// The two receipts of this run: A (3 items, partly returned) and B (one item, voided).
let saleA = '';
let saleB = '';
let returnNo = '';

test.beforeAll(async ({ browser }, info) => {
    mkdirSync('test-results/.auth', { recursive: true });
    const context = await browser.newContext({ baseURL: info.project.use.baseURL, locale: 'id-ID' });
    const page = await context.newPage();
    await login(page, cashier(info.project.name), DEMO_PASSWORD);
    await context.storageState({ path: authFile(info.project.name) });
    await context.close();
});

test.beforeEach(async ({ context, page }, info) => {
    const state = JSON.parse(readFileSync(authFile(info.project.name), 'utf8')) as {
        cookies: Parameters<typeof context.addCookies>[0];
    };
    await context.addCookies(state.cookies);
    await installPrintStub(page);
});

/** A fresh browser context shaped like the running project (viewport, touch), for the other roles. */
function device(info: TestInfo) {
    const use = info.project.use;
    return {
        baseURL: use.baseURL,
        locale: 'id-ID',
        viewport: use.viewport,
        isMobile: use.isMobile,
        hasTouch: use.hasTouch,
    };
}

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

const scanField = (page: Page) => page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });

/** Opens the register, opening a shift first when this cashier has none (shifts persist across runs). */
async function openRegister(page: Page): Promise<void> {
    await page.goto('/pos');
    const open = page.getByRole('button', { name: 'Buka shift' });
    await expect(scanField(page).or(open)).toBeVisible();
    if (await open.isVisible()) {
        await page.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
        await expect(page.getByText('Shift dibuka. Selamat berjualan.').first()).toBeVisible();
    }
    await expect(scanField(page)).toBeVisible();
    await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();
}

/** Scans the codes and pays the exact amount in cash; returns the sale number. */
async function sell(page: Page, codes: string[]): Promise<string> {
    for (const code of codes) await hidScan(page, code);
    await page.getByRole('button', { name: 'Bayar', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Uang pas', exact: true }).click();
    await dialog.getByRole('button', { name: 'Selesaikan pembayaran' }).click();
    await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
    const number = (await page.getByTestId('sale-number').textContent())!.trim();
    expect(number).toMatch(/^LTS1-\d{6}-\d{4}$/);
    return number;
}

const saleLink = (page: Page, number: string) => page.locator(`a[href="/sales/${number}"]:visible`).first();

/** SCR-APPROVAL: choose the approver and type the PIN; the sixth digit submits. */
async function approve(page: Page, name: string, pin: string) {
    const dialog = page.getByRole('dialog', { name: 'Perlu persetujuan' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('radio', { name }).click();
    await dialog.getByLabel('PIN penyetuju').fill(pin);
    return dialog;
}

test.describe('E2E-SALES-01', () => {
    test('two receipts to work on', async ({ page }) => {
        test.setTimeout(120_000);
        await openRegister(page);
        saleA = await sell(page, [PEN, PENCIL, PEN]);
        // The scan after the result panel starts the next sale (IS-16).
        saleB = await sell(page, [FOLDER]);
        expect(saleB).not.toBe(saleA);
    });

    test('list, lookup by scan or number with and without dashes, filters, empty and miss states', async ({
        page,
    }, info) => {
        const project = info.project.name;
        await page.goto('/sales');
        await expect(page.getByRole('heading', { name: 'Transaksi', exact: true })).toBeVisible();
        await expect(saleLink(page, saleA)).toBeVisible();
        await expect(saleLink(page, saleB)).toBeVisible();
        // Kasir: the cashier filter is not offered (R-VIEW), the Shift tab is.
        await expect(page.getByRole('combobox', { name: 'Kasir', exact: true })).toHaveCount(0);
        await expect(page.getByRole('link', { name: 'Shift', exact: true }).first()).toBeVisible();
        await checkScreen(page, 'sales-list', project);

        // SALES-LOOKUP: a typed number that does not exist, then a scan of the receipt code without dashes.
        const field = page.getByLabel('Scan struk atau ketik nomor');
        await field.fill('LTS1-000000-9999');
        await field.press('Enter');
        await expect(page.getByText('Struk tidak ditemukan.')).toBeVisible();
        await expect(page).toHaveURL(/\/sales\?/);
        await checkScreen(page, 'sales-miss', project);

        await field.fill(saleB.toLowerCase());
        await field.press('Enter');
        await page.waitForURL(`**/sales/${saleB}`);
        await page.goto('/sales');
        await expect(saleLink(page, saleA)).toBeVisible();
        await hidScan(page, saleA.replace(/-/g, ''));
        await page.waitForURL(`**/sales/${saleA}`);

        // SALES-FILTER: a period without sales says so and offers Hapus filter.
        await page.goto('/sales');
        await page.getByLabel('Sampai tanggal').fill('2000-01-31');
        await expect(page.getByLabel('Dari tanggal')).toHaveValue('2000-01-31');
        await page.getByLabel('Dari tanggal').fill('2000-01-01');
        await expect(page.getByText('Belum ada transaksi pada periode ini.')).toBeVisible();
        await page.getByRole('button', { name: 'Hapus filter' }).click();
        await expect(saleLink(page, saleA)).toBeVisible();
        // A range longer than 366 days is refused with a message beside the field.
        await page.getByLabel('Dari tanggal').fill('2020-01-01');
        await expect(page.getByText('Rentang tanggal paling lama 366 hari.')).toBeVisible();
    });

    test('detail, Cetak ulang prints a SALINAN, and the shift link', async ({ page }, info) => {
        const project = info.project.name;
        await page.goto('/sales');
        await saleLink(page, saleA).click();
        await page.waitForURL(`**/sales/${saleA}`);
        await expect(page.getByRole('heading', { name: saleA })).toBeVisible();
        await expect(page.getByText('Selesai', { exact: true }).first()).toBeVisible();
        await expect(page.getByTestId('sale-lines')).toContainText('Pulpen gel hitam 0,5 mm');
        await expect(page.getByTestId('sale-total')).toHaveText(rupiah(12_000));
        await expect(page.getByRole('link', { name: /^Shift \d+$/ })).toBeVisible();
        await checkScreen(page, 'sale-detail', project);

        // SALE-REPRINT: the receipt view loads with copy=1 in the hidden iframe and prints (stub).
        await page.getByRole('button', { name: 'Cetak ulang' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const [printed] = await printCalls(page);
        expect(printed.url).toBe(`/sales/${saleA}/receipt?copy=1&width=58`);
        expect(printed.html).toContain('SALINAN');
        expect(printed.html).toContain(saleA);
    });

    test('partial return with the approver PIN, its result and receipt', async ({ page }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        await page.goto(`/sales/${saleA}`);
        await page.getByRole('link', { name: 'Retur', exact: true }).click();
        await page.waitForURL(`**/sales/${saleA}/return`);
        await expect(page.getByRole('heading', { name: 'Retur', exact: true })).toBeVisible();

        const submit = page.getByRole('button', { name: 'Simpan retur' });
        await expect(submit).toBeDisabled();
        await expect(page.getByText('Isi jumlah retur minimal satu barang.')).toBeVisible();
        await expect(page.getByTestId('return-refund')).toHaveText(rupiah(0));

        // More than was sold is refused beside the field; one pen of two is Rp 4.500 (BR-12).
        const pen = page.getByRole('listitem').filter({ hasText: 'Pulpen gel hitam' });
        const qty = pen.getByLabel(/^Jumlah retur/);
        await qty.fill('3');
        await expect(pen.getByText('Jumlah retur melebihi sisa yang bisa diretur (2 pcs).')).toBeVisible();
        await expect(submit).toBeDisabled();
        await qty.fill('1');
        await expect(page.getByTestId('return-refund')).toHaveText(rupiah(4_500));

        // BR-11: Rusak does not restock by default, any other reason does.
        const restock = pen.getByRole('checkbox', { name: 'Kembalikan ke stok' });
        await page.getByRole('radio', { name: 'Rusak' }).click();
        await expect(restock).toHaveAttribute('aria-checked', 'false');
        await page.getByRole('radio', { name: 'Lainnya' }).click();
        await expect(page.getByText('Tulis alasan retur.')).toBeVisible();
        await page.getByRole('radio', { name: 'Salah barang' }).click();
        await expect(restock).toHaveAttribute('aria-checked', 'true');
        await expect(page.getByRole('radio', { name: 'Tunai' })).toHaveAttribute('aria-checked', 'true');

        // RET-ALL fills every line to its maximum, and the refund is the whole receipt.
        await page.getByRole('button', { name: 'Retur semua' }).click();
        await expect(qty).toHaveValue('2');
        await expect(page.getByTestId('return-refund')).toHaveText(rupiah(12_000));
        await qty.fill('1');
        await page.getByRole('button', { name: 'Retur semua' }).click();
        await page.getByLabel(/^Jumlah retur Pensil/).fill('0');
        await qty.fill('1');
        await expect(page.getByTestId('return-refund')).toHaveText(rupiah(4_500));
        await checkScreen(page, 'return-form', project);

        // A Kasir needs an approver (SCR-APPROVAL): a wrong PIN shows the attempts left, the right one saves.
        await submit.click();
        const dialog = await approve(page, 'Dimas Operasional', '135791');
        await expect(dialog.getByText(/PIN salah\. Sisa \d percobaan\./)).toBeVisible();
        await expect(dialog.getByLabel('PIN penyetuju')).toHaveValue('');
        await checkScreen(page, 'approval', project);
        await dialog.getByLabel('PIN penyetuju').fill(PIN);

        await expect(page.getByRole('heading', { name: 'Retur tersimpan' })).toBeVisible();
        returnNo = (await page.getByTestId('return-number').textContent())!.trim();
        expect(returnNo).toMatch(/^RT-LTS1-\d{6}-\d{4}$/);
        await expect(page.getByTestId('return-refund-done')).toHaveText(rupiah(4_500));
        await checkScreen(page, 'return-done', project);

        // RET-PRINT: the return receipt says RETUR and the original number.
        await page.getByRole('button', { name: 'Cetak struk retur' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const [printed] = await printCalls(page);
        expect(printed.url).toBe(`/returns/${returnNo}/receipt?width=58`);
        expect(printed.html).toContain('RETUR');
        expect(printed.html).toContain(saleA);

        // Back to the sale: the return is listed with its receipt, and the sale can no longer be voided.
        await page.getByRole('link', { name: 'Kembali' }).click();
        await page.waitForURL(`**/sales/${saleA}`);
        await expect(page.getByTestId('sale-returns')).toContainText(returnNo);
        await expect(page.getByTestId('sale-lines')).toContainText('Diretur 1');
        await expect(page.getByRole('button', { name: `Struk retur ${returnNo}` })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Batalkan transaksi' })).toHaveCount(0);
        await expect(
            page.getByText('Transaksi ini tidak bisa dibatalkan: sudah ada retur. Gunakan Retur.'),
        ).toBeVisible();
        await page.getByRole('button', { name: `Struk retur ${returnNo}` }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        await checkScreen(page, 'sale-with-return', project);
    });

    test('void in the open shift with a reason and the approver PIN', async ({ page }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        await page.goto(`/sales/${saleB}`);
        await page.getByRole('button', { name: 'Batalkan transaksi' }).click();
        const dialog = page.getByRole('dialog', { name: 'Batalkan transaksi' });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByText(/Stok dikembalikan dan uang Rp\s3\.500 keluar dari laci shift ini\./),
        ).toBeVisible();
        const confirm = dialog.getByRole('button', { name: 'Batalkan transaksi' });
        await expect(confirm).toBeDisabled();
        await expect(dialog.getByText('Pilih alasan pembatalan.').last()).toBeVisible();
        await dialog.getByRole('radio', { name: 'Lainnya' }).click();
        await expect(dialog.getByText('Tulis alasan pembatalan.').last()).toBeVisible();
        await expect(confirm).toBeDisabled();
        await dialog.getByRole('radio', { name: 'Salah input' }).click();
        await expect(confirm).toBeEnabled();
        await checkScreen(page, 'void-dialog', project);

        // The approver's PIN comes next; Kembali there returns to the reason dialog with nothing saved.
        await confirm.click();
        const approval = page.getByRole('dialog', { name: 'Perlu persetujuan' });
        await expect(approval).toBeVisible();
        await expect(approval.getByTestId('approval-summary')).toContainText(saleB);
        await approval.getByRole('button', { name: 'Kembali' }).click();
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('radio', { name: 'Salah input' })).toHaveAttribute('aria-checked', 'true');
        await confirm.click();
        await approve(page, 'Dimas Operasional', PIN);

        await expect(page.getByText(`Transaksi ${saleB} dibatalkan.`)).toBeVisible();
        await expect(page.getByText(/^Dibatalkan pada /)).toBeVisible();
        await expect(page.getByText('Alasan: Salah input')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Batalkan transaksi' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Cetak ulang' })).toHaveCount(0);
        await checkScreen(page, 'sale-voided', project);
    });

    test('status filter and the Penjualan / Shift tabs', async ({ page }, info) => {
        const project = info.project.name;
        await page.goto('/sales');
        await page.getByLabel('Status').selectOption('VOIDED');
        await expect(saleLink(page, saleB)).toBeVisible();
        await expect(saleLink(page, saleA)).toHaveCount(0);
        await page.getByLabel('Status').selectOption('COMPLETED');
        await expect(saleLink(page, saleA)).toBeVisible();
        await expect(saleLink(page, saleB)).toHaveCount(0);
        await page.getByLabel('Status').selectOption('');
        await expect(saleLink(page, saleB)).toBeVisible();

        // SALES-TAB-SHIFTS, then the shift of the sale lists its sales (SHIFT-OPEN-SALE) and SHIFTS-TAB-SALES leads back.
        await page.getByRole('link', { name: 'Shift', exact: true }).first().click();
        await page.waitForURL('**/shifts');
        await expect(page.getByRole('heading', { name: 'Shift', exact: true })).toBeVisible();
        await page.getByRole('link', { name: 'Penjualan', exact: true }).first().click();
        await page.waitForURL('**/sales');

        await saleLink(page, saleA).click();
        await page.getByRole('link', { name: /^Shift \d+$/ }).click();
        await page.waitForURL(/\/shifts\/\d+$/);
        const list = page.getByTestId('shift-sales');
        await expect(list.locator(`a[href="/sales/${saleA}"]`)).toBeVisible();
        await expect(list.locator(`a[href="/sales/${saleB}"]`)).toContainText('Dibatalkan');
        await checkScreen(page, 'shift-sales', project);
        await list.locator(`a[href="/sales/${saleA}"]`).click();
        await page.waitForURL(`**/sales/${saleA}`);
    });

    test('Admin Operasional lists every cashier; another Kasir opens a receipt by its exact number only', async ({
        browser,
    }, info) => {
        const project = info.project.name;

        const adminContext = await browser.newContext(device(info));
        const admin = await adminContext.newPage();
        await installPrintStub(admin);
        await login(admin, ROLES.admin);
        await admin.goto('/sales');
        await expect(admin.getByRole('combobox', { name: 'Kasir', exact: true })).toBeVisible();
        await admin.getByRole('combobox', { name: 'Kasir', exact: true }).selectOption({ label: cashierName(project) });
        await expect(saleLink(admin, saleA)).toBeVisible();
        await expect(admin.getByRole('combobox', { name: 'Kasir', exact: true })).toHaveValue(/\d+/);
        await checkScreen(admin, 'sales-list-admin', project);
        await admin.goto(`/sales/${saleA}`);
        await expect(admin.getByRole('button', { name: 'Cetak ulang' })).toBeVisible();
        await adminContext.close();

        // R-VIEW: another Kasir does not see the sale in the list, but a scan of its exact number opens it
        // (a Kasir holds sales.reprint, so Cetak ulang is there).
        const otherContext = await browser.newContext(device(info));
        const other = await otherContext.newPage();
        await installPrintStub(other);
        await login(other, otherCashier(project), DEMO_PASSWORD);
        await other.goto('/sales');
        await expect(other.getByLabel('Scan struk atau ketik nomor')).toBeVisible();
        await expect(saleLink(other, saleA)).toHaveCount(0);
        await hidScan(other, saleA);
        await other.waitForURL(`**/sales/${saleA}`);
        await expect(other.getByRole('heading', { name: saleA })).toBeVisible();
        await expect(other.getByRole('button', { name: 'Cetak ulang' })).toBeVisible();
        await expectNoDeadControls(other);
        await otherContext.close();
    });

    test('KASIR-F17-306 guides closed-shift users from disabled SALE-RETURN to open shift and back', async ({
        browser,
    }, info) => {
        test.setTimeout(90_000);
        const context = await browser.newContext({
            baseURL: info.project.use.baseURL,
            viewport: info.project.use.viewport,
            isMobile: info.project.use.isMobile,
            hasTouch: info.project.use.hasTouch,
            locale: 'id-ID',
        });
        const page = await context.newPage();
        await installPrintStub(page);
        await login(page, 'admin_nopin', DEMO_PASSWORD);

        const closeOwnShift = async () => {
            await page.goto('/pos');
            const raw = await page.locator('script[data-page="app"]').textContent();
            const own = (JSON.parse(raw ?? '{}') as { props: { ownShift: { id: number } | null } }).props.ownShift;
            if (!own) return;
            const xsrf = decodeURIComponent(
                (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '',
            );
            const headers = {
                'X-XSRF-TOKEN': xsrf,
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            const probeRes = await page.request.post(`/shifts/${own.id}/count`, {
                headers,
                data: { client_uuid: randomUUID(), counted_cash: 0 },
            });
            const probe = (await probeRes.json()) as { expected_cash: number };
            await page.request.post(`/shifts/${own.id}/count`, {
                headers,
                data: { client_uuid: randomUUID(), counted_cash: probe.expected_cash },
            });
            await page.request.post(`/shifts/${own.id}/close`, {
                headers,
                data: { client_uuid: randomUUID() },
            });
        };

        try {
            await closeOwnShift();
            await page.goto(`/sales/${saleA}`);
            const returnBtn = page.getByRole('button', { name: 'Retur', exact: true });
            await expect(returnBtn).toBeDisabled();
            await expect(returnBtn).toHaveAttribute('aria-describedby', 'sale-return-shift-reason');
            const reason = page.locator('#sale-return-shift-reason');
            await expect(reason).toContainText('Buka shift dulu untuk mengembalikan uang.');

            await reason.getByRole('link', { name: 'Buka shift' }).click();
            await page.waitForURL(
                (url) => url.pathname === '/pos' && url.searchParams.get('return_to') === `/sales/${saleA}/return`,
            );
            await page.getByLabel('Uang di laci sekarang (modal awal)').fill('50000');
            await page.getByRole('button', { name: 'Buka shift' }).click();
            await page.waitForURL(`**/sales/${saleA}/return`);
            await expect(page.getByRole('heading', { name: 'Retur', exact: true })).toBeVisible();
        } finally {
            await closeOwnShift();
            await context.close();
        }
    });
});
