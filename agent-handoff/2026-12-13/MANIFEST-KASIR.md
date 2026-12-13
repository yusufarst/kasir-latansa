# Handoff manifest — Kasir Latansa (2026-12-13)

Written by the Kasir cloud implementation writer on the owner's directive "safe checkpoint, quiesce and cross-account handoff" (2026-12-13). The receiving writer reconstructs the full state from this file, `main` and GitHub; nothing needed lives only in the previous cloud container. The repository is public: this file holds no credentials, session URLs, personal data or private audit details (audit IDs are opaque).

## 1. Writer status

- **RELEASED.** The previous writer made its last commit on this branch and stops: no commits, pushes, merges, workers or background tasks after this manifest. It stays read-only until a new explicit owner authorization.
- The receiving writer becomes active only after the owner authorizes it and records the ownership change in issue #17 and `docs/STATUS.md`.
- No subagents, background jobs, stashes, unpushed commits, uncommitted changes or untracked implementation files remained at release (checked across both local worktrees).

## 2. Baseline

| Item | Value | State |
|---|---|---|
| `main` | `3d44140f9b8557670ad4048ad129b45d8aa88867` ("Remediasi batch 8: keputusan pemilik 2026-12-13 (#45)") | VERIFIED |
| `ci` on `main` at `3d44140` | run 49101832085: secrets, checks (full Pest on PostgreSQL 18 with client tools), e2e, gate all success | VERIFIED |
| `release` on `main` at `3d44140` | run 49101832039: build (image, PostgreSQL 18 smoke, E2E-POS-01 on the image) and release (push by digest) success | VERIFIED |
| Release PR #16 (`release/next` → `main`) | open, not merged, head `0290056` "Release 3d44140f9b85"; its `ci` run 49103323893 is `action_required` (bot pull request, known behaviour F1) | OPEN — merge only on owner authorization |
| Production | not deployed; no production database, migration, deployment or infrastructure change | — |

## 3. Branches (all remote heads verified equal to the local heads at release)

| Branch | Base | Head (local = remote) | PR | State | Note |
|---|---|---|---|---|---|
| `main` | — | `3d44140` | — | VERIFIED | Integration result |
| `vs17-accounts-backup` | main | `141934b` | #38 merged as `6c82508` | VERIFIED | Recovery only |
| `vs17-cash-count` | main | `6cd6e88` | #39 merged as `fb8a5b3` | VERIFIED | Recovery only |
| `vs17-stock` | main | `c3578f9` | #40 merged as `bfa7f47` | VERIFIED | Recovery only |
| `vs17-print` | main | `9703635` | #41 merged as `2001e9d` | VERIFIED | Recovery only |
| `vs17-contracts` | main | `7f86c30` | #42 merged as `235bf1a` | VERIFIED | Recovery only |
| `vs17-hardening` | main | `9d7cd1e` | #43 merged as `e3c45d4` | VERIFIED | Recovery only |
| `vs18-release-build` | main | `b151aad` | #44 merged as `7055458` | VERIFIED | CI on head: gate success |
| `vs18-decisions` | main | `6d3e660` | #45 merged as `3d44140` | VERIFIED | CI on head run 49100127747: success |
| `claude/affectionate-hopper-h06cdm` | main | local only, no commits beyond an older `main` | — | — | Nothing to preserve |
| `handoff-kasir-2026-12-13` | main | this manifest | none (never merge) | VERIFIED after push | Handoff record |

Merged commits are on `main`; the branches are kept only for recovery and must not be deleted.

## 4. Worktrees at release

- `/home/user/kasir-latansa` (container path): `main` at `3d44140`, then this branch; clean.
- `/home/user/kasir-int` (container path): `vs18-decisions` at `6d3e660`; clean.
- Both live only in the previous cloud container and hold nothing that is not on GitHub.

## 5. Completed audit items (all VERIFIED: merged with the required gate green on the exact head; checkpoint comment on each PR)

| PR | Batch | Audit IDs |
|---|---|---|
| #37 | 1 approvals | KASIR-GAP-004, KASIR-GAP-010, KASIR-NEW-04, KASIR-GAP-020 |
| #38 | 2 accounts and backup | KASIR-NEW-01, KASIR-NEW-02, KASIR-NEW-03, KASIR-GAP-001, KASIR-NEW-08 |
| #39 | 3 cash and blind count | KASIR-DEF-004, KASIR-NEW-05, KASIR-GAP-005 |
| #40 | 4 stock and cost | KASIR-DEF-007, KASIR-GAP-003, KASIR-GAP-014, KASIR-DEF-005 (option B), KASIR-DEF-006, KASIR-GAP-002 |
| #41 | 5 print and reports | KASIR-DEF-008, KASIR-DEF-002, KASIR-DEF-003 |
| #42 | 6 contracts and matrix | KASIR-DEF-001, COMMON-GAP-002, KASIR-GAP-011, KASIR-GAP-023 |
| #43 | 7 remaining P1 and mandatory P2 | KASIR-DEF-010, KASIR-DEF-011, KASIR-NEW-06, KASIR-NEW-07, KASIR-DEF-009, KASIR-GAP-022 |
| #44 | release image build fix | KSR-13 (regression of #43: keyless Wayfinder step met the encrypted-session default) |
| #45 | 8 owner decisions 2026-12-13 | KASIR-DEF-005 (option A), KASIR-GAP-007, KASIR-GAP-008, KASIR-GAP-009, D-10 |

Per-ID status, behaviour, implementation and tests: `docs/REQUIREMENTS-MATRIX.md`. What is built: `docs/BACKEND-CAPABILITY-MATRIX.md`, `contracts/backend-map.json` (regenerate and check with `node scripts/capability-matrix.mjs [--check]`).

## 6. Remaining work

| Item | State | Next action |
|---|---|---|
| Independent re-verification of the audit against `main` at `3d44140` | NOT STARTED | Use `docs/AUDIT-HANDOFF.md`; read-only |
| COMMON-GAP-001: runtime evidence G-07…G-11 | BLOCKED (owner) | Pre-acceptance installation, coordinated by the owner and the Master Coordinator |
| Backend Completeness Gate (VS17) | BLOCKED on the two items above | — |
| Optional: KASIR-GAP-006, -012, -013, -015, -016, -017, -018, -019, -021, -024; COMMON-GAP-003, -004 | OPTIONAL | Only if the owner asks |
| Professional validation: KASIR-DEF-005 option A (REVALUE rows) and D-03 if the business is or becomes PKP | OPEN (real world) | Accountant / tax adviser |
| Frontend overhaul (Antigravity) | NOT AUTHORIZED before the Backend Completeness Gate | — |
| Release, deployment, production migrations | NOT AUTHORIZED | Owner only; PR #16 stays unmerged |

## 7. Migrations pending for the next release (additive; never run outside `kasir:migrate`, never on start)

- `2026_12_12_000400_add_products_price_limit` (#43): `products.price <= 999999999`, `NOT VALID` then `VALIDATE`.
- `2026_12_13_000100_allow_stock_revalue_movements` (#45): `stock_movements` type and quantity checks widened for REVALUE, `NOT VALID` then `VALIDATE`, old checks dropped after.

## 8. Business decisions (owner directive and delegation 2026-12-13)

- Register with rationale, implementation, regression and real-world setup: `docs/01-PRODUCT.md` §7.1 (D-02, D-03, D-04, D-05, D-06, D-07, D-09, D-10, A-7, KASIR-GAP-007, KASIR-GAP-009, KASIR-DEF-005 option A, KASIR-GAP-008).
- Latansa Jogja decisions of the same directive (J-12/GAP-027, DEF-014 option (a), GAP-010, GAP-021, GAP-005) were recorded for the coordinator in issue #17; a Kasir session never edits Jogja.

## 9. Test status at release

- CI on `main` `3d44140`: all green (section 2).
- Local on the batch 8 head (PHP 8.4, PostgreSQL 18): Pest 800 passed; the 44 failures are BackupEngineTest (3) and RecoveryWorkerTest (41) only, which need the PostgreSQL 18 client tools missing locally and pass in CI. Vitest 374/374, `types`, `lint`, Prettier, Pint, capability matrix check.
- Never run Pest with `--parallel` (concurrency tests).

## 10. Issues recorded in `docs/STATUS.md`

- KSR-13 (release build after #43): SOLVED. Evidence: release runs 49098539470 (`7055458`) and 49101832039 (`3d44140`). Guard: `tests/Feature/ReleaseOpsTest.php` "release image asset build".
- KSR-14 (`ShowcaseSeederTest` statement timeout once on `2001e9d`): SOLVED by the in-test `ANALYZE` of #43.

## 11. Policies and restrictions that bind the receiving writer

- `AGENTS.md`, `CLAUDE.md`, `COMMON-STANDARD.md` (never edited by a Kasir session), `docs/09-DATA-PROTECTION.md`; never edit `docs/AUDIT-REMEDIATION.md` (coordinator dashboard).
- Owner-facing communication in Indonesian; code and technical docs in English.
- Production data protection (permanent): no production database credentials or access; no destructive operations; migrations additive and only through `kasir:migrate` after owner authorization.
- Not authorized: merging release PR #16 (or Jogja #22), production deployment or migration, auto-deploy, VPS/Coolify/DNS/firewall/webhook changes, force-push, history rewriting, destructive cleanup, paid services, disclosure of confidential audit information, Antigravity frontend overhaul before the Backend Completeness Gate.
- Standing merge authorization (2026-12-13) for non-release remediation PRs within scope: exact-head CI green, regression passes, nothing weakened, single writer, recoverable checkpoint. It applies to the writer the owner authorizes.
- Git: commits only under the owner's configured identity; no AI co-author or attribution trailers; no history rewriting.
- Cross-account coordination: GitHub only (issue #17, `docs/STATUS.md`); nothing personal or sensitive in issues or the repository.
- Model routing: Router Picks Adaptive v6.0.0 as in `CLAUDE.md` (lead `claude-opus-5-5` at high effort; Haiku/Sonnet 5.5 workers by risk; Haiku never owns critical logic; lead works directly when the plugin agents are unavailable and reports it; Rp0, no Fast mode).
- Tooling used by the previous writer: plugin `router-picks-adaptive` 6.0.0; skills `incremental-implementation`, `security-and-hardening`, `session-start-hook` (account-synced; the receiving account installs its own); `codebase-memory-mcp` v0.12.1 per `CLAUDE.md` (cloud only); gitleaks for the pre-push scan.

## 12. Recovery instructions for the receiving writer

1. Confirm the owner's authorization and record the ownership change in issue #17 and `docs/STATUS.md`.
2. `git fetch origin`; check `origin/main` is `3d44140` and that this manifest's branch is present. Do not merge this branch.
3. Read `docs/STATUS.md`, `docs/AUDIT-HANDOFF.md`, `docs/REQUIREMENTS-MATRIX.md` and this manifest.
4. Local checks follow `AGENTS.md` "Commands"; the capability matrix check must pass.
5. Next action: support the independent re-verification against `main` at `3d44140` and coordinate COMMON-GAP-001 with the Master Coordinator. Start no implementation batch without a new owner authorization.
