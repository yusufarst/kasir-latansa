// FT-CONTRACT-01 (Vitest part, docs/06 §4), both ways (KASIR-DEF-001): every action ID the front end renders
// exists in contracts/actions.json, and every contract action is rendered by the front end unless it is an
// official cut in contracts/cuts.json, which is rendered nowhere. The route side (every contract route is
// registered, except cut routes) is the Pest part in tests/Feature/ContractTest.php.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

import { cuts, renderedActions } from '../../scripts/frontend-actions.mjs';

type Action = { id: string; target: string; scr: string };

const root = new URL('../../', import.meta.url).pathname;
const contract = JSON.parse(readFileSync(join(root, 'contracts/actions.json'), 'utf8')) as {
    actions: Action[];
    routes: Record<string, unknown>;
};
const ids = new Set(contract.actions.map((a) => a.id));
const used = renderedActions();
const cutActions = new Set(cuts().flatMap((c) => c.actions));
const cutRoutes = cuts().flatMap((c) => c.routes);

describe('FT-CONTRACT-01 front end', () => {
    it('renders only action IDs that exist in the contract', () => {
        expect([...used].filter((id) => !ids.has(id))).toEqual([]);
    });

    it('renders every contract action except the official cuts (KASIR-DEF-001)', () => {
        const missing = contract.actions.filter((a) => !cutActions.has(a.id) && !used.has(a.id)).map((a) => a.id);
        expect(missing, 'contract actions with no control in resources/js').toEqual([]);
    });

    it('renders no cut action, and every cut names contract actions and routes', () => {
        expect([...cutActions].filter((id) => used.has(id)), 'built: remove it from contracts/cuts.json').toEqual([]);
        expect([...cutActions].filter((id) => !ids.has(id))).toEqual([]);
        expect(cutRoutes.filter((r) => !(r in contract.routes))).toEqual([]);
    });
});
