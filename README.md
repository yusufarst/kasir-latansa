# Kasir Latansa

Point-of-sale and inventory web app for CV Latansa Jogjakarta: scanner-first selling, shift cash control, a stock ledger and simple, exact reports. Planned production address: https://kasir.latansajogja.co.id.

**Status:** planning baseline v1.3 (2026-12-05), awaiting the owner's review and visual approval of the interactive preview, which is sent to the owner privately. There is no application code yet; implementation follows [docs/08-EXECUTION.md](docs/08-EXECUTION.md).

**Conforms to COMMON-STANDARD 1.4.1**, the baseline shared with Latansa Jogja: [COMMON-STANDARD.md](COMMON-STANDARD.md).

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

## Planned stack

PHP 8.4 and Laravel 13 · React 19 with Inertia and TypeScript · Tailwind CSS 4, shadcn/ui, Lucide and Inter · PostgreSQL 18 · GitHub Actions and GHCR · Coolify on a shared VPS. Exact versions are locked at the first slice ([COMMON-STANDARD §2](COMMON-STANDARD.md#2-stack-and-versions)).

## Development

Remote-first: code is written and tested in Claude Code Cloud sessions and GitHub Actions; no local Docker is needed. A GitHub Codespace from `.devcontainer/` serves as the preview with synthetic data. Commands arrive with the first slice (VS0).

## Security

Never commit secrets or real business data. Please report vulnerabilities privately through GitHub's private vulnerability reporting for this repository.

## License

No license has been chosen yet; until one is added, all rights are reserved by the owner.
