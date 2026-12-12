/* global URL */
// The contract action IDs the front end renders (KASIR-DEF-001), shared by scripts/capability-matrix.mjs and
// tests/js/contract.test.ts so the matrix and the gate count the same thing.
//
// An action is rendered when its ID is given to a control: `data-action="ID"`, or a prop that ends up as
// data-action (`action`, `closeAction`, `openAction`, `sortAction`). Beranda's attention items are rendered as
// `data-action={queue.id}` from the IDs the server sends (`'id' => 'HOME-…'` in app/Support/Reports/Dashboard.php).
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('../', import.meta.url));
const ID = '[A-Z0-9]+(?:-[A-Z0-9]+)+';

function files(dir, ext) {
    if (!existsSync(dir)) return [];
    return readdirSync(dir)
        .sort()
        .flatMap((name) => {
            const path = join(dir, name);
            return statSync(path).isDirectory() ? files(path, ext) : ext.test(name) ? [path] : [];
        });
}

/** @returns {string} the front-end sources: resources/js (without generated route files) and the Blade views */
export function frontendSources(root = ROOT) {
    return [...files(join(root, 'resources/js'), /\.tsx?$/), ...files(join(root, 'resources/views'), /\.blade\.php$/)]
        .filter((f) => !/^js[\\/](routes|actions|wayfinder)[\\/]/.test(relative(join(root, 'resources'), f)))
        .map((f) => readFileSync(f, 'utf8'))
        .join('\n');
}

/** @returns {Set<string>} every action ID the front end renders */
export function renderedActions(root = ROOT) {
    const sources = frontendSources(root);
    const ids = [
        ...sources.matchAll(
            new RegExp(`\\b(?:data-action|closeAction|openAction|sortAction|action)(?:=|:\\s?)["'](${ID})["']`, 'g'),
        ),
    ].map((m) => m[1]);
    if (sources.includes('data-action={queue.id}')) {
        const dashboard = join(root, 'app/Support/Reports/Dashboard.php');
        const php = existsSync(dashboard) ? readFileSync(dashboard, 'utf8') : '';
        ids.push(...[...php.matchAll(/'(HOME(?:-[A-Z0-9]+)+)'/g)].map((m) => m[1]));
    }
    return new Set(ids);
}

/** @returns {{ item: string, reason: string, actions: string[], routes: string[] }[]} contracts/cuts.json */
export function cuts(root = ROOT) {
    return JSON.parse(readFileSync(join(root, 'contracts/cuts.json'), 'utf8')).cuts;
}
