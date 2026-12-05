import { expect, type Page, test } from '@playwright/test';

import {
    clearToasts,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    imageSize,
    login,
    makeImage,
    ROLES,
} from './helpers';

/*
 * VS2 catalog: E2E-PROD-01 (product add/edit with a photo, barcodes, "Simpan & tambah lagi", deactivate, list
 * No. column / thumbnails / sort / search / filters) and SCR-CATEGORIES. Each run creates uniquely named
 * records, so phone and desktop projects and reruns never collide.
 *
 * Not built in VS2 and therefore not covered: packs (PF-PACK), print labels (PROD-LABELS, P2) and the
 * "+ Kategori baru" dialog in the form (PF-CATEGORY-NEW). Column sort controls exist only in the table
 * (md and up); phones show the numbered two-line list, so sort is asserted on the desktop project.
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
        await page.getByRole('button', { name: 'Nonaktifkan produk' }).click();
        await expect(page.getByText(`${names.a} dinonaktifkan.`)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Aktifkan produk' })).toBeVisible();
        await page.locator('[data-sonner-toast]').getByRole('button', { name: 'Urungkan' }).click();
        await expect(page.getByText(`${names.a} diaktifkan.`)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Nonaktifkan produk' })).toBeVisible();
        await clearToasts(page);
        await page.getByRole('button', { name: 'Nonaktifkan produk' }).click();
        await expect(page.getByRole('button', { name: 'Aktifkan produk' })).toBeVisible();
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
        await page.getByRole('combobox', { name: 'Status' }).selectOption({ label: 'Aktif' });
        await expect(page.getByText('Menampilkan 2 dari 2 produk')).toBeVisible();
        await checkScreen(page, 'products-filtered', project);

        // A filter with no match offers a way back.
        await page.getByRole('combobox', { name: 'Kategori' }).selectOption({ label: 'Kertas' });
        await expect(page.getByText('Menampilkan')).toHaveCount(0);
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
