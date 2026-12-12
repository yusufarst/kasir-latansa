#!/usr/bin/env node
/* global URL, process, console */
// Generates contracts/backend-map.json and docs/BACKEND-CAPABILITY-MATRIX.md from the contracts.
// Usage: node scripts/capability-matrix.mjs [--check]
import { createHash } from 'node:crypto';
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

import { cuts as readCuts, renderedActions } from './frontend-actions.mjs';

const root = fileURLToPath(new URL('../', import.meta.url));
const MAP_PATH = 'contracts/backend-map.json';
const DOC_PATH = 'docs/BACKEND-CAPABILITY-MATRIX.md';

const actionsRaw = readFileSync(join(root, 'contracts/actions.json'), 'utf8');
const permissionsRaw = readFileSync(join(root, 'contracts/permissions.json'), 'utf8');
const cutsRaw = readFileSync(join(root, 'contracts/cuts.json'), 'utf8');
const sha = (s) => createHash('sha256').update(s).digest('hex');
// KASIR-DEF-001: official cuts are marked, never counted as built; the front-end column is read from the sources.
const cutList = readCuts(root);
const cutOfAction = Object.fromEntries(cutList.flatMap((c) => c.actions.map((id) => [id, c.item])));
const cutOfRoute = Object.fromEntries(cutList.flatMap((c) => c.routes.map((r) => [r, c.item])));
const rendered = renderedActions(root);
const contract = JSON.parse(actionsRaw);
const perms = JSON.parse(permissionsRaw);

const cmp = (a, b) => (a < b ? -1 : a > b ? 1 : 0);
const uniqSorted = (xs) => [...new Set(xs)].sort(cmp);

// ---- roles ----------------------------------------------------------------------------------
// Feature flags are evaluated at their documented defaults (both "on"); the "off" effects are
// stated in permissions.json and noted in the generated document.
const roleIds = Object.keys(perms.roles);
const flagOff = {}; // no flag is off at default
const grantsOf = (role) => {
    const g = perms.roles[role].grants;
    const all = Object.keys(perms.permissions);
    const set = new Set(g.includes('*') ? all : g);
    if (flagOff.KASIR_DISCOUNT) set.delete('pos.discount');
    if (flagOff.KASIR_COSTING) set.delete('reports.costing');
    return set;
};
const grants = Object.fromEntries(roleIds.map((r) => [r, grantsOf(r)]));

// Roles that may use a `perm` expression: terms separated by "|" (any of); a term is a pseudo
// permission, "a+b" (all of), "approval:<key>" (holds requester_needs, so may proceed through it)
// or a single permission key.
function rolesFor(perm) {
    const out = new Set();
    for (const term of perm.split('|').map((t) => t.trim())) {
        if (term === 'guest' || term === 'public') {
            out.add(term);
        } else if (term === 'auth') {
            roleIds.forEach((r) => out.add(r));
        } else if (term.startsWith('approval:')) {
            const need = perms.approvals.actions[term.slice(9)]?.requester_needs ?? [];
            roleIds.filter((r) => need.every((p) => grants[r].has(p))).forEach((r) => out.add(r));
        } else {
            const all = term.split('+').map((t) => t.trim());
            roleIds.filter((r) => all.every((p) => grants[r].has(p))).forEach((r) => out.add(r));
        }
    }
    const order = [...roleIds, 'guest', 'public'];
    return order.filter((r) => out.has(r));
}

// ---- tests ----------------------------------------------------------------------------------
function walk(dir, ext) {
    if (!existsSync(dir)) return [];
    return readdirSync(dir)
        .sort(cmp)
        .flatMap((name) => {
            const p = join(dir, name);
            return statSync(p).isDirectory() ? walk(p, ext) : ext.test(name) ? [p] : [];
        });
}
const testFiles = [
    ...walk(join(root, 'tests'), /\.php$/).filter((f) => !f.includes('/tests/e2e/') && !f.includes('/tests/js/')),
    ...walk(join(root, 'tests/js'), /\.ts$/),
    ...walk(join(root, 'tests/e2e'), /\.ts$/),
].map((f) => ({ path: relative(root, f).split('\\').join('/'), text: readFileSync(f, 'utf8') }));
const filesFor = (id) =>
    testFiles
        .filter((f) => f.text.includes(id))
        .map((f) => f.path)
        .sort(cmp);

// ---- build ----------------------------------------------------------------------------------
const routeNames = Object.keys(contract.routes);
const errorCodes = Object.keys(contract.errors);
const parseTargets = (t) =>
    t
        .split('|')
        .map((s) => s.trim())
        .filter(Boolean);

const actions = contract.actions.map((a) => {
    const targets = parseTargets(a.target);
    const tests =
        a.test.trim() === '-'
            ? []
            : uniqSorted(
                  a.test
                      .split(',')
                      .map((s) => s.trim())
                      .filter(Boolean),
              );
    const fail = a.fail === '-' ? '' : a.fail;
    return {
        id: a.id,
        screen: a.scr,
        label: a.label,
        type: a.type,
        perm: a.perm,
        roles: rolesFor(a.perm),
        routes: uniqSorted(targets.filter((t) => !t.startsWith('client:'))),
        client: uniqSorted(targets.filter((t) => t.startsWith('client:')).map((t) => t.slice(7))),
        effect: a.effect,
        confirm: a.confirm,
        errors: errorCodes.filter((c) => new RegExp(`(^|[^A-Z0-9_])${c}($|[^A-Z0-9_])`).test(fail)).sort(cmp),
        tests: tests.map((id) => ({ id, files: filesFor(id) })),
        priority: a.p,
        frontend: cutOfAction[a.id] ? 'cut' : rendered.has(a.id) ? 'rendered' : 'missing',
        ...(cutOfAction[a.id] ? { cut: cutOfAction[a.id] } : {}),
    };
});

const usedBy = {};
for (const a of actions) for (const r of a.routes) (usedBy[r] ??= []).push(a.id);

const routes = routeNames.map((name) => {
    const r = contract.routes[name];
    return {
        name,
        method: r.m,
        path: r.path,
        perm: r.perm,
        handler: r.h,
        priority: r.p,
        usedBy: uniqSorted(usedBy[name] ?? []),
        roles: rolesFor(r.perm),
        ...(cutOfRoute[name] ? { cut: cutOfRoute[name] } : {}),
    };
});

const screens = contract.screens.map((id) => ({
    id,
    actions: actions.filter((a) => a.screen === id).map((a) => a.id),
}));

const allTests = uniqSorted(actions.flatMap((a) => a.tests.map((t) => t.id)));
// HW-xx are the go-live device checks of docs/06 (G-11): run by hand on the real devices, never in a test file.
const isManual = (id) => /^HW-\d+$/.test(id);
const manualChecks = allTests.filter(isManual);
const gaps = {
    actionsWithoutTests: actions.filter((a) => a.tests.length === 0).map((a) => a.id),
    testIdsNotFound: allTests.filter((id) => !isManual(id) && filesFor(id).length === 0),
    routesWithoutAction: routeNames.filter((n) => !contract.routes[n].sys && !(usedBy[n] ?? []).length).sort(cmp),
    actionsWithoutFrontend: actions.filter((a) => a.frontend === 'missing').map((a) => a.id),
    unknownTargets: uniqSorted(
        actions.flatMap((a) => a.routes.filter((r) => !(r in contract.routes)).map((r) => `${a.id}: ${r}`)),
    ),
};

const map = {
    $comment:
        'Generated by scripts/capability-matrix.mjs from contracts/actions.json and contracts/permissions.json. Do not edit.',
    generatedFrom: { actions: sha(actionsRaw), permissions: sha(permissionsRaw), cuts: sha(cutsRaw) },
    screens,
    routes,
    actions,
    cuts: cutList,
    manualChecks,
    gaps,
};
const mapText = JSON.stringify(map, null, 4) + '\n';

// ---- markdown -------------------------------------------------------------------------------
const esc = (s) =>
    String(s ?? '')
        .replace(/\|/g, '\\|')
        .replace(/\r?\n/g, ' ');
const code = (s) => '`' + esc(s) + '`';
const list = (xs, f = code) => (xs.length ? xs.map(f).join(', ') : '-');
const rowRaw = (cells) => '| ' + cells.join(' | ') + ' |';

const md = [];
md.push('# Backend capability matrix', '');
md.push(
    'This document maps every screen action in `contracts/actions.json` to the backend routes, client handlers, roles and tests that implement it. It is the checklist for a front-end rebuild: every action here must keep working, with the same permission, route and error behavior.',
    '',
    '**Generated file. Do not edit by hand.** Regenerate with `node scripts/capability-matrix.mjs`; verify it is current with `node scripts/capability-matrix.mjs --check` (exits 1 when this file or `contracts/backend-map.json` is stale). The machine-readable twin is `contracts/backend-map.json`.',
    '',
);
const built = routes.filter((r) => !r.cut);
const nonSys = built.filter((r) => !contract.routes[r.name].sys).length;
const count = (state) => actions.filter((a) => a.frontend === state).length;
md.push('## Summary', '', '| Item | Count |', '|---|---|');
md.push(
    rowRaw(['Screens', screens.length]),
    rowRaw(['Actions in the contract', actions.length]),
    rowRaw(['Actions rendered in the front end', count('rendered')]),
    rowRaw(['Actions cut (DIPOTONG, `contracts/cuts.json`)', count('cut')]),
    rowRaw(['Actions missing in the front end', gaps.actionsWithoutFrontend.length]),
    rowRaw(['Routes in the contract', routes.length]),
    rowRaw([
        'Routes registered (FT-CONTRACT-01 compares them with `route:list`)',
        `${built.length} (${nonSys} non-system)`,
    ]),
    rowRaw(['Routes cut (DIPOTONG)', routes.length - built.length]),
    rowRaw(['Actions without tests', gaps.actionsWithoutTests.length]),
    rowRaw(['Test IDs not found in test sources', gaps.testIdsNotFound.length]),
    rowRaw(['Manual device checks (docs/06, G-11)', manualChecks.length]),
    rowRaw(['Routes without action', gaps.routesWithoutAction.length]),
    rowRaw(['Unknown targets', gaps.unknownTargets.length]),
    '',
);
md.push('## Roles legend', '');
md.push('| Role | Name | Note |', '|---|---|---|');
for (const r of roleIds)
    md.push(
        rowRaw([
            code(r),
            esc(perms.roles[r].label),
            esc(r === 'owner' ? 'All permissions' : `${grants[r].size} permissions`),
        ]),
    );
for (const [k, v] of Object.entries(perms.pseudo))
    md.push(rowRaw([code(k), esc(k === 'auth' ? 'Any signed-in role' : k), esc(v)]));
md.push(
    '',
    'Roles are computed from `contracts/permissions.json` with feature flags at their defaults (`KASIR_DISCOUNT=on`, `KASIR_COSTING=on`); with `KASIR_DISCOUNT=off` nobody holds `pos.discount`, with `KASIR_COSTING=off` nobody holds `reports.costing`. Permission syntax: `a|b` any of, `a+b` all of, `approval:<key>` the role may request that approval (it can then proceed once an approver confirms), `auth`, `guest`, `public`. Outlet scope (rule R1) and own-record limits (R-VIEW) apply on top and are not shown here.',
    '',
);
const actById = Object.fromEntries(actions.map((a) => [a.id, a]));
for (const s of screens) {
    md.push(`## ${s.id}`, '');
    if (!s.actions.length) {
        md.push('No actions.', '');
        continue;
    }
    md.push(
        '| Action ID | Label | Type | Permission | Roles | Route(s) / client handler | Effect | Tests | Front end |',
        '|---|---|---|---|---|---|---|---|---|',
    );
    for (const id of s.actions) {
        const a = actById[id];
        const targets = [...a.routes.map((r) => code(r)), ...a.client.map((c) => code('client:' + c))].join(', ');
        md.push(
            rowRaw([
                code(a.id),
                esc(a.label),
                esc(a.type),
                code(a.perm),
                list(a.roles),
                targets || '-',
                esc(a.effect),
                list(a.tests.map((t) => t.id)),
                a.frontend === 'cut' ? '**DIPOTONG**' : a.frontend === 'rendered' ? 'yes' : '**MISSING**',
            ]),
        );
    }
    md.push('');
}
md.push(
    '## Routes',
    '',
    '| Route | Method | Path | Permission | Roles | Priority | Used by |',
    '|---|---|---|---|---|---|---|',
);
for (const r of routes) {
    md.push(
        rowRaw([
            code(r.name),
            esc(r.method),
            code(r.path),
            code(r.perm),
            list(r.roles),
            esc(r.priority),
            (r.cut ? '**DIPOTONG**, ' : '') +
                (contract.routes[r.name].sys
                    ? 'system' + (r.usedBy.length ? ', ' + list(r.usedBy) : '')
                    : list(r.usedBy)),
        ]),
    );
}
md.push('', '## Cuts (DIPOTONG)', '');
md.push(
    'Absent on purpose and listed in `contracts/cuts.json` (docs/08 §5, docs/RELEASE-NOTES.md). A cut route is not registered and a cut action is rendered nowhere; FT-CONTRACT-01 fails when either is built without removing the cut.',
    '',
);
md.push(
    ...(cutList.length
        ? cutList.map(
              (c) => `- ${esc(c.item)}: actions ${list(c.actions)}; routes ${list(c.routes)}. ${esc(c.reason)}.`,
          )
        : ['None.']),
);
md.push('', '## Gaps', '');
const gapList = (title, xs) => {
    md.push(`### ${title} (${xs.length})`, '');
    md.push(...(xs.length ? xs.map((x) => `- ${code(x)}`) : ['None.']), '');
};
gapList('Actions missing in the front end', gaps.actionsWithoutFrontend);
gapList('Actions without tests', gaps.actionsWithoutTests);
gapList('Test IDs not found in test sources', gaps.testIdsNotFound);
gapList('Routes without action', gaps.routesWithoutAction);
gapList('Unknown targets', gaps.unknownTargets);
md.push(
    '## Manual device checks',
    '',
    'Not gaps: these IDs are the go-live checks on the real counter and storeroom devices (docs/06-TEST-SECURITY.md, gate G-11), recorded in the go-live checklist rather than in a test file.',
    '',
    ...manualChecks.map((x) => `- ${code(x)}`),
    '',
);
const docText = md.join('\n').replace(/\n+$/, '') + '\n';

// ---- write / check --------------------------------------------------------------------------
const outputs = [
    [MAP_PATH, mapText],
    [DOC_PATH, docText],
];
if (process.argv.includes('--check')) {
    const stale = outputs.filter(([p, t]) => !existsSync(join(root, p)) || readFileSync(join(root, p), 'utf8') !== t);
    if (stale.length) {
        console.error(
            `Stale generated file(s): ${stale.map(([p]) => p).join(', ')}. Run: node scripts/capability-matrix.mjs`,
        );
        process.exit(1);
    }
    console.log('Capability matrix is up to date.');
} else {
    for (const [p, t] of outputs) writeFileSync(join(root, p), t);
    console.log(`Wrote ${outputs.map(([p]) => p).join(', ')}`);
}
