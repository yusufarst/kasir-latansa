import AxeBuilder from '@axe-core/playwright';
import { expect, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';

// Synthetic demo users from DemoSeeder (docs/06 §2); never real staff.
export const DEMO_PASSWORD = process.env.DEMO_PASSWORD ?? 'demo-kasir';
export const ROLES = { owner: 'owner1', admin: 'admin1', cashier: 'kasir1' } as const;

const contract = JSON.parse(readFileSync(new URL('../../contracts/actions.json', import.meta.url), 'utf8')) as {
    actions: { id: string }[];
};
export const ACTION_IDS = new Set(contract.actions.map((a) => a.id));

export async function login(page: Page, username: string, password = DEMO_PASSWORD): Promise<void> {
    // The login limiter (5 a minute per username and IP, FortifyServiceProvider) stays on in E2E. The
    // whole suite signs the same demo users in more often than that, so a throttled attempt waits the
    // time the 429 page states and tries again, as a person would.
    const throttled = page.getByRole('heading', { name: 'Terlalu banyak percobaan.' });
    for (let attempt = 1; attempt <= 4; attempt++) {
        await page.goto('/login');
        await page.getByLabel('Username').fill(username);
        await page.getByLabel('Kata sandi', { exact: true }).fill(password);
        await page.getByRole('button', { name: 'Masuk' }).click();
        // The losing wait is settled quietly so it never surfaces as an unhandled rejection later.
        await Promise.race([
            page.waitForURL((url) => !url.pathname.startsWith('/login')).catch(() => undefined),
            throttled.waitFor().catch(() => undefined),
        ]);
        if (!(await throttled.isVisible())) {
            break;
        }
        const wait = await page.getByText(/Coba lagi dalam \d+ detik/).textContent();
        await page.waitForTimeout((Number(wait?.match(/\d+/)?.[0] ?? 60) + 1) * 1000);
    }
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

/** axe: no serious or critical violation (docs/06 E2E-UI-01). */
export async function expectAccessible(page: Page): Promise<void> {
    // Measure settled colours, not a frame in the middle of a hover or active-state transition.
    await page.waitForFunction(() => document.getAnimations().every((a) => a.playState !== 'running'));
    const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    const blocking = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
    expect(blocking.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(', ')}`)).toEqual([]);
}

/** Every visible control maps to a contract action (no dead controls). */
export async function expectNoDeadControls(page: Page): Promise<void> {
    const unmapped = await page.evaluate(
        (ids) => {
            const known = new Set(ids);
            const controls = document.querySelectorAll<HTMLElement>(
                'a[href], button, input:not([type=hidden]), select, textarea, [role=button], [role=menuitem], [role=option], [role=tab]',
            );
            const out: string[] = [];
            for (const el of controls) {
                const r = el.getBoundingClientRect();
                const visible = r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden';
                if (!visible || el.closest('[data-sonner-toaster]')) continue;
                const action = el.closest<HTMLElement>('[data-action]')?.dataset.action;
                if (!action || !known.has(action))
                    out.push(
                        `${el.tagName.toLowerCase()} "${(el.textContent ?? el.getAttribute('aria-label') ?? '').trim().slice(0, 40)}" → ${action ?? 'none'}`,
                    );
            }
            return out;
        },
        [...ACTION_IDS],
    );
    expect(unmapped).toEqual([]);
}

/** Phone layout rules at 360×800: no horizontal page scroll, targets ≥ 44 px, inputs 16 px. */
export async function expectPhoneLayout(page: Page): Promise<void> {
    const problems = await page.evaluate(() => {
        const out: string[] = [];
        if (document.documentElement.scrollWidth > window.innerWidth) {
            out.push(`horizontal scroll ${document.documentElement.scrollWidth} > ${window.innerWidth}`);
        }
        for (const el of document.querySelectorAll<HTMLElement>(
            'button, [role=button], input:not([type=hidden]):not([type=checkbox]), select, textarea',
        )) {
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0 || el.closest('[data-sonner-toaster]')) continue;
            if (r.height < 44 && !el.closest('[data-compact-ok]'))
                out.push(`target ${Math.round(r.height)} px: ${el.outerHTML.slice(0, 80)}`);
            if (el.matches('input, select, textarea') && parseFloat(getComputedStyle(el).fontSize) < 16) {
                out.push(`input font ${getComputedStyle(el).fontSize}: ${el.outerHTML.slice(0, 80)}`);
            }
        }
        return out;
    });
    expect(problems).toEqual([]);
}

/** A synthetic gradient image drawn in the browser (no fixtures committed); returns the encoded bytes. */
export async function makeImage(
    page: Page,
    width: number,
    height: number,
    type: 'image/jpeg' | 'image/png' = 'image/jpeg',
    hue = 200,
): Promise<Buffer> {
    const base64 = await page.evaluate(
        async ({ width, height, type, hue }) => {
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d')!;
            const gradient = ctx.createLinearGradient(0, 0, width, height);
            gradient.addColorStop(0, `hsl(${hue} 70% 40%)`);
            gradient.addColorStop(1, `hsl(${(hue + 120) % 360} 70% 70%)`);
            ctx.fillStyle = gradient;
            ctx.fillRect(0, 0, width, height);
            const blob: Blob = await new Promise((resolve) => canvas.toBlob((b) => resolve(b!), type, 0.8));
            const bytes = new Uint8Array(await blob.arrayBuffer());
            let binary = '';
            for (let i = 0; i < bytes.length; i += 0x8000)
                binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
            return btoa(binary);
        },
        { width, height, type, hue },
    );
    return Buffer.from(base64, 'base64');
}

/** Natural size of an image URL (http or blob:) as decoded by the browser. */
export async function imageSize(page: Page, url: string): Promise<{ width: number; height: number }> {
    return page.evaluate(async (u) => {
        const bitmap = await createImageBitmap(await (await fetch(u)).blob());
        return { width: bitmap.width, height: bitmap.height };
    }, url);
}

/** Wait until every toast is gone (on phones a toast covers the bottom of the page until it times out). */
export async function clearToasts(page: Page): Promise<void> {
    await page.mouse.move(0, 0);
    await expect(page.locator('[data-sonner-toast]')).toHaveCount(0, { timeout: 12_000 });
}

/**
 * Scanner emulation (docs/06 §2, IS-20): real key events with scanner timing. A HID scanner sends its keys
 * without waiting for the page, so the whole burst is queued at once through the DevTools protocol; Playwright's
 * own typing waits for each key to be handled, and on a busy page that stretches the gaps past the burst gap.
 * The suffix is Enter (the supported one) or Tab (to check the diagnostics name it); `suffix: null` leaves the
 * 100 ms silence to end the scan. `gapMs` emulates a slow scanner with Playwright's typing at that delay.
 */
export async function hidScan(
    page: Page,
    code: string,
    { suffix = 'Enter', gapMs }: { suffix?: 'Enter' | 'Tab' | null; gapMs?: number } = {},
): Promise<void> {
    if (gapMs !== undefined) {
        await page.keyboard.type(code, { delay: gapMs });
        if (suffix) await page.keyboard.press(suffix);
        return;
    }
    const cdp = await page.context().newCDPSession(page);
    try {
        const sends: Promise<unknown>[] = [];
        for (const ch of code) {
            sends.push(cdp.send('Input.dispatchKeyEvent', { type: 'keyDown', key: ch, text: ch, unmodifiedText: ch }));
            sends.push(cdp.send('Input.dispatchKeyEvent', { type: 'keyUp', key: ch }));
        }
        if (suffix === 'Enter') {
            const enter = { key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 };
            sends.push(
                cdp.send('Input.dispatchKeyEvent', { type: 'keyDown', ...enter, text: '\r', unmodifiedText: '\r' }),
            );
            sends.push(cdp.send('Input.dispatchKeyEvent', { type: 'keyUp', ...enter }));
        } else if (suffix === 'Tab') {
            const tab = { key: 'Tab', code: 'Tab', windowsVirtualKeyCode: 9 };
            sends.push(cdp.send('Input.dispatchKeyEvent', { type: 'rawKeyDown', ...tab }));
            sends.push(cdp.send('Input.dispatchKeyEvent', { type: 'keyUp', ...tab }));
        }
        await Promise.all(sends);
    } finally {
        await cdp.detach();
    }
}

/** Typing like a person: gaps of at least 80 ms never count as a scan (IS-05). */
export async function humanType(page: Page, text: string, gapMs = 90): Promise<void> {
    await page.keyboard.type(text, { delay: Math.max(80, gapMs) });
}

/** Print stub (docs/06 §2): print() in the hidden iframe records the view instead of opening the dialog. */
export async function installPrintStub(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as { __prints?: { url: string; html: string }[] };
        if (window.top === window) {
            w.__prints = [];
            return;
        }
        window.print = () => {
            const top = window.top as unknown as { __prints: { url: string; html: string }[] };
            top.__prints.push({ url: location.pathname + location.search, html: document.documentElement.outerHTML });
            window.dispatchEvent(new Event('afterprint'));
        };
    });
}

export async function printCalls(page: Page): Promise<{ url: string; html: string }[]> {
    return page.evaluate(() => (window as unknown as { __prints: { url: string; html: string }[] }).__prints);
}

/** Records the scan sounds the app announces (docs/04 §9.7) so tests can assert them without audio output. */
export async function installSoundSpy(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as { __sounds: string[] };
        w.__sounds = [];
        window.addEventListener('kasir:sound', (e) => w.__sounds.push((e as CustomEvent<string>).detail));
    });
}

export async function sounds(page: Page): Promise<string[]> {
    return page.evaluate(() => (window as unknown as { __sounds: string[] }).__sounds);
}

/** The whole-rupiah text of the app ("Rp 11.500" with a non-breaking space) as a regular expression. */
export function rupiah(amount: number): RegExp {
    return new RegExp(`Rp\\s*${new Intl.NumberFormat('id-ID').format(amount).replace(/\./g, '\\.')}(?!\\d|\\.\\d)`);
}
