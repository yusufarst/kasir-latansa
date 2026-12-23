import { expect, type Page, test, type TestInfo } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';

import {
    clearToasts,
    DEMO_PASSWORD,
    expectAccessible,
    expectNoDeadControls,
    expectPhoneLayout,
    installPrintStub,
    login,
    printCalls,
    ROLES,
    rupiah,
} from './helpers';

/*
 * E2E-SHIFT-01 (VS6): cash in and out, the blind count with denominations, the reveal, the difference note,
 * the recap print, recount, resume, and the shift list and detail by role. Shifts persist across runs and
 * pos.spec.ts shares the demo cashiers, so every test works on whatever shift is open (or opens one) and
 * asserts relative figures only. Phone uses kasir1, desktop kasir2.
 */

const authFile = (project: string) => `test-results/.auth/shift-${project}.json`;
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
    await installChipRecorder(page);
});

/**
 * KSR-02 evidence: a page-side record (the last 300 entries, in window.__ksr02) of what happens around the shift
 * chip menu: pointer, mouse, touch, click, focus and Escape events with their targets, the menu appearing,
 * changing state and disappearing, Inertia navigation events and viewport resizes, with milliseconds since load.
 */
async function installChipRecorder(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as { __ksr02: string[] };
        w.__ksr02 = [];
        const t0 = performance.now();
        const push = (entry: string) => {
            w.__ksr02.push(`${(performance.now() - t0).toFixed(0).padStart(6)} ${entry}`);
            if (w.__ksr02.length > 300) w.__ksr02.shift();
        };
        const describe = (node: EventTarget | null): string => {
            if (!(node instanceof Element))
                return node === document ? 'document' : node === window ? 'window' : String(node);
            const role = node.getAttribute('role');
            const id = node.getAttribute('data-testid') ?? node.getAttribute('data-action');
            const state = node.getAttribute('data-state');
            return `${node.tagName.toLowerCase()}${role ? `[${role}]` : ''}${id ? `#${id}` : ''}${state ? `(${state})` : ''}`;
        };
        const types = [
            'pointerdown',
            'pointerup',
            'pointercancel',
            'mousedown',
            'mouseup',
            'click',
            'touchstart',
            'touchend',
            'focusin',
            'focusout',
        ];
        for (const type of types) {
            document.addEventListener(
                type,
                (e) => {
                    const pointer = 'pointerType' in e ? `(${(e as PointerEvent).pointerType})` : '';
                    const related =
                        'relatedTarget' in e && e.relatedTarget
                            ? ` <- ${describe((e as FocusEvent).relatedTarget)}`
                            : '';
                    push(`${type}${pointer} ${describe(e.target)}${related}${e.isTrusted ? '' : ' untrusted'}`);
                },
                true,
            );
        }
        document.addEventListener(
            'keydown',
            (e) => e.key === 'Escape' && push(`keydown Escape ${describe(e.target)}`),
            true,
        );
        for (const name of ['start', 'navigate', 'finish', 'success', 'before', 'prefetching', 'flash'])
            document.addEventListener(`inertia:${name}`, () => push(`inertia:${name} ${location.pathname}`));
        window.visualViewport?.addEventListener('resize', () =>
            push(`visualViewport ${window.visualViewport?.width}x${window.visualViewport?.height}`),
        );
        const watch = () =>
            new MutationObserver((mutations) => {
                for (const m of mutations) {
                    if (m.type === 'attributes' && m.target instanceof Element) {
                        const role = m.target.getAttribute('role');
                        if (role === 'menu' || m.target.getAttribute('data-testid') === 'shift-chip')
                            push(
                                `${describe(m.target)} ${m.attributeName}=${m.target.getAttribute(m.attributeName ?? '')}`,
                            );
                        continue;
                    }
                    for (const n of m.addedNodes)
                        if (
                            n instanceof Element &&
                            (n.matches('[role=menu],[data-testid=shift-chip]') ||
                                n.querySelector('[role=menu],[data-testid=shift-chip]'))
                        )
                            push(
                                `added ${describe(n.matches('[role=menu],[data-testid=shift-chip]') ? n : n.querySelector('[role=menu],[data-testid=shift-chip]'))}`,
                            );
                    for (const n of m.removedNodes)
                        if (
                            n instanceof Element &&
                            (n.matches('[role=menu],[data-testid=shift-chip]') ||
                                n.querySelector('[role=menu],[data-testid=shift-chip]'))
                        )
                            push(
                                `removed ${describe(n.matches('[role=menu],[data-testid=shift-chip]') ? n : n.querySelector('[role=menu],[data-testid=shift-chip]'))}`,
                            );
                }
            }).observe(document.documentElement, {
                subtree: true,
                childList: true,
                attributes: true,
                attributeFilter: ['data-state', 'aria-expanded', 'aria-hidden'],
            });
        if (document.documentElement) watch();
        else document.addEventListener('DOMContentLoaded', watch);
    });
}

/** Attaches the KSR-02 record to the test and prints it, so the CI log keeps the sequence. */
async function reportChipEvents(page: Page, what: string): Promise<void> {
    const events = await page
        .evaluate(() => (window as unknown as { __ksr02?: string[] }).__ksr02 ?? [])
        .catch(() => []);
    const text = `KSR-02 ${what} (${test.info().project.name}, ${page.url()}):\n${events.join('\n')}`;
    console.log(text);
    await test.info().attach('ksr02-events', { body: text, contentType: 'text/plain' });
}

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

const chip = (page: Page) => page.locator('[data-testid=shift-chip]:visible').first();
const int = (text: string | null) => Number((text ?? '').replace(/[^\d-]/g, ''));

/**
 * Opens the shift chip menu once and picks an item. KSR-02: on the phone project in CI (VS6) the menu was seen
 * to close by itself right after it opened. VS15 removed the retry that reopened it: a menu that closes by
 * itself fails the test, with the page-side event record attached (reportChipEvents).
 */
async function chipMenu(page: Page, name: string): Promise<void> {
    const menu = page.getByRole('menu');
    await chip(page).click();
    try {
        await expect(menu).toBeVisible();
        await menu.getByRole('menuitem', { name, exact: true }).click({ timeout: 10_000 });
    } catch (error) {
        await reportChipEvents(page, `menu closed before "${name}" was picked`);
        throw error;
    }
}

/** Opens the register, opening a shift first when this cashier has none. Returns the shift id from the chip menu. */
async function ensureOpenShift(page: Page): Promise<number> {
    await page.goto('/pos');
    const open = page.getByRole('button', { name: 'Buka shift' });
    const scan = page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });
    await expect(scan.or(open)).toBeVisible();
    if (await open.isVisible()) {
        await expect(chip(page)).toHaveText('Belum buka shift');
        await page.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
        await open.click();
        await expect(page.getByText('Shift dibuka. Selamat berjualan.').first()).toBeVisible();
    }
    await expect(scan).toBeVisible();
    await expect(chip(page)).toContainText('Shift buka');
    return openChipLink(page, 'Ringkasan shift');
}

/** Opens the shift chip menu and follows a link item; returns the shift id found in the URL. */
async function openChipLink(page: Page, name: 'Ringkasan shift' | 'Tutup shift'): Promise<number> {
    await chipMenu(page, name);
    await page.waitForURL(/\/shifts\/\d+(\/close)?$/);
    const id = Number(new URL(page.url()).pathname.split('/')[2]);
    // The URL changes before Inertia renders the new page; a chip clicked in between belongs to the
    // page being replaced and its menu disappears with it.
    const heading = name === 'Tutup shift' ? 'Tutup shift' : `Shift ${id}`;
    await expect(page.getByRole('heading', { level: 1, name: heading, exact: true })).toBeVisible();
    return id;
}

async function cashMove(
    page: Page,
    kind: 'masuk' | 'keluar',
    amount: string,
    reason: string,
    note?: string,
): Promise<void> {
    await chipMenu(page, `Kas ${kind}`);
    const dialog = page.getByRole('dialog', { name: `Kas ${kind}` });
    await expect(dialog).toBeVisible();
    await dialog.getByLabel('Jumlah').fill(amount);
    await dialog.getByRole('radio', { name: reason }).click();
    if (note) await dialog.getByLabel(/^Keterangan/).fill(note);
    await dialog.getByRole('button', { name: 'Simpan', exact: true }).click();
    await expect(dialog).toHaveCount(0);
}

test.describe('E2E-SHIFT-01', () => {
    // KSR-02 (VS15): the sequence that failed three CI runs in VS6, repeated. A chip menu link is followed from
    // the Kasir screen (the phone header chip survives the navigation), then the chip menu is opened on the new
    // page right away and watched; it must stay open until Escape closes it.
    test('KSR-02: the shift chip menu stays open right after a chip menu link was followed, repeatedly', async ({
        page,
    }, info) => {
        test.setTimeout(150_000);
        const rounds = info.project.name === 'phone' ? 12 : 4;
        await ensureOpenShift(page);
        const menu = page.getByRole('menu');
        for (let round = 1; round <= rounds; round++) {
            await page.goto('/pos');
            await expect(page.getByRole('combobox', { name: 'Scan barcode atau cari produk' })).toBeVisible();
            const id = await openChipLink(page, 'Ringkasan shift');
            await chip(page).click();
            await expect(menu).toBeVisible();
            // An observation window, not a wait for the app: in VS6 the menu closed within about 150 ms.
            await page.waitForTimeout(600);
            const open = await menu.isVisible();
            if (!open) await reportChipEvents(page, `menu closed by itself in round ${round} on shift ${id}`);
            expect(open, `KSR-02: the shift chip menu closed by itself (round ${round})`).toBe(true);
            await page.keyboard.press('Escape');
            await expect(menu).toHaveCount(0);
        }
    });

    // KSR-02 (VS15), the cause recorded in CI: the chip was pressed while the menu that had just navigated was
    // still playing its closing animation; that press opened the menu and, reaching the closing menu's
    // outside-press listener, closed it at once. The closing animation is stretched here so the press always
    // lands in that window. On the phone the header chip keeps its menu across the page visit, so the recorded
    // sequence is replayed (link, then a press while closing); on the desktop the menu of the page left behind
    // goes with that page, so the menu is closed with Escape on the same page instead. Without the fix in
    // components/ui/dropdown-menu.tsx the phone sequence fails every round.
    test('KSR-02: a press on the chip while its menu is still closing opens the menu, and it stays open', async ({
        page,
    }, info) => {
        const phone = info.project.name === 'phone';
        await ensureOpenShift(page);
        const menu = page.getByRole('menu');
        const closing = page.locator('[data-slot=dropdown-menu-content][data-state=closed]');
        for (let round = 1; round <= 3; round++) {
            await page.goto('/pos');
            await page.addStyleTag({
                content:
                    '[data-slot=dropdown-menu-content][data-state=closed] { animation-duration: 1500ms !important; }',
            });
            await expect(page.getByRole('combobox', { name: 'Scan barcode atau cari produk' })).toBeVisible();
            await chip(page).click();
            await expect(menu).toBeVisible();
            if (phone) {
                await menu.getByRole('menuitem', { name: 'Ringkasan shift', exact: true }).click();
                await page.waitForURL(/\/shifts\/\d+$/);
                // CSS, not the role: the closing menu still hides the page from the accessibility tree.
                await expect(page.locator('h1', { hasText: /^Shift \d+$/ })).toBeVisible();
            } else {
                await page.keyboard.press('Escape');
            }
            await expect(closing).toHaveCount(1);
            await chip(page).click();
            await page.waitForTimeout(600);
            const open = await menu.isVisible();
            if (!open)
                await reportChipEvents(page, `menu closed by itself after a press while closing, round ${round}`);
            expect(open, `KSR-02: a press while the menu was closing did not keep it open (round ${round})`).toBe(true);
            await page.keyboard.press('Escape');
            await expect(menu).toHaveCount(0);
        }
    });

    test('cash in and out, blind count with denominations, difference note, recap print, new shift', async ({
        page,
    }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;
        await ensureOpenShift(page);
        await expect(chip(page)).toContainText('Shift buka');

        // SCR-CASHMOVE: validation reasons beside the button, Lainnya needs a note, Kembali closes.
        await chipMenu(page, 'Kas keluar');
        const dialog = page.getByRole('dialog', { name: 'Kas keluar' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Simpan', exact: true })).toBeDisabled();
        await expect(dialog.getByText('Isi jumlah lebih dari Rp0.')).toBeVisible();
        await expect(dialog.getByRole('radio', { name: 'Tambah modal' })).toHaveCount(0);
        await dialog.getByLabel('Jumlah').fill('1000');
        await dialog.getByRole('radio', { name: 'Lainnya' }).click();
        await expect(dialog.getByText('Tulis keterangan untuk alasan Lainnya.')).toBeVisible();
        await expect(dialog.getByRole('button', { name: 'Simpan', exact: true })).toBeDisabled();
        if (project === 'phone') await expectPhoneLayout(page);
        await expectNoDeadControls(page);
        await expectAccessible(page);
        await dialog.getByRole('button', { name: 'Kembali' }).click();
        await expect(dialog).toHaveCount(0);

        // Cash in and out are recorded with their toasts.
        await cashMove(page, 'masuk', '50000', 'Tambah modal');
        await expect(page.getByText(/Kas masuk Rp\s50\.000 tercatat\./)).toBeVisible();
        await cashMove(page, 'keluar', '20000', 'Beli keperluan toko', 'Lakban dan kertas');
        await expect(page.getByText(/Kas keluar Rp\s20\.000 tercatat\./)).toBeVisible();

        // SCR-SHIFT of the own open shift: the expected cash and the movements stay hidden (blind count).
        const shiftId = await openChipLink(page, 'Ringkasan shift');
        await expect(page.getByRole('heading', { name: `Shift ${shiftId}` })).toBeVisible();
        await expect(page.getByText('Catatan kas masuk dan keluar muncul setelah uang dihitung.')).toBeVisible();
        await expect(page.getByText('Kas masuk · Tambah modal')).toHaveCount(0);
        await expect(page.getByText('Lakban dan kertas')).toHaveCount(0);
        await expect(page.getByText('Seharusnya di laci', { exact: true })).toHaveCount(0);
        // KASIR-DEF-004: nothing the expected cash can be worked out from is shown before the count.
        await expect(page.getByTestId('cash-sales')).toHaveText('Muncul setelah dihitung');
        await expect(page.getByTestId('sales-total')).toHaveText('Muncul setelah dihitung');
        await expect(page.locator('dt:text-is("Kas masuk")')).toHaveCount(0);
        await expect(page.getByText(/^Non-tunai:/)).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Cetak rekap' })).toHaveCount(0);
        await clearToasts(page);
        await checkScreen(page, 'shift-show-open', project);

        // SCR-SHIFT-CLOSE step 1: the expected cash is not shown; denominations fill the total.
        await page.getByRole('link', { name: 'Tutup shift' }).click();
        await page.waitForURL(`**/shifts/${shiftId}/close`);
        await expect(page.getByRole('heading', { name: 'Tutup shift', level: 1 })).toBeVisible();
        await expect(page.locator('[aria-current=step]')).toHaveText(/Hitung uang/);
        await expect(page.getByText('Seharusnya di laci')).toHaveCount(0);
        const next = page.getByRole('button', { name: 'Lanjut', exact: true });
        await expect(next).toBeDisabled();
        await expect(page.getByText('Isi total uang di laci.')).toBeVisible();
        await checkScreen(page, 'shift-close-step1', project);

        await page.getByRole('button', { name: 'Hitung per pecahan' }).click();
        await page.getByLabel('100.000 ×', { exact: true }).fill('1');
        await page.getByLabel('50.000 ×', { exact: true }).fill('2');
        await page.getByLabel('1.000 ×', { exact: true }).fill('3');
        await page.getByLabel('Lainnya (Rp)').fill('500');
        // 100.000 + 2 × 50.000 + 3 × 1.000 + 500, summed in whole rupiah.
        await expect(page.getByLabel('Total uang di laci')).toHaveValue('203.500');
        await checkScreen(page, 'shift-close-denominations', project);
        await next.click();

        // Step 2: the server reveals the expected cash and the difference; the note is required.
        await expect(page.locator('[aria-current=step]')).toHaveText(/Cocokkan/);
        await expect(page.getByTestId('counted-cash')).toHaveText(rupiah(203_500));
        const expected = int(await page.getByTestId('expected-cash').textContent());
        expect(expected).toBeGreaterThanOrEqual(230_000); // float 200.000 + 50.000 in − 20.000 out, plus any cash sales
        await expect(page.getByTestId('difference')).toContainText(`Kurang`);
        await expect(page.getByTestId('difference')).toContainText(
            new Intl.NumberFormat('id-ID').format(expected - 203_500),
        );
        const closeButton = page.getByRole('button', { name: 'Tutup shift', exact: true });
        await expect(closeButton).toBeDisabled();
        await expect(page.getByText('Tulis catatan selisih.')).toBeVisible();
        await checkScreen(page, 'shift-close-step2', project);

        // Recount: step 1 again with an empty amount; the first count stays on record.
        await page.getByRole('button', { name: 'Hitung ulang' }).click();
        await expect(page.locator('[aria-current=step]')).toHaveText(/Hitung uang/);
        await expect(page.getByLabel('Total uang di laci')).toHaveValue('');
        await page.getByLabel('Total uang di laci').fill('205000');
        await next.click();
        await expect(page.getByTestId('counted-cash')).toHaveText(rupiah(205_000));
        await expect(page.getByText(/Hitungan pertama: Rp\s203\.500/)).toBeVisible();

        // Close with the difference note.
        await clearToasts(page);
        await page.getByLabel('Catatan selisih (wajib)').fill('Uang receh terselip, dicek besok.');
        await expect(closeButton).toBeEnabled();
        await closeButton.click();
        await expect(page.locator('[aria-current=step]')).toHaveText(/Selesai/);
        await expect(page.getByTestId('closed-summary')).toContainText(/Shift ditutup \d\d:\d\d · selisih kurang Rp\s/);
        await checkScreen(page, 'shift-close-step3', project);

        // Recap print (hidden iframe, stubbed print): the print view carries the figures and the note.
        await page.getByRole('button', { name: 'Cetak rekap' }).click();
        await expect.poll(async () => (await printCalls(page)).length).toBe(1);
        const [call] = await printCalls(page);
        expect(call.url).toBe(`/shifts/${shiftId}/print?width=58`);
        expect(call.html).toContain('REKAP SHIFT');
        expect(call.html).toContain('Uang receh terselip, dicek besok.');
        expect(call.html).toContain('Hitungan pertama');

        // The closed shift detail shows the frozen BR-09 breakdown and the recap button.
        const detail = await page.request.get(`/shifts/${shiftId}/print`);
        expect(detail.status()).toBe(200);
        await page.goto(`/shifts/${shiftId}`);
        const figure = async (label: string) =>
            int(await page.locator(`dt:text-is("${label}") + dd`).first().textContent());
        const sales = await figure('Penjualan tunai');
        // Cash returns (sales.spec.ts leaves one in the open shift) are shown negative and leave the drawer (BR-09).
        const refunds =
            (await page.locator('dt:text-is("Retur tunai") + dd').count()) > 0 ? await figure('Retur tunai') : 0;
        expect(await figure('Seharusnya di laci')).toBe(
            (await figure('Modal awal')) + sales + refunds + 50_000 - 20_000,
        );
        expect(await figure('Hasil hitung')).toBe(205_000);
        await expect(page.getByText('Kas masuk · Tambah modal')).toBeVisible();
        await expect(page.getByText('Kas keluar · Beli keperluan toko')).toBeVisible();
        await expect(page.getByText('Lakban dan kertas')).toBeVisible();
        await expect(page.getByText('Hitungan pertama').first()).toBeVisible();
        await expect(page.getByText('Hitung ulang ke-1')).toBeVisible();
        await expect(page.getByText(/Catatan selisih:/)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Cetak rekap' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Tutup shift' })).toHaveCount(0);
        await checkScreen(page, 'shift-show-closed', project);

        // The closed shift has no chip menu and no cash dialog; Buka shift baru leads to the open-shift card.
        await page.goto(`/shifts/${shiftId}/close`);
        await expect(page.getByTestId('closed-summary')).toBeVisible();
        await page.getByRole('link', { name: 'Buka shift baru' }).click();
        await page.waitForURL('**/pos');
        await expect(page.getByRole('heading', { name: 'Buka shift untuk mulai berjualan' })).toBeVisible();
        await expect(chip(page)).toHaveText('Belum buka shift');
    });

    test('resume and recount, stale warning is absent for a fresh shift, then close and sign out', async ({
        page,
    }, info) => {
        test.setTimeout(180_000);
        const project = info.project.name;
        const shiftId = await ensureOpenShift(page);
        await page.goto('/pos');
        await expect(page.locator('[data-action="POS-STALE-CLOSE"]')).toHaveCount(0);

        // A count makes the shift wait for closing; the Kasir screen says so and offers the way on.
        await openChipLink(page, 'Tutup shift');
        await expect(page.getByRole('link', { name: 'Kembali berjualan' })).toBeVisible();
        await page.getByLabel('Total uang di laci').fill('1000');
        await page.getByRole('button', { name: 'Lanjut', exact: true }).click();
        await expect(page.locator('[aria-current=step]')).toHaveText(/Cocokkan/);
        await page.goto('/pos');
        await expect(page.getByText(/Shift sedang ditutup/)).toBeVisible();
        await expect(chip(page)).toContainText('Menunggu tutup');
        await expectNoDeadControls(page);

        // Reloaded as COUNTED, step 2 shows the revealed figures; Kembali berjualan resumes the shift.
        await openChipLink(page, 'Tutup shift');
        await expect(page.locator('[aria-current=step]')).toHaveText(/Cocokkan/);
        await expect(page.getByTestId('expected-cash')).toBeVisible();
        await page.getByRole('button', { name: 'Kembali berjualan' }).click();
        await page.waitForURL('**/pos');
        await expect(page.getByRole('combobox', { name: 'Scan barcode atau cari produk' })).toBeVisible();
        await expect(chip(page)).toContainText('Shift buka');
        // Cash in is allowed again after resuming.
        await cashMove(page, 'masuk', '10000', 'Lainnya', 'Koreksi modal');
        await expect(page.getByText(/Kas masuk Rp\s10\.000 tercatat\./)).toBeVisible();
        await clearToasts(page);

        // Count again (a recount of the same shift), then close with a note and sign out from step 3.
        await openChipLink(page, 'Tutup shift');
        await page.waitForURL(`**/shifts/${shiftId}/close`);
        await page.getByLabel('Total uang di laci').fill('1');
        await page.getByRole('button', { name: 'Lanjut', exact: true }).click();
        await expect(page.getByTestId('counted-cash')).toHaveText(rupiah(1));
        await page.getByLabel('Catatan selisih (wajib)').fill('Hitung uji.');
        await page.getByRole('button', { name: 'Tutup shift', exact: true }).click();
        await expect(page.getByTestId('closed-summary')).toBeVisible();
        if (project === 'phone') await expectPhoneLayout(page);
        await page.getByRole('button', { name: 'Keluar' }).click();
        await page.waitForURL(/\/login$/);
    });

    test('shift list and detail by role: own shifts for a Kasir, every shift with a Kasir filter for Admin and Owner', async ({
        page,
        browser,
    }, info) => {
        test.setTimeout(120_000);
        const project = info.project.name;
        // The previous test signed this cashier out and revoked the session: sign in again.
        await login(page, cashier(project));

        await page.goto('/shifts');
        await expect(page.getByRole('heading', { name: 'Shift', level: 1 })).toBeVisible();
        await expect(page.getByRole('combobox', { name: 'Kasir', exact: true })).toHaveCount(0);
        await expect(page.getByLabel('Dari tanggal')).toBeVisible();
        const rows =
            project === 'phone'
                ? page.locator('ul li a[href^="/shifts/"]')
                : page.locator('table tbody tr a[href^="/shifts/"]');
        await expect.poll(() => rows.count()).toBeGreaterThan(0);
        await checkScreen(page, 'shifts-list', project);

        // Filters: an empty period says so; clearing restores the list.
        await page.getByLabel('Dari tanggal').fill('2000-01-01');
        await page.getByLabel('Sampai tanggal').fill('2000-01-31');
        await expect(page.getByText('Belum ada shift pada periode ini.')).toBeVisible();
        await page.getByRole('button', { name: 'Hapus filter' }).click();
        await expect.poll(() => rows.count()).toBeGreaterThan(0);
        await page.getByLabel('Status').selectOption('CLOSED');
        await expect.poll(() => rows.count()).toBeGreaterThan(0);
        await rows.first().click();
        await page.waitForURL(/\/shifts\/\d+$/);
        await expect(page.getByTestId('expected-cash')).toBeVisible();
        await expect(page.getByRole('button', { name: 'Cetak rekap' })).toBeVisible();
        const mine = new URL(page.url()).pathname;

        // Navigation: the Transaksi group offers Shift to a Kasir.
        if (project === 'desktop') {
            await page.locator('[data-action="SHELL-NAV-SALES"]:visible').first().click();
        }

        // Admin Operasional sees every shift of the outlet, filters by Kasir and may open the Kasir's shift (R4).
        const other = await browser.newContext(device(info));
        const admin = await other.newPage();
        await installPrintStub(admin);
        await login(admin, ROLES.admin);
        await admin.goto('/shifts');
        await expect(admin.getByRole('combobox', { name: 'Kasir', exact: true })).toBeVisible();
        await admin.getByLabel('Status').selectOption('CLOSED');
        await expect(
            admin
                .locator(project === 'phone' ? 'ul li a[href^="/shifts/"]' : 'table tbody tr a[href^="/shifts/"]')
                .first(),
        ).toBeVisible();
        await admin
            .getByRole('combobox', { name: 'Kasir', exact: true })
            .selectOption({ label: project === 'phone' ? 'Sari Kasir' : 'Bayu Kasir' });
        await expect(admin.locator(`a[href="${mine}"]:visible`).first()).toBeVisible();
        await checkScreen(admin, 'shifts-list-admin', project);
        await admin.goto(mine);
        await expect(admin.getByTestId('expected-cash')).toBeVisible();
        await expect(admin.getByRole('button', { name: 'Cetak rekap' })).toBeVisible();

        // R4: a Kasir never opens another user's shift (the JSON list of the Admin names the shift owners).
        const listing = await admin.request.get('/shifts', { headers: { Accept: 'application/json' } });
        const all = (await listing.json()) as { data: { id: number; cashier: string }[] };
        const myName = project === 'phone' ? 'Sari Kasir' : 'Bayu Kasir';
        const foreign = all.data.find((r) => r.cashier !== myName);
        if (foreign) expect((await page.request.get(`/shifts/${foreign.id}`)).status()).toBe(403);
        else test.info().annotations.push({ type: 'note', description: 'no other cashier shift to probe R4 with' });
        await other.close();
        const ownerCtx = await browser.newContext(device(info));
        const owner = await ownerCtx.newPage();
        await login(owner, ROLES.owner);
        await owner.goto(mine);
        await expect(owner.getByRole('heading', { name: /^Shift \d+$/ })).toBeVisible();
        await expect(owner.getByTestId('shift-chip')).toHaveCount(0); // the Owner's pages stay free of the chip
        await ownerCtx.close();
    });
});
