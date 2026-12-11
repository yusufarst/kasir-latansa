// VS16-D: the generated backend capability matrix is current and consistent with the contract.
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

type Action = { id: string; target: string };
type MapAction = { id: string; routes: string[] };

const root = new URL('../../', import.meta.url).pathname;
const contract = JSON.parse(readFileSync(join(root, 'contracts/actions.json'), 'utf8')) as {
    routes: Record<string, unknown>;
    actions: Action[];
};
const map = JSON.parse(readFileSync(join(root, 'contracts/backend-map.json'), 'utf8')) as {
    actions: MapAction[];
    gaps: { unknownTargets: string[] };
};

describe('backend capability matrix', () => {
    it('is up to date (node scripts/capability-matrix.mjs --check)', () => {
        expect(() =>
            execFileSync('node', ['scripts/capability-matrix.mjs', '--check'], { cwd: root, stdio: 'pipe' }),
        ).not.toThrow();
    });

    it('lists every contract action exactly once', () => {
        const ids = map.actions.map((a) => a.id);
        expect(new Set(ids).size).toBe(ids.length);
        expect([...ids].sort()).toEqual(contract.actions.map((a) => a.id).sort());
    });

    it('only targets routes that exist in the contract', () => {
        const missing = contract.actions.flatMap((a) =>
            a.target
                .split('|')
                .map((t) => t.trim())
                .filter((t) => t && !t.startsWith('client:') && !(t in contract.routes))
                .map((t) => `${a.id}: ${t}`),
        );
        expect(missing).toEqual([]);
    });

    it('has no unknown targets', () => {
        expect(map.gaps.unknownTargets).toEqual([]);
    });
});
