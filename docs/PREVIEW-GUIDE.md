# Preview guide — Kasir Latansa

A private, disposable preview of the real app with synthetic data, for the owner's milestone reviews (decision 6) and for the frontend agent. It runs in a GitHub Codespace from this repository's `.devcontainer`. It is never connected to production, holds no real data and must never receive production credentials (AGENTS.md rule 7).

## 1. Start

1. Open <https://codespaces.new/yusufarst/kasir-latansa?quickstart=1> while signed in to GitHub, keep the branch `main` (or the branch under review) and the default 2-core machine, and create the codespace.
2. The first start builds the image, installs dependencies, builds the front end, migrates a fresh PostgreSQL database and seeds the demo (`.devcontainer/post-create.sh`). It takes several minutes; the terminal ends with `Pratinjau siap: https://…-8000.app.github.dev`.
3. Open the **Ports** tab, port 8000 "Kasir Latansa", and open its address. The port stays **private**: only your GitHub account can open it.

Free quota guard: personal GitHub accounts get a monthly free Codespaces allowance and a Codespaces spending limit of US$0 (Rp 0) by default, so a codespace stops when the allowance is used instead of billing. Check *Settings → Billing → Codespaces* before a long review, use the 2-core machine, and **stop** the codespace when done (§5). Never raise the spending limit for a preview.

## 2. Demo accounts

| Username | Role | Outlet | Approval PIN |
|---|---|---|---|
| `owner1` | Owner | all | yes |
| `admin1` | Admin Operasional | LTS1 | yes |
| `admin_nopin` | Admin Operasional | LTS1 | no (shows the "no PIN" state) |
| `kasir1`, `kasir2` | Kasir | LTS1 | — |
| `kasir_lts2` | Kasir | LTS2 | — |

The password and the PIN are generated for each preview when it is seeded and written to `storage/logs/demo-accounts.txt` inside the codespace (readable only there; `storage/logs` is never committed). Open that file in the codespace editor. Do not paste it into issues or chats.

Two-step verification (2FA) is optional per account. To try it, sign in as `owner1` or `admin1`, open *Akun saya → Keamanan*, turn it on with any authenticator app and keep the recovery codes shown. It applies to this preview only; deleting the codespace removes it.

## 3. What the demo contains

A stationery (ATK) shop with two outlets. `PreviewSeeder` runs `DemoSeeder` (the small fixed set the automated tests use) and then `ShowcaseSeeder`: about 70 products in several categories with generated illustrations (about 70% of products; the rest show the "no photo" state), packs and barcodes; about 14 months of daily shifts and sales at LTS1 and 3 months at LTS2 with cash and non-cash payments, discounts, cash in and out, blind counts with occasional differences, returns and voids, weekly receivings with changing costs, monthly issues and quarterly counts. Today has an open shift with sales, some products are low or out of stock, and the attention queues are populated, so every Beranda period and report has data. Everything is fictional; it is created through the app's own services, so stock, costing and numbering are consistent (`php artisan kasir:integrity` passes on it in CI).

Empty states remain where they are real: LTS2 has no history before its three months, some products have no photo or price, and a new custom range before the history shows the empty period.

## 4. Smoke checks on first start

The automated tests cover these (FT-PREVIEW-01, E2E-NAV-01); confirm them once in the real codespace:

1. `/login` loads with its styles and scripts; the browser's address stays on `https://…-8000.app.github.dev` (never `localhost`).
2. Sign in as each role: the Owner lands on Beranda (executive), the Admin on Beranda (operational), the Kasir on the counter.
3. Open a page while signed out (for example `/reports`), sign in: you return to that page on the same address.
4. Every menu entry opens without a full page reload; *Pengaturan → Pengguna* (Owner) lists the six demo accounts.
5. Sign out returns to `/login` on the same address.

If an address shows `localhost`, run `bash .devcontainer/preview-origin.sh` in the codespace terminal and reload; it prints the origin it set.

## 5. Stop, restart, update, delete

- **Stop**: *Codespaces* list → the codespace → *Stop codespace* (or it stops after 30 minutes idle). Stopped codespaces keep their data and use only storage.
- **Restart**: open it again; the app server and the preview origin start by themselves (`postStartCommand`).
- **Update to a newer commit**: `git pull` in the terminal, then `bash .devcontainer/post-create.sh`. It migrates additively and leaves the demo data unchanged ("Data demo sudah ada; tidak diubah."); nothing is reset.
- **Fresh demo**: delete the codespace and create a new one. There is no reset command, on purpose.
- **Delete**: *Codespaces* list → *Delete*. This removes the database and every demo account.

## 6. Branding (private logo)

The original Latansa logo is a private asset (D-10, REV-05): it is never committed, never in CI artifacts or images, and never in this repository's history. The app reads it from `storage/app/private/branding/` (`lockup.svg|png` for the horizontal logo, `mark.svg|png` for the square mark), a folder Git ignores. To see the real logo in a preview, the owner drags the PNG files into that folder in the codespace's file explorer and renames them `lockup.png` and `mark.png`. Without them the app shows its text name, and branding is **not** passed.

## 7. What was and was not verified

Verified in CI: migrations on a fresh database, the preview seeders (with a short history span), integrity of the seeded data, the preview origin rules and redirects, navigation without reload, and the whole test suite. **Not** verified from the agent's cloud session: creating a real Codespace, the forwarded HTTPS address and the time a first start takes, because the agent has no Codespaces access. The owner's first start (§4) is that check; report any failure with the last lines of the creation log.
