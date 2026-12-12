# Release notes — Kasir Latansa 1.0 (first release)

The first production release, built in slices VS0–VS15 ([08 §8](08-EXECUTION.md#8-progress-log)). The release pull request (`release/next`) carries the image digest, commits, gate results and the migration flag; this file carries what a release pull request cannot: scope, cuts and known limits (G-05).

## Scope

All P1 capabilities of [01 §4](01-PRODUCT.md#4-capability-inventory-and-classification), behind server-side authorization for the three roles (Owner, Admin Operasional, Kasir):
- **Selling:** shifts with blind count and reconciliation, the Kasir screen with scanner, search and catalog, cash and non-cash payment, receipts and reprint, void and return with PIN approval.
- **Stock:** receiving with moving-average cost, issue, counts with review and posting, stock card and documents, one stock ledger.
- **Catalog and people:** products with barcodes, photos and categories; users, roles and PINs; settings, payment methods, units; activity log; this device.
- **Overview:** Beranda per role, reports, Pencarian Cepat.
- **Data protection:** database identities and destructive guards, encrypted verified backups by the ops worker, external copy from the browser, recovery and restore drill from Backup & Pemulihan, numbering that survives a restore ([09](09-DATA-PROTECTION.md)).

P2 built in VS13: discount with approval, split payment, quick registration at scan and in counts, one-line stock correction, packs, barcode labels, receipt code, product import (CSV/XLSX), report print and CSV export, setup checklist and attention items, second-tab takeover, installable app, extra shortcuts and multiplier.

## Cuts (docs/08 §5)

| Cut | What is absent | Why | Workaround |
|---|---|---|---|
| Item 4: CAP-06 outlet switcher | `SHELL-OUTLET-SWITCH` and the route `outlet.switch`; the report filter `RPT-OUTLET` | D-02 defaults to one outlet; the switcher and the filter only appear with several | Schema and authorization stay outlet-scoped. A second outlet needs this feature first |

No other P2 item was cut. The machine-readable list is `contracts/cuts.json`: FT-CONTRACT-01 (`tests/Feature/ContractTest.php`, `tests/js/contract.test.ts`) and the capability matrix read it, so a cut is marked DIPOTONG there and never counted as built.

## Known limits

- **Import:** a 5,000-row file takes about 11 seconds. Since VS15 a file whose content was imported before, and a row without a code or barcode whose name already exists or repeats in the file, are refused with the row numbers (D-11); such rows need a code or barcode, or must be removed.
- **Numbering after a restore:** resolved in VS15. Floors are kept per printed prefix, so an outlet re-created with the same code or with a changed code never prints a number again; when the evidence is incomplete numbering stays blocked until the operator raises the floors from paper ([09 §8](09-DATA-PROTECTION.md#8-issuance-register-and-numbering-after-a-restore)).
- **Recovery:** every failure path listed after VS12 is tested since VS15, with a crash at every phase; a recovery that cannot prove its state keeps maintenance on and keeps every copy for the operator ([09 §9](09-DATA-PROTECTION.md)).
- **Shift chip menu on phones (KSR-02):** resolved in VS15. A press on the chip while its previous menu was still closing reopened it and closed it at once; reproduced in CI with an event record, fixed and covered by a deterministic test ([STATUS](STATUS.md)).
- **Stock shown on the Kasir screen (KSR-06):** resolved in VS15. After a sale, receipt or correction the screen could bring back the stock it had cached, because the catalog ETag did not change with stock; it now does. The server always refused sales beyond stock (BR-16).

## Before go-live (not done by coding agents)

- Server setup and first release: [07 §3](07-DEPLOYMENT.md#3-one-time-setup), on the owner's authorization (D-08, G-12).
- Hardware and UX validation on the real devices: HW-01…HW-06 and UXV ([06 §6–§7](06-TEST-SECURITY.md#6-hardware-checklist-real-devices-before-go-live)), G-11.
- First backup key, external copy and **Uji pemulihan** in production (G-10).
