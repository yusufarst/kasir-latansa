# Antigravity frontend handoff — Kasir Latansa

For the agent that performs the light-mode frontend overhaul after the owner's visual rejection of 2026-12-11. The backend work of the reset (VS16) is complete and tested; the visual design is **rejected** and yours to redo. Production is **NO-GO** until the owner explicitly accepts the real app (decision 6) and authorizes a release.

Read in this order: this file, [OWNER-VISUAL-REJECTION.md](OWNER-VISUAL-REJECTION.md) (what the owner wants, REV-01 – REV-14), [BACKEND-CAPABILITY-MATRIX.md](BACKEND-CAPABILITY-MATRIX.md) (every screen, action, route, role and test), [DASHBOARD-DATA-CONTRACTS.md](DASHBOARD-DATA-CONTRACTS.md) (Beranda data), [PREVIEW-GUIDE.md](PREVIEW-GUIDE.md) (running the app), then `AGENTS.md` and `CLAUDE.md` (how to work here).

## 1. What you may change

Everything visual and interactive: palette (one of your own, different from Latansa Jogja's), layout, navigation presentation (compact icon rail expanding to icon + text), components, motion, copy and flows (decisions 1 – 4). You may also improve flows end to end, backend included, when you keep the invariants of §3 and prove them with tests. Light mode only.

## 2. Where things are

| Need | File |
|---|---|
| Product rules (BR-xx), roles, owner decisions | `docs/01-PRODUCT.md` |
| Journeys, screen inventory, wireframes, interaction rules (scanner, commit safety, undo, states, keyboard, printing) | `docs/04-UI-UX.md` (§2 journeys, §6 screens, §9 interactions); the visual parts of §8 and §10 are superseded by your design |
| Sitemap and critical workflows (Mermaid) | `docs/05-FLOWS.md` FLOW-01 – FLOW-13 |
| Architecture, security, runtime | `docs/02-ARCHITECTURE.md` |
| Schema, locking, idempotency, numbering | `docs/03-DATABASE.md` |
| Every action, route, error code, screen | `contracts/actions.json` (generated view: `contracts/backend-map.json`, `docs/BACKEND-CAPABILITY-MATRIX.md`) |
| Roles, permissions, approvals, flags | `contracts/permissions.json` |
| Request schema of every write route (fields, types, limits, allowed values, messages) | `contracts/forms.json` (generated from the validation code; FT-CONTRACT-02) |
| Props schema of every page | `contracts/props/<page>.json`, shared props in `contracts/props/_shared.json` (recorded from real responses; FT-CONTRACT-03) |
| Shared standard with Latansa Jogja | `COMMON-STANDARD.md` (owner-reset overlay in its §0) |
| Tests and release gate | `docs/06-TEST-SECURITY.md` |
| Frontend code | `resources/js/` (`pages/` one per Inertia page, `components/`, `lib/` pure helpers with Vitest tests, `hooks/`) |

## 3. Invariants you must keep

1. **The server decides.** Money (integer rupiah), quantities (integer thousandths), totals, discounts, costs, stock, permissions and report figures come from the server. The browser formats them (`lib/format.ts`) and never computes a figure that is stored or reported.
2. **Commits are idempotent and explicit.** Every write sends a `client_uuid`, locks its control while in flight and shows the server's result, never an optimistic success (docs/04 §9.2, COMMON-STANDARD §8). Keep `lib/commit.ts` and its tests.
3. **No dead UI.** Every visible control carries `data-action="<ID>"` from `contracts/actions.json`, has a real route or client handler and is tested. A control a role may not use is absent, not disabled. Changing or adding an action means changing the contract, then the code, then `node scripts/capability-matrix.mjs`.
4. **Blind cash count (BR-09).** The person counting never sees expected cash before counting; the server already withholds it (`expectedCash: null`), together with every figure it could be worked out from: the cash sales, refunds, cash in and out, the sales total and the non-cash split are `null` too (show "Muncul setelah dihitung"), and the cash-movement reply carries only `drawer_negative`. Do not ask for them.
5. **Cost data only for its holders (R8).** HPP, stock value and profit appear only where the server sends them (`costing`, `stock.value`, receiving screens); never on Kasir screens or receipts.
6. **The counter keeps working.** Scanner routing (FLOW-04, docs/04 §9.1), the cart and pending checkout surviving reloads, single-tab takeover, keyboard shortcuts and printing are tested (E2E-POS-*); a redesign must keep them.
7. **No full page loads for navigation** (REV-10): Inertia visits with `preserveState`/`preserveScroll` where state matters; E2E-NAV-01 fails otherwise.
8. **Dates**: business dates are WIB; show `DD-MM-YYYY` or `8 September 2026`; never send local-time dates of your own making to the server (use `range.query`).
9. **Privacy**: no real people, logos or business data in code, tests, screenshots or CI artifacts. The logo arrives only through the private path (PREVIEW-GUIDE §6).

## 4. Architecture and data map

```mermaid
flowchart LR
  subgraph Browser["Browser (React 19, Inertia)"]
    P["pages/*.tsx<br/>one per route"] --> L["lib/* helpers<br/>format, commit, reports"]
  end
  P -- "Inertia visit (GET)<br/>props as JSON" --> C
  P -- "commit (POST/PUT, JSON,<br/>client_uuid)" --> C
  subgraph Server["Laravel 13"]
    M["middleware: PreviewOrigin, RequestId, SecurityHeaders,<br/>RecoveryMaintenance, auth, EnsureActiveUser,<br/>ResolveOutlet, perm:*"] --> C["Controllers<br/>(contracts/actions.json routes)"]
    C --> S["app/Support services<br/>Checkout, SaleReturn, SaleVoid, ShiftCash,<br/>Receiving, Issue, StockCount, Metrics, Dashboard"]
  end
  S -- "one transaction,<br/>lock order docs/03 §5" --> DB[("PostgreSQL 18")]
  S --> AUD["audit_logs"]
```

```mermaid
flowchart TB
  SALE["sales + sale_lines<br/>(price and cost snapshots)"] --> LEDGER["stock_movements<br/>(append-only ledger)"]
  RCV["stock_documents TB / BK / SO"] --> LEDGER
  LEDGER --> BAL["stock_balances<br/>(qty, moving-average value)"]
  SALE --> PAY["sale_payments"]
  RET["sale_returns"] --> LEDGER
  SHIFT["shifts + cash_movements + shift_counts"] --> REC["blind reconciliation (BR-09)"]
  SALE --> MET["Metrics (BR-30)"]
  RET --> MET
  PAY --> MET
  BAL --> HEALTH["stock health, stock value"]
  MET --> HOME["Beranda props"]
  HEALTH --> HOME
  MET --> REP["Laporan"]
```

## 5. Backend ready for the new UI

- **Beranda**: presets and custom ranges, baselines, trend granularity, gross/discount/returns, costing baseline, stock health, attention queues with their drilldowns ([DASHBOARD-DATA-CONTRACTS.md](DASHBOARD-DATA-CONTRACTS.md)). Types in `resources/js/lib/reports.ts`. The current presentation only offers three period buttons; the range picker is yours (use `range.presets`, `range.maxDays`, `range.earliest`, show `range.error`).
- **Laporan** accepts the same presets (`period`) and explicit `from`/`to`.
- **Pengguna** works and shows each approver's PIN state correctly (REV-09).
- **Preview**: reliable start, correct public origin, rich demo data (REV-13, REV-14).
- **Capability matrix** (counts as generated; corrected by KASIR-DEF-001): 46 screens, 278 actions of which 276 are rendered and 2 cut, 122 contract routes of which 121 are registered and 1 cut (`contracts/cuts.json`), no untested action, no orphan route; the four `HW-*` items are manual device checks. FT-CONTRACT-01 fails when a contract action other than a cut has no control in `resources/js`.

## 6. Known frontend work (from the register)

REV-01 – REV-06, REV-08, REV-11 and the presentation parts of REV-07, REV-10 and REV-12 are yours; see the register for each. Frontend defects found while checking the backend:

- The Beranda period buttons offer only today, 7 and 30 days; other presets are reachable by URL only (`?period=this_month`). VS16-B added labels and a monthly trend so those URLs render correctly, without redesign.
- No range picker exists yet on Beranda; Laporan has its own date fields.

## 7. Working rules

- Branch per milestone (`ag-<topic>`), pull requests to `main`, squash-merge only with the required `gate` check green (Pest, Vitest, Pint, ESLint, Prettier, TypeScript, build, Playwright at 360×800 and 1280×800, axe, audit, secret scan). Never weaken or skip a test to pass; update a test only when the behaviour it guards changes on purpose, and say so in the pull request.
- Update `docs/STATUS.md` (Indonesian) at each milestone; owner-facing messages in Indonesian.
- Tokens: `tests/Unit/TokensTest.php` ties `resources/css` tokens to the tables of COMMON-STANDARD §6.3 and §7. A new palette changes those tables first (version bump, §0 of the standard, coordinated with Latansa Jogja through issue #17), then the CSS, in the same pull request.
- Owner milestones (decision 6): concept, shell and Beranda, complete workflows, final role and device acceptance — each on a running preview, never by screenshot alone.
- Do not merge release pull request #16, deploy, migrate production or touch servers. No paid services.

## 8. Commands

```bash
composer install && npm ci
```

```bash
php artisan test
```

```bash
npx vitest run && npm run lint && npm run types && npm run build
```

```bash
node scripts/capability-matrix.mjs --check
```

Playwright runs in CI (`npm run e2e` against a running app with `DemoSeeder`).
