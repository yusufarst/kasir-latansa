# AGENTS.md — Kasir Latansa

Universal policy for every coding agent in this repository. Specifications live in `COMMON-STANDARD.md`, `docs/` and `contracts/`; this file says how to work.

## Sources of truth

| Question | Authoritative file |
|---|---|
| Rules shared with Latansa Jogja: stack, patterns, mobile-first UX, design tokens, motion, scanning, verification, security baseline, delivery, agent and cost policy | `COMMON-STANDARD.md` |
| Scope, business rules (BR-xx), owner decisions | `docs/01-PRODUCT.md` |
| Kasir screens, wireframes, interaction specifics, copy | `docs/04-UI-UX.md` |
| Routes, actions, error codes | `contracts/actions.json` |
| Roles, permissions, approvals, feature flags (server-enforced) | `contracts/permissions.json` |
| Kasir stack choices, structure, security specifics, runtime | `docs/02-ARCHITECTURE.md` |
| Schema, locking, idempotency, numbering | `docs/03-DATABASE.md` |
| Tests and release gate | `docs/06-TEST-SECURITY.md` |
| Server setup, releases, backups, rollback, Hostinger Agent prompt | `docs/07-DEPLOYMENT.md` |
| Slice order, cuts, blockers, progress log | `docs/08-EXECUTION.md` |
| Production data protection, database identities, backup, external copies, recovery, numbering after a restore | `docs/09-DATA-PROTECTION.md` |
| Current status for the owner and the second review (Indonesian) | `docs/STATUS.md` |

Each requirement has one home: change it there instead of copying it. A shared rule changes in `COMMON-STANDARD.md` first, with a version bump (its §0). Contracts and BR rules win over prose. Ask the owner only about genuine business ambiguity; otherwise choose the simplest reversible option and record it where it belongs.

## Rules

1. **Language:** code, comments and docs in English; UI text, `docs/STATUS.md` and every owner-facing message in Indonesian, including narration during tool use, progress updates, checkpoints, reports and messages between sessions or agents ([COMMON-STANDARD §0.2](COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 1; glossary in `docs/04-UI-UX.md` §11). Pass this rule to every delegated agent.
2. **No dead UI:** every visible control is an action in `contracts/actions.json` with a real route or handler, server-side authorization and a test. No placeholders or fake success; excluded features are absent, not disabled.
3. **Mobile first:** design and build each screen at 360×800 first, then tablet and desktop (COMMON-STANDARD §5); light theme only, tokens and motion from COMMON-STANDARD §6–§7.
4. **Exactness:** money is integer rupiah, quantities are integer thousandths; never floating point. Every commit is one transaction with an idempotent `client_uuid`, the lock order of `docs/03-DATABASE.md` §5 and an audit entry.
5. **Never trade safety for time:** authorization, idempotency, the stock ledger, shift reconciliation, backups and the release gate are not cuttable. Cut P2 in the order of `docs/08-EXECUTION.md` §5 and report each cut.
6. **Secrets and privacy:** never commit secrets, `.env` files, credentials, private references, real staff, customer or financial data, dumps or logs. Fixtures are synthetic. Run the secret scan before every push.
7. **Production data (permanent owner directive 2026-12-05):** no coding agent or subagent ever receives production database credentials or queries, browses, clones, migrates, corrects or restores the production database. Never run or suggest `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`, seeders, `DROP`, `TRUNCATE`, mass deletes, a restore over the live database, volume removal or prune against production, and never use one as a workaround for a failed deploy or migration. Migrations are additive and run only through `kasir:migrate` after the owner authorizes them; a container never migrates on start. Development and tests use disposable synthetic databases only. Hostinger and Coolify connectors are used read-only. Details: `docs/09-DATA-PROTECTION.md`.
8. **Infrastructure:** coding agents get no VPS, Coolify or DNS access; server work is done by the owner, the Hostinger Agent with the prompt in `docs/07-DEPLOYMENT.md` §12, or the deployment coordinator session within an owner-authorized phase ([COMMON-STANDARD §0.2](COMMON-STANDARD.md#02-deployment-first-overlay-2026-12-11) item 7). Never touch Latansa Jogja or legacy resources. A release PR is merged only on the owner's authorization (COMMON-STANDARD §12.4).
9. **Workflow:** one writer per branch; slice branches `vsN-name`; squash-merge when the required `gate` check is green, never bypassing a failing check; update the progress log in `docs/08-EXECUTION.md` §8.
10. **Stop and ask only for:** missing access, risk to other applications, paid usage, an unresolved correctness or security blocker, or a destructive action. Otherwise diagnose, fix, retest and continue.
11. **Rp0:** never enable billable features or paid usage; use existing subscriptions, free quotas and open source (COMMON-STANDARD §13).
12. **Versions:** check official docs (Context7) before using version-specific APIs; keep lock files; pin Actions by SHA and images by digest.
13. **Economy:** read docs by section, run the relevant tests, keep diffs focused and reports short. Where a code graph is available (Claude Code: `codebase-memory-mcp`, cloud sessions only), use it for call paths and impact questions that would otherwise need many file reads, use grep for exact strings, and verify every graph finding against the source before acting on it. Indexes stay out of the repository (`.cbmignore`, `.gitignore`).

## Commands

Available from VS0 (see `docs/08-EXECUTION.md`): `composer install`, `npm ci`, `php artisan test`, `npx vitest run`, `vendor/bin/pint --test`, `npm run lint`, `npm run types`, `npm run build`, `php artisan kasir:integrity`. Playwright runs in CI.
