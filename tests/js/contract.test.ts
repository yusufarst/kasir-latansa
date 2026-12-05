// FT-CONTRACT-01 (Vitest part, docs/06 §4): every action ID the front end renders exists in
// contracts/actions.json, and every contract action handled on the device (target client:…) is
// registered in the front end. NOT_YET_BUILT only shrinks; built entries must be removed from it.
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

type Action = { id: string; target: string; scr: string };

const NOT_YET_BUILT = [
    'SHELL-SHIFT-MENU',
    'SHELL-CASH-IN',
    'SHELL-CASH-OUT',
    'SHELL-HID-SCAN',
    'SHELL-KEY-F2',
    'SHELL-KEY-CTRL-ENTER',
    'HOME-MIX',
    'POS-STALE-CONTINUE',
    'POS-SCAN',
    'POS-SEARCH-PICK',
    'POS-CATALOG-ADD',
    'POS-CATEGORY',
    'POS-MULTIPLIER',
    'POS-KEY-F9',
    'POS-LINE-INC',
    'POS-LINE-DEC',
    'POS-LINE-EDIT',
    'POS-LINE-REMOVE',
    'POS-CLEAR',
    'POS-UNKNOWN-VIEW',
    'POS-UNKNOWN-REGISTER',
    'POS-UNKNOWN-SEARCH',
    'POS-UNKNOWN-DISMISS',
    'POS-DISCOUNT',
    'POS-DISCOUNT-REMOVE',
    'POS-PAY',
    'POS-CART-SHEET',
    'POS-NEW-SALE',
    'POS-TAKEOVER',
    'PAY-METHOD',
    'PAY-QUICK',
    'PAY-ADD-METHOD',
    'PAY-REMOVE-METHOD',
    'PAY-BACK',
    'DISC-APPLY',
    'DISC-BACK',
    'CASH-BACK',
    'QREG-BACK',
    'APPR-BACK',
    'CLOSE-DENOMS',
    'CLOSE-RECOUNT',
    'RET-ALL',
    'RCV-SCAN',
    'RCV-UNIT',
    'RCV-LINE-REMOVE',
    'RCV-REGISTER',
    'RCV-DISCARD',
    'RCV-AGAIN',
    'ISS-SCAN',
    'ISS-UNIT',
    'ISS-LINE-REMOVE',
    'ISS-DISCARD',
    'COUNT-SCAN',
    'COUNT-UNCOUNTED',
    'COUNT-BACK',
    'PF-BARCODE-ADD',
    'PF-BARCODE-REMOVE',
    'PF-PHOTO-CAMERA',
    'PF-PHOTO-PICK',
    'PF-PHOTO-REMOVE',
    'PF-PACK',
    'IMP-RESET',
    'RPT-PRINT',
    'USR-COPY',
    'DEV-SCAN-TEST',
    'DEV-SETTINGS',
    'DEV-SOUND',
    'DEV-INSTALL',
    'PRINT-MANUAL',
];

const root = new URL('../../', import.meta.url).pathname;
const contract = JSON.parse(readFileSync(join(root, 'contracts/actions.json'), 'utf8')) as { actions: Action[] };
const ids = new Set(contract.actions.map((a) => a.id));

function files(dir: string): string[] {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        return statSync(path).isDirectory() ? files(path) : /\.tsx?$/.test(name) ? [path] : [];
    });
}

const sources = files(join(root, 'resources/js'))
    .filter((f) => !f.includes('/routes/') && !f.includes('/actions/') && !f.includes('/wayfinder/'))
    .map((f) => readFileSync(f, 'utf8'))
    .join('\n');

const used = new Set(
    [...sources.matchAll(/\b(?:data-action|closeAction|action)(?:=|:\s?)["']([A-Z0-9]+(?:-[A-Z0-9]+)+)["']/g)].map(
        (m) => m[1],
    ),
);

describe('FT-CONTRACT-01 front end', () => {
    it('renders only action IDs that exist in the contract', () => {
        expect([...used].filter((id) => !ids.has(id))).toEqual([]);
    });

    it('registers every client handler of the contract, except those not yet built', () => {
        const client = contract.actions.filter((a) => a.target.split('|').some((t) => t.trim().startsWith('client:')));
        for (const action of client) {
            if (NOT_YET_BUILT.includes(action.id)) {
                expect(used.has(action.id), `${action.id} is built: remove it from NOT_YET_BUILT`).toBe(false);
            } else {
                expect(used.has(action.id), `${action.id} (${action.target}) is not registered`).toBe(true);
            }
        }
        expect(NOT_YET_BUILT.filter((id) => !ids.has(id))).toEqual([]);
    });
});
