import { expect, type Locator, type Page, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

import {
    DEMO_PASSWORD,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    hidScan,
    humanType,
    installPrintStub,
    installSoundSpy,
    login,
    makeImage,
    printCalls,
    rupiah,
    sounds,
} from './helpers';

/*
 * VS3 first sale: E2E-POS-01 (open shift, scan, edit, undo, quick cash, change, receipt print, next sale),
 * E2E-POS-02 (scanner robustness; the multiplier, F2 and Ctrl+Enter are in shell-keys.spec.ts, F9 too), E2E-POS-04
 * (lost response, reload during checkout, double click, same-uuid retry) and E2E-POS-06 (catalog grid, chips,
 * cart sheet), and VS13 E2E-POS-03 (Kasir discount through the approval dialog, split payment). Shifts persist across runs, so every test opens one only when none is open; phone uses kasir1
 * and desktop kasir2 (demo cashiers of LTS1). Sales consume demo stock, so tests sell cheap, plentiful items
 * (never P000005, which has two pieces) and never assert absolute stock.
 */

const PEN = '8991234500031'; // P000003 Pulpen gel hitam 0,5 mm, Rp 4.500
const PENCIL = '8991234500048'; // P000004 Pensil 2B, Rp 3.000
const BOOK = '8991234500062'; // P000007 Buku tulis 38 lembar, Rp 4.000
const FOLDER = '8991234500079'; // P000008 Map plastik kancing, Rp 3.500
const UNPRICED = '8991234500086'; // P000011 Lakban bening 2 inci, no price

const authFile = (project: string) => `test-results/.auth/pos-${project}.json`;
const cashier = (project: string) => (project === 'phone' ? 'kasir1' : 'kasir2');
const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

test.describe.configure({ mode: 'serial' });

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
    await installSoundSpy(page);
});

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

const scanField = (page: Page) => page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });
const total = (page: Page) => page.locator('[data-testid=cart-total]:visible').first();

/** Opens the register, opening a shift first when this cashier has none (shifts persist across runs). */
async function openRegister(page: Page, project: string, checkForm = false): Promise<void> {
    await page.goto('/pos');
    const open = page.getByRole('button', { name: 'Buka shift' });
    await expect(scanField(page).or(open)).toBeVisible();
    if (await open.isVisible()) {
        await expect(page.getByRole('heading', { name: 'Buka shift untuk mulai berjualan' })).toBeVisible();
        if (checkForm) await checkScreen(page, 'pos-open-shift', project);
        await page.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
        await expect(page.getByText('Shift dibuka. Selamat berjualan.').first()).toBeVisible();
    }
    await expect(scanField(page)).toBeVisible();
    await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();
}

/** The cart lines: a bottom sheet on phones (opened from the bar), the right column otherwise. */
async function cartScope(page: Page, project: string): Promise<Locator> {
    if (project === 'phone') {
        if (!(await page.getByRole('dialog').isVisible()))
            await page.getByRole('button', { name: /lihat keranjang/ }).click();
        return page.getByRole('dialog');
    }
    return page.getByRole('complementary', { name: 'Keranjang' });
}

async function closeCart(page: Page, project: string): Promise<void> {
    if (project !== 'phone') return;
    const sheet = page.getByRole('dialog', { name: /^Keranjang/ });
    if ((await sheet.count()) > 0) {
        // It may be mid-close (clearing the cart closes it); a missed click is fine, the end state is checked.
        await page
            .getByRole('button', { name: 'Tutup keranjang' })
            .click({ timeout: 2_000 })
            .catch(() => undefined);
    }
    await expect(sheet).toHaveCount(0);
}

const line = (scope: Locator, name: string) => scope.locator('li[data-line]').filter({ hasText: name });

async function payCash(page: Page, tendered: string | 'pas'): Promise<void> {
    await page.getByRole('button', { name: 'Bayar', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: tendered === 'pas' ? 'Uang pas' : tendered, exact: true }).click();
    await dialog.getByRole('button', { name: 'Selesaikan pembayaran' }).click();
}

async function stockOf(page: Page, code: string): Promise<number> {
    const res = await page.request.get('/catalog');
    const data = (await res.json()) as { products: { code: string; stockMilli: number }[] };
    return data.products.find((p) => p.code === code)!.stockMilli;
}

test.describe('VS3 first sale', () => {
    test('E2E-POS-01 shift, scan, edit, undo, quick cash, change, receipt, next sale', async ({ page }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        await openRegister(page, project, true);
        await expect(page.getByText('Scan barang pertama.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Bayar', exact: true })).toBeDisabled();
        await expect(page.getByText(/Keranjang (masih )?kosong/).first()).toBeVisible();
        await checkScreen(page, 'pos-empty', project);

        // Three scans, in the order they arrive (focus outside any field on touch, in the field otherwise).
        await hidScan(page, PEN);
        await expect(page.getByText(/Pulpen gel hitam 0,5 mm, jumlah 1/)).toBeAttached();
        await hidScan(page, PENCIL);
        await hidScan(page, BOOK);
        await expect(total(page)).toHaveText(rupiah(11_500));
        await expect.poll(() => sounds(page).then((s) => s.filter((x) => x === 'success').length)).toBe(3);

        // Quantity edit, increase, decrease.
        let cart = await cartScope(page, project);
        await expect(cart.locator('li[data-line]')).toHaveCount(3);
        await line(cart, 'Pulpen gel hitam')
            .getByRole('button', { name: /^Ubah jumlah/ })
            .click();
        const editor = page.getByRole('dialog', { name: 'Ubah jumlah' });
        await editor.getByLabel(/^Jumlah/).fill('0');
        await editor.getByRole('button', { name: 'Simpan' }).click();
        await expect(editor.getByText('Jumlah tidak valid.')).toBeVisible();
        await editor.getByLabel(/^Jumlah/).fill('3');
        await editor.getByRole('button', { name: 'Simpan' }).click();
        await expect(editor).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(13_500 + 3_000 + 4_000));

        cart = await cartScope(page, project);
        await line(cart, 'Pensil 2B')
            .getByRole('button', { name: /^Tambah satu/ })
            .click();
        await expect(total(page)).toHaveText(rupiah(13_500 + 6_000 + 4_000));
        await line(cart, 'Pensil 2B')
            .getByRole('button', { name: /^Kurangi satu/ })
            .click();
        await expect(total(page)).toHaveText(rupiah(20_500));
        if (project === 'phone') await checkScreen(page, 'pos-cart-sheet', project);

        // Remove with undo (6 s toast).
        await line(cart, 'Buku tulis')
            .getByRole('button', { name: /^Hapus/ })
            .click();
        await expect(line(cart, 'Buku tulis')).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(16_500));
        const toast = page.locator('[data-sonner-toast]').filter({ hasText: 'Dihapus' });
        await expect(toast).toBeVisible();
        await toast.getByRole('button', { name: 'Urungkan' }).click();
        await expect(line(cart, 'Buku tulis')).toHaveCount(1);
        await expect(total(page)).toHaveText(rupiah(20_500));

        // Kosongkan with undo.
        await cart.getByRole('button', { name: 'Kosongkan' }).click();
        await expect(cart.locator('li[data-line]')).toHaveCount(0);
        await page
            .locator('[data-sonner-toast]')
            .filter({ hasText: 'Keranjang dikosongkan' })
            .getByRole('button', { name: 'Urungkan' })
            .click();
        await expect(total(page)).toHaveText(rupiah(20_500));
        await closeCart(page, project);

        // Cart survives a reload (RC-04).
        await page.reload();
        await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(20_500));

        // Payment: quick cash chips for 20.500, change in large type.
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
        await expect(dialog.getByTestId('pay-total')).toHaveText(rupiah(20_500));
        await expect(dialog.getByRole('button', { name: 'Selesaikan pembayaran' })).toBeDisabled();
        await expect(dialog.getByText('Uang kurang Rp 20.500')).toBeVisible();
        await expect(dialog.locator('[data-action="PAY-QUICK"]')).toHaveText([
            'Uang pas',
            '25.000',
            '30.000',
            '40.000',
            '50.000',
        ]);
        await expect(dialog.getByRole('radio', { name: 'QRIS' })).toBeVisible();
        await expect(dialog.getByRole('button', { name: /Tambah metode lain/ })).toBeEnabled();
        await dialog.getByRole('button', { name: '30.000', exact: true }).click();
        await expect(dialog.getByTestId('pay-change')).toHaveText(rupiah(9_500));
        await checkScreen(page, 'pos-pay', project);
        await dialog.getByRole('button', { name: 'Selesaikan pembayaran' }).click();

        const done = page.getByRole('heading', { name: 'Transaksi selesai' });
        await expect(done).toBeVisible();
        const number = (await page.getByTestId('sale-number').textContent())!.trim();
        expect(number).toMatch(/^LTS1-\d{6}-\d{4}$/);
        await expect(page.getByTestId('sale-change')).toHaveText(rupiah(9_500));
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await checkScreen(page, 'pos-done', project);

        // Auto-print is off by default: Cetak struk loads the receipt in the hidden iframe and prints it (stub).
        await page.getByRole('button', { name: 'Cetak struk' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const [printed] = await printCalls(page);
        // KASIR-DEF-002: the device's paper width (58 mm by default) reaches the server.
        expect(printed.url).toBe(`/sales/${number}/receipt?width=58`);
        expect(printed.html).toContain('size: 58mm auto');
        expect(printed.html).toContain(number);
        expect(printed.html).toContain('Pulpen gel hitam 0,5 mm');
        expect(printed.html).toContain('TOTAL');
        expect(printed.html).toContain('20.500');
        expect(printed.html).toContain('Kembalian');
        expect(printed.html).not.toContain('SALINAN');

        // The receipt view itself (SCR-PRINT): opened on its own it offers Cetak. The original was printed above,
        // so the server renders every later receipt of the sale as SALINAN, with or without copy=1 (KASIR-DEF-003).
        const view = await page.context().newPage();
        await view.goto(`/sales/${number}/receipt`);
        await expect(view.getByRole('button', { name: 'Cetak', exact: true })).toBeVisible();
        await expect(view.getByText('SALINAN')).toBeVisible();
        await expect(view.getByText('Tgl')).toBeVisible();
        await expect(view.locator('body')).toContainText(/\d{2}-\d{2}-\d{4} \d{2}:\d{2} WIB/);
        await expectNoDeadControls(view);
        await expectAccessible(view);
        await view.goto(`/sales/${number}/receipt?copy=1`);
        await expect(view.getByText('SALINAN')).toBeVisible();
        await view.close();

        // Next sale by scanning straight away: the scan closes the result panel (IS-16) and starts the cart.
        await hidScan(page, FOLDER);
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(3_500));

        // Second sale: search pick, non-cash (QRIS) and auto-print on this device with 80 mm paper.
        await page.evaluate(() =>
            localStorage.setItem('kasir.device.v1', JSON.stringify({ autoPrint: true, paperWidth: 80 })),
        );
        await page.reload();
        await expect(total(page)).toHaveText(rupiah(3_500));
        await scanField(page).click();
        await humanType(page, 'penghapus');
        const pick = page.getByRole('option', { name: /Penghapus putih kecil/ });
        await expect(pick).toBeVisible();
        await pick.click();
        await expect(total(page)).toHaveText(rupiah(5_500));
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const pay2 = page.getByRole('dialog', { name: 'Pembayaran' });
        await pay2.getByRole('radio', { name: 'QRIS' }).click();
        await pay2.getByLabel('Nomor referensi (opsional)').fill('QR-0001');
        await expect(pay2.getByLabel('Uang diterima')).toHaveCount(0);
        await pay2.getByRole('button', { name: 'Selesaikan pembayaran' }).click();
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        await expect(page.getByText('Struk dikirim ke printer.')).toBeVisible();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const number2 = (await page.getByTestId('sale-number').textContent())!.trim();
        expect((await printCalls(page))[0].url).toBe(`/sales/${number2}/receipt?width=80`);
        expect((await printCalls(page))[0].html).toContain('size: 80mm auto');
        expect((await printCalls(page))[0].html).not.toContain('SALINAN');
        expect((await printCalls(page))[0].html).toContain('QRIS');
        expect((await printCalls(page))[0].html).toContain('Ref QR-0001');

        // Cetak ulang prints the copy (the cashier may reprint).
        await page.getByRole('button', { name: 'Cetak ulang' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(2);
        const copy = (await printCalls(page))[1];
        expect(copy.url).toBe(`/sales/${number2}/receipt?copy=1&width=80`);
        expect(copy.html).toContain('SALINAN');

        await page.getByRole('button', { name: 'Transaksi baru' }).click();
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Bayar', exact: true })).toBeDisabled();
        await page.evaluate(() => localStorage.removeItem('kasir.device.v1'));
    });

    test('E2E-POS-02 scanner robustness: burst vs typing, suffix, double read, dialogs, routing', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        await openRegister(page, project);
        await page.evaluate(() => localStorage.removeItem('kasir.device.v1'));
        const cart = () => page.locator('[data-testid=cart-total]:visible').first();
        const live = page.getByRole('status').filter({ hasText: /, jumlah \d/ });
        const field = scanField(page);

        // Typing at human speed is not a scan: the text stays in the field and nothing is added (IS-05, IS-13).
        await field.click();
        await humanType(page, 'pulpen');
        await expect(field).toHaveValue('pulpen');
        await expect(page.getByRole('option', { name: /Pulpen gel hitam/ })).toBeVisible();
        await expect(cart()).toHaveText(rupiah(0));
        // Enter on text without an exact code lists results and still adds nothing.
        await page.keyboard.press('Enter');
        await expect(cart()).toHaveText(rupiah(0));
        // Esc closes the list and keeps the text.
        await page.keyboard.press('Escape');
        await expect(page.getByRole('option')).toHaveCount(0);
        await expect(field).toHaveValue('pulpen');
        await field.fill('');

        // A typed exact barcode plus Enter is a lookup (IS-07); ArrowDown + Enter picks a result (IS-14).
        await humanType(page, 'P000004');
        await page.keyboard.press('Enter');
        await expect(cart()).toHaveText(rupiah(3_000));
        await expect(field).toHaveValue('');
        await humanType(page, 'buku');
        const option = page.getByRole('option', { name: /Buku tulis/ });
        await expect(option).toBeVisible();
        await page.keyboard.press('ArrowDown');
        await expect(option).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('Enter');
        await expect(cart()).toHaveText(rupiah(7_000));
        await expect(field).toHaveValue('');

        // A burst ended by Enter, and one ended by 100 ms of silence (no suffix), both add and never stay in the field.
        await hidScan(page, PEN);
        await expect(cart()).toHaveText(rupiah(11_500));
        await expect(field).toHaveValue('');
        await hidScan(page, FOLDER, { suffix: null });
        await expect(cart()).toHaveText(rupiah(15_000));
        await expect(field).toHaveValue('');

        // Exact lookups: leading zero barcode, product code in any case; no fuzzy match.
        await hidScan(page, '0012345678905');
        await expect(cart()).toHaveText(rupiah(19_500));
        await hidScan(page, 'p000004');
        await expect(cart()).toHaveText(rupiah(22_500));
        await hidScan(page, '899123450003');
        await expect(page.getByText('Barcode 899123450003 belum terdaftar.')).toBeVisible();
        await expect(cart()).toHaveText(rupiah(22_500));

        // Double read within 250 ms is ignored; a later repeat counts (IS-18). Short codes keep the burst quick.
        await page.keyboard.press('Escape');
        await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
        const before = 22_500;
        await hidScan(page, 'P000004');
        await hidScan(page, 'P000004');
        await expect(cart()).toHaveText(rupiah(before + 3_000));
        await page.waitForTimeout(400);
        await hidScan(page, 'P000004');
        await expect(cart()).toHaveText(rupiah(before + 6_000));
        await expect(live).toBeAttached();

        // Outside any input the scan is routed to the screen (IS-17): the heading has focus here.
        await page.getByRole('heading', { name: /^Kasir/ }).evaluate((el) => {
            el.setAttribute('tabindex', '-1');
            (el as HTMLElement).focus();
        });
        await hidScan(page, 'P000007');
        await expect(cart()).toHaveText(rupiah(before + 6_000 + 4_000));

        // Unknown, unpriced and not-for-sale codes (IS-11, IS-12).
        await hidScan(page, '9999999999999');
        await expect(page.getByText('Barcode 9999999999999 belum terdaftar.')).toBeVisible();
        await expect(page.getByRole('button', { name: '2 barang belum terdaftar' })).toBeVisible();
        await page.getByRole('button', { name: '2 barang belum terdaftar' }).click();
        await page.getByRole('button', { name: 'Tutup 899123450003' }).click();
        await expect(page.getByRole('button', { name: '1 barang belum terdaftar' })).toBeVisible();
        await page.getByRole('button', { name: 'Cari manual' }).click();
        await expect(field).toBeFocused();
        await hidScan(page, UNPRICED);
        await expect(page.getByText('Lakban bening 2 inci belum punya harga jual.')).toBeVisible();
        await hidScan(page, 'P000012');
        await expect(page.getByText('Kantong plastik toko bukan barang jual.')).toBeVisible();
        await hidScan(page, '1'.repeat(70));
        await expect(page.getByText('Kode terlalu panjang (maks. 64 karakter).')).toBeVisible();
        await expect(cart()).toHaveText(rupiah(before + 10_000));
        expect(await sounds(page)).toContain('error');
        await checkScreen(page, 'pos-scan-errors', project);

        // IS-15: a scan while the payment dialog is open never lands in its fields and never commits.
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
        const tendered = dialog.getByLabel('Uang diterima');
        await tendered.click();
        await hidScan(page, PEN);
        await expect(tendered).toHaveValue('');
        await expect(dialog.getByText('Scan diabaikan. Selesaikan atau tutup jendela ini dulu.')).toBeVisible();
        await dialog.getByRole('button', { name: '50.000', exact: true }).focus();
        await hidScan(page, PEN);
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId('pay-total')).toHaveText(rupiah(before + 10_000));
        // The Enter suffix of the burst did not press the focused "50.000" chip (CS-02).
        await expect(tendered).toHaveValue('');
        await expect(dialog.getByRole('button', { name: 'Selesaikan pembayaran' })).toBeDisabled();
        // Esc closes the dialog and returns to the cart, nothing was committed.
        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
        await expect(cart()).toHaveText(rupiah(before + 10_000));

        // Enter right after a burst never activates a focused button (CS-02).
        await page.locator('[data-action="POS-CATALOG-ADD"]', { hasText: 'Map plastik kancing' }).focus();
        await hidScan(page, 'P000007', { suffix: null });
        await page.waitForTimeout(150);
        await page.keyboard.press('Enter');
        await expect(cart()).toHaveText(rupiah(before + 10_000 + 4_000));
        // ...but a deliberate Enter later does (CS-01 allows Enter on a focused control after 500 ms).
        await page.waitForTimeout(600);
        await page.locator('[data-action="POS-CATALOG-ADD"]', { hasText: 'Map plastik kancing' }).focus();
        await page.keyboard.press('Enter');
        await expect(cart()).toHaveText(rupiah(before + 10_000 + 4_000 + 3_500));

        // The whole cart is left alone on the server: nothing was sold. Clear it for the next test.
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toHaveCount(0);
        const scope = await cartScope(page, project);
        await scope.getByRole('button', { name: 'Kosongkan' }).click();
        await closeCart(page, project);
        await expect(cart()).toHaveText(rupiah(0));
    });

    test('E2E-POS-04 lost response, pending re-check after reload, double click, same-uuid retry', async ({
        page,
    }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;
        await openRegister(page, project);

        // The response is lost: the request reaches the server, the page sees a network failure (RC-01).
        let posts = 0;
        let statusBlocked = false;
        await page.route('**/pos/checkout', async (route) => {
            posts++;
            await route.fetch();
            await route.abort('failed');
        });
        await page.route('**/pos/checkout/*', async (route) => {
            if (statusBlocked) await route.abort('failed');
            else await route.continue();
        });

        const stockBefore = await stockOf(page, 'P000004');
        await hidScan(page, PENCIL);
        await payCash(page, 'pas');
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        expect(posts).toBe(1);
        // Recorded exactly once: the stock fell by one piece and a reload shows an empty cart, not a second sale.
        expect(await stockOf(page, 'P000004')).toBe(stockBefore - 1000);
        await page.reload();
        await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(0));
        expect(posts).toBe(1);

        // The status endpoint is unreachable too: the screen stays locked with "Periksa lagi".
        statusBlocked = true;
        const penBefore = await stockOf(page, 'P000003');
        await hidScan(page, PEN);
        await payCash(page, 'pas');
        const dialog = page.getByRole('dialog', { name: 'Pembayaran' });
        await expect(dialog.getByText(/Belum bisa memastikan transaksi tercatat/)).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Selesaikan pembayaran' })).toBeDisabled();
        await expect(dialog.getByRole('button', { name: 'Kembali' })).toBeDisabled();
        await dialog.getByRole('button', { name: 'Periksa lagi' }).click();
        await expect(dialog.getByRole('button', { name: 'Periksa lagi' })).toBeVisible();
        expect(posts).toBe(2);

        // Reload during checkout: the pending uuid is re-checked on load before the cart can be edited (RC-04).
        await page.reload();
        const banner = page.getByText(/Belum bisa memastikan transaksi sebelumnya tercatat/);
        await expect(banner).toBeVisible();
        await expect(page.getByRole('button', { name: 'Bayar', exact: true })).toBeDisabled();
        await expect(page.getByText('Memeriksa transaksi sebelumnya').first()).toBeVisible();
        await hidScan(page, PENCIL);
        await expect(page.getByText('Memeriksa transaksi sebelumnya…').first()).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(4_500));
        await checkScreen(page, 'pos-pending', project);
        statusBlocked = false;
        await page.getByRole('button', { name: 'Periksa lagi' }).click();
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        expect(posts).toBe(2);
        expect(await stockOf(page, 'P000003')).toBe(penBefore - 1000);
        expect(await stockOf(page, 'P000004')).toBe(stockBefore - 1000);
        await page.unroute('**/pos/checkout');

        // Double click: one request, one sale.
        await page.getByRole('button', { name: 'Transaksi baru' }).click();
        const folderBefore = await stockOf(page, 'P000008');
        let clicks = 0;
        await page.route('**/pos/checkout', async (route) => {
            clicks++;
            await route.continue();
        });
        await hidScan(page, FOLDER);
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const pay = page.getByRole('dialog', { name: 'Pembayaran' });
        await pay.getByRole('button', { name: 'Uang pas' }).click();
        await pay.getByRole('button', { name: 'Selesaikan pembayaran' }).dblclick();
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        expect(clicks).toBe(1);
        expect(await stockOf(page, 'P000008')).toBe(folderBefore - 1000);
        await page.unroute('**/pos/checkout');

        // Not recorded: the request never reached the server; "Coba lagi" resends the SAME client_uuid.
        await page.getByRole('button', { name: 'Transaksi baru' }).click();
        const uuids: string[] = [];
        await page.route('**/pos/checkout', async (route) => {
            uuids.push((route.request().postDataJSON() as { client_uuid: string }).client_uuid);
            if (uuids.length === 1) await route.abort('failed');
            else await route.continue();
        });
        const bookBefore = await stockOf(page, 'P000007');
        await hidScan(page, BOOK);
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const pay2 = page.getByRole('dialog', { name: 'Pembayaran' });
        await pay2.getByRole('button', { name: 'Uang pas' }).click();
        await pay2.getByRole('button', { name: 'Selesaikan pembayaran' }).click();
        await expect(pay2.getByText('Belum tercatat. Coba lagi.')).toBeVisible();
        await expect(pay2.getByTestId('pay-total')).toHaveText(rupiah(4_000));
        await pay2.getByRole('button', { name: 'Selesaikan pembayaran' }).click();
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        expect(uuids).toHaveLength(2);
        expect(uuids[1]).toBe(uuids[0]);
        expect(await stockOf(page, 'P000007')).toBe(bookBefore - 1000);
    });

    test('RC-08 price change and server stock refusal keep the cart and flag the lines', async ({ page }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        // The page was loaded with stale catalog data: a cheaper spidol and plenty of stock (the server knows better).
        await page.route('**/catalog', async (route) => {
            const res = await route.fetch();
            const json = (await res.json()) as { products: { code: string; price: number; stockMilli: number }[] };
            const spidol = json.products.find((p) => p.code === 'P000005')!;
            spidol.price = 9_000;
            spidol.stockMilli = 50_000;
            await route.fulfill({ response: res, json });
        });
        await openRegister(page, project);

        await hidScan(page, '8991234500055');
        await expect(total(page)).toHaveText(rupiah(9_000));
        await payCash(page, 'pas');
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(
            page.getByText('Harga 1 barang berubah. Periksa dengan pelanggan, lalu bayar lagi.'),
        ).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(9_500));
        const cart = await cartScope(page, project);
        await expect(line(cart, 'Spidol permanen hitam')).toContainText('harga baru');
        await closeCart(page, project);

        // Three pieces against a stock of two: the line is flagged and Bayar says why.
        const scope = await cartScope(page, project);
        await line(scope, 'Spidol')
            .getByRole('button', { name: /^Tambah satu/ })
            .click();
        await line(scope, 'Spidol')
            .getByRole('button', { name: /^Tambah satu/ })
            .click();
        await closeCart(page, project);
        await payCash(page, 'pas');
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByText('Stok Spidol permanen hitam tidak cukup. Tersedia 2.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Bayar', exact: true })).toBeDisabled();
        await expect(page.getByText('Ada barang dengan stok tidak cukup').first()).toBeAttached();
        const flagged = await cartScope(page, project);
        await expect(flagged.getByText('Stok tidak cukup (tersedia 2 pcs)')).toBeVisible();
        await checkScreen(page, 'pos-stock-flag', project);
        await line(flagged, 'Spidol')
            .getByRole('button', { name: /^Kurangi satu/ })
            .click();
        await expect(flagged.getByText('Stok tidak cukup')).toHaveCount(0);
        await closeCart(page, project);
        await expect(page.getByRole('button', { name: 'Bayar', exact: true })).toBeEnabled();
    });

    test('E2E-POS-06 catalog grid, category chips, cart sheet and layout stability', async ({ page }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        const sha = 'a'.repeat(64);
        const image = await makeImage(page, 320, 240);
        // Pulpen gets a photo that loads slowly; every other product keeps the placeholder.
        await page.route('**/catalog', async (route) => {
            const res = await route.fetch();
            const json = (await res.json()) as { products: { code: string; photo: string | null }[] };
            json.products.find((p) => p.code === 'P000003')!.photo = sha;
            await route.fulfill({ response: res, json });
        });
        await page.route('**/media/products/*', async (route) => {
            await new Promise((r) => setTimeout(r, 700));
            await route.fulfill({ status: 200, contentType: 'image/jpeg', body: image });
        });
        await openRegister(page, project);

        const card = (name: string) => page.locator('[data-action="POS-CATALOG-ADD"]', { hasText: name });
        const pen = card('Pulpen gel hitam');
        await expect(pen).toBeVisible();
        const grid = page.locator('ul').filter({ has: pen });
        const box = async () => (await grid.boundingBox())!;
        const loading = await box();
        await expect(pen.locator('img')).toHaveCount(1);
        await expect
            .poll(() => pen.locator('img').evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0))
            .toBe(true);
        const loaded = await box();
        expect(loaded.height).toBeCloseTo(loading.height, 0);
        expect(loaded.width).toBeCloseTo(loading.width, 0);
        await expect(card('Pensil 2B').locator('[data-placeholder]')).toBeVisible();
        await checkScreen(page, 'pos-grid', project);

        // Category chips filter the grid; the pressed chip says so; scanning ignores the filter.
        const chips = page.locator('[data-action="POS-CATEGORY"]');
        await expect(chips.first()).toHaveText('Semua');
        await expect(chips.first()).toHaveAttribute('aria-pressed', 'true');
        // The import test of products.spec adds categories of its own; the seeded ones stay, in order.
        const names = (await chips.allTextContents()).map((t) => t.trim());
        expect(names.filter((n) => ['Semua', 'Alat Tulis', 'Kertas', 'Map & Arsip'].includes(n))).toEqual([
            'Semua',
            'Alat Tulis',
            'Kertas',
            'Map & Arsip',
        ]);
        await page.getByRole('button', { name: 'Kertas', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Kertas', exact: true })).toHaveAttribute('aria-pressed', 'true');
        await expect(chips.first()).toHaveAttribute('aria-pressed', 'false');
        await expect(card('Buku tulis')).toBeVisible();
        await expect(card('Kertas HVS A4')).toBeVisible();
        await expect(card('Pulpen gel hitam')).toHaveCount(0);
        await hidScan(page, PEN);
        await expect(total(page)).toHaveText(rupiah(4_500));
        await page.getByRole('button', { name: 'Semua', exact: true }).click();

        // A sold-out card is disabled while the outlet blocks negative stock.
        const sold = card('Ordner folio');
        await expect(sold).toBeDisabled();
        await expect(sold).toContainText('Stok habis');

        // A tap adds a line with a sound and a highlight and shows the quantity in the cart.
        const successes = (await sounds(page)).filter((x) => x === 'success').length;
        await card('Map plastik kancing').click();
        await expect(card('Map plastik kancing')).toContainText('di keranjang 1');
        await expect(total(page)).toHaveText(rupiah(8_000));
        await expect.poll(async () => (await sounds(page)).filter((x) => x === 'success').length).toBe(successes + 1);
        await card('Map plastik kancing').click();
        await expect(card('Map plastik kancing')).toContainText('di keranjang 2');

        const cart = await cartScope(page, project);
        await expect(line(cart, 'Map plastik kancing').locator('.flash-highlight')).toBeAttached();
        await expect(line(cart, 'Pulpen gel hitam').locator('img')).toHaveCount(1);
        await closeCart(page, project);

        if (project === 'phone') {
            // The cart bar opens the cart sheet; focus stays inside; Esc closes it; Bayar works from the bar.
            const open = page.getByRole('button', { name: /3 barang · lihat keranjang/ });
            await expect(open).toBeVisible();
            await open.click();
            const sheet = page.getByRole('dialog');
            await expect(sheet).toBeVisible();
            for (let i = 0; i < 14; i++) {
                await page.keyboard.press('Tab');
                expect(await sheet.evaluate((d) => d.contains(document.activeElement))).toBe(true);
            }
            await expectAccessible(page);
            await page.keyboard.press('Escape');
            await expect(sheet).toHaveCount(0);
            await page.getByRole('button', { name: 'Bayar', exact: true }).click();
            await expect(page.getByRole('dialog', { name: 'Pembayaran' })).toBeVisible();
            await page.getByRole('button', { name: 'Kembali' }).click();
            await expect(page.getByRole('dialog')).toHaveCount(0);
        } else {
            await expect(page.getByRole('complementary', { name: 'Keranjang' })).toBeVisible();
            await expect(page.locator('[data-action="POS-CART-SHEET"]')).toHaveCount(0);
        }
    });
});

/**
 * VS13 CAP-22 and CAP-21: a Kasir discount needs an approver's PIN (wrong PIN with the attempts left, the lock message),
 * shows in the summary with the approver's name, can be removed and undone, survives a reload and is sold; the payment
 * dialog then splits the total over a QRIS row and the cash row, refuses non-cash above what is due and recomputes after
 * Hapus metode. The demo approvers are admin1 (Dimas Operasional) and owner1 (Rina Pemilik); only owner1 is locked, so the
 * other specs that use admin1's PIN are not affected, and a repeated run finds owner1 already locked and says so.
 */
test.describe('VS13 discount and split payment', () => {
    const PIN = process.env.DEMO_PIN ?? '246810';
    const WRONG = '135791';

    test('E2E-POS-03 Kasir discount through the approval dialog, then split payment add and remove', async ({
        page,
    }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;
        // Start from an empty cart: the earlier tests leave one in the device draft.
        await page.goto('/pos');
        await page.evaluate(() =>
            Object.keys(localStorage)
                .filter((k) => k.startsWith('kasir.cart.v1.'))
                .forEach((k) => localStorage.removeItem(k)),
        );
        await openRegister(page, project);
        await hidScan(page, PEN);
        await hidScan(page, BOOK);
        await hidScan(page, FOLDER);
        await expect(total(page)).toHaveText(rupiah(12_000));

        // + Diskon: Rp or %, a live preview, the BR-04 messages.
        let cart = await cartScope(page, project);
        await expect(cart.locator('[data-testid=cart-discount]')).toHaveCount(0);
        await cart.getByRole('button', { name: '+ Diskon', exact: true }).click();
        const form = page.getByRole('dialog', { name: 'Diskon', exact: true });
        await expect(form).toBeVisible();
        await expect(form.getByTestId('disc-subtotal')).toHaveText(rupiah(12_000));
        await expect(form.getByRole('button', { name: 'Terapkan' })).toBeDisabled();
        await form.getByLabel('Nilai diskon').fill('20000');
        await expect(form.getByText('Diskon melebihi subtotal.')).toBeVisible();
        await expect(form.getByRole('button', { name: 'Terapkan' })).toBeDisabled();
        await form.getByLabel('Nilai diskon').fill('12000');
        await expect(form.getByText('Diskon tidak boleh menghabiskan seluruh total.')).toBeVisible();
        await form.getByLabel('Nilai diskon').fill('1000');
        await expect(form.getByTestId('disc-preview-amount')).toHaveText(/-Rp\s*1\.000/);
        await expect(form.getByTestId('disc-preview-total')).toHaveText(rupiah(11_000));

        await form.getByRole('radio', { name: '%' }).click();
        await form.getByLabel('Nilai diskon').fill('12,345');
        await expect(form.getByText('Persen paling banyak 100 dengan 2 desimal.')).toBeVisible();
        await form.getByLabel('Nilai diskon').fill('150');
        await expect(form.getByText('Diskon melebihi subtotal.')).toBeVisible();
        await form.getByLabel('Nilai diskon').fill('12,5');
        await expect(form.getByTestId('disc-preview-amount')).toHaveText(/-Rp\s*1\.500/); // 12,5 % of 12.000
        await form.getByLabel('Nilai diskon').fill('10');
        await expect(form.getByTestId('disc-preview-amount')).toHaveText(/-Rp\s*1\.200/);
        await expect(form.getByTestId('disc-preview-total')).toHaveText(rupiah(10_800));
        await checkScreen(page, 'pos-discount', project);

        // Kembali closes with nothing applied; + Diskon again, then Terapkan asks a Kasir for an approver.
        await form.getByRole('button', { name: 'Kembali' }).click();
        await expect(page.getByRole('dialog', { name: 'Diskon', exact: true })).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(12_000));
        cart = await cartScope(page, project);
        await cart.getByRole('button', { name: '+ Diskon', exact: true }).click();
        await form.getByRole('radio', { name: '%' }).click();
        await form.getByLabel('Nilai diskon').fill('10');
        await form.getByRole('button', { name: 'Terapkan' }).click();

        const approval = page.getByRole('dialog', { name: 'Perlu persetujuan' });
        await expect(approval).toBeVisible();
        await expect(approval.getByText(/untuk memberi diskon/)).toBeVisible();
        // GAP-020: the approver reads what the token will back before typing the PIN.
        const approved = approval.getByTestId('approval-summary');
        await expect(approved).toContainText('10%');
        await expect(approved).toContainText('Total setelah diskon');
        await expect(approved).toContainText(/Rp\s*10\.800/);
        const pin = approval.getByLabel('PIN penyetuju');
        // A wrong PIN shows the attempts left and clears the field.
        await approval.getByRole('radio', { name: /Dimas Operasional/ }).click();
        await pin.fill(WRONG);
        await expect(approval.getByText(/PIN salah\. Sisa \d percobaan\./)).toBeVisible();
        await expect(pin).toHaveValue('');
        await checkScreen(page, 'pos-discount-approval', project);

        // Five wrong PINs lock one approver: the lock message names the time and the approver is disabled.
        const owner = approval.getByRole('radio', { name: /Rina Pemilik/ });
        let lockedNow = false;
        for (let i = 0; i < 5 && (await owner.isEnabled()); i++) {
            await owner.click();
            await pin.fill(WRONG);
            await expect(pin).toHaveValue(''); // the answer is in: PIN_INVALID or PIN_LOCKED
            lockedNow = !(await owner.isEnabled());
        }
        if (lockedNow) await expect(approval.getByText(/PIN Rina Pemilik terkunci sampai \d{2}:\d{2}\./)).toBeVisible();
        await expect(owner).toBeDisabled();
        await expect(owner).toContainText('Terkunci sampai');

        // The right PIN of the other approver applies the discount with the approver's name in the summary.
        await approval.getByRole('radio', { name: /Dimas Operasional/ }).click();
        await pin.fill(PIN);
        await expect(page.getByRole('dialog', { name: 'Perlu persetujuan' })).toHaveCount(0);
        cart = await cartScope(page, project);
        await expect(cart.getByTestId('cart-discount-label')).toHaveText('Diskon (disetujui Dimas Operasional)');
        await expect(cart.getByTestId('cart-discount')).toHaveText(/-Rp\s*1\.200/);
        await expect(cart.getByTestId('cart-subtotal')).toHaveText(rupiah(12_000));
        await expect(total(page)).toHaveText(rupiah(10_800));
        await expect(cart.getByRole('button', { name: '+ Diskon', exact: true })).toHaveCount(0);
        await checkScreen(page, 'pos-discount-applied', project);

        // Hapus diskon with Urungkan: the discount and its approval come back whole.
        await cart.getByRole('button', { name: 'Hapus diskon' }).click();
        await expect(cart.getByTestId('cart-discount')).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(12_000));
        await expect(cart.getByRole('button', { name: '+ Diskon', exact: true })).toBeVisible();
        const removed = page.locator('[data-sonner-toast]').filter({ hasText: 'Diskon dihapus' });
        await expect(removed).toBeVisible();
        await removed.getByRole('button', { name: 'Urungkan' }).click();
        await expect(cart.getByTestId('cart-discount-label')).toHaveText('Diskon (disetujui Dimas Operasional)');
        await expect(total(page)).toHaveText(rupiah(10_800));
        await closeCart(page, project);

        // The discount is part of the device draft (RC-04).
        await page.reload();
        await expect(page.locator('[data-action="POS-CATALOG-ADD"]').first()).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(10_800));

        // Split payment: the total is the discounted one; cash first, then + Tambah metode lain.
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const pay = page.getByRole('dialog', { name: 'Pembayaran' });
        await expect(pay.getByTestId('pay-total')).toHaveText(rupiah(10_800));
        await expect(pay.getByTestId('pay-discount')).toHaveText(rupiah(1_200));
        await expect(pay.getByTestId('pay-remaining')).toHaveCount(0);
        await expect(pay.getByRole('button', { name: /Hapus metode/ })).toHaveCount(0);
        await pay.getByRole('button', { name: 'Tambah metode lain' }).click();
        const row1 = pay.getByRole('group', { name: 'Pembayaran 1' });
        const row2 = pay.getByRole('group', { name: 'Pembayaran 2' });
        await expect(row2.getByRole('radio', { name: 'QRIS' })).toHaveAttribute('aria-checked', 'true');
        await expect(row2.getByRole('radio', { name: 'Tunai' })).toHaveCount(0); // at most one cash row (BR-07)
        await expect(pay.getByTestId('pay-remaining')).toHaveText(rupiah(10_800));
        await expect(pay.getByTestId('pay-cash-due')).toHaveText(rupiah(10_800));

        // Non-cash above what is due is refused; the right amount leaves the rest to cash.
        await row2.getByLabel('Jumlah').fill('20000');
        await expect(row2.getByText('Jumlah melebihi sisa tagihan.')).toBeVisible();
        await expect(pay.getByRole('button', { name: 'Selesaikan pembayaran' })).toBeDisabled();
        await row2.getByLabel('Jumlah').fill('5000');
        await row2.getByLabel('Nomor referensi (opsional)').fill('QR-0003');
        await expect(pay.getByTestId('pay-cash-due')).toHaveText(rupiah(5_800));
        await expect(pay.getByTestId('pay-remaining')).toHaveText(rupiah(5_800));
        await expect(pay.getByText('Uang kurang Rp 5.800')).toBeVisible();
        await row1.getByLabel('Uang diterima').fill('10000');
        await expect(pay.getByTestId('pay-remaining')).toHaveText(rupiah(0));
        await expect(pay.getByTestId('pay-change')).toHaveText(rupiah(4_200));
        await expect(pay.getByRole('button', { name: 'Selesaikan pembayaran' })).toBeEnabled();
        await checkScreen(page, 'pos-pay-split', project);

        // Hapus metode recomputes: cash alone owes the whole total again.
        await pay.getByRole('button', { name: 'Hapus metode pembayaran 2' }).click();
        await expect(pay.getByTestId('pay-remaining')).toHaveCount(0);
        await expect(pay.getByText('Uang kurang Rp 800')).toBeVisible();
        await expect(pay.getByRole('button', { name: 'Selesaikan pembayaran' })).toBeDisabled();

        // Add it back and sell: QRIS 5.000 + cash tendered 10.000 → cash applied 5.800, change 4.200 (BR-07).
        await pay.getByRole('button', { name: 'Tambah metode lain' }).click();
        await pay.getByRole('group', { name: 'Pembayaran 2' }).getByLabel('Jumlah').fill('5000');
        await pay.getByRole('group', { name: 'Pembayaran 2' }).getByLabel('Nomor referensi (opsional)').fill('QR-0003');
        await expect(pay.getByTestId('pay-change')).toHaveText(rupiah(4_200));
        await pay.getByRole('button', { name: 'Selesaikan pembayaran' }).click();

        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        const number = (await page.getByTestId('sale-number').textContent())!.trim();
        expect(number).toMatch(/^LTS1-\d{6}-\d{4}$/);
        await expect(page.getByTestId('sale-change')).toHaveText(rupiah(4_200));
        await expect(page.getByRole('dialog')).toHaveCount(0);

        // The sale: the discount line with the approver, both payments, the receipt.
        await page.goto(`/sales/${number}`);
        await expect(page.getByText('Diskon (disetujui Dimas Operasional)')).toBeVisible();
        await expect(page.getByTestId('sale-discount')).toHaveText(/-Rp\s*1\.200/);
        await expect(page.getByTestId('sale-total')).toHaveText(rupiah(10_800));
        await expect(page.getByText('QRIS (QR-0003)')).toBeVisible();
        await expect(page.getByText('Uang diterima')).toBeVisible();
        const receipt = await page.request.get(`/sales/${number}/receipt`);
        const html = await receipt.text();
        expect(html).toContain('Diskon');
        expect(html).toContain('-1.200');
        expect(html).toContain('10.800');
        expect(html).toContain('Ref QR-0003');
    });
});

/*
 * VS13 quick registration (CAP-11, SCR-QREG, IS-11, IS-12, POS-OPEN-RECEIPT, POS-LINE-CORRECT). A Kasir registers an unknown
 * code through the approval dialog (admin1's PIN; the owner may be locked by E2E-POS-03) and the opening count of "Jumlah di toko
 * sekarang" shows as the stock and as a posted count in Riwayat dokumen. An Admin registers directly, from Terima with no price,
 * fills that price on Kasir, attaches a code to a product, corrects a flagged line, keeps a code in the list after Kembali and
 * dismisses it, and opens a receipt from a scan of its number. Everything the demo seed owns stays as it is: the specs create their own
 * products with codes unique to the run and the project (the database outlives a run), and never price Lakban (P000011).
 */
test.describe('VS13 quick registration', () => {
    const PIN = process.env.DEMO_PIN ?? '246810';
    const stamp = String(Date.now()).slice(-8);
    // 13 digits: 899 + run + project + purpose.
    const codeOf = (project: string, n: number) => `899${stamp}${project === 'phone' ? 1 : 2}${n}`;
    const made = new Map<string, { name: string; code: string; number: string }>();

    test('E2E-POS-05 Kasir registers an unknown code through the approval dialog, with its opening count', async ({
        page,
        browser,
    }, info) => {
        test.setTimeout(240_000);
        const project = info.project.name;
        const barcode = codeOf(project, 1);
        const name = `Penghapus ${stamp} ${project}`;
        await page.goto('/pos');
        await page.evaluate(() =>
            Object.keys(localStorage)
                .filter((k) => k.startsWith('kasir.cart.v1.'))
                .forEach((k) => localStorage.removeItem(k)),
        );
        await openRegister(page, project);

        // IS-11: the unknown code is listed with Daftarkan and Cari manual.
        await hidScan(page, barcode);
        await expect(page.getByText(`Barcode ${barcode} belum terdaftar.`)).toBeVisible();
        await expect(page.getByRole('button', { name: '1 barang belum terdaftar' })).toBeVisible();
        await page.getByRole('button', { name: `Daftarkan ${barcode}` }).click();
        const dialog = page.getByRole('dialog', { name: 'Daftarkan barcode' });
        await expect(dialog.getByText(`Barcode ${barcode} belum terdaftar`)).toBeVisible();

        // The Kasir form: price and Jumlah di toko sekarang are required, the button asks for an approval.
        const save = dialog.getByRole('button', { name: 'Simpan (perlu persetujuan)' });
        await expect(dialog.getByRole('radio', { name: 'Produk baru' })).toHaveAttribute('aria-checked', 'true');
        await expect(save).toBeDisabled();
        await expect(dialog.getByLabel('Jumlah di toko sekarang')).toHaveValue('1');
        await expect(
            dialog.getByText('Hitung barang ini di rak dan yang dibawa pelanggan; menjadi stok awal produk.'),
        ).toBeVisible();
        await dialog.getByLabel('Nama produk').fill(name);
        await expect(save).toBeDisabled();
        await dialog.getByLabel('Harga jual').fill('2500');
        await dialog.getByLabel('Jumlah di toko sekarang').fill('0');
        await expect(save).toBeEnabled();
        await save.click();
        await expect(dialog.getByText('Jumlah di toko minimal 1.')).toBeVisible();
        await expect(page.getByRole('dialog', { name: 'Perlu persetujuan' })).toHaveCount(0);
        await dialog.getByLabel('Jumlah di toko sekarang').fill('6');
        await checkScreen(page, 'qreg-new-kasir', project);

        // Enter never saves (the Enter suffix of a scanner must not submit a half-typed product).
        await dialog.getByLabel('Nama produk').press('Enter');
        await expect(page.getByRole('dialog', { name: 'Perlu persetujuan' })).toHaveCount(0);

        // Simpan asks for an approver; the PIN of the right one sends the same commit with the token.
        await save.click();
        const approval = page.getByRole('dialog', { name: 'Perlu persetujuan' });
        await expect(approval.getByText(/untuk mendaftarkan barang atau mengisi harga/)).toBeVisible();
        await expect(approval.getByTestId('approval-summary')).toContainText(name);
        await expect(approval.getByTestId('approval-summary')).toContainText(/Rp\s*2\.500/);
        await approval.getByRole('radio', { name: /Dimas Operasional/ }).click();
        const answered = page.waitForResponse(
            (r) => r.url().endsWith('/products/quick') && r.request().method() === 'POST' && r.status() === 200,
        );
        await approval.getByLabel('PIN penyetuju').fill(PIN);
        const reply = (await (await answered).json()) as {
            mode: string;
            product_code: string;
            number: string;
            barcode: string;
        };
        expect(reply.mode).toBe('new');
        expect(reply.barcode).toBe(barcode);
        expect(reply.number).toMatch(/^SO-LTS1-\d{6}-\d{4}$/);
        made.set(project, { name, code: reply.product_code, number: reply.number });

        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'Produk didaftarkan.' })).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(2_500));
        await expect(page.getByRole('button', { name: /barang belum terdaftar/ })).toHaveCount(0);
        // The opening count is the stock (BR-32): six in the shop.
        expect(await stockOf(page, reply.product_code)).toBe(6_000);

        // Seven against six is flagged; a Kasir cannot count and post, so there is no Koreksi stok (BR-16).
        let cart = await cartScope(page, project);
        await line(cart, name)
            .getByRole('button', { name: /^Ubah jumlah/ })
            .click();
        const editor = page.getByRole('dialog', { name: 'Ubah jumlah' });
        await editor.getByLabel(/^Jumlah/).fill('7');
        await editor.getByRole('button', { name: 'Simpan' }).click();
        await expect(editor).toHaveCount(0);
        cart = await cartScope(page, project);
        await expect(cart.getByText('Stok tidak cukup (tersedia 6 pcs)')).toBeVisible();
        await expect(cart.getByRole('button', { name: /^Koreksi stok/ })).toHaveCount(0);
        await line(cart, name)
            .getByRole('button', { name: /^Ubah jumlah/ })
            .click();
        await editor.getByLabel(/^Jumlah/).fill('1');
        await editor.getByRole('button', { name: 'Simpan' }).click();
        await expect(editor).toHaveCount(0);
        await closeCart(page, project);

        // Sell it: 2.500 cash, and the stock is five.
        await payCash(page, 'pas');
        await expect(page.getByRole('heading', { name: 'Transaksi selesai' })).toBeVisible();
        const sold = (await page.getByTestId('sale-number').textContent())!.trim();
        expect(await stockOf(page, reply.product_code)).toBe(5_000);

        // POS-OPEN-RECEIPT: the number of that sale, scanned without its dashes, offers Buka transaksi (IS-11).
        await hidScan(page, sold.replaceAll('-', ''));
        await expect(page.getByRole('button', { name: /^Daftarkan LTS1/ })).toHaveCount(0);
        await checkScreen(page, 'pos-open-receipt', project);
        await page.getByRole('link', { name: `Buka transaksi ${sold}` }).click();
        await page.waitForURL(`**/sales/${sold}`);
        await expect(page.getByText(name).first()).toBeVisible();

        // The Kasir has no access to Riwayat dokumen; an Admin sees the opening count as a posted count (SO).
        const use = info.project.use;
        const adminContext = await browser.newContext({
            baseURL: use.baseURL,
            locale: 'id-ID',
            timezoneId: 'Asia/Jakarta',
            reducedMotion: 'reduce',
            viewport: use.viewport,
            isMobile: use.isMobile,
            hasTouch: use.hasTouch,
        });
        const admin = await adminContext.newPage();
        await login(admin, 'admin1', DEMO_PASSWORD);
        await admin.goto('/stock/documents?type=SO');
        await expect(admin.getByText(reply.number).filter({ visible: true }).first()).toBeVisible();
        await admin.goto(`/stock/documents/${reply.number}`);
        await expect(admin.getByText(name).filter({ visible: true }).first()).toBeVisible();
        await expect(admin.getByText('Hitung stok').filter({ visible: true }).first()).toBeVisible();
        await adminContext.close();
    });

    test('E2E-POS-05 Admin registers directly, from Terima, attaches, fills a price, corrects stock and dismisses', async ({
        browser,
    }, info) => {
        test.setTimeout(360_000);
        const project = info.project.name;
        const use = info.project.use;
        const earlier = made.get(project);
        expect(earlier, 'the Kasir test registered a product first').toBeDefined();
        const context = await browser.newContext({
            baseURL: use.baseURL,
            locale: 'id-ID',
            timezoneId: 'Asia/Jakarta',
            reducedMotion: 'reduce',
            viewport: use.viewport,
            isMobile: use.isMobile,
            hasTouch: use.hasTouch,
        });
        const page = await context.newPage();
        await installSoundSpy(page);
        await login(page, 'admin1', DEMO_PASSWORD);

        // RCV-REGISTER: Terima registers an unknown code with no price (R6); nothing is received here.
        const unpriced = codeOf(project, 2);
        const unpricedName = `Isolasi ${stamp} ${project}`;
        await page.goto('/stock/receive');
        const receiveField = page.getByRole('combobox', { name: 'Scan atau cari produk' });
        await expect(receiveField).toBeVisible();
        await receiveField.fill(unpriced);
        await receiveField.press('Enter');
        await expect(page.getByText(`Barcode ${unpriced} belum terdaftar.`)).toBeVisible();
        await page.getByRole('button', { name: `Daftarkan ${unpriced}` }).click();
        const rq = page.getByRole('dialog', { name: 'Daftarkan barcode' });
        await expect(rq.getByLabel('Jumlah di toko sekarang')).toHaveCount(0);
        await expect(rq.getByText('Kosongkan bila harga jual belum diketahui.')).toBeVisible();
        await rq.getByLabel('Nama produk').fill(unpricedName);
        await expect(rq.getByRole('button', { name: 'Simpan & tambahkan' })).toBeEnabled();
        await checkScreen(page, 'qreg-new-receive', project);
        await rq.getByRole('button', { name: 'Simpan & tambahkan' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByTestId('receive-line').filter({ hasText: unpricedName })).toBeVisible();

        // Kasir screen, direct: the button has no approval note and no approver is asked.
        await page.goto('/pos');
        await page.evaluate(() =>
            Object.keys(localStorage)
                .filter((k) => k.startsWith('kasir.cart.v1.'))
                .forEach((k) => localStorage.removeItem(k)),
        );
        await openRegister(page, project);
        const direct = codeOf(project, 3);
        const directName = `Stabilo ${stamp} ${project}`;
        await hidScan(page, direct);
        await page.getByRole('button', { name: `Daftarkan ${direct}` }).click();
        const dialog = page.getByRole('dialog', { name: 'Daftarkan barcode' });
        await expect(dialog.getByRole('button', { name: 'Simpan & tambahkan' })).toBeDisabled();
        await dialog.getByLabel('Nama produk').fill(directName);
        await dialog.getByLabel('Harga jual').fill('4000');
        await dialog.getByLabel('Jumlah di toko sekarang').fill('3');
        await dialog.getByRole('button', { name: 'Simpan & tambahkan' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByRole('dialog', { name: 'Perlu persetujuan' })).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(4_000));
        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'Produk didaftarkan.' })).toBeVisible();

        // POS-LINE-CORRECT (BR-16): five against three is flagged; Koreksi stok reviews and posts a count of ten.
        let cart = await cartScope(page, project);
        await line(cart, directName)
            .getByRole('button', { name: /^Ubah jumlah/ })
            .click();
        const editor = page.getByRole('dialog', { name: 'Ubah jumlah' });
        await editor.getByLabel(/^Jumlah/).fill('5');
        await editor.getByRole('button', { name: 'Simpan' }).click();
        await expect(editor).toHaveCount(0);
        cart = await cartScope(page, project);
        await expect(cart.getByText('Stok tidak cukup (tersedia 3 pcs)')).toBeVisible();
        await cart.getByRole('button', { name: /^Koreksi stok/ }).click();
        const correct = page.getByRole('dialog', { name: 'Koreksi stok' });
        await expect(correct.getByText(/Stok di sistem 3\s*pcs/)).toBeVisible();
        await expect(correct.getByRole('button', { name: 'Tinjau koreksi' })).toBeDisabled();
        await correct.getByLabel(/^Jumlah di toko sekarang/).fill('1,5');
        await correct.getByRole('button', { name: 'Tinjau koreksi' }).click();
        await expect(correct.getByText('Jumlah tidak valid.')).toBeVisible();
        await correct.getByLabel(/^Jumlah di toko sekarang/).fill('10');
        await correct.getByRole('button', { name: 'Tinjau koreksi' }).click();
        await expect(correct.getByTestId('correction-review')).toContainText('Stok sistem 3');
        await expect(correct.getByTestId('correction-review')).toContainText('+7');
        await checkScreen(page, 'pos-line-correct', project);
        const posted = page.waitForResponse(
            (r) => r.url().endsWith('/stock/corrections') && r.request().method() === 'POST' && r.status() === 200,
        );
        await correct.getByRole('button', { name: 'Koreksi stok' }).click();
        const corrected = (await (await posted).json()) as { number: string; system_qty_milli: number };
        expect(corrected.system_qty_milli).toBe(3_000);
        await expect(page.getByRole('dialog', { name: 'Koreksi stok' })).toHaveCount(0);
        await expect(
            page.locator('[data-sonner-toast]').filter({ hasText: `Stok ${directName} dikoreksi.` }),
        ).toBeVisible();
        cart = await cartScope(page, project);
        await expect(cart.getByText('Stok tidak cukup')).toHaveCount(0);
        await closeCart(page, project);
        expect(await stockOf(page, (await catalogCode(page, directName))!)).toBe(10_000);

        // QREG-ATTACH: another code becomes a barcode of the product the Kasir registered; a scan then adds it.
        const attach = codeOf(project, 4);
        await hidScan(page, attach);
        await page.getByRole('button', { name: `Daftarkan ${attach}` }).click();
        const second = page.getByRole('dialog', { name: 'Daftarkan barcode' });
        await second.getByRole('radio', { name: 'Tambahkan ke produk lain' }).click();
        await expect(second.getByRole('button', { name: 'Tambahkan barcode' })).toBeDisabled();
        await second.getByLabel('Cari produk').fill(earlier!.name);
        await checkScreen(page, 'qreg-attach', project);
        await second.getByRole('button', { name: new RegExp(earlier!.name) }).click();
        await expect(second.getByText(earlier!.code)).toBeVisible();
        await second.getByRole('button', { name: 'Tambahkan barcode' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.locator('[data-sonner-toast]').filter({ hasText: 'Barcode ditambahkan.' })).toBeVisible();
        await expect(total(page)).toHaveText(rupiah(20_000 + 2_500)); // five Stabilo at 4.000 stay in the cart
        await hidScan(page, attach);
        await expect(total(page)).toHaveText(rupiah(20_000 + 2_500 + 2_500));

        // IS-12 and QREG-PRICE: the product Terima saved without a price offers Isi harga; the price makes it sellable.
        await hidScan(page, unpriced);
        await expect(page.getByText(`${unpricedName} belum punya harga jual.`)).toBeVisible();
        await page.getByRole('button', { name: `Isi harga ${unpricedName}` }).click();
        const priceDialog = page.getByRole('dialog', { name: 'Isi harga' });
        await expect(priceDialog.getByRole('button', { name: 'Simpan harga' })).toBeDisabled();
        await priceDialog.getByLabel('Harga jual').fill('6500');
        await checkScreen(page, 'qreg-price', project);
        await priceDialog.getByRole('button', { name: 'Simpan harga' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(total(page)).toHaveText(rupiah(20_000 + 2_500 + 2_500 + 6_500));

        // QREG-BACK: Kembali keeps the code in the list; Tutup removes it (POS-UNKNOWN-DISMISS).
        const kept = codeOf(project, 5);
        await hidScan(page, kept);
        await expect(page.getByRole('button', { name: '1 barang belum terdaftar' })).toBeVisible();
        await page.getByRole('button', { name: `Daftarkan ${kept}` }).click();
        await page.getByRole('dialog', { name: 'Daftarkan barcode' }).getByRole('button', { name: 'Kembali' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByRole('button', { name: '1 barang belum terdaftar' })).toBeVisible();
        await page.getByRole('button', { name: `Tutup ${kept}` }).click();
        await expect(page.getByRole('button', { name: /barang belum terdaftar/ })).toHaveCount(0);

        // POS-OPEN-RECEIPT, no such sale: the number-shaped code leads to "Struk tidak ditemukan.".
        await hidScan(page, 'LTS1-200101-0001');
        await page.getByRole('link', { name: 'Buka transaksi LTS1-200101-0001' }).click();
        await page.waitForURL(/\/sales\?q=/);
        await expect(page.getByText('Struk tidak ditemukan.')).toBeVisible();
        await context.close();
    });
});

/** The internal code of the catalog product with this name (the Kasir screen shows names, the stock check needs codes). */
async function catalogCode(page: Page, name: string): Promise<string | null> {
    const res = await page.request.get('/catalog');
    const data = (await res.json()) as { products: { code: string; name: string }[] };
    return data.products.find((p) => p.name === name)?.code ?? null;
}
