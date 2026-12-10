# 08 — Execution plan

Status: planning baseline v1.3 (2026-12-05) with the owner's final correction of the same day (product identity, roles, interactive preview), owner-approved with execution authorized 2026-12-05; conforms to COMMON-STANDARD 1.4.1.

This file is authoritative for slice order, checkpoints, blockers, scope cuts, timeline and the execution prompt. What to build is defined in [COMMON-STANDARD](../COMMON-STANDARD.md), docs 01–07 and the contracts; this file says in which order and how to stop.

## 1. Environment and working loop

- **Where:** Claude Code Cloud sessions on the GitHub repository, plus GitHub Actions for CI, E2E and images ([COMMON-STANDARD §13](../COMMON-STANDARD.md#13-ai-agents-and-cost-policy)). The owner's laptop and the production VPS never build or run tests.
- **Model:** adaptive routing as defined in [CLAUDE.md](../CLAUDE.md) (Model routing): Opus 5.5 at High effort in the primary session, with subagent model and effort chosen per task.
- **Tools:**
  - Context7 for version-specific documentation;
  - the shadcn CLI, and Laravel Boost as an optional dev dependency;
  - DesainPakeAI guides for UI decisions (layout, color, writing, motion), and the owner-approved interactive preview as the visual reference ([04 §14](04-UI-UX.md#14-interactive-preview-desainpakeai-reference-and-briefs)): match it with shadcn/ui and the tokens, never copy its code; the DesainPakeAI prototype is a reference only;
  - no plugin marathons and no Graphify (there is no legacy code).
- **Remote setup:** VS0 adds:
  - `scripts/cloud-setup.sh`, idempotent: PHP 8.4 with extensions, Composer, Node LTS, PostgreSQL 18;
  - `.devcontainer/` for the preview Codespace ([COMMON-STANDARD §12.6](../COMMON-STANDARD.md#126-preview-environment)).

  If the session's network cannot install them, run tests through GitHub Actions and read the results with `gh`.
- **Loop per slice:**
  1. Read CI status on `main` and the progress log (§8). A failure left by an earlier session is fixed first: inactive sessions do not repair CI.
  2. Read the slice row and only the referenced sections.
  3. Create branch `vsN-name`.
  4. Build migrations → services and Actions → routes and middleware exactly as in [actions.json](../contracts/actions.json).
  5. Build pages phone first (360×800), then tablet and desktop ([COMMON-STANDARD §5](../COMMON-STANDARD.md#5-ux-and-mobile-first-standard)), with all states (04 §9.4) and Indonesian copy (04 §11).
  6. Write the slice's tests; run targeted tests while building.
  7. Open a pull request and squash-merge it when `gate` is green. Never bypass a failing check.
  8. Update the progress log (§8).
- **Done for every slice:**
  - contract routes and actions implemented and enforced server-side;
  - no placeholder, dead control or fake success;
  - the slice's screens pass the layout and axe checks at both viewports (E2E-UI-01);
  - listed tests green;
  - audit events per [03 §13](03-DATABASE.md#13-audit-event-catalog);
  - no secrets, private files or real data committed (Gitleaks before every push).

  Migrations for all tables are created in the slice that first needs them, including columns used later by P2 features, so P2 adds no schema changes.
- **Stop only for:** missing access, risk to Latansa Jogja or other VPS resources, paid usage, an unresolved correctness or security blocker, or a destructive action. Recoverable errors: diagnose, fix, retest, continue.
- **Economy:** read docs by section, run the relevant tests, keep outputs short and diffs focused. The progress log lets a new session resume without rereading everything.

## 2. Blockers and owner inputs

| ID | Needed | By | If missing |
|---|---|---|---|
| B-01 | **Closed 2026-12-05.** The owner approved this package and COMMON-STANDARD 1.4.1 and gave the final execution authorization; first publication after the secret scan | Before VS0 | Closed |
| B-12 | **Closed 2026-12-05.** The owner approved the visual direction of the interactive preview `KASIR-LATANSA-INTERACTIVE-PREVIEW.html` ([04 §14](04-UI-UX.md#14-interactive-preview-desainpakeai-reference-and-briefs)) as a reference, not a pixel-perfect contract | Before VS0 | Closed |
| B-02 | Cloud session with write access to the repository; GitHub settings G1–G2 ([07 §3](07-DEPLOYMENT.md#3-one-time-setup)) | VS0 | Execution cannot start |
| B-03 | Live VPS inventory and headroom, read-only, through the Hostinger Agent ([07 §12](07-DEPLOYMENT.md#12-hostinger-agent-prompt-copy-ready)); kept private | VS11 | No production deploy |
| B-04 | Coolify setup, 07 §3 steps 2–10, by the Hostinger Agent or the owner, each step approved | VS11 | No production deploy |
| B-05 | DNS record for `kasir.latansajogja.co.id` after a conflict check | VS11 | No TLS on the production hostname |
| B-06 | D-08 answered: release authorization, and Concurrent builds = 1 approved | First release | The release PR waits; production is unchanged |
| B-07 | Real scanners, thermal printer and counter device | VS14 | Hardware readiness not claimed (G-11) |
| B-08 | Go-live data: user list, product list with prices, opening stock (D-07) | Go-live day | Go-live slips or starts with a partial catalog plus quick registration |
| B-09 | Owner decisions D-02…D-09 and the 2FA part of D-10 ([01 §7](01-PRODUCT.md#7-owner-decisions)); D-01 (costing on) and the logo part of D-10 were decided 2026-12-05 | Their "needed by" | Build defaults stay; reported as pending |
| B-10 | Off-server backup destination, one provider shared with Latansa Jogja (D-09) | Go-live | Gap reported; weekly manual download meanwhile |
| B-11 | **Closed 2026-12-05.** Latansa Jogja adopted COMMON-STANDARD 1.4.0: it states the version and recorded the same SHA-256 (it had adopted 1.3.0 earlier that day, after its final read-only comparison against 1.2.1). It re-adopted 1.4.1 the same day (§8) ([§15](../COMMON-STANDARD.md#15-reconciliation-record-and-change-log)) | First release of either app | Closed; the shared server settings are still re-checked before the release |

## 3. Vertical slices

Estimates are agent hours including CI waits. P1 slices are never cut; P2 lives only in VS13. VS12 (production data protection, backup and recovery) was added by the owner's directive of 2026-12-05 and is mandatory before the first release.

| ID | Slice | Scope | Tests | Est. |
|---|---|---|---|---|
| VS0 | Foundation | Laravel 13 React starter kit scaffolded in a temporary directory and merged in (keep `docs/`, `contracts/`, `COMMON-STANDARD.md`, root policy files and the `.gitignore` rules); versions verified with Context7 and locked ([COMMON-STANDARD §2](../COMMON-STANDARD.md#2-stack-and-versions)); registration, reset, verification, account deletion and the appearance setting removed; username sign-in; PostgreSQL; UTC + `BusinessTime`; `Money`/`Qty`; contract-driven `Permissions` and middleware; error envelope; request ID and security headers; `tokens.css` (shared) and `brand.css` (Latansa Warm Bronze), Inter, focus ring and motion tokens, the **K** favicon and the tab title `{Halaman} · Kasir Latansa` (COMMON §6–§7); AppShell with the canvas frame and inset panel, sidebar groups, icon rail, drawer, phone top and bottom bars, and Pencarian Cepat with its Navigasi and Tindakan groups (record groups arrive with their slices) (SCR-SHELL, SCR-CMDK, COMMON §5.3–§5.4); `ResponsiveDialog`, `ActionBar`, `DataList`, `ListState`, `lib/format.ts`; error pages; `/version`; `.env.example`; `scripts/cloud-setup.sh`; `.devcontainer/` with `DemoSeeder`; `ci.yml` with the `gate` job; Playwright projects `phone` and `desktop` with axe; FT-CONTRACT-01 with a shrinking "not yet built" list | UT-MONEY-01 (base), UT-TOKENS-01, FT-CONTRACT-01, FT-OPS-01 (headers, CSRF, version), E2E-UI-01 (shell) | 3.5 |
| VS1 | Access | SCR-LOGIN, SCR-2FA-CHALLENGE, SCR-PWD-REQUIRED, SCR-ACCOUNT (profile, password, 2FA, PIN), SCR-USERS, SCR-USER-FORM, role start pages (`start_pages`); outlets and assignments; `kasir:install`; audit service with append-only triggers | FT-AUTH-01…03, FT-ACL-01 (grows each slice), FT-ACL-02 (R2, R3), FT-ADMIN-01 (users), E2E-AUTH-01 | 2.5 |
| VS2 | Catalog | SCR-PRODUCTS (No. column, thumbnails, server-side sort and filters), SCR-PRODUCT-FORM (photo field), SCR-CATEGORIES; units seeded; barcodes; `ProductPhotos`, `products.photo`, `app:prune` and the files volume ([COMMON-STANDARD §3.7](../COMMON-STANDARD.md#37-files-and-product-photos)); catalog endpoints and version counter; product code sequence | FT-PROD-01, FT-PHOTO-01 (without the file copy), FT-LIST-01 (products), E2E-PROD-01 | 3.5 |
| VS3 | **First sale (M1)** | Open shift; SCR-POS (scan field per 04 §9.1 and COMMON §8, search, catalog grid with photos and category chips, cart with undo, phone cart sheet, persistence); SCR-POS-PAY (cash with quick cash, one non-cash method); checkout C-01 with idempotency, locks, numbering, ledger and costing; status endpoint and RC-01; receipt print view (SCR-PRINT) | UT-SCAN-01, UT-CASH-01, UT-COMMIT-01, FT-SALE-01 (no discount), FT-SALE-02, FT-SHIFT-01 (open), E2E-POS-01, E2E-POS-02, E2E-POS-04, E2E-POS-06 | 5.5 |
| VS4 | Stock in and views | SCR-STOCK (No. column, thumbnails), SCR-STOCK-ITEM (stock card), SCR-RECEIVE (draft autosave, supplier suggestions), SCR-DOCS, SCR-DOC; C-04; `kasir:integrity` | FT-INV-01 (receiving), E2E-INV-01 (receiving), FT-OPS-01 (integrity), FT-LIST-01 (stock) | 2.5 |
| VS5 | Approvals and payments | `approvals.store` and SCR-APPROVAL; non-cash methods with references; approval hooks reused by later slices | FT-APPR-01, FT-SALE-01 (non-cash) | 2.5 |
| VS6 | Shift cash | SCR-CASHMOVE, SCR-SHIFT-CLOSE (blind count, recount, resume, close, recap print), SCR-SHIFTS, SCR-SHIFT, shift chip, stale-shift prompts | FT-SHIFT-01, FT-SHIFT-02, E2E-SHIFT-01 | 2.5 |
| VS7 | After the sale | SCR-SALES (R-VIEW, receipt-number lookup, No. column), SCR-SALE (reprint SALINAN, void), SCR-RETURN and return receipt; C-02, C-03 | FT-SALE-03, FT-RET-01, FT-RET-02, FT-ACL-02 (R-VIEW, R4), FT-LIST-01 (sales), E2E-SALES-01 | 3.5 |
| VS8 | Issue and count | SCR-ISSUE; SCR-COUNTS, SCR-COUNT (scan counting, review, post with approval, cancel); C-05…C-09 | FT-INV-01 (issue), FT-INV-02, E2E-INV-01 (issue), E2E-INV-02 | 3.5 |
| VS9 | Beranda and reports | SCR-HOME: the Owner's executive composition (W-12: today figures, payment methods, hourly bar chart with its table, best sellers with thumbnails, attention list) and the Admin Operasional's operational composition (W-12A: work queues, quick actions, open shifts, latest stock documents); SCR-REPORTS (BR-30 tabs; costing only with flag) | FT-RPT-01, E2E-RPT-01, E2E-OPS-01 | 2.5 |
| VS10 | Administration and device | SCR-ADMIN, SCR-ADMIN-OUTLET, SCR-ADMIN-PAY, SCR-ADMIN-UNITS, SCR-AUDIT, SCR-DEVICE (scanner diagnostics and threshold, "Scanner terpasang", paper width, test receipt) | FT-ADMIN-01, FT-AUDIT-01, E2E-ADMIN-01, E2E-DEVICE-01, E2E-ROLE-01 | 2.5 |
| VS11 | Release pipeline | Root `Dockerfile` (no migration on start), `release.yml` (image smoke, release PR, `gate` status), `smoke.yml`, `deploy/Dockerfile`; GitHub G1–G3; `app:backup-files`; `kasir:numbering-floor`. Server setup and the first deployment move to VS14, after VS12 | FT-OPS-01 (complete), FT-PHOTO-01 (file copy) | 3 |
| VS12 | Production data protection, backup and recovery | [09](09-DATA-PROTECTION.md): database identities and `deploy/sql` bootstrap, destructive guards with `system_identity`, `kasir:migrate` with the migration guard; encrypted packages, the ops worker (`kasir:ops`), schedule and retention, shared ops lock, issuance register; SCR-BACKUP, SCR-BACKUP-KEY, SCR-RECOVERY, SCR-MAINTENANCE with external save and file check; restore drill and recovery with numbering reconciliation; pg client in the image; disaster recovery runbook; COMMON-STANDARD 1.5.0 | FT-DB-01, FT-DB-02, FT-BACKUP-01…03, FT-RECOVERY-01…03, FT-DEPLOY-01, E2E-BACKUP-01 | 10 |
| VS13 | P2 by value | Build in this order and stop where the clock says (section 5 cuts from the end): quick registration (CAP-11), packs (CAP-09), discount if D-04 allows (CAP-22), split payment (CAP-21), shortcuts and multiplier (CAP-26), denominations (CAP-36), sounds (CAP-27), receipt code (CAP-25), barcode labels (CAP-16), one-line correction, uncounted list and count from item (CAP-42), setup checklist and attention extras (CAP-49), second-tab takeover, outlet switcher if D-02 (CAP-06), installable app (CAP-58), report print and export (CAP-52), CSV/XLSX import (CAP-12) | FT-PROD-02, FT-IMPORT-01, FT-PROD-01 and E2E-PROD-01 (labels), E2E-POS-03, E2E-POS-05, remaining parts of E2E-POS-02 | 6 |
| VS14 | Hardening and go-live | Full regression; UXT-01/03 timing; accessibility and layout checks (COMMON §5.6, §10); HW-01…HW-06; UXV in the preview Codespace; gate G-01…G-12; server setup through the Hostinger Agent (07 §3, §12; B-03…B-06) with the database identities, the ops worker and its host paths; first release PR merged on owner authorization; `kasir:install`; backup key set by the owner, first external copy confirmed and an in-app restore drill passed; real setup in production; go-live | All | 4 + owner |
| VS15 | Final remediation and data integrity (owner authorization 2026-12-10, [#17](https://github.com/yusufarst/kasir-latansa/issues/17), [VS15-HANDOFF](VS15-HANDOFF.md)) | A1 numbering floors per printed prefix (`number_floors`), the numbering fence and fail-closed reconciliation; B1–B4 and C1–C2 durable, restart-safe recovery phases (file journal, commit point, drain with DRAIN_TIMEOUT, restore generation, VERIFY_FAILED and NUMBERING_FAILED handling); D1 repeated and ambiguous product imports refused (D-11, `product_imports`); E1 KSR-02 evidence capture, cause and fix; F1 release-gate documentation and the deploy-pin check | FT-NUM-REUSE, FT-RECOVERY-01/02 (extended), FT-IMPORT-DUP, the full regression | 1 |

## 4. Readiness-based execution and checkpoints

Owner directive of 2026-12-05: execution is readiness-based, not calendar-based. There is no waiting for a day or hour; the target is completion as fast as correctness allows (preferably within 24 hours, never at the cost of correctness or a false completion claim). Slices run continuously without routine approval; production releases stay sequential (Kasir first, then Latansa Jogja after Kasir's stability and resource checks) and each needs the owner's separate authorization.

| Checkpoint | Reached when |
|---|---|
| **CP-1 (M1)** | VS0–VS3 merged: first end-to-end cash sale with receipt green in CI |
| **CP-2** | VS4–VS8 merged: selling, shift, after-sale and stock flows green; the owner may run the Hostinger Agent setup (07 §3, §12) in parallel |
| **CP-3** | VS9–VS11 merged: all P1 ready for release on owner authorization; backup and restore drill planned |
| **CP-4** | VS13 merged or cut: P2 frozen, cuts listed |
| **CP-5** | VS14 merged: go/no-go with the owner on gate results |

**Reports** (Indonesian, after each merged slice): project, slices done/total, remaining, verified percentage (merged and CI-verified slices only), active and next task, branch and PR, CI status, blockers, estimate when evidence allows, additional cost (Rp0), production readiness. Status labels, used verbatim: **SEDANG DIKERJAKAN**, **HAMBATAN — BUTUH TINDAKAN ANDA**, **CODING SELESAI — SIAP DEPLOYMENT**, **MENUNGGU OTORISASI DEPLOYMENT**, **VERIFIKASI PRODUCTION**, **PRODUCTION SELESAI — GO LIVE**. *Coding selesai* requires every mandatory slice merged, required CI green, and release artifacts plus deployment instructions ready; then development stops at *menunggu otorisasi deployment*.

**At every checkpoint** the agent links the CI screenshot pack (phone and desktop) and says how to open the preview Codespace; the Codespace is deleted after the review.

**Cut rule:** P2 is cut in the order of section 5 only when it would delay P1 readiness; P1 is never shipped partially.

## 5. Scope cut order

Cut first → last (the reverse of the VS13 build order). A cut removes the feature completely: no menu, button or route. It is listed in the release notes and in FT-CONTRACT-01's cut list (G-05).

1. CAP-12 CSV/XLSX import (fallback: product form with "Simpan & tambah lagi")
2. CAP-52 report print and CSV export
3. CAP-58 installable app (bookmark instead)
4. CAP-06 outlet switcher (only relevant if D-02 = several)
5. Second-tab takeover (one tab per counter is instructed)
6. CAP-49 setup checklist and extra attention items
7. CAP-42 one-line correction, uncounted list, count from item page (full counts remain)
8. CAP-16 barcode labels (items without a barcode are found by name or product code)
9. CAP-25 receipt code (type the receipt number)
10. CAP-27 scan sounds
11. CAP-36 denomination calculator (enter the total)
12. CAP-26 extra shortcuts and multiplier (pointer and focused-button commits remain)
13. CAP-21 split payment
14. CAP-22 discount (also removed if D-04 = no discounts)
15. CAP-09 packs (enter base quantities)
16. CAP-11 quick registration at scan (register on the Produk page; the unknown list keeps codes)

Never cut: any P1 capability, business rules, authorization, idempotency, the stock ledger, shift reconciliation, backups or the release gate.

## 6. Risks

| Risk | Mitigation |
|---|---|
| Schedule overrun | P1-first order, checkpoints, cut list, no partial P1 |
| Scanner behaviour differs by model | Classifier threshold adjustable on SCR-DEVICE; diagnostics; HW-01/02 |
| Printer layouts differ | 58/80 mm views, browser setup guide, HW-03/05 |
| VPS headroom or sibling impact | B-03 inventory, limits, Concurrent builds = 1, G-08 before and after |
| Server operator oversteps | Hostinger Agent prompt scoped to `kasir-*` names, read-only first, approval per step, sibling check after each change (07 §12) |
| Shared rules drift between the apps | Change COMMON-STANDARD first, bump its version, log it in §15; B-11 |
| Remote environment or quota limits | GitHub Actions fallback for every test level; Codespace stopped when idle and deleted after checkpoints; CI screenshot pack as the visual fallback |
| Late business decisions | Defaults and feature flags; decisions change configuration, not code |
| Concurrency or valuation defects | FT-SALE-02, FT-INV-01/02 vectors, `kasir:integrity` after every deploy |
| Photo uploads strain memory or disk | Browser pre-shrink, one processing slot, 10 MB and 24 MP limits, volume size reviewed (07 §8) |
| Visual approval or the final comparison with Latansa Jogja arrives late | Coding waits for B-12; B-11 only blocks claims of ecosystem consistency and the first release, not the slices |
| Go-live data entry burden | Import (P2), quick registration (P2), "Simpan & tambah lagi" |

## 7. Execution bootstrap prompt

```text
You are the execution agent for Kasir Latansa: repository yusufarst/kasir-latansa, branch main.
Read AGENTS.md, then docs/08-EXECUTION.md; open COMMON-STANDARD.md and other docs only at the
sections a slice needs. Start every session by reading CI status on main and the progress log.
The owner approved the package, the visual direction and execution on 2026-12-05 (B-01, B-12 closed).
The approved preview (docs/04 section 14) is a reference, not a pixel-perfect contract: rebuild it
with shadcn/ui and the tokens, never copy its code, keep the Warm Bronze identity and improve
hierarchy, spacing, navigation, motion, accessibility and usability where it helps. Its preview
strip (Peran, Kurangi gerak, Atur ulang data), demo data and simulated states never reach the app.
Costing is on (D-01, BR-15); the logo is a private asset served by brand.logo (D-10). Product photos follow COMMON-STANDARD
section 3.7, and every list shows the No. column of section 5.4. Route models and effort as in
CLAUDE.md (Model routing).
Build slices VS0 to VS14 in order, exactly as specified by COMMON-STANDARD.md, docs/01-07 and
contracts/*.json (authoritative; do not redesign). Build every screen phone first (360x800), then
tablet and desktop. Work only in Claude Code Cloud sessions and GitHub Actions: no local Docker
Desktop, no VPS, Coolify or DNS access, no production changes; server work belongs to the owner and
the Hostinger Agent (docs/07-DEPLOYMENT.md section 12). Per slice: branch vsN-name, implement end to
end, add the listed tests, open a pull request, squash-merge it when the gate check is green (never
bypass a failing check), update the progress log in docs/08-EXECUTION.md section 8. At VS0 verify
current stable versions with Context7 and lock them. Run Gitleaks before every push; never commit
secrets, .env files, private or real data; fixtures stay synthetic. Pending owner decisions use the
build defaults in docs/01-PRODUCT.md section 7. Keep incremental cost at Rp0: never enable billable
features or paid usage. If time runs short, cut P2 in the order of section 5 and report each cut;
never cut P1, business rules, authorization, idempotency, the stock ledger, shift reconciliation,
backups or the release gate. Merge a release pull request only when the owner authorizes that
release. Stop and ask only for missing access, risk to other applications, paid usage, an
unresolved correctness or security blocker, or a destructive action. Execution is readiness-based
(section 4): no calendar waiting. All owner-visible communication is in Indonesian; report after
each merged slice with the section 4 fields and status labels.
```

## 8. Progress log

Updated by the execution agent after each merged slice. Planning state (2026-12-05): baseline v1.3 conforms to COMMON-STANDARD 1.4.1, SHA-256 `ff1051a1819d37d1b6f176245fd7f3b4df316518c70e3fc1b92ac36899678f74`. 1.4.1 is the owner-approved technical UX amendment of the same day (toasts never cover a sticky action bar, preview overlays below the strip, no **Layar** control) plus adaptive model routing (CLAUDE.md); it is not the visual approval. Latansa Jogja re-adopted 1.4.1 the same day with the same SHA-256 (it links the canonical copy; it had adopted 1.4.0, SHA-256 `2b606c22df62f89e77447b2749a11cbc8dc5daa689310fe1b339be36caa9d35d`). The owner's final correction of 2026-12-05 is applied: independent product identities (Kasir Latansa in Latansa Warm Bronze, Latansa Jogja in Latansa Corporate Navy), exactly three roles (Owner, Admin Operasional, Kasir) with least privilege and role start pages, the operational Beranda (W-12A), and the interactive preview `KASIR-LATANSA-INTERACTIVE-PREVIEW.html` as the review artifact, sent to the owner privately and never committed. The earlier DesainPakeAI prototype (the owner's visual revision of 2026-12-04 and its rendered check of 2026-12-05) stays a reference only and still shows Corporate Navy. Building the preview surfaced one rule, now recorded: quick registration on the Kasir screen posts the shelf quantity as an opening count (BR-32). On 2026-12-05 the owner approved the package, COMMON-STANDARD 1.4.1 and the visual direction, and authorized publication and execution (B-01, B-12 closed). Final decisions: costing on with moving average (D-01, `KASIR_COSTING=on`), and the original logo as a private production asset served by `brand.logo` from the files volume (D-10). Publication runs the secret scan and private-term check on the staged files; Gitleaks scans the full history in CI from VS0.

From VS12 (2026-12-09) Kasir Latansa conforms to COMMON-STANDARD 1.5.0, SHA-256 `15171eabd46f5d4300634aa3943042b2af118ed1b45611674485635aff7ce131` (the production data protection directive of 2026-12-05 and the code graph tool, §15). Latansa Jogja adopts it in its next slice and records the same SHA-256.

| Slice | PR | Merged (WIB) | Tests | Notes and cuts |
|---|---|---|---|---|
| VS0 | [#1](https://github.com/yusufarst/kasir-latansa/pull/1) | 2026-12-05 19:10 | CI `gate` green (checks, e2e, secrets): Pint, ESLint/Prettier, tsc, Vitest, Pest, build, Playwright E2E-UI-01 phone+desktop, Gitleaks full history | Foundation. First CI run failed on two workflow faults, fixed in the PR: Pest ran before the Vite build (Inertia pages need the manifest) and the e2e job wrote its server log into the Git-ignored `storage/logs`. No cuts. |
| VS1 | [#2](https://github.com/yusufarst/kasir-latansa/pull/2) | 2026-12-05 19:21 | CI `gate` green: Pest (FT-AUTH-01…03, FT-ACL-01/02, FT-ADMIN-01, FT-IDEM-01, FT-EDIT-01, FT-AUDIT-01), Vitest, Playwright E2E-AUTH-01, E2E-ADMIN-01 phone+desktop, Gitleaks | Access. Tests surfaced and fixed: `FOR UPDATE` with `count()` in the last-owner guard (PostgreSQL rejects it) and a create retry refused as a taken username instead of replaying. No cuts. |
| VS2 | [#3](https://github.com/yusufarst/kasir-latansa/pull/3) | 2026-12-05 19:33 | CI `gate` green: Pest incl. the concurrency harness (FT-PROD-01, FT-PHOTO-01, FT-LIST-01, FT-IDEM-01, FT-TX-01), Vitest, Playwright incl. E2E-PROD-01 phone+desktop, Gitleaks | Catalog: products, barcodes, photos, categories, catalog feed. Owner directive "Transaction Integrity and Concurrency Safety" (2026-12-05) integrated here: `Tx` helper with SQLSTATE-based bounded whole-transaction retry (Laravel's default detector recognises 40P01 only by its English message), BUSY that keeps the form and key, `FOR NO KEY UPDATE` for edits, products `FOR SHARE` step for checkout (docs/03 §5), real PostgreSQL concurrency harness (docs/06 §2). The harness and tests surfaced and fixed: a resubmitted category or user create could fail as "already taken" instead of replaying (uniqueness now checked after the key claim), unique-index races between different keys returned 500 (now field errors), password and PIN hashing ran inside transactions, and the category list failed once a category had products. Photos moved from the interim gd functions to intervention/image 4.4 now that GitHub is reachable (packages installed from source; zip downloads stay blocked by the session proxy, CI is unaffected). Not built in VS2 by plan: the P2 controls of the product screens (PF-PACK, PF-CATEGORY-NEW, PROD-LABELS, PROD-IMPORT) arrive with VS12 and the stock-card link (PF-STOCK) with the stock card; they are absent, not disabled. No cuts. |
| VS3 | [#4](https://github.com/yusufarst/kasir-latansa/pull/4) | 2026-12-05 20:20 | CI `gate` green: Pest incl. concurrency (FT-SALE-01/02, FT-SHIFT-01, checkout races), Vitest, Playwright E2E-POS-01/02/04/06 phone+desktop, Gitleaks | First sale: shift open, checkout C-01 under the docs/03 §5 lock order, document numbering, stock ledger with moving-average cost snapshots, Kasir screen, payment dialog, receipt print view, commit status route for lost responses. No cuts. |
| VS4 | [#5](https://github.com/yusufarst/kasir-latansa/pull/5) | 2026-12-05 20:56 | CI `gate` green: Pest incl. concurrency (FT-INV-01, receiving races, ledger checks in `kasir:integrity`), Vitest, Playwright E2E-INV-01 (receiving part) phone+desktop, Gitleaks | Stock in: receiving C-04 with moving-average cost, stock list, stock card, documents. The contract gained STOCK-MORE, ITEM-MORE and DOCS-MORE for the paged stock lists. DemoSeeder gained a synthetic "Dus" pack. Issue and count links on the stock screens arrive with VS8; they are absent, not disabled. No cuts. |
| VS5 | [#6](https://github.com/yusufarst/kasir-latansa/pull/6) | 2026-12-05 21:04 | CI `gate` green: Pest incl. FT-APPR-01 (token scope, single use, expiry, PIN throttling, approver rules), Vitest, Playwright, Gitleaks | PIN approvals: C-17 `approvals.store`, single-use tokens consumed at lock step (d). Sequencing decision: the approval dialog SCR-APPROVAL is built with VS7, its first consumer (void and return), so it is tested against a real flow; split payment stays P2 (VS12). Neither control is shown before then. No cuts. |
| VS6 | [#7](https://github.com/yusufarst/kasir-latansa/pull/7) | 2026-12-05 22:10 | CI `gate` green: Pest incl. concurrency (FT-SHIFT-01/02, cash movements, close races, blind count), Vitest, Playwright E2E-SHIFT-01 phone+desktop, Gitleaks | Shift cash: cash in and out, blind count with denominations (expected cash revealed only after the count, server-side), close with difference note, recap print, shift list and detail by role, shift chip menu. CI's phone run twice saw the shift chip menu close while it rendered; it never reproduced locally (Chromium 1243 and CI's 1255, CPU throttling), so E2E-SHIFT-01 reopens the menu and logs each reopening; the merged run needed none. No cuts. |
| VS7 | [#8](https://github.com/yusufarst/kasir-latansa/pull/8) | 2026-12-05 22:29 | CI `gate` green: Pest incl. concurrency (FT-SALE-03, FT-RET-01/02, void and return races), Vitest, Playwright E2E-SALES-01 and E2E-SHIFT-01 phone+desktop, Gitleaks | After sale: void C-02 and return C-03 with approval tokens, BR-10 to BR-12 (the last partial return takes the exact remainder), sales list and detail with role scope, return screen, and the SCR-APPROVAL dialog shared by void and return. The Transaksi entry now opens sales with a Penjualan/Shift tab pair, shift pages list their sales and stock-card sale rows link to the sale. Defaults recorded in the PR: tab pair only with both permissions, damaged items not restocked by default, no automatic return-receipt print. No cuts. |
| VS8 | [#9](https://github.com/yusufarst/kasir-latansa/pull/9) | 2026-12-05 23:35 | CI `gate` green: Pest incl. concurrency (FT-INV-02, issue and count races), Vitest, Playwright E2E-INV-02 phone+desktop, Gitleaks | Stock out and counts: issue C-05, counts C-06 to C-09 with line versions (STALE_VERSION), posting with adjustment ledger rows; issue, count list and count sheet screens with the system quantity hidden until review. The contract gained COUNTS-MORE and COUNT-RELOAD (both controls had borrowed unrelated IDs). The issue race test no longer depends on the order racers finish. No cuts. |
| VS9 | [#10](https://github.com/yusufarst/kasir-latansa/pull/10) | 2026-12-06 00:27 | CI `gate` green: Pest (FT-RPT-01/02, blind-count scope), Vitest, Playwright E2E-RPT-01, E2E-OPS-01 and the full suite phone+desktop, Gitleaks | Beranda (W-12, W-12A) and Laporan. Fixed in the PR: KSR-01, scan characters lost under a busy main thread (gaps measured with `event.timeStamp`, listener in a layout effect, E2E `hidScan` sends the burst through the DevTools protocol; COMMON-STANDARD §8); KSR-03, expected cash of the viewer's own open shift was visible on Beranda and Laporan (BR-09); KSR-04, the first CI run read Beranda before `goBack` finished, and the empty-period test assumed yesterday was empty. `docs/STATUS.md` added as the owner-facing report. No cuts. |
| VS10 | [#11](https://github.com/yusufarst/kasir-latansa/pull/11) | 2026-12-08 23:37 | CI `gate` green: Pest incl. FT-SEARCH-01, Vitest, Playwright E2E-CMDK-01, E2E-ROLE-01 and the full suite phone+desktop, Gitleaks | Settings and this device: outlet and receipt settings, payment methods, units (decimal flag rechecked inside the product transaction), activity log, Perangkat ini with the scan check; Pencarian Cepat gains Penjualan (outlet scope, a Kasir sees own sales or a sale by its exact number) and Dokumen stok. Fixed from E2E-ROLE-01: phone task screens had no Menu button for Admin and Owner; the palette gains Cetak ulang struk. Contract decision: CMDK-MORE stays on Produk, because the sales and document lists filter by date and type, not by text. No cuts. |
| VS11 | [#12](https://github.com/yusufarst/kasir-latansa/pull/12) | 2026-12-09 00:02 | CI `gate` green: Pest, Vitest, Playwright phone+desktop, Gitleaks; locally the image build, image smoke and E2E-POS-01 against the image | Release pipeline: root Dockerfile pinned by digest, the container never migrates on start, release.yml (build, smoke, E2E-POS-01 on the image, GHCR push by digest, release PR from `release/next`), smoke.yml, `kasir:numbering-floor`. Fixed while verifying: the smoke's `migrate --isolated` needs `cache_locks`, absent on an empty database. `composer audit` turned red on 13 new advisories against spomky-labs/cbor-php and pki-framework (WebAuthn dependencies), updated to 3.5.0 and 1.6.4. The first release run pushed the image to GHCR but could not open the release PR: the repository does not yet allow GitHub Actions to create pull requests (owner step G1). No cuts. |
| VS12 | [#13](https://github.com/yusufarst/kasir-latansa/pull/13) | 2026-12-09 05:16 | CI `gate` green: Pest 562, Vitest 242, Playwright phone+desktop (E2E-BACKUP-01 with a real ops worker), Gitleaks; locally the release image build and image smoke with FT-DEPLOY-01 | Production data protection, backup and recovery (docs/09): database identities and destructive guards by identity, `kasir:migrate` with a verified backup, `/up` 503 until the schema is current, encrypted KLB1 packages with a recovery code, backup engine and ops worker with retention, Backup & Pemulihan screen with external save, recovery by rename cutover with numbering reconciliation, restore drill and fail-closed maintenance. COMMON-STANDARD 1.5.0 adopted. Untested failure paths and the re-created outlet numbering limit are listed in the PR and docs/09 §8. Not cut. |
| VS13 | [#14](https://github.com/yusufarst/kasir-latansa/pull/14) | 2026-12-09 21:32 | CI `gate` green: Pest 671, Vitest 353, Playwright phone+desktop 171 passed, 1 conditional skip, Gitleaks | P2 by value: discounts with approval, split payment, quick registration from the Kasir screen and counts (COUNT-REGISTER), stock correction, labels with Code 128/EAN-13, product import (spatie/simple-excel), report CSV export and print, setup checklist, tab takeover, installable PWA, packs, shell keys. Fixed while verifying: KSR-05, stock brought in only by a count sold at cost 0 without the cost-missing flag; E2E login hitting the 5-per-minute throttle in CI (the helper now waits it out). Cut (docs/08 §5 item 4): the outlet switcher CAP-06 and the per-outlet report filter, by the D-02 single-outlet default; listed in the release notes. |
| VS14 | [#15](https://github.com/yusufarst/kasir-latansa/pull/15) | 2026-12-10 02:42 | Pest, Vitest, Playwright phone+desktop, Gitleaks; locally the production layout with separate database roles (roles SQL, `kasir:migrate` from empty, `kasir:install`, the ops worker image as `kasir_ops`: 3 backups VERIFIED, integrity PASS) and the visual review | Hardening and release readiness: unified visual review (every role, 360/768/1280; 5 defects fixed, automated layout checks in `tests/e2e/visual-review.spec.ts`, run with `VISUAL_REVIEW=1`), release notes (G-05), gate checklist in STATUS. Found while proving the setup: the ops worker had no deployable command or health check; the release PR now pins `deploy/ops/Dockerfile` too and lists the new migrations with their `--expect` hash. docs/07 rewritten for the two applications, host paths, per-application variables and the first-release role and migration steps; docs/09 §5 migration order made executable in Coolify; a dangling `deploy/sql/roles.sql` reference replaced by `kasir:db-roles-sql`. No cuts. |
| VS15 | [#18](https://github.com/yusufarst/kasir-latansa/pull/18), [#19](https://github.com/yusufarst/kasir-latansa/pull/19), [#21](https://github.com/yusufarst/kasir-latansa/pull/21) | 2026-12-10 10:18, 13:22, 14:20 | CI `gate` (checks, e2e, secrets): Pest incl. FT-NUM-REUSE, FT-RECOVERY-01/02 with every injected crash and failure path, the restore of a package made before VS15, FT-IMPORT-DUP and its concurrency test; Vitest; Playwright phone+desktop incl. the repeated and the deterministic KSR-02 checks; Gitleaks. Old-behaviour proof: a temporary commit (`1774df4`, reverted) switching off the D1 and A1 guards failed FT-IMPORT-DUP and FT-NUM-REUSE in CI (10 failed, 693 passed; run 48457390490); the tenth failure exposed a drain test that compared second-precision event times and now checks the pre-recovery backup instead | Final remediation A1–F1 (docs/VS15-HANDOFF.md). One additive migration (`2026_12_10_000100_create_vs15_integrity_tables`). KSR-02 reproduced in CI by the new repeated check (run 48458558141, event record): a press on the trigger while the previous menu content was still mounted for its closing animation opened the menu and the closing content's outside-press listener closed it at once (phone only: the header chip keeps one menu across pages). Fixed in `components/ui/dropdown-menu.tsx` (a press on the menu's own trigger is not outside), with a deterministic test that stretches the closing animation. No cuts. Production stays NO-GO; release PR #16 is not merged by VS15. After the merge the `main` e2e run failed on E2E-POS-05 (KSR-06): the catalog ETag ignored stock changes, so a refresh after a stock correction got a 304 and the cached stock; the ETag now also names the latest stock movement (follow-up pull request, FT-PROD-01 extended). The release workflow correctly refused to build while the `main` gate was red. After #19 `main` is green at `aeacfc6` (ci 48486774825) and the release workflow (48486774913) updated release PR #16 to `726ab4a`: digest `sha256:251c12e82375a881ff6b16f904c3197c0a7c0a80229cee7066f48955c42e20e9` built from `aeacfc6`, 15 pending migrations with hash `84a4bf8dbe870a495f9a911c547c2e8acb52c9843d6da159c7936a8a89532f1c`; #16 not merged. The handback pull request's CI then failed once on E2E-ROLE-01 (KSR-07, run 48489177228, phone, admin): the test pressed ArrowDown and Enter back to back while Radix moves an arrow key's focus in a `setTimeout`, so Enter sometimes opened the second item; the test now asserts the focused item after each key (#21; local reproduction 1/60 → 0/60; test only). `main` is green at `5576913` (ci 48494774125) and the release workflow (48494774200) updated #16 to `f00ba95`: digest `sha256:59977aed3f3692c966d26e3dbbe9989750f1631b9407fb6c8970dc75c74d1b4a` built from `5576913`, migrations unchanged (15 pending, hash `84a4bf8dbe870a495f9a911c547c2e8acb52c9843d6da159c7936a8a89532f1c`); the `aeacfc6` build is superseded; #16 not merged. Handback in docs/VS15-HANDOFF.md §5. |
