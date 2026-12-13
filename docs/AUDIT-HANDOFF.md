# Independent re-verification handoff — Kasir Latansa

Prepared for the independent re-verification of the phase-2 audit (read-only) after remediation batches 1–8. The repository is public: this file holds opaque audit IDs and pointers only. Findings, evidence and reproduction steps stay with the coordinator.

## 1. Baseline

| Item | Value |
|---|---|
| Audit baseline | `6296c50` |
| Re-verification baseline | `main` once #45 (remediation batch 8) is merged; its squash SHA is in the checkpoint comment on #45 |
| Remediation pull requests | #37 (batch 1), #38–#43 (batches 2–7), #44 (release image build fix after #43), #45 (batch 8, owner decisions 2026-12-13), each squash-merged with the required `gate` green on its exact head; a checkpoint comment on each PR records the merge SHA, CI and the audit IDs it closed |
| Production | Not deployed. No production database, migration or deployment was touched. Release PR #16 stays unmerged |

## 2. Where to look

| Question | File |
|---|---|
| Status, correct behaviour, implementation and tests per audit ID; BR-01…BR-32 | [REQUIREMENTS-MATRIX](REQUIREMENTS-MATRIX.md) |
| Owner decisions, rationale, real-world setup and professional validation | [01 §7.1](01-PRODUCT.md#71-decision-register-owner-decisions-2026-12-13) |
| What is built: actions, routes, front end, cuts | [BACKEND-CAPABILITY-MATRIX](BACKEND-CAPABILITY-MATRIX.md), `contracts/cuts.json` |
| Request and response schema of every screen | `contracts/forms.json`, `contracts/props/` |
| Test catalogue | [06](06-TEST-SECURITY.md) |
| Schema, ledger, locking, numbering | [03](03-DATABASE.md) |
| Release pipeline (build without write token, publish without third-party code) | [07 §2](07-DEPLOYMENT.md), `.github/workflows/release.yml`, `tests/js/workflows.test.ts` |

## 3. How to verify

- CI on any commit: `secrets` (gitleaks), `checks` (Composer and npm audit, Pint, ESLint, Prettier, types, Vitest, the full Pest suite on PostgreSQL 18 with the client tools, capability matrix and contracts), `e2e` (Playwright, phone and desktop), and the aggregate `gate`.
- Locally: the commands of AGENTS.md. `php artisan kasir:integrity` runs read-only and checks the ledger, cost (COST-01), sales, returns, shifts and numbering.
- Do not run the Pest suite with `--parallel`: the concurrency tests need sequential runs.

## 4. Open items

| ID | Status | Why |
|---|---|---|
| COMMON-GAP-001 | BLOCKED (owner) | Runtime evidence for gates G-07…G-11 needs a pre-acceptance installation; coordinated with the Master Coordinator |
| KASIR-GAP-006, -012, -013, -015, -016, -017, -018, -019, -021, -024; COMMON-GAP-003, -004 | OPTIONAL | Done only if the owner asks |
| KASIR-DEF-005 option A | DONE, professional validation | An accountant confirms the bookkeeping treatment of REVALUE rows before relying on them for tax |
| D-03 | DONE (no tax lines) | If the business is or becomes PKP, a tax adviser confirms the treatment first |

Every other Kasir and shared audit item in the matrix is DONE with a regression test that fails on the code before its fix.
