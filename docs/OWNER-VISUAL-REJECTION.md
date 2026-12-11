# Owner visual rejection (2026-12-11) — Kasir Latansa

**Status: VISUAL REJECTED. Production: NO-GO.** The owner rejected the visual design of both Kasir Latansa and Latansa Jogja on 2026-12-11. Earlier automated visual passes and preview approvals are not owner acceptance. Nothing in this repository claims that the owner has approved the visuals; only the owner's explicit acceptance of the real interactive app at each milestone does (decision 6).

The owner's review that prompted the decisions was of **Latansa Jogja**. For Kasir the same requirements bind, but each Kasir defect below is reproduced or checked in Kasir's own code, not assumed. Source column: *owner-reported* (stated in the owner's package) or *verified* (reproduced or checked here, with the evidence named). Screenshots from the owner's review are kept privately and are not published in this public repository.

## 1. The seven decisions

| # | Decision | Kasir consequence | Owner |
|---|---|---|---|
| 1 | The frontend agent (Antigravity) chooses two different premium palettes, one per app; earlier palettes are history | Kasir gets its own palette, different from Jogja's | Antigravity |
| 2 | Light mode only; no dark mode or theme switcher | Already light-only (COMMON-STANDARD §6); keep it | Antigravity |
| 3 | Compact icon rail that expands to icon + text; accessible names, tooltips, focus, clear active state; discoverable labels on phones; menus grouped by real task | Replace the current rail and sidebar presentation; routes and permissions stay | Antigravity |
| 4 | Antigravity may innovate across frontend, backend and flows while preserving data integrity, authorization, essential capabilities and exact calculations; document changes with regression evidence | Invariants in [ANTIGRAVITY-FRONTEND-HANDOFF.md §3](ANTIGRAVITY-FRONTEND-HANDOFF.md#3-invariants-you-must-keep) | Antigravity |
| 5 | Comprehensive realistic synthetic demo data with product images, charts, scenarios for every role, empty and error states; never in production | Preview dataset (VS16-C), [PREVIEW-GUIDE.md](PREVIEW-GUIDE.md) | Backend (done in VS16-C) |
| 6 | The owner reviews the real interactive app at every milestone: concept, shell and dashboard, complete workflows, final role and device acceptance | No test pass or screenshot substitutes; preview per milestone | Owner, Antigravity |
| 7 | After visual approval, release automation through authorized Hostinger/Coolify with explicit owner release and migration approval; Kasir first | Release PR #16 stays open; no deployment before final acceptance | Owner, ops agent |

## 2. Requirement register (REV-01 – REV-14)

Severity: **H** blocks owner acceptance, **M** must be fixed before final acceptance. Disposition: **Backend done** (fixed and tested here), **Frontend** (Antigravity's overhaul), **Both**.

| ID | Requirement (summary) | Source | Sev | Kasir finding and evidence | Disposition | Remaining work |
|---|---|---|---|---|---|---|
| REV-01 | UX first: a novice finishes tasks without technical knowledge; plain Indonesian; clear next action | owner-reported | H | Copy and glossary exist (docs/04 §11); the owner rejects the experience as a whole | Frontend | Redesign flows and copy; keep contract labels or update `contracts/actions.json` with them |
| REV-02 | Premium, cohesive enterprise design system | owner-reported | H | Current tokens rejected | Frontend | New design system (light only) |
| REV-03 | Symmetric, proportionate layout; consistent widths, gutters, rhythm; one screen one purpose | owner-reported | H | Not reproduced separately in Kasir; applies by decision | Frontend | Layout system at 320–1920 px |
| REV-04 | Aligned labels, filters, toolbars, tables, cards, forms; intentional wrapping, no clipping | owner-reported | M | Same as REV-03 | Frontend | Alignment rules and checks |
| REV-05 | Real Latansa branding from the original logo, provisioned privately; no invented logo | owner-reported | H | The original logo is not in this public repository and must not be. Secure injection path: [PREVIEW-GUIDE.md §6](PREVIEW-GUIDE.md#6-branding-private-logo). **Branding is not passed.** | Both | Owner provides the logo through the private path; Antigravity designs with it |
| REV-06 | Premium, purposeful motion; reduced motion; fast input | owner-reported | M | Motion tokens exist (COMMON-STANDARD §7); rejected with the visuals | Frontend | Motion recipes per app |
| REV-07 | Informative owner dashboard: next actions, alerts, context, trends, comparisons | owner-reported | H | **Backend done (VS16-B):** presets and custom ranges, baselines, gross/discount/returns KPIs, monthly trend, costing baseline, stock health; contracts in [DASHBOARD-DATA-CONTRACTS.md](DASHBOARD-DATA-CONTRACTS.md); tests FT-RPT-03 | Both | New Beranda presentation on these props |
| REV-08 | Interactive, accessible charts, sparklines, progress, distributions; accurate values; empty fallback | owner-reported | H | **Backend done:** every series and fraction comes from the server (`trend`, `mix`, `inStock` numerator/denominator), with null versus zero defined | Frontend | Chart components on the contract |
| REV-09 | Every menu and action works for its role; investigate the reported empty Pengguna screen | owner-reported (Jogja) / verified (Kasir) | H | **Verified:** Kasir's Pengguna (`/admin/users`, Owner only, reached from Pengaturan) lists the accounts (FT-ADMIN-01, E2E-NAV-01). Found and fixed a real defect: the PIN column showed "—" for an Owner or Admin who had set a PIN (`needsPin` was sent only when the PIN was missing); fixed and tested (AdminUsersTest). Every contract action has a route and a test ID ([BACKEND-CAPABILITY-MATRIX.md](BACKEND-CAPABILITY-MATRIX.md), no gaps). | Backend done | The owner checks Pengguna in the preview |
| REV-10 | No unexpected reload, lost input, lost scroll or focus | owner-reported (Jogja) / verified (Kasir) | H | **Checked:** Kasir has no service worker and no timed full reload; partial reloads only (`router.reload({ only })`) on backup and recovery progress. Full loads happen by design after a new build (Inertia asset version, 409), on the error page's *Muat ulang*, and after a completed recovery. The preview could redirect to localhost (REV-14), which the browser sees as leaving the app. New regression test E2E-NAV-01: every sidebar entry per role is an in-app visit with no page load. | Both | Antigravity keeps visits in-app (`preserveState`, `preserveScroll`), keeps drafts: the POS cart and the receiving and issue forms already keep a device draft (browser storage), stock counts are server drafts (`DRAFT` status) |
| REV-11 | Ctrl+K search centered in the top bar, mobile equivalent, scoped results, no scanner capture at the counter | owner-reported | M | Search is permission-scoped (`/search`, FT and E2E-CMDK-01); the counter's scanner routing is separate (FLOW-04) | Frontend | Placement and mobile entry |
| REV-12 | Date presets and custom start/end range; valid inclusive WIB; comparison and granularity; bounded queries | owner-reported | H | **Backend done (VS16-B):** `DateRange` presets, custom ranges up to 366 days, Indonesian errors, bounded aggregates; Laporan accepts the presets | Frontend | Range picker UI on `range.presets`, `range.error` |
| REV-13 | A fresh preview starts reliably with demo data and a real URL, without owner troubleshooting | owner-reported (Jogja) / verified (Kasir) | H | **Backend done (VS16-C):** idempotent `post-create.sh`, preview origin written on create and start, `PreviewSeeder` never resets an existing preview. The Jogja-specific failures (Yarn APT key, `PHP_INI_DIR` under sudo, `DB_HOST=localhost`) do not occur in Kasir's image and compose files. A fresh Codespace was **not** started from this session (see PREVIEW-GUIDE §7). | Backend done | Owner starts the preview once and confirms |
| REV-14 | Redirects, sign-in, 2FA, sign-out and assets use the preview origin; no localhost | owner-reported (Jogja) / verified (Kasir) | H | **Verified risk and fixed:** without a configured origin, the forwarded request reaches Laravel as localhost, so the intended URL after sign-in and absolute redirects could point at localhost. `PreviewOrigin` applies the configured https origin, never a forwarded header, and is ignored in production. Tests FT-PREVIEW-01. | Backend done | Confirm in a real Codespace |

## 3. What is not claimed

- Visual acceptance: **not** given. Branding: **not** passed (no logo in the public repository).
- A real Codespace preview was not opened from the cloud agent session; the guide states what was verified by tests and what the owner checks on first start.
- Production: no deployment, migration or server change was made or authorized. Release PR #16 stays open.
