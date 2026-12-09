import { type BrowserContext, expect, type Page, test } from '@playwright/test';

import {
    clearToasts,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    DEMO_PASSWORD,
    installPrintStub,
    printCalls,
    ROLES,
} from './helpers';

/*
 * VS10 administration: the settings parts of E2E-ADMIN-01 (outlet and receipt, payment methods, units; the
 * user parts live in access.spec.ts) and a pass over the audit viewer (SCR-AUDIT). The setup checklist of Beranda is in setup-checklist.spec.ts; it is
 * not part of this hub. Every run uses its own stamped names, so phone and desktop projects and reruns never collide.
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

const row = (page: Page, text: string) => page.locator('li:not([data-sonner-toast])').filter({ hasText: text });

/** Signs in once per project and role, then reuses the session cookies: sign-in is throttled to 5 a minute. */
const sessions = new Map<string, Parameters<BrowserContext['addCookies']>[0]>();
async function signIn(page: Page, project: string, username: string): Promise<void> {
    const key = `${project}:${username}`;
    const cookies = sessions.get(key);
    if (cookies) {
        await page.context().addCookies(cookies);
        return;
    }
    // The sign-in request is sent directly: the landing page of a role is another slice's concern here.
    await page.goto('/login');
    const xsrf = (await page.context().cookies()).find((c) => c.name === 'XSRF-TOKEN')?.value ?? '';
    const response = await page.request.post('/login', {
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(xsrf), Accept: 'application/json' },
        data: { username, password: DEMO_PASSWORD },
    });
    expect(response.ok(), `sign-in of ${username}`).toBe(true);
    sessions.set(key, await page.context().cookies());
}

test.describe.configure({ mode: 'serial' });

test.describe('VS10 administration', () => {
    test('E2E-ADMIN-01 hub lists every settings area for the Owner and only the permitted ones for others', async ({
        page,
    }, info) => {
        await signIn(page, info.project.name, ROLES.owner);
        await page.goto('/admin');
        for (const id of ['ADM-OUTLET', 'ADM-PAY', 'ADM-UNITS', 'ADM-USERS', 'ADM-AUDIT']) {
            await expect(page.locator(`[data-action="${id}"]`).first()).toBeVisible();
        }
        await checkScreen(page, 'admin-hub', info.project.name);

        // The setup checklist (P2) and any sound or install control are absent, not disabled.
        await expect(page.getByText('Persiapan outlet')).toHaveCount(0);

        // Admin Operasional has none of these permissions (R2): the page is refused outright.
        await page.context().clearCookies();
        await signIn(page, info.project.name, ROLES.admin);
        for (const path of [
            '/admin/outlet',
            '/admin/payment-methods',
            '/admin/units',
            '/admin/audit',
            '/admin/users',
        ]) {
            const response = await page.goto(path);
            expect(response?.status(), path).toBe(403);
        }
    });

    test('E2E-ADMIN-01 outlet and receipt: save, code read-only, edit conflict, test receipt', async ({
        page,
        browser,
    }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        const footer = `Terima kasih ${project} ${stamp}`;
        await installPrintStub(page);
        await signIn(page, info.project.name, ROLES.owner);
        await page.goto('/admin');
        await page.locator('[data-action="ADM-OUTLET"]:visible').first().click();
        await page.waitForURL(/\/admin\/outlet$/);
        await checkScreen(page, 'outlet', project);

        // The outlet code is shown as text, never as a field.
        await expect(page.getByTestId('outlet-code')).toHaveText('LTS1');
        await expect(page.getByLabel('Kode outlet')).toHaveCount(0);
        const save = page.getByRole('button', { name: 'Simpan', exact: true });
        await expect(save).toBeDisabled();

        // Validation keeps the input and marks the field.
        const name = page.getByLabel('Nama outlet');
        const original = await name.inputValue();
        await name.fill('   ');
        await save.click();
        await expect(page.getByText('Nama outlet wajib diisi.')).toBeVisible();
        await name.fill(original);

        await page.getByLabel('Teks di bawah struk (opsional)').fill(footer);
        await page.getByRole('radio', { name: /^Izinkan/ }).check();
        await save.click();
        await expect(page.getByText('Pengaturan disimpan.').first()).toBeVisible();
        await clearToasts(page);

        await page.reload();
        await expect(page.getByLabel('Teks di bawah struk (opsional)')).toHaveValue(footer);
        await expect(page.getByRole('radio', { name: /^Izinkan/ })).toBeChecked();
        await expect(page.getByTestId('outlet-code')).toHaveText('LTS1');

        // The test receipt prints the saved text through the hidden iframe at the device paper width.
        await page.getByRole('button', { name: 'Cetak struk uji' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const [call] = await printCalls(page);
        expect(call.url).toBe('/settings/device/test-receipt?width=58');
        expect(call.html).toContain('STRUK UJI');
        expect(call.html).toContain(footer);

        // A second session that loaded the same version is refused with the contract message and writes nothing.
        const other = await browser.newContext({
            baseURL: info.project.use.baseURL,
            viewport: info.project.use.viewport,
        });
        const page2 = await other.newPage();
        await page2.context().addCookies(await page.context().cookies());
        await page2.goto('/admin/outlet');
        await page2.getByLabel('Teks di atas struk (opsional)').fill(`Atas ${stamp}`);
        await page.getByLabel('Teks di atas struk (opsional)').fill(`Lain ${stamp}`);
        await page.getByRole('button', { name: 'Simpan', exact: true }).click();
        await expect(page.getByText('Pengaturan disimpan.').first()).toBeVisible();
        await page2.getByRole('button', { name: 'Simpan', exact: true }).click();
        await expect(page2.getByRole('alert').filter({ hasText: 'Data ini baru diubah oleh' })).toBeVisible();
        await expect(page2.getByLabel('Teks di atas struk (opsional)')).toHaveValue(`Atas ${stamp}`);
        await other.close();

        // Restore the shared outlet for the other specs.
        await clearToasts(page);
        await page.reload();
        await page.getByLabel('Teks di atas struk (opsional)').fill('');
        await page.getByLabel('Teks di bawah struk (opsional)').fill('');
        await page.getByRole('radio', { name: /^Blokir/ }).check();
        await page.getByRole('button', { name: 'Simpan', exact: true }).click();
        await expect(page.getByText('Pengaturan disimpan.').first()).toBeVisible();
    });

    test('E2E-ADMIN-01 payment methods: add, refuse a duplicate, edit, deactivate with undo, cash is fixed', async ({
        page,
    }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        const name = `Uji Bayar ${project} ${stamp}`;
        const renamed = `${name} B`;
        await signIn(page, info.project.name, ROLES.owner);
        await page.goto('/admin/payment-methods');
        await checkScreen(page, 'payment-methods', project);

        // The cash method can be edited but never deactivated, and has no reference flag.
        await expect(row(page, 'Tunai · selalu aktif')).toHaveCount(1);
        await expect(page.getByRole('button', { name: 'Nonaktifkan Tunai' })).toHaveCount(0);
        await page.getByRole('button', { name: 'Ubah Tunai' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog.getByText('Metode tunai tidak memakai nomor referensi')).toBeVisible();
        await expect(dialog.getByRole('checkbox')).toHaveCount(0);
        await dialog.getByRole('button', { name: 'Batal' }).click();
        await expect(dialog).toHaveCount(0);

        // Add: the button waits for a name; a name already taken is refused beside the field.
        const form = page.locator('form[data-action="PM-ADD"]');
        const add = form.getByRole('button', { name: 'Tambah metode' });
        await expect(add).toBeDisabled();
        await form.getByLabel('Nama metode').fill('qris');
        await add.click();
        await expect(form.getByText('Nama metode sudah dipakai.')).toBeVisible();

        await form.getByLabel('Nama metode').fill(name);
        await form.getByRole('checkbox', { name: 'Minta no. referensi' }).check();
        await add.click();
        await expect(page.getByText('Metode pembayaran ditambahkan.').first()).toBeVisible();
        await expect(row(page, name)).toContainText('Minta no. referensi');
        await clearToasts(page);

        // Edit: name and order under the loaded version.
        await page.getByRole('button', { name: `Ubah ${name}` }).click();
        await dialog.getByLabel('Nama metode').fill(renamed);
        await dialog.getByLabel('Urutan').fill('7');
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(page.getByText('Metode pembayaran disimpan.').first()).toBeVisible();
        await expect(row(page, renamed)).toContainText('Urutan 7');
        await clearToasts(page);

        // Deactivate shows a toast with Urungkan; undo brings it back.
        await page.getByRole('button', { name: `Nonaktifkan ${renamed}` }).click();
        await expect(page.getByText(/dinonaktifkan\. Riwayat penjualan tidak berubah\./).first()).toBeVisible();
        await expect(row(page, renamed).getByText('Nonaktif', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: 'Urungkan' }).click();
        await expect(row(page, renamed).getByText('Nonaktif', { exact: true })).toHaveCount(0);
        await clearToasts(page);
        await checkScreen(page, 'payment-methods-after', project);

        // Leave the shared list as found: the new method ends inactive.
        await page.getByRole('button', { name: `Nonaktifkan ${renamed}` }).click();
        await expect(row(page, renamed).getByText('Nonaktif', { exact: true })).toBeVisible();
    });

    test('E2E-ADMIN-01 units: add, rename, decimals locked while a product uses the unit', async ({ page }, info) => {
        test.setTimeout(90_000);
        const project = info.project.name;
        const code = `u${project[0]}${stamp}`;
        const unitName = `Uji ${project[0]}${stamp}`;
        await signIn(page, info.project.name, ROLES.owner);
        await page.goto('/admin/units');
        await checkScreen(page, 'units', project);

        const form = page.locator('form[data-action="UNIT-ADD"]');
        const add = form.getByRole('button', { name: 'Tambah satuan' });
        await expect(add).toBeDisabled();
        await form.getByLabel('Kode').fill('PCS');
        await form.getByLabel('Nama satuan').fill('Pcs lagi');
        await add.click();
        await expect(form.getByText('Kode satuan sudah dipakai.')).toBeVisible();

        await form.getByLabel('Kode').fill(code);
        await form.getByLabel('Nama satuan').fill(unitName);
        await add.click();
        await expect(page.getByText('Satuan ditambahkan.').first()).toBeVisible();
        await expect(row(page, `(${code})`)).toContainText('0 produk');
        await clearToasts(page);

        // A unit nobody uses may switch decimals on, and rename.
        const dialog = page.getByRole('dialog');
        await page.getByRole('button', { name: `Ubah ${unitName}`, exact: true }).click();
        await expect(dialog.getByRole('checkbox', { name: 'Boleh desimal' })).toBeEnabled();
        await dialog.getByLabel('Nama satuan').fill(`${unitName} B`);
        await dialog.getByRole('checkbox', { name: 'Boleh desimal' }).check();
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(page.getByText('Satuan disimpan.').first()).toBeVisible();
        await expect(row(page, `(${code})`)).toContainText('Desimal');
        await clearToasts(page);

        // pcs is used by the demo products: the decimals flag is locked and says why.
        await page.getByRole('button', { name: 'Ubah Pcs', exact: true }).click();
        await expect(dialog.getByRole('checkbox', { name: 'Boleh desimal' })).toBeDisabled();
        await expect(dialog.getByText(/Dikunci: \d+ produk memakai satuan ini\./)).toBeVisible();
        await dialog.getByRole('button', { name: 'Batal' }).click();
        await checkScreen(page, 'units-after', project);
    });

    test('FT-AUDIT-01 viewer: settings changes appear, rows expand, filters narrow, a long range is refused', async ({
        page,
    }, info) => {
        const project = info.project.name;
        await signIn(page, info.project.name, ROLES.owner);
        await page.goto('/admin/audit');
        await checkScreen(page, 'audit', project);

        await expect(page.getByRole('list', { name: 'Daftar aktivitas' })).toBeVisible();
        await page.getByLabel('Jenis').selectOption('outlet.updated');
        await page.waitForURL(/event=outlet\.updated/);
        const first = page.getByRole('button', { name: /Pengaturan outlet diubah/ }).first();
        await expect(first).toBeVisible();
        await first.click();
        await expect(first).toHaveAttribute('aria-expanded', 'true');
        await expect(page.getByText('Teks bawah struk').first()).toBeVisible();
        await expect(page.getByText('Pengguna', { exact: true }).first()).toBeVisible();

        // A period without that event says so in one sentence.
        await page.getByLabel('Dari tanggal').fill('2020-01-01');
        await page.getByLabel('Sampai tanggal').fill('2020-01-02');
        await expect(page.getByText('Tidak ada aktivitas pada periode ini.')).toBeVisible();

        // More than 366 days is refused beside the field.
        await page.getByLabel('Dari tanggal').fill('2024-01-01');
        await expect(page.getByText('Rentang tanggal maksimal 366 hari.')).toBeVisible();
        await expectAccessible(page);
    });
});
