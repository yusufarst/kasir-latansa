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
    await page.goto('/login');
    await page.getByLabel('Username').fill(username);
    await page.getByLabel('Kata sandi', { exact: true }).fill(password);
    await page.getByRole('button', { name: 'Masuk' }).click();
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
