# Kasir Latansa

Point-of-sale and inventory web app for CV Latansa Jogjakarta: scanner-first selling, shift cash control, a stock ledger and simple, exact reports. Planned production address: https://kasir.latansajogja.co.id.

**Status:** in implementation (from 2026-12-05) after the owner's approval of baseline v1.3 and the visual direction. Slices land in order; the progress log in [docs/08-EXECUTION.md §8](docs/08-EXECUTION.md#8-progress-log) is the current state. Not yet released to production.

**Conforms to COMMON-STANDARD 1.6.0**, the baseline shared with Latansa Jogja: [COMMON-STANDARD.md](COMMON-STANDARD.md).

## Documentation

| File | Content |
|---|---|
| [COMMON-STANDARD.md](COMMON-STANDARD.md) | Rules shared by the Latansa apps: stack, patterns, mobile-first UX, design system, motion, scanning, verification, security, delivery |
| [docs/01-PRODUCT.md](docs/01-PRODUCT.md) | Users, scope, business rules, owner decisions |
| [docs/02-ARCHITECTURE.md](docs/02-ARCHITECTURE.md) | Kasir's stack choices, code structure, security specifics, runtime |
| [docs/03-DATABASE.md](docs/03-DATABASE.md) | Schema, invariants, locking, idempotency, numbering |
| [docs/04-UI-UX.md](docs/04-UI-UX.md) | Journeys, screens, wireframes, Kasir interaction rules and copy |
| [docs/05-FLOWS.md](docs/05-FLOWS.md) | Sitemap and workflow diagrams, failure and recovery map |
| [docs/06-TEST-SECURITY.md](docs/06-TEST-SECURITY.md) | Test scenarios, security verification, release gate |
| [docs/07-DEPLOYMENT.md](docs/07-DEPLOYMENT.md) | Server setup, releases, backups, rollback, Hostinger Agent prompt |
| [docs/08-EXECUTION.md](docs/08-EXECUTION.md) | Slices, checkpoints, blockers, cut order, bootstrap prompt, progress |
| [contracts/actions.json](contracts/actions.json) | Every screen action, route and error code |
| [contracts/permissions.json](contracts/permissions.json) | Roles, permissions, approvals, feature flags |
| [AGENTS.md](AGENTS.md) | Policy for coding agents ([CLAUDE.md](CLAUDE.md) points to it) |

## Stack

PHP 8.4 and Laravel 13 (Fortify, Wayfinder) · React 19 with Inertia 3 and TypeScript · Tailwind CSS 4, shadcn/ui, Lucide and self-hosted Inter · PostgreSQL 18 · Pest, Vitest, Playwright with axe · GitHub Actions and GHCR · Coolify on a shared VPS. Exact versions are locked in `composer.lock` and `package-lock.json` ([COMMON-STANDARD §2](COMMON-STANDARD.md#2-stack-and-versions)).

## Development

Remote-first: code is written and tested in Claude Code Cloud sessions and GitHub Actions. `scripts/cloud-setup.sh` prepares a session (native packages, or `--docker` for PHP 8.4 and PostgreSQL 18 in containers). A GitHub Codespace from `.devcontainer/` is the preview with synthetic data only; `DemoSeeder` prints that codespace's demo sign-in and refuses production.

| Check | Command |
|---|---|
| PHP tests (PostgreSQL 18) | `php artisan test` |
| TypeScript unit tests | `npx vitest run` |
| Style and lint | `vendor/bin/pint --test` · `npm run lint` |
| Types | `npm run types` (after `php artisan wayfinder:generate --with-form`) |
| Build | `npm run build` |
| E2E (app running with `DemoSeeder` data) | `npx playwright test --trace off` |

CI (`.github/workflows/ci.yml`) runs all of these plus audits and Gitleaks; the `gate` job is the required check.

## Security

Never commit secrets or real business data. Please report vulnerabilities privately through GitHub's private vulnerability reporting for this repository.

## License

No license has been chosen yet; until one is added, all rights are reserved by the owner.
