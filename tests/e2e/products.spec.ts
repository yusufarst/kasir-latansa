import { expect, type Page, test } from '@playwright/test';

import {
    clearToasts,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    imageSize,
    installPrintStub,
    login,
    makeImage,
    printCalls,
    ROLES,
} from './helpers';

/*
 * VS2 catalog: E2E-PROD-01 (product add/edit with a photo, barcodes, "Simpan & tambah lagi", deactivate, list
 * No. column / thumbnails / sort / search / filters) and SCR-CATEGORIES. Each run creates uniquely named
 * records, so phone and desktop projects and reruns never collide.
 *
 * VS13 adds the label part of E2E-PROD-01 (PROD-LABELS: Jumlah, Ukuran and Kode, the refusal of a code that
 * does not fit, the print view through the print stub) and SCR-IMPORT (template download, a file with row
 * errors that saves nothing, a clean file that creates the products, categories and opening stock).
 *
 * VS13 also covers packs (PF-PACK) in the form. KASIR-GAP-011 adds "+ Kategori baru" (PF-CATEGORY-NEW), the stock-card
 * link (PF-STOCK) and Nonaktifkan / Aktifkan from the list (PROD-TOGGLE). Column
 * sort controls exist only in the table (md and up); phones show the numbered two-line list, so sort is
 * asserted on the desktop project.
 *
 */

const stamp = `${Date.now() % 100000000}`;
const shot = (name: string, project: string) => ({
    path: `test-results/screens/${project}-${name}.png`,
    fullPage: true,
});

async function checkScreen(page: Page, name: string, project: string): Promise<void> {
    await expectNoDeadControls(page);
    await expectAccessible(page);
    if (project === 'phone') await expectPhoneLayout(page);
    await page.screenshot(shot(name, project));
}

/** Opens a product from the list by searching its name (the list shows the matching row as a link). */
async function openByName(page: Page, name: string): Promise<void> {
    await page.goto('/products');
    await page.getByRole('textbox', { name: 'Scan atau cari produk' }).fill(name);
    await page.keyboard.press('Enter');
    await page
        .getByRole('link', { name: new RegExp(name) })
        .first()
        .click();
    await page.waitForURL(/\/products\/\d+\/edit$/);
}

/** Submits the form with Simpan and waits for the redirect and toast. */
async function save(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Simpan', exact: true }).click();
    await page.waitForURL(/\/products$/);
    await expect(page.getByText('Produk disimpan.').first()).toBeVisible();
}

test.describe.configure({ mode: 'serial' });

test.describe('VS2 catalog', () => {
    test('E2E-PROD-01 photo: pick, preview, replace, cancel, remove, undo, wrong type, 6000x4000 shrink', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        const name = `Uji Foto ${project} ${stamp}`;
        await login(page, ROLES.owner);

        await page.goto('/products/create');
        await checkScreen(page, 'product-form', project);

        // Ambil foto exists only on the phone viewport and asks the rear camera.
        const camera = page.getByRole('button', { name: 'Ambil foto' });
        if (project === 'phone') {
            await expect(camera).toBeVisible();
            await expect(page.locator('input[type=file][capture="environment"]')).toHaveCount(1);
        } else {
            await expect(camera).toHaveCount(0);
        }
        const input = page.locator('input[type=file]:not([capture])');

        // A wrong type is refused inline and nothing is staged.
        await input.setInputFiles({ name: 'catatan.txt', mimeType: 'text/plain', buffer: Buffer.from('bukan foto') });
        await expect(page.getByText('Format foto harus JPG, PNG, atau WebP.', { exact: true })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Pilih foto' })).toBeVisible();
        await expect(page.getByText('Foto baru siap')).toHaveCount(0);

        // A 6000 x 4000 photo is shrunk in the browser: the staged preview is 2400 x 1600.
        const big = await makeImage(page, 6000, 4000, 'image/jpeg', 30);
        await input.setInputFiles({ name: 'besar.jpg', mimeType: 'image/jpeg', buffer: big });
        await expect(page.getByText('Foto baru siap: besar.jpg.')).toBeVisible();
        await expect(page.getByText('Baru', { exact: true })).toBeVisible();
        await expect(page.getByText('Format foto harus JPG, PNG, atau WebP.')).toHaveCount(0);
        const preview = page.locator('fieldset img[src^="blob:"]');
        await expect(preview).toBeVisible();
        const staged = await imageSize(page, (await preview.getAttribute('src'))!);
        expect(staged).toEqual({ width: 2400, height: 1600 });
        expect(Math.max(staged.width, staged.height)).toBeLessThanOrEqual(2400);

        // Replace with a small PNG: preview follows, the file is re-encoded as JPEG and keeps its size.
        await expect(page.getByRole('button', { name: 'Ganti foto' })).toBeVisible();
        const small = await makeImage(page, 800, 600, 'image/png', 120);
        await input.setInputFiles({ name: 'kecil.png', mimeType: 'image/png', buffer: small });
        await expect(page.getByText('Foto baru siap: kecil.jpg.')).toBeVisible();
        expect(await imageSize(page, (await preview.getAttribute('src'))!)).toEqual({ width: 800, height: 600 });

        // Batalkan foto baru drops it.
        await page.getByRole('button', { name: 'Batalkan foto baru' }).click();
        await expect(page.getByText('Foto baru siap')).toHaveCount(0);
        await expect(preview).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Pilih foto' })).toBeVisible();

        // Pick the large one again and save with the product.
        await input.setInputFiles({ name: 'besar.jpg', mimeType: 'image/jpeg', buffer: big });
        await expect(page.getByText('Foto baru siap: besar.jpg.')).toBeVisible();
        await page.getByLabel('Nama produk').fill(name);
        await page.getByLabel('Harga jual').fill('7500');
        await save(page);

        // The list shows a real thumbnail for it (and a placeholder is not an img).
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).fill(name);
        await page.keyboard.press('Enter');
        const thumb = page.locator('img[src*="-thumb.webp"]').filter({ visible: true });
        await expect(thumb).toHaveCount(1);
        await expect.poll(() => thumb.evaluate((el: HTMLImageElement) => el.naturalWidth)).toBeGreaterThan(0);
        await checkScreen(page, 'products-search', project);

        // The stored photo is at most 1600 px on its long edge (server re-encode of the 2400 px upload).
        await page
            .getByRole('link', { name: new RegExp(name) })
            .first()
            .click();
        await page.waitForURL(/\/products\/\d+\/edit$/);
        const saved = page.locator('fieldset img[src*="-card.webp"]');
        await expect(saved).toBeVisible();
        const cardUrl = (await saved.getAttribute('src'))!;
        const full = await imageSize(page, cardUrl.replace('-card.webp', '.webp'));
        expect(Math.max(full.width, full.height)).toBeLessThanOrEqual(1600);
        expect(full).toEqual({ width: 1600, height: 1067 });
        await checkScreen(page, 'product-edit', project);

        // Replace the saved photo with a different one.
        await expect(page.getByRole('button', { name: 'Ganti foto' })).toBeVisible();
        await input.setInputFiles({ name: 'ganti.png', mimeType: 'image/png', buffer: small });
        await expect(page.getByText('Foto baru siap: ganti.jpg.')).toBeVisible();
        await save(page);
        await openByName(page, name);
        const replaced = (await page.locator('fieldset img[src*="-card.webp"]').getAttribute('src'))!;
        expect(replaced).not.toBe(cardUrl);

        // Hapus foto, Urungkan hapus, then remove for real.
        await page.getByRole('button', { name: 'Hapus foto' }).click();
        await expect(page.getByText('Foto akan dihapus setelah Anda menekan Simpan.')).toBeVisible();
        await expect(page.locator('fieldset img')).toHaveCount(0);
        await page.getByRole('button', { name: 'Urungkan hapus' }).click();
        await expect(page.getByText('Foto akan dihapus')).toHaveCount(0);
        await expect(page.locator('fieldset img[src*="-card.webp"]')).toBeVisible();
        await page.getByRole('button', { name: 'Hapus foto' }).click();
        await save(page);

        await openByName(page, name);
        await expect(page.locator('fieldset img')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Pilih foto' })).toBeVisible();

        // The product now appears under "Belum ada foto".
        await page.goto('/products');
        await page.getByRole('textbox', { name: 'Scan atau cari produk' }).fill(name);
        await page.keyboard.press('Enter');
        await expect(page.getByText('Menampilkan 1 dari 1 produk')).toBeVisible();
        await page.getByRole('checkbox', { name: 'Belum ada foto' }).click();
        await expect(page.getByRole('link', { name: new RegExp(name) }).first()).toBeVisible();
    });

    test('E2E-PROD-01 barcodes, Simpan & tambah lagi, list No./sort/filter/search, deactivate', async ({
        page,
    }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;
        const prefix = `Uji Katalog ${project} ${stamp}`;
        const names = { a: `${prefix} A`, b: `${prefix} B`, c: `${prefix} C` };
        const code = `E2E${project[0]}${stamp}`;
        const barcodes = { a: `${code}1`, a2: `${code}2` };
        await login(page, ROLES.admin);

        await page.goto('/products');
        await checkScreen(page, 'products', project);
        await page.locator('[data-action="PROD-ADD"]:visible').first().click();
        await page.waitForURL(/\/products\/create$/);

        // A: category, price, two barcodes; checks around the barcode chips.
        await page.getByLabel('Nama produk').fill(names.a);
        await page.getByRole('combobox', { name: 'Kategori' }).selectOption({ label: 'Alat Tulis' });
        await page.getByLabel('Harga jual').fill('12500');
        const field = page.getByLabel('Scan atau ketik barcode');
        const add = page.getByRole('button', { name: 'Tambah', exact: true });
        await field.fill(barcodes.a);
        await add.click();
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(barcodes.a)).toBeVisible();
        // Enter adds the second code without submitting the form.
        await field.fill(barcodes.a2);
        await field.press('Enter');
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(barcodes.a2)).toBeVisible();
        await expect(page).toHaveURL(/\/products\/create$/);
        // Duplicate in the list, and a code owned by another product.
        await field.fill(barcodes.a);
        await field.press('Enter');
        await expect(page.getByText('Barcode ini sudah ada di daftar.')).toBeVisible();
        await field.fill('8991234500017');
        await field.press('Enter');
        await expect(page.getByText(/Barcode sudah dipakai oleh Kertas HVS A4/)).toBeVisible();
        // A pending (typed, not added) barcode blocks saving.
        await page.getByRole('button', { name: 'Simpan', exact: true }).click();
        await expect(
            page.getByText('Tekan Tambah untuk memasukkan barcode ini ke daftar, atau hapus isinya.'),
        ).toBeVisible();
        await expect(page).toHaveURL(/\/products\/create$/);
        await field.fill('');
        // Remove then Urungkan puts the code back.
        await page.getByRole('button', { name: `Hapus barcode ${barcodes.a2}` }).click();
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(barcodes.a2)).toHaveCount(0);
        await expect(page.getByText(`Barcode ${barcodes.a2} dihapus.`)).toBeVisible();
        await page.locator('[data-sonner-toast]').getByRole('button', { name: 'Urungkan' }).click();
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(barcodes.a2)).toBeVisible();
        await clearToasts(page);

        // Simpan & tambah lagi: saved, the form is blank again but keeps unit and category.
        await page.getByRole('button', { name: 'Simpan & tambah lagi' }).click();
        await expect(page.getByText('Produk disimpan.')).toBeVisible();
        await expect(page.getByLabel('Nama produk')).toHaveValue('');
        await expect(page.getByRole('combobox', { name: 'Kategori' })).toHaveValue(/\d+/);
        await expect(page.getByRole('list', { name: 'Daftar barcode' })).toHaveCount(0);
        await clearToasts(page);

        // B: priced lower, saved and add again; C: no price, saved normally.
        await page.getByLabel('Nama produk').fill(names.b);
        await page.getByRole('combobox', { name: 'Kategori' }).selectOption({ label: 'Tanpa kategori' });
        await page.getByLabel('Harga jual').fill('4500');
        await page.getByRole('button', { name: 'Simpan & tambah lagi' }).click();
        await expect(page.getByText('Produk disimpan.')).toBeVisible();
        await expect(page.getByLabel('Nama produk')).toHaveValue('');
        await page.getByLabel('Nama produk').fill(names.c);
        await field.fill(`${code}3`);
        await field.press('Enter');
        // PF-CATEGORY-NEW (KASIR-GAP-011): a new category is saved, selected, and the typed values stay.
        const category = `Kategori ${project} ${stamp}`;
        await page.getByRole('button', { name: 'Kategori baru' }).click();
        const dialog = page.getByRole('dialog', { name: 'Kategori baru' });
        await dialog.getByLabel('Nama kategori').fill(category);
        await dialog.getByRole('button', { name: 'Tambah kategori' }).click();
        await expect(dialog).toHaveCount(0);
        await expect(page.getByText('Kategori ditambahkan.')).toBeVisible();
        await expect(page.getByRole('combobox', { name: 'Kategori' }).locator('option:checked')).toHaveText(category);
        await expect(page.getByLabel('Nama produk')).toHaveValue(names.c);
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(`${code}3`)).toBeVisible();
        // Still the new-product form, with the unit and category "Simpan & tambah lagi" carried: the dialog never left it.
        await expect(page).toHaveURL(/\/products\/create(\?.*)?$/);
        await clearToasts(page);
        await save(page);

        // Search by name lists the three rows numbered 1..3 (name order).
        const search = page.getByRole('textbox', { name: 'Scan atau cari produk' });
        await search.fill(prefix);
        await page.keyboard.press('Enter');
        await expect(page.getByText('Menampilkan 3 dari 3 produk')).toBeVisible();
        const rows =
            project === 'phone' ? page.locator('ul[aria-label="Daftar produk"] > li') : page.locator('tbody tr');
        await expect(rows).toHaveCount(3);
        for (let i = 0; i < 3; i++) {
            await expect(rows.nth(i)).toContainText(project === 'phone' ? `${i + 1}.` : new RegExp(`^${i + 1}`));
        }
        await expect(rows.nth(0)).toContainText(names.a);
        await expect(rows.nth(2)).toContainText(names.c);
        await expect(rows.nth(2)).toContainText('Belum ada harga');
        // Placeholders: no photo, so no thumbnail image.
        await expect(page.locator('img[src*="-thumb.webp"]').filter({ visible: true })).toHaveCount(0);
        await checkScreen(page, 'products-list', project);

        if (project === 'desktop') {
            await expect(page.getByRole('columnheader', { name: 'No.' })).toBeVisible();
            const price = page.getByRole('button', { name: 'Harga jual' });
            await price.click();
            await expect(page.getByRole('columnheader', { name: 'Harga jual' })).toHaveAttribute(
                'aria-sort',
                'ascending',
            );
            await expect(rows.nth(0)).toContainText(names.c);
            await expect(rows.nth(1)).toContainText(names.b);
            await expect(rows.nth(2)).toContainText(names.a);
            await expect(rows.nth(0).locator('td').first()).toHaveText('1');
            await price.click();
            await expect(page.getByRole('columnheader', { name: 'Harga jual' })).toHaveAttribute(
                'aria-sort',
                'descending',
            );
            await expect(rows.nth(0)).toContainText(names.a);
            await expect(rows.nth(2).locator('td').first()).toHaveText('3');
            await page.getByRole('columnheader', { name: 'Produk' }).getByRole('button').click();
            await expect(page.getByRole('columnheader', { name: 'Produk' })).toHaveAttribute('aria-sort', 'ascending');
            await expect(rows.nth(0)).toContainText(names.a);
        }

        // PROD-FILTER: Belum ada harga, Kategori, Status.
        await page.getByRole('checkbox', { name: 'Belum ada harga' }).click();
        await expect(page.getByText('Menampilkan 1 dari 1 produk')).toBeVisible();
        await expect(rows.nth(0)).toContainText(names.c);
        await page.getByRole('checkbox', { name: 'Belum ada harga' }).click();
        await expect(page.getByText('Menampilkan 3 dari 3 produk')).toBeVisible();
        await page.getByRole('combobox', { name: 'Kategori' }).selectOption({ label: 'Alat Tulis' });
        await expect(page.getByText('Menampilkan 1 dari 1 produk')).toBeVisible();
        await expect(rows.nth(0)).toContainText(names.a);
        await page.getByRole('combobox', { name: 'Kategori' }).selectOption({ label: 'Semua kategori' });
        await expect(page.getByText('Menampilkan 3 dari 3 produk')).toBeVisible();

        // Exact barcode opens the product for editing, with both codes.
        await search.fill(barcodes.a2);
        await page.keyboard.press('Enter');
        await page.waitForURL(/\/products\/\d+\/edit$/);
        await expect(page.getByRole('heading', { name: 'Ubah produk' })).toBeVisible();
        await expect(page.getByLabel('Nama produk')).toHaveValue(names.a);
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(barcodes.a)).toBeVisible();
        await expect(page.getByLabel('Kode')).not.toHaveValue('');

        // Edit: change the price and drop a barcode, then check it.
        await page.getByLabel('Harga jual').fill('13000');
        await page.getByRole('button', { name: `Hapus barcode ${barcodes.a2}` }).click();
        await save(page);
        await clearToasts(page);
        await page.goto('/products');
        await search.fill(barcodes.a2);
        await page.keyboard.press('Enter');
        await expect(page).toHaveURL(/\/products\?/);
        await expect(page.getByRole('link', { name: new RegExp(names.a) })).toHaveCount(0);

        // Scan miss: a fast burst of keystrokes (scanner) for an unknown code shows the message.
        await search.fill('');
        await search.pressSequentially('0000111122223', { delay: 4 });
        await page.keyboard.press('Enter');
        await expect(
            page.getByRole('status').filter({ hasText: 'Barcode 0000111122223 tidak ditemukan.' }),
        ).toBeVisible();
        await expect(page.getByRole('status').getByRole('link', { name: 'Tambah produk' })).toBeVisible();

        // Deactivate A from its form: badge, undo via the toast, then deactivate again.
        await openByName(page, names.a);
        await expect(page.getByLabel('Harga jual')).toHaveValue('13000');
        // PF-STOCK (KASIR-GAP-011): the stock card of this product.
        await page.getByRole('link', { name: 'Lihat kartu stok' }).click();
        await page.waitForURL(/\/stock\/items\/\d+$/);
        await expect(page.getByRole('heading', { name: names.a })).toBeVisible();
        await page.goBack();
        await page.waitForURL(/\/products\/\d+\/edit$/);
        await page.getByRole('button', { name: 'Nonaktifkan produk' }).click();
        await expect(page.getByText(`${names.a} dinonaktifkan.`)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Aktifkan produk' })).toBeVisible();
        await page.locator('[data-sonner-toast]').getByRole('button', { name: 'Urungkan' }).click();
        await expect(page.getByText(`${names.a} diaktifkan.`)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Nonaktifkan produk' })).toBeVisible();
        await clearToasts(page);
        await page.getByRole('button', { name: 'Nonaktifkan produk' }).click();
        await expect(page.getByRole('button', { name: 'Aktifkan produk' })).toBeVisible();
        // Wait for this toast: otherwise the flash can still be pending and arrive on the list page.
        await expect(page.getByText(`${names.a} dinonaktifkan.`)).toBeVisible();
        await clearToasts(page);

        // Status filter: Nonaktif shows only A; Aktif the other two.
        await page.goto('/products');
        await search.fill(prefix);
        await page.keyboard.press('Enter');
        await expect(page.getByText('Menampilkan 3 dari 3 produk')).toBeVisible();
        await page.getByRole('combobox', { name: 'Status' }).selectOption({ label: 'Nonaktif' });
        await expect(page.getByText('Menampilkan 1 dari 1 produk')).toBeVisible();
        await expect(rows.nth(0)).toContainText(names.a);
        await expect(rows.nth(0)).toContainText('Nonaktif');
        // PROD-TOGGLE (KASIR-GAP-011) from the list: Aktifkan leaves the Nonaktif filter; Urungkan brings it back.
        await page.getByRole('button', { name: `Aktifkan ${names.a}` }).click();
        await expect(page.getByText(`${names.a} diaktifkan.`)).toBeVisible();
        await expect(page.getByText('Menampilkan 1 dari 1 produk')).toHaveCount(0);
        await expect(page.locator('[data-sonner-toast]')).toHaveCount(1);
        await page.locator('[data-sonner-toast]').getByRole('button', { name: 'Urungkan' }).click();
        await expect(page.getByText(`${names.a} dinonaktifkan.`)).toBeVisible();
        await expect(page.getByText('Menampilkan 1 dari 1 produk')).toBeVisible();
        await expect(page.getByRole('button', { name: `Aktifkan ${names.a}` })).toBeVisible();
        await clearToasts(page);
        await page.getByRole('combobox', { name: 'Status' }).selectOption({ label: 'Aktif' });
        await expect(page.getByText('Menampilkan 2 dari 2 produk')).toBeVisible();
        await checkScreen(page, 'products-filtered', project);

        // A filter with no match offers a way back.
        await page.getByRole('combobox', { name: 'Kategori' }).selectOption({ label: 'Kertas' });
        await expect(page.getByText('Menampilkan')).toHaveCount(0);
    });

    test('E2E-PROD-01 packs: add with a barcode, validation, edit, a used pack keeps its size, remove', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        const name = `Uji Kemasan ${project} ${stamp}`;
        const packBarcode = `PK${project[0]}${stamp}`;
        await login(page, ROLES.admin);

        await page.goto('/products/create');
        await page.getByLabel('Nama produk').fill(name);
        const toggle = page.getByRole('button', { name: /Kemasan \(opsional\)/ });
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await expect(page.getByTestId('pack-section')).toHaveCount(0);
        await toggle.click();
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        await page.getByRole('button', { name: 'Tambah kemasan' }).click();
        await page.getByLabel('Nama kemasan').fill('Dus');
        await page.getByLabel('Isi (pcs)').fill('1');
        const barcode = page.getByLabel('Barcode kemasan (opsional)');
        await barcode.fill(packBarcode);
        await barcode.press('Enter'); // a scanner's Enter never submits the form
        await expect(page).toHaveURL(/\/products\/create$/);
        await page.getByRole('button', { name: 'Simpan', exact: true }).click();
        await expect(page.getByText('Isi kemasan harus bilangan bulat lebih dari 1.')).toBeVisible();
        await expect(page).toHaveURL(/\/products\/create$/);
        await page.getByLabel('Isi (pcs)').fill('12');
        await expect(page.getByText('1 Dus = 12 pcs')).toBeVisible();
        await checkScreen(page, 'product-pack', project);
        await save(page);

        // The saved pack and its barcode reach the catalog that Terima, Keluarkan and Kasir load.
        type CatalogProduct = {
            id: number;
            name: string;
            packs: { id: number; factorMilli: number }[];
            barcodes: { code: string; packId: number | null }[];
        };
        const catalogProduct = async (): Promise<CatalogProduct> =>
            ((await (await page.request.get('/catalog')).json()) as { products: CatalogProduct[] }).products.find(
                (p) => p.name === name,
            )!;
        const saved = await catalogProduct();
        expect(saved.packs).toHaveLength(1);
        expect(saved.packs[0].factorMilli).toBe(12_000);
        expect(saved.barcodes).toEqual([{ code: packBarcode, packId: saved.packs[0].id }]);

        // The edit form opens the section with the saved pack.
        await openByName(page, name);
        await expect(page.getByRole('button', { name: /Kemasan \(opsional\)/ })).toHaveAttribute(
            'aria-expanded',
            'true',
        );
        await expect(page.getByLabel('Nama kemasan')).toHaveValue('Dus');
        await expect(page.getByLabel('Isi (pcs)')).toHaveValue('12');
        await expect(page.getByLabel('Barcode kemasan (opsional)')).toHaveValue(packBarcode);

        // A stock document uses the pack: its size is locked from then on, the name stays editable.
        const token = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN');
        const receipt = await page.request.post('/stock/receive', {
            data: {
                client_uuid: crypto.randomUUID(),
                lines: [
                    { product_id: saved.id, entered_qty_milli: 2_000, unit_cost: 24_000, pack_id: saved.packs[0].id },
                ],
            },
            headers: {
                'X-XSRF-TOKEN': decodeURIComponent(token?.value ?? ''),
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        expect(receipt.ok()).toBe(true);
        await page.reload();
        await expect(page.getByLabel('Isi (pcs)')).toBeDisabled();
        await expect(page.getByText('Isi dikunci karena kemasan ini sudah dipakai dokumen stok.')).toBeVisible();
        await page.getByLabel('Nama kemasan').fill('Kardus');
        await save(page);
        expect((await catalogProduct()).packs).toHaveLength(1);

        // Removing a used pack deactivates it: gone from the catalog and the form, its barcode released.
        await openByName(page, name);
        await page.getByRole('button', { name: /^Nonaktifkan kemasan/ }).click();
        await expect(page.getByTestId('pack-row')).toHaveCount(0);
        await save(page);
        const after = await catalogProduct();
        expect(after.packs).toHaveLength(0);
        expect(after.barcodes).toHaveLength(0);
        await openByName(page, name);
        await expect(page.getByTestId('pack-row')).toHaveCount(0);
    });

    test('E2E-PROD-01 print labels: quantity, size, code, a code that does not fit, the print view', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        const name = `Uji Label ${project} ${stamp}`;
        // Letters only, so it cannot shrink into the compact digit set: far wider than any label here.
        const longCode = `LBL${project[0].toUpperCase()}${Number(stamp).toString(36).toUpperCase()}ZQXWVTUSRP`;
        await installPrintStub(page);
        await login(page, ROLES.admin);

        await page.goto('/products/create');
        await page.getByLabel('Nama produk').fill(name);
        await page.getByLabel('Harga jual').fill('9000');
        const field = page.getByLabel('Scan atau ketik barcode');
        await field.fill(longCode);
        await field.press('Enter');
        await expect(page.getByRole('list', { name: 'Daftar barcode' }).getByText(longCode)).toBeVisible();
        // Labels need a saved product: the create form has no Cetak label.
        await expect(page.getByRole('button', { name: 'Cetak label' })).toHaveCount(0);
        await save(page);
        await clearToasts(page);

        await openByName(page, name);
        const id = /\/products\/(\d+)\/edit$/.exec(page.url())![1];
        const code = await page.getByLabel('Kode', { exact: true }).inputValue();
        expect(code).not.toBe('');
        await page.getByRole('button', { name: 'Cetak label' }).click();
        const dialog = page.getByRole('dialog', { name: 'Cetak label' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByLabel('Jumlah')).toHaveValue('1');
        await expect(dialog.getByLabel('Ukuran')).toHaveValue('58');
        await expect(dialog.getByLabel('Kode')).toHaveValue(code);
        await expect(dialog.getByRole('button', { name: 'Cetak 1 label' })).toBeVisible();
        await checkScreen(page, 'label-dialog', project);

        // The quantity is checked in the dialog, before anything is asked of the server.
        await dialog.getByLabel('Jumlah').fill('0');
        await dialog.getByRole('button', { name: 'Cetak label' }).click();
        await expect(dialog.getByText('Jumlah label 1 sampai 200.')).toBeVisible();
        expect(await printCalls(page)).toHaveLength(0);

        // Three labels of the internal code on a 58 mm roll.
        await dialog.getByLabel('Jumlah').fill('3');
        await dialog.getByRole('button', { name: 'Cetak 3 label' }).click();
        await expect(dialog).toBeHidden();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const roll = (await printCalls(page))[0];
        const rollUrl = new URL(roll.url, 'http://localhost');
        expect(rollUrl.pathname).toBe(`/products/${id}/labels`);
        expect(rollUrl.searchParams.get('qty')).toBe('3');
        expect(rollUrl.searchParams.get('size')).toBe('58');
        expect(rollUrl.searchParams.get('code')).toBe(code);
        expect(roll.html.match(/class="label"/g)).toHaveLength(3);
        expect(roll.html).toContain('<svg');
        expect(roll.html).toContain(name);
        expect(roll.html).not.toMatch(/Rp\s*9\.000/);

        // A4: 30 labels fill one sheet of 24 and part of a second.
        await page.getByRole('button', { name: 'Cetak label' }).click();
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Jumlah').fill('30');
        await dialog.getByLabel('Ukuran').selectOption('a4');
        await dialog.getByRole('button', { name: 'Cetak 30 label' }).click();
        await expect(dialog).toBeHidden();
        await expect.poll(async () => (await printCalls(page)).length).toBe(2);
        const sheet = (await printCalls(page))[1];
        expect(new URL(sheet.url, 'http://localhost').searchParams.get('size')).toBe('a4');
        expect(sheet.html.match(/class="label"/g)).toHaveLength(30);
        expect(sheet.html.match(/class="sheet"/g)).toHaveLength(2);

        // A barcode of the product that does not fit the roll is refused in the dialog, not printed.
        await page.getByRole('button', { name: 'Cetak label' }).click();
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Kode').selectOption(longCode);
        await dialog.getByRole('button', { name: 'Cetak 1 label' }).click();
        await expect(dialog.getByText('Kode terlalu panjang untuk label ini.')).toBeVisible();
        await expect(dialog).toBeVisible();
        expect(await printCalls(page)).toHaveLength(2);
        await checkScreen(page, 'label-refused', project);
        // Back to the internal code, which fits.
        await dialog.getByLabel('Kode').selectOption(code);
        await dialog.getByRole('button', { name: 'Cetak 1 label' }).click();
        await expect(dialog).toBeHidden();
        await expect.poll(async () => (await printCalls(page)).length).toBe(3);
    });

    test('SCR-IMPORT template, a file with errors saves nothing, a clean file creates products and opening stock', async ({
        page,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        const category = `Impor ${project} ${stamp}`;
        const names = [`Uji Impor ${project} ${stamp} A`, `Uji Impor ${project} ${stamp} B`];
        const header = 'Nama produk,Kode produk,Barcode,Kategori,Satuan,Harga jual,Stok minimum,Stok awal,Harga beli';
        const csv = (lines: string[]) => ({
            name: 'produk.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(`${header}\n${lines.join('\n')}\n`, 'utf8'),
        });
        await login(page, ROLES.admin);

        await page.goto('/products');
        await page.locator('[data-action="PROD-IMPORT"]:visible').first().click();
        await page.waitForURL(/\/products\/import$/);
        await expect(page.getByRole('heading', { name: 'Impor produk', level: 1 })).toBeVisible();
        await checkScreen(page, 'import', project);

        // IMP-TEMPLATE downloads an .xlsx.
        const download = page.waitForEvent('download');
        await page.getByRole('link', { name: 'Unduh template' }).click();
        expect((await download).suggestedFilename()).toMatch(/\.xlsx$/);

        // Nothing to check yet.
        await expect(page.getByRole('button', { name: 'Periksa file' })).toBeDisabled();

        // A wrong type is refused in the page.
        await page
            .locator('#import-file')
            .setInputFiles({ name: 'foto.png', mimeType: 'image/png', buffer: Buffer.from('x') });
        await expect(page.getByText('Format file harus .xlsx atau .csv.')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Periksa file' })).toBeDisabled();

        // A file with one bad row: the preview names the row and the commit button asks to fix it first.
        await page
            .locator('#import-file')
            .setInputFiles(
                csv([
                    `${names[0]},,,${category},pcs,12500,,12,8000`,
                    `${names[1]},,,${category},pcs,dua belas ribu,,3,8000`,
                ]),
            );
        await page.getByRole('button', { name: 'Periksa file' }).click();
        await expect(page.getByTestId('import-totals')).toContainText('2 baris dibaca: 1 siap, 1 perlu diperbaiki.');
        await expect(
            page.getByText('Harga jual harus angka rupiah tanpa desimal, mis. 12500.').filter({ visible: true }),
        ).toBeVisible();
        await expect(page.getByRole('button', { name: 'Perbaiki 1 baris dulu' })).toBeDisabled();
        await checkScreen(page, 'import-errors', project);

        // Ganti file clears the preview; the check saved nothing.
        await page.getByRole('button', { name: 'Ganti file' }).click();
        await expect(page.getByTestId('import-preview')).toHaveCount(0);
        await page.goto(`/products?q=${encodeURIComponent(`Uji Impor ${project} ${stamp}`)}`);
        await expect(page.getByText('Menampilkan')).toHaveCount(0);
        await page.goto('/products/import');

        // A clean file: two products, one new category, two opening stock lines.
        await page
            .locator('#import-file')
            .setInputFiles(
                csv([`${names[0]},,,${category},pcs,12500,,12,8000`, `${names[1]},,,${category},pcs,4500,,3,2500`]),
            );
        await page.getByRole('button', { name: 'Periksa file' }).click();
        await expect(page.getByTestId('import-totals')).toContainText('2 baris dibaca: 2 siap.');
        await expect(page.getByTestId('import-totals')).toContainText('1 kategori baru, 2 produk dengan stok awal.');
        await expect(page.getByRole('button', { name: 'Impor 2 produk' })).toBeEnabled();
        await checkScreen(page, 'import-preview', project);
        await page.getByRole('button', { name: 'Impor 2 produk' }).click();
        const done = page.getByTestId('import-done');
        await expect(done).toContainText('Impor selesai: 2 produk, 2 stok awal.');
        await expect(done).toContainText('1 kategori baru dibuat.');
        await expect(done).toContainText(/Stok awal tercatat di dokumen TB/);
        // The sticky bar is gone after the import, so the result is not covered.
        await expect(page.getByRole('button', { name: 'Impor 2 produk' })).toHaveCount(0);
        await checkScreen(page, 'import-done', project);

        // The products are in the catalog under the new category.
        await page.goto(`/products?q=${encodeURIComponent(`Uji Impor ${project} ${stamp}`)}`);
        await expect(page.getByText('Menampilkan 2 dari 2 produk')).toBeVisible();
        await expect(
            page.getByRole('combobox', { name: 'Kategori' }).locator('option', { hasText: category }),
        ).toHaveCount(1);
    });

    test('SCR-CATEGORIES add, rename, deactivate with Urungkan', async ({ page }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        const original = `Uji Kat ${project} ${stamp}`;
        const renamed = `${original} baru`;
        // admin_nopin: the sign-in throttle is per username and the other specs already sign in as the others.
        await login(page, 'admin_nopin');

        await page.goto('/products');
        await page.locator('[data-action="PROD-CATEGORIES"]:visible').first().click();
        await page.waitForURL(/\/categories$/);
        await checkScreen(page, 'categories', project);

        await page.getByLabel('Nama kategori').fill(original);
        await page.getByRole('button', { name: 'Tambah kategori' }).click();
        await expect(page.getByText('Kategori ditambahkan.')).toBeVisible();
        await expect(page.getByText(original, { exact: true })).toBeVisible();
        // The server keeps names unique, ignoring case.
        await page.getByLabel('Nama kategori').fill(original.toUpperCase());
        await page.getByRole('button', { name: 'Tambah kategori' }).click();
        await expect(page.getByText('Nama kategori sudah dipakai.')).toBeVisible();
        await page.getByLabel('Nama kategori').fill('');
        await clearToasts(page);

        // Rename through the dialog.
        await page.getByRole('button', { name: `Ubah ${original}` }).click();
        const dialog = page.getByRole('dialog', { name: 'Ubah kategori' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Simpan' })).toBeDisabled();
        await dialog.getByLabel('Nama kategori').fill(renamed);
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(dialog).toBeHidden();
        await expect(page.getByText('Kategori disimpan.')).toBeVisible();
        await expect(page.getByText(renamed, { exact: true })).toBeVisible();
        await expect(page.getByText(original, { exact: true })).toHaveCount(0);
        await clearToasts(page);

        // Deactivate, Urungkan from the toast, deactivate again.
        const toggle = (verb: string) => page.getByRole('button', { name: `${verb} ${renamed}` });
        await toggle('Nonaktifkan').click();
        await expect(
            page.getByText(`Kategori ${renamed} dinonaktifkan. Produknya tetap memakai kategori ini.`),
        ).toBeVisible();
        await expect(toggle('Aktifkan')).toBeVisible();
        await page.locator('[data-sonner-toast]').getByRole('button', { name: 'Urungkan' }).click();
        await expect(page.getByText(`Kategori ${renamed} diaktifkan.`)).toBeVisible();
        await expect(toggle('Nonaktifkan')).toBeVisible();
        await clearToasts(page);
        await toggle('Nonaktifkan').click();
        await expect(toggle('Aktifkan')).toBeVisible();
        await checkScreen(page, 'categories-changed', project);

        // An inactive category is no longer offered in the product filter.
        await page.goto('/products');
        await expect(
            page.getByRole('combobox', { name: 'Kategori' }).locator('option', { hasText: renamed }),
        ).toHaveCount(0);
    });
});
