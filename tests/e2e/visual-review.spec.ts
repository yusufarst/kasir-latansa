import AxeBuilder from '@axe-core/playwright';
import { type Browser, type BrowserContext, type Locator, type Page, test } from '@playwright/test';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';

import { ACTION_IDS, DEMO_PASSWORD, hidScan, login, ROLES } from './helpers';

/*
 * Unified visual review before coding is done (owner directive): every role, phone, tablet and desktop, with a
 * screenshot per screen and automatic checks recorded to test-results/review/findings.json. It never fails on a
 * finding; the lead judges the screenshots. Runs only with VISUAL_REVIEW=1 (CI skips it), on the `desktop`
 * project (it makes its own browser contexts per viewport), and writes under test-results/ (gitignored).
 *
 *   VISUAL_REVIEW=1 npx playwright test tests/e2e/visual-review.spec.ts --project=desktop
 */

type ViewportName = 'phone' | 'tablet' | 'desktop';
type Viewport = { name: ViewportName; width: number; height: number; mobile: boolean; touch: boolean };
type RoleKey = 'cashier' | 'admin' | 'owner';
type Finding = {
    viewport: ViewportName;
    role: RoleKey | 'guest';
    screen: string;
    kind:
        | 'overflow'
        | 'touch-target'
        | 'clipped-text'
        | 'axe'
        | 'toast-over-action-bar'
        | 'no-contract-action'
        | 'step-error';
    detail: string;
};

const VIEWPORTS: Viewport[] = [
    { name: 'phone', width: 360, height: 800, mobile: true, touch: true },
    { name: 'tablet', width: 768, height: 1024, mobile: false, touch: true },
    { name: 'desktop', width: 1280, height: 800, mobile: false, touch: false },
];
// The cashier goes first: the sales, shift and cart it leaves behind are what the other roles review.
const ROLE_ORDER: { key: RoleKey; username: string }[] = [
    { key: 'cashier', username: ROLES.cashier },
    { key: 'admin', username: ROLES.admin },
    { key: 'owner', username: ROLES.owner },
];

const OUT = 'test-results/review';
const findings: Finding[] = [];
const shotNames: { viewport: ViewportName; role: string; screen: string; file: string; view?: string }[] = [];
const sessions = new Map<RoleKey, Awaited<ReturnType<BrowserContext['storageState']>>>();

// Facts discovered while reviewing (a sale number, product ids), shared by the later roles.
const known: { sale?: string; doc?: string; penId?: number; shiftId?: string; countUrl?: string } = {};

const PEN = '8991234500031';
const PENCIL = '8991234500048';
const BOOK = '8991234500062';
const FOLDER = '8991234500079';
const UNKNOWN = '9999999999999';

function flush(): void {
    mkdirSync(OUT, { recursive: true });
    writeFileSync(`${OUT}/findings.json`, JSON.stringify(findings, null, 2));
    writeFileSync(`${OUT}/shots.json`, JSON.stringify(shotNames, null, 2));
}

/** Browser-side audit of the settled page; returns findings without the viewport/role/screen fields. */
async function audit(page: Page, vp: Viewport): Promise<Pick<Finding, 'kind' | 'detail'>[]> {
    const raw = await page.evaluate(
        ({ ids, phone }) => {
            const out: { kind: string; detail: string }[] = [];
            const describe = (el: Element): string => {
                const h = el as HTMLElement;
                const text = (h.getAttribute('aria-label') ?? h.textContent ?? '')
                    .replace(/\s+/g, ' ')
                    .trim()
                    .slice(0, 40);
                const action = h.closest<HTMLElement>('[data-action]')?.dataset.action;
                return `${el.tagName.toLowerCase()}${action ? `[${action}]` : ''} "${text}"`;
            };
            // Hidden from people: aria-hidden, inert, closed, visibility, or the sr-only clip (also as max-md:sr-only).
            const hidden = (el: Element): boolean => {
                const s = getComputedStyle(el);
                return (
                    !!el.closest('[aria-hidden="true"], [inert], [data-state="closed"]') ||
                    s.visibility === 'hidden' ||
                    s.clip === 'rect(0px, 0px, 0px, 0px)' ||
                    (s.clipPath !== 'none' && s.clipPath.startsWith('inset(50%'))
                );
            };
            const visible = (el: Element): boolean => {
                const r = el.getBoundingClientRect();
                return r.width > 0 && r.height > 0 && !hidden(el);
            };
            const clipsX = (el: Element): boolean => {
                for (let p = el.parentElement; p && p !== document.documentElement; p = p.parentElement) {
                    if (/(auto|scroll|hidden|clip)/.test(getComputedStyle(p).overflowX)) return true;
                }
                return false;
            };

            // 1. Horizontal overflow of the page and of the elements that stick out of the viewport.
            const doc = document.documentElement;
            if (doc.scrollWidth > doc.clientWidth + 1)
                out.push({ kind: 'overflow', detail: `document scrollWidth ${doc.scrollWidth} > ${doc.clientWidth}` });
            const main = document.querySelector<HTMLElement>('main#main');
            if (main && main.scrollWidth > main.clientWidth + 1)
                out.push({ kind: 'overflow', detail: `main scrollWidth ${main.scrollWidth} > ${main.clientWidth}` });
            let stuck = 0;
            for (const el of document.body.querySelectorAll('*')) {
                if (stuck >= 5) break;
                const s = getComputedStyle(el);
                if (s.position === 'fixed' || !visible(el) || el.closest('[data-sonner-toaster]')) continue;
                const r = el.getBoundingClientRect();
                if (
                    (r.right > window.innerWidth + 1 || r.left < -1) &&
                    !clipsX(el) &&
                    !el.closest('svg') &&
                    s.position !== 'absolute'
                ) {
                    stuck++;
                    out.push({
                        kind: 'overflow',
                        detail: `${describe(el)} spans ${Math.round(r.left)}..${Math.round(r.right)} of ${window.innerWidth}`,
                    });
                }
            }

            // 2. Touch targets under 44 px (phone only).
            if (phone) {
                let small = 0;
                const controls = document.querySelectorAll<HTMLElement>(
                    'button, a[href], input:not([type=hidden]), select, textarea, [role=button], [role=menuitem], [role=tab], [role=option], [role=radio], [role=switch]',
                );
                for (const el of controls) {
                    if (small >= 25) break;
                    if (!visible(el) || el.closest('[data-sonner-toaster]') || el.closest('[data-compact-ok]'))
                        continue;
                    const s = getComputedStyle(el);
                    if (el.tagName === 'A' && s.display === 'inline') continue; // inline text link (WCAG 2.5.8 exemption)
                    let r = el.getBoundingClientRect();
                    if (r.width <= 1 || r.height <= 1) continue; // skip link and sr-only
                    if (el instanceof HTMLInputElement && /checkbox|radio/.test(el.type)) {
                        const label =
                            el.closest('label') ?? (el.id ? document.querySelector(`label[for="${el.id}"]`) : null);
                        if (label) r = label.getBoundingClientRect();
                    }
                    if (r.width < 44 || r.height < 44) {
                        small++;
                        out.push({
                            kind: 'touch-target',
                            detail: `${describe(el)} ${Math.round(r.width)}x${Math.round(r.height)}`,
                        });
                    }
                }
            }

            // 3. Text cut off without an ellipsis or a line clamp.
            let clipped = 0;
            for (const el of document.body.querySelectorAll<HTMLElement>('*')) {
                if (clipped >= 10) break;
                if (!el.firstChild || !(el.textContent ?? '').trim() || !visible(el)) continue;
                const s = getComputedStyle(el);
                const clampsLines = s.webkitLineClamp !== 'none' && s.webkitLineClamp !== '';
                const cutX =
                    /(hidden|clip)/.test(s.overflowX) &&
                    el.scrollWidth > el.clientWidth + 1 &&
                    s.textOverflow !== 'ellipsis';
                const cutY = /(hidden|clip)/.test(s.overflowY) && el.scrollHeight > el.clientHeight + 2 && !clampsLines;
                if ((cutX || cutY) && !el.classList.contains('sr-only')) {
                    clipped++;
                    out.push({
                        kind: 'clipped-text',
                        detail: `${describe(el)} ${cutX ? `scrollWidth ${el.scrollWidth} > ${el.clientWidth}` : `scrollHeight ${el.scrollHeight} > ${el.clientHeight}`}`,
                    });
                }
            }

            // 4. A toast covering a sticky action bar or the phone bottom navigation.
            const toasts = [...document.querySelectorAll('[data-sonner-toast]')].filter(visible);
            if (toasts.length > 0) {
                const bars = [...document.querySelectorAll('[data-action-bar], [data-bottom-nav]')].filter(visible);
                for (const bar of bars) {
                    const b = bar.getBoundingClientRect();
                    for (const toast of toasts) {
                        const t = toast.getBoundingClientRect();
                        const w = Math.min(b.right, t.right) - Math.max(b.left, t.left);
                        const h = Math.min(b.bottom, t.bottom) - Math.max(b.top, t.top);
                        if (w > 4 && h > 4)
                            out.push({
                                kind: 'toast-over-action-bar',
                                detail: `${describe(toast)} overlaps ${describe(bar)} by ${Math.round(w)}x${Math.round(h)}`,
                            });
                    }
                }
            }

            // 5. Visible controls without a contract data-action.
            const known = new Set(ids);
            let dead = 0;
            for (const el of document.querySelectorAll<HTMLElement>(
                'a[href], button, input:not([type=hidden]), select, textarea, [role=button], [role=menuitem], [role=option], [role=tab]',
            )) {
                if (dead >= 15) break;
                if (!visible(el) || el.closest('[data-sonner-toaster]')) continue;
                const r = el.getBoundingClientRect();
                if (r.width <= 1 && r.height <= 1) continue;
                const action = el.closest<HTMLElement>('[data-action]')?.dataset.action;
                if (!action || !known.has(action)) {
                    dead++;
                    out.push({ kind: 'no-contract-action', detail: `${describe(el)} -> ${action ?? 'none'}` });
                }
            }
            return out;
        },
        { ids: [...ACTION_IDS], phone: vp.width <= 400 },
    );
    return raw as Pick<Finding, 'kind' | 'detail'>[];
}

async function settle(page: Page): Promise<void> {
    await page.waitForLoadState('domcontentloaded').catch(() => undefined);
    await page.waitForLoadState('networkidle', { timeout: 4_000 }).catch(() => undefined);
    await page.evaluate(() => document.fonts.ready).catch(() => undefined);
    await page
        .waitForFunction(() => document.getAnimations().every((a) => a.playState !== 'running'), undefined, {
            timeout: 3_000,
        })
        .catch(() => undefined);
    await page.waitForTimeout(150);
}

class Reviewer {
    constructor(
        readonly page: Page,
        readonly vp: Viewport,
        readonly role: RoleKey | 'guest',
    ) {}

    /** Screenshot plus automatic checks; never throws. */
    async cap(screen: string): Promise<void> {
        const { page, vp, role } = this;
        try {
            await settle(page);
            mkdirSync(`${OUT}/${vp.name}`, { recursive: true });
            // A fullPage capture stretches fixed layers (dialog, sheet, sticky bars) over the whole page, which is
            // not what a person sees: with a dialog open the viewport shot is the primary image; with only a
            // sticky bar or bottom navigation, the fullPage image stays primary and a viewport shot is added.
            const layers = await page.evaluate(() => ({
                dialog: !!document.querySelector('[role=dialog][data-state=open], [role=alertdialog]'),
                bar: !!document.querySelector('[data-action-bar], [data-bottom-nav]'),
            }));
            const base = `${vp.name}/${role}-${screen}`;
            // From 768 px the shell is exactly one viewport tall and <main> scrolls inside it, so a fullPage image
            // would show only the first screen. The viewport is grown by what <main> hides, then restored.
            const hidden = layers.dialog
                ? 0
                : await page.evaluate(() => {
                      const m = document.querySelector<HTMLElement>('main#main');
                      return m && getComputedStyle(m).overflowY !== 'visible'
                          ? Math.max(0, m.scrollHeight - m.clientHeight)
                          : 0;
                  });
            const view = (layers.bar || hidden > 0) && !layers.dialog;
            if (view) await page.screenshot({ path: `${OUT}/${base}@view.png` });
            if (hidden > 0) {
                await page.setViewportSize({ width: vp.width, height: Math.min(vp.height + hidden + 8, 6000) });
                await page.waitForTimeout(250);
                await page.screenshot({ path: `${OUT}/${base}.png` });
                await page.setViewportSize({ width: vp.width, height: vp.height });
                await page.waitForTimeout(250);
            } else {
                await page.screenshot({ path: `${OUT}/${base}.png`, fullPage: !layers.dialog });
            }
            shotNames.push({
                viewport: vp.name,
                role,
                screen,
                file: `${base}.png`,
                view: view ? `${base}@view.png` : undefined,
            });
            for (const f of await audit(page, vp))
                findings.push({ viewport: vp.name, role, screen, ...(f as Pick<Finding, 'kind' | 'detail'>) });
            try {
                const results = await new AxeBuilder({ page })
                    .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
                    .analyze();
                for (const v of results.violations.filter((x) => x.impact === 'serious' || x.impact === 'critical')) {
                    findings.push({
                        viewport: vp.name,
                        role,
                        screen,
                        kind: 'axe',
                        detail: `${v.id} (${v.impact}): ${v.nodes
                            .slice(0, 3)
                            .map((n) => n.target.join(' '))
                            .join(' | ')}`,
                    });
                }
            } catch (e) {
                findings.push({
                    viewport: vp.name,
                    role,
                    screen,
                    kind: 'step-error',
                    detail: `axe failed: ${String(e).slice(0, 160)}`,
                });
            }
        } catch (e) {
            findings.push({
                viewport: vp.name,
                role,
                screen,
                kind: 'step-error',
                detail: `capture failed: ${String(e).slice(0, 200)}`,
            });
        }
        flush();
    }

    /** One review step: setup then capture; a failing step is recorded and the review goes on. */
    async step(screen: string, setup: () => Promise<void>, capture = true): Promise<void> {
        try {
            await setup();
        } catch (e) {
            findings.push({
                viewport: this.vp.name,
                role: this.role,
                screen,
                kind: 'step-error',
                detail: String(e).split('\n').slice(0, 2).join(' ').slice(0, 220),
            });
            await this.page.keyboard.press('Escape').catch(() => undefined);
            await this.page.keyboard.press('Escape').catch(() => undefined);
            if (capture) await this.cap(`${screen}-ERROR`);
            return;
        }
        if (capture) await this.cap(screen);
    }

    async go(path: string): Promise<void> {
        await this.page.goto(path);
        // Print views (receipt) have no shell, so any content element will do.
        await this.page
            .locator('main#main, main, h1, body > *')
            .first()
            .waitFor({ state: 'attached', timeout: 10_000 });
    }

    /** Opens a path and captures it. */
    async visit(screen: string, path: string): Promise<void> {
        await this.step(screen, () => this.go(path));
    }

    async firstHref(listPath: string, pattern: RegExp): Promise<string | null> {
        await this.go(listPath);
        await settle(this.page);
        const hrefs = await this.page
            .locator('a[href]')
            .evaluateAll((els) => els.map((e) => e.getAttribute('href') ?? ''));
        return hrefs.find((h) => pattern.test(h)) ?? null;
    }
}

const scanField = (page: Page) => page.getByRole('combobox', { name: 'Scan barcode atau cari produk' });

async function cartScope(page: Page, vp: Viewport): Promise<Locator> {
    if (vp.name === 'phone') {
        if (!(await page.getByRole('dialog').isVisible()))
            await page.getByRole('button', { name: /lihat keranjang/ }).click();
        return page.getByRole('dialog');
    }
    return page.getByRole('complementary', { name: 'Keranjang' });
}

async function closeCartSheet(page: Page, vp: Viewport): Promise<void> {
    if (vp.name !== 'phone') return;
    await page
        .getByRole('button', { name: 'Tutup keranjang' })
        .click({ timeout: 2_000 })
        .catch(() => undefined);
    await page
        .getByRole('dialog')
        .waitFor({ state: 'detached', timeout: 3_000 })
        .catch(() => undefined);
}

/** Kasir: open shift, cart, discount, QREG, split payment, receipt (docs/04 W-01 to W-05). */
async function reviewRegister(r: Reviewer): Promise<void> {
    const { page, vp } = r;
    await r.step('pos-awal', async () => {
        await r.go('/pos');
        const open = page.getByRole('button', { name: 'Buka shift' });
        await scanField(page).or(open).waitFor();
        if (await open.isVisible()) {
            await r.cap('pos-buka-shift');
            await page.getByLabel('Uang di laci sekarang (modal awal)').fill('200000');
            await open.click();
            await page.getByText('Shift dibuka. Selamat berjualan.').first().waitFor();
            await r.cap('pos-shift-dibuka-toast');
        }
        await page.evaluate(() =>
            Object.keys(localStorage)
                .filter((k) => k.startsWith('kasir.cart.v1.'))
                .forEach((k) => localStorage.removeItem(k)),
        );
        await page.reload();
        await scanField(page).waitFor();
    });

    await r.step('pos-keranjang', async () => {
        for (const code of [PEN, BOOK, FOLDER, PEN]) {
            await hidScan(page, code);
            await page.waitForTimeout(350);
        }
    });
    if (vp.name === 'phone') {
        await r.step('pos-keranjang-terbuka', async () => {
            await cartScope(page, vp);
        });
    }
    await closeCartSheet(page, vp);

    await r.step('pos-dialog-diskon', async () => {
        const cart = await cartScope(page, vp);
        await cart.getByRole('button', { name: '+ Diskon', exact: true }).click();
        const form = page.getByRole('dialog', { name: 'Diskon', exact: true });
        await form.waitFor();
        await form.getByRole('radio', { name: '%' }).click();
        await form.getByLabel('Nilai diskon').fill('10');
    });
    await page
        .getByRole('button', { name: 'Kembali' })
        .first()
        .click()
        .catch(() => undefined);
    await closeCartSheet(page, vp);

    await r.step('pos-barang-belum-terdaftar', async () => {
        await page.keyboard.press('Escape');
        await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
        await hidScan(page, UNKNOWN);
        await page.getByText(`Barcode ${UNKNOWN} belum terdaftar.`).first().waitFor();
        await r.cap('pos-toast-scan-gagal');
        await page.getByRole('button', { name: /barang belum terdaftar/ }).click();
    });
    await r.step('pos-dialog-qreg', async () => {
        await page.getByRole('button', { name: `Daftarkan ${UNKNOWN}` }).click();
        await page.getByRole('dialog', { name: 'Daftarkan barcode' }).waitFor();
    });
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await page
        .getByRole('button', { name: `Tutup ${UNKNOWN}` })
        .click()
        .catch(() => undefined);
    await page.keyboard.press('Escape');

    await r.step('pos-dialog-bayar-split', async () => {
        await page.getByRole('button', { name: 'Bayar', exact: true }).click();
        const pay = page.getByRole('dialog', { name: 'Pembayaran' });
        await pay.waitFor();
        await r.cap('pos-dialog-bayar');
        await pay.getByRole('button', { name: 'Tambah metode lain' }).click();
        await pay.getByRole('group', { name: 'Pembayaran 2' }).getByLabel('Jumlah').fill('5000');
        await pay
            .getByRole('group', { name: 'Pembayaran 2' })
            .getByLabel('Nomor referensi (opsional)')
            .fill('QR-REVIEW');
        await pay.getByRole('group', { name: 'Pembayaran 1' }).getByLabel('Uang diterima').fill('20000');
    });
    await r.step('pos-selesai', async () => {
        const pay = page.getByRole('dialog', { name: 'Pembayaran' });
        await pay.getByRole('button', { name: 'Selesaikan pembayaran' }).click();
        await page.getByRole('heading', { name: 'Transaksi selesai' }).waitFor({ timeout: 15_000 });
        known.sale = (await page.getByTestId('sale-number').textContent())?.trim() ?? known.sale;
    });
    await r.step('pos-kosong-setelah-jual', async () => {
        await r.go('/pos');
        await scanField(page).waitFor();
    });
}

async function reviewShell(r: Reviewer): Promise<void> {
    const { page, vp } = r;
    await r.step('pencarian-cepat', async () => {
        await page.locator('[data-action="CMDK-OPEN"]:visible').first().click();
        await page.getByRole('dialog', { name: 'Pencarian Cepat' }).waitFor();
        await page.getByRole('combobox').fill('p');
        await page.waitForTimeout(400);
    });
    await page.keyboard.press('Escape');
    if (vp.name === 'phone' && r.role !== 'cashier') {
        await r.step('menu-lainnya', async () => {
            await page
                .locator('[data-action="SHELL-MENU-SHEET"]:visible, [data-bottom-nav] button:visible')
                .first()
                .click();
            await page.getByRole('dialog').waitFor();
        });
        await page.keyboard.press('Escape');
    }
    if (vp.name === 'phone' && r.role === 'cashier') {
        await r.step('menu-akun', async () => {
            await page
                .locator('[data-action="SHELL-ACCOUNT-MENU"]:visible, [data-action="SHELL-MENU-SHEET"]:visible')
                .first()
                .click();
        });
        await page.keyboard.press('Escape');
    }
}

async function reviewSales(r: Reviewer): Promise<void> {
    await r.visit('penjualan', '/sales');
    if (!known.sale) {
        const href = await r.firstHref('/sales', /^\/sales\/[^/?]+$/);
        if (href) known.sale = decodeURIComponent(href.split('/')[2]);
    }
    if (known.sale) {
        await r.visit('penjualan-detail', `/sales/${encodeURIComponent(known.sale)}`);
        await r.visit('penjualan-struk', `/sales/${encodeURIComponent(known.sale)}/receipt`);
        if (r.role !== 'cashier') await r.visit('retur', `/sales/${encodeURIComponent(known.sale)}/return`);
    }
}

async function reviewShifts(r: Reviewer): Promise<void> {
    const { page } = r;
    await r.visit('shift-daftar', '/shifts');
    const href = await r.firstHref('/shifts', /^\/shifts\/\d+$/);
    if (href) {
        known.shiftId = href.split('/')[2];
        await r.visit('shift-detail', href);
        await r.visit('shift-tutup', `${href}/close`);
    }
    if (r.role === 'cashier') {
        await r.step('shift-kas-masuk', async () => {
            await r.go('/pos');
            await page.locator('[data-testid=shift-chip]:visible').first().click();
            await page.getByRole('menuitem', { name: 'Kas masuk', exact: true }).click();
            await page.getByRole('dialog', { name: 'Kas masuk' }).waitFor();
        });
        await page.keyboard.press('Escape');
    }
}

async function reviewStock(r: Reviewer): Promise<void> {
    const { page } = r;
    await r.visit('stok-hub', '/stock');
    if (known.penId) await r.visit('stok-item', `/stock/items/${known.penId}`);
    await r.visit('stok-terima-kosong', '/stock/receive');
    await r.step('stok-terima-berisi', async () => {
        await r.go('/stock/receive');
        const field = page
            .getByRole('combobox', { name: 'Scan atau cari produk' })
            .or(page.getByRole('textbox', { name: 'Scan atau cari produk' }))
            .first();
        for (const code of [PEN, PENCIL]) {
            await field.fill(code);
            await field.press('Enter');
            await page.waitForTimeout(500);
        }
    });
    await r.step('stok-keluarkan-berisi', async () => {
        await r.go('/stock/issue');
        const field = page
            .getByRole('combobox', { name: 'Scan atau cari produk' })
            .or(page.getByRole('textbox', { name: 'Scan atau cari produk' }))
            .first();
        await field.fill(PEN);
        await field.press('Enter');
        await page.waitForTimeout(500);
    });
    await r.visit('stok-hitung-daftar', '/stock/counts');
    await r.step('stok-hitung-lembar', async () => {
        if (!known.countUrl) {
            await r.go('/stock/counts');
            await page.getByRole('button', { name: 'Mulai hitung' }).click();
            await page.waitForURL(/\/stock\/counts\/\d+$/);
            known.countUrl = new URL(page.url()).pathname;
            const field = page.getByRole('combobox', { name: 'Scan barang yang dihitung' });
            for (const code of [PEN, BOOK]) {
                await field.fill(code);
                await field.press('Enter');
                await page.waitForTimeout(500);
            }
        } else {
            await r.go(known.countUrl);
        }
    });
    await r.visit('stok-dokumen-daftar', '/stock/documents');
    if (!known.doc) {
        const href = await r.firstHref('/stock/documents', /^\/stock\/documents\/[^/?]+$/);
        if (href) known.doc = href;
    }
    if (known.doc) await r.visit('stok-dokumen-detail', known.doc);
}

async function reviewProducts(r: Reviewer): Promise<void> {
    const { page } = r;
    await r.visit('produk-daftar', '/products');
    if (known.penId) {
        await r.step('produk-form-kemasan', async () => {
            await r.go(`/products/${known.penId}/edit`);
            const toggle = page.getByRole('button', { name: /Kemasan \(opsional\)/ });
            if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
        });
        await r.step('produk-cetak-label', async () => {
            await page.getByRole('button', { name: 'Cetak label' }).click();
            await page.getByRole('dialog', { name: 'Cetak label' }).waitFor();
        });
        await page.keyboard.press('Escape');
    }
    await r.visit('produk-form-baru', '/products/create');
    await r.visit('produk-impor', '/products/import');
    await r.visit('kategori', '/categories');
}

async function reviewReports(r: Reviewer): Promise<void> {
    const tabs = [
        'summary',
        'products',
        'payments',
        'shifts',
        'returns',
        'stock',
        ...(r.role === 'owner' ? ['profit'] : []),
    ];
    for (const tab of tabs) await r.visit(`laporan-${tab}`, `/reports?tab=${tab}`);
}

async function reviewAdmin(r: Reviewer): Promise<void> {
    await r.visit('pengaturan-indeks', '/admin');
    await r.visit('pengaturan-outlet', '/admin/outlet');
    await r.visit('pengaturan-metode-bayar', '/admin/payment-methods');
    await r.visit('pengaturan-satuan', '/admin/units');
    await r.visit('pengguna-daftar', '/admin/users');
    await r.visit('pengguna-form', '/admin/users/create');
    await r.visit('log-aktivitas', '/admin/audit');
    await r.visit('backup-pemulihan', '/admin/backup');
    await r.visit('backup-kunci-konfirmasi-sandi', '/admin/backup/key');
}

async function reviewAccount(r: Reviewer): Promise<void> {
    await r.visit('akun-saya', '/settings/profile');
    await r.visit('akun-kata-sandi', '/settings/password');
    if (r.role !== 'cashier') {
        await r.visit('akun-pin', '/settings/pin');
        await r.visit('akun-dua-langkah', '/settings/two-factor');
    }
    await r.visit('perangkat-ini', '/settings/device');
}

async function reviewErrors(r: Reviewer): Promise<void> {
    await r.step('error-404', async () => {
        const response = await r.page.goto('/halaman-yang-tidak-ada-review');
        if (response?.status() !== 404) throw new Error(`expected 404, got ${response?.status()}`);
    });
    const forbidden = r.role === 'cashier' ? '/admin/users' : r.role === 'admin' ? '/admin/users' : null;
    if (forbidden) {
        await r.step('error-403', async () => {
            const response = await r.page.goto(forbidden);
            if (response?.status() !== 403) throw new Error(`expected 403, got ${response?.status()}`);
        });
    }
}

async function newContext(browser: Browser, vp: Viewport, role?: RoleKey): Promise<BrowserContext> {
    const context = await browser.newContext({
        baseURL: test.info().project.use.baseURL,
        locale: 'id-ID',
        timezoneId: 'Asia/Jakarta',
        reducedMotion: 'reduce',
        viewport: { width: vp.width, height: vp.height },
        deviceScaleFactor: 1,
        isMobile: vp.mobile,
        hasTouch: vp.touch,
        storageState: role ? sessions.get(role) : undefined,
    });
    // Playwright's action timeout is unlimited by default; a stuck step must become a finding, not a hang.
    context.setDefaultTimeout(10_000);
    return context;
}

test.describe('visual review', () => {
    test.describe.configure({ mode: 'serial' });
    test.skip(!process.env.VISUAL_REVIEW, 'Set VISUAL_REVIEW=1 to run the unified visual review.');

    test.beforeAll(async ({ browser }, info) => {
        if (!process.env.VISUAL_REVIEW || info.project.name !== 'desktop') return;
        rmSync(OUT, { recursive: true, force: true });
        mkdirSync(OUT, { recursive: true });
        for (const { key, username } of ROLE_ORDER) {
            const context = await newContext(browser, VIEWPORTS[2]);
            const page = await context.newPage();
            await login(page, username, DEMO_PASSWORD);
            sessions.set(key, await context.storageState());
            await context.close();
        }
        const context = await newContext(browser, VIEWPORTS[2], 'admin');
        const page = await context.newPage();
        const catalog = (await (await page.request.get('/catalog')).json()) as {
            products: { id: number; name: string }[];
        };
        known.penId = catalog.products.find((p) => p.name.startsWith('Pulpen gel hitam'))?.id;
        await context.close();
    });

    test.afterAll(() => {
        if (process.env.VISUAL_REVIEW) flush();
    });

    for (const { key } of ROLE_ORDER) {
        for (const vp of VIEWPORTS) {
            test(`${key} on ${vp.name} (${vp.width}x${vp.height})`, async ({ browser }, info) => {
                test.skip(
                    info.project.name !== 'desktop',
                    'The review makes its own contexts; run it on the desktop project.',
                );
                test.setTimeout(600_000);
                const context = await newContext(browser, vp, key);
                const page = await context.newPage();
                const r = new Reviewer(page, vp, key);
                try {
                    if (key === 'cashier') {
                        await reviewRegister(r);
                    } else {
                        await r.visit('beranda', '/dashboard');
                        await r.visit('kasir-awal', '/pos');
                    }
                    await reviewShell(r);
                    await reviewSales(r);
                    await reviewShifts(r);
                    if (key !== 'cashier') await reviewStock(r);
                    if (key !== 'cashier') await reviewProducts(r);
                    if (key !== 'cashier') await reviewReports(r);
                    if (key !== 'cashier') await reviewAdmin(r);
                    await reviewAccount(r);
                    await reviewErrors(r);
                } finally {
                    await context.close();
                }
            });
        }
    }

    for (const vp of VIEWPORTS) {
        test(`guest on ${vp.name}: login and 429`, async ({ browser }, info) => {
            test.skip(
                info.project.name !== 'desktop',
                'The review makes its own contexts; run it on the desktop project.',
            );
            test.setTimeout(180_000);
            const context = await newContext(browser, vp);
            const page = await context.newPage();
            const r = new Reviewer(page, vp, 'guest');
            try {
                await r.visit('login', '/login');
                await r.step('login-salah', async () => {
                    await page.getByLabel('Username').fill('tamu.review');
                    await page.getByLabel('Kata sandi', { exact: true }).fill('salah-sekali');
                    await page.getByRole('button', { name: 'Masuk' }).click();
                    await page.getByText('Username atau kata sandi salah.').waitFor();
                });
                await r.step('error-429', async () => {
                    const throttled = page.getByRole('heading', { name: 'Terlalu banyak percobaan.' });
                    for (let i = 0; i < 8 && !(await throttled.isVisible()); i++) {
                        await page.goto('/login');
                        await page.getByLabel('Username').fill(`throttle.${vp.name}`);
                        await page.getByLabel('Kata sandi', { exact: true }).fill('salah-sekali');
                        await page.getByRole('button', { name: 'Masuk' }).click();
                        await throttled.waitFor({ timeout: 1_500 }).catch(() => undefined);
                    }
                    await throttled.waitFor({ timeout: 2_000 });
                });
            } finally {
                await context.close();
            }
        });
    }
});
