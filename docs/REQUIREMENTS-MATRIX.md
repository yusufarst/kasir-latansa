# Requirements matrix — Kasir Latansa

Traceability from the phase-2 audit items and the business rules to the code that implements them and the tests that prove them. The repository is public: this file holds opaque audit IDs, the correct behaviour and test IDs only. Findings, evidence and reproduction steps stay private ([AUDIT-REMEDIATION](AUDIT-REMEDIATION.md) is the coordinator's dashboard).

Statuses:

| Status | Meaning |
|---|---|
| DONE | Implemented on `main`, with regression tests that failed on the earlier code and pass now; merged with a green `gate` |
| MISSING | Required, not done yet (scheduled in a remediation batch) |
| MISSING-DECISION | Waits for an owner decision; the current build default stays in force |
| OPTIONAL | Done only if the owner asks for it |
| CUT | Removed with the owner's approval (date given) |

**Last updated:** 2026-12-12 (batch 3: cash and blind count)

## 1. Audit items (Kasir and shared)

| ID | Priority | Batch | Status | Requirement (correct behaviour) | Implementation | Tests |
|---|---|---|---|---|---|---|
| KASIR-GAP-004 | P0 | 1 | DONE | An approval token covers the content it was given for: the discount and every cart line (product, quantity, price) for `pos.discount`; the sale, every return line (line, quantity, restock) and the refund method for `sales.return`. Lines are compared regardless of order; any other content is refused with `APPROVAL_INVALID` and the token stays unused | `contracts/permissions.json` (`binds`, `list_binds`), `app/Support/Approvals/Approvals.php`, `Checkout`, `SaleReturn` | FT-APPR-01 (ApprovalTest, DiscountTest), FT-RET-01 (SaleAfterTest), Vitest `discount.test.ts` |
| KASIR-GAP-010 | P0 | 1 | DONE | A quick-registration approval covers the mode, the code, the product or pack, the name, unit, selling price and opening quantity that were approved | `QuickRegistration::approvalBinds`, `resources/js/lib/quick-register.ts` | FT-PROD-02 (QuickRegistrationTest), Vitest `quick-register.test.ts` |
| KASIR-NEW-04 | P1 | 1 | DONE | The approver is checked again when the token is used: still active, PIN set, `approvals.give`, the target permission, outlet access and not the requester; otherwise `APPROVAL_INVALID` | `Approvals::consume` | FT-APPR-01 (ApprovalTest) |
| KASIR-GAP-020 | P1 | 1 | DONE | The approval dialog shows the approver what is being approved (discount and totals, return lines and method, void number and cash out, new product, price and quantity); a token is reused only for unchanged content | `components/approvals/approval-dialog.tsx` (`summary`, `bindsSignature`), POS, return, void and quick-registration screens | E2E-POS-03, E2E-POS-05, E2E-SALES-01 (`approval-summary`), Vitest `discount.test.ts` |
| KASIR-NEW-01 | P0 | 2 | DONE | The required-password form (no current password asked) serves only a user who must replace a temporary password; anyone else gets 403 and changes the password on the security page | `RequiredPasswordController::update`, `contracts/actions.json` PWD-REQ-SUBMIT | FT-AUTH-02 (AuthTest) |
| KASIR-NEW-02 | P0 | 2 | DONE | After a recovery the backup key that was active before it stays active, whatever key the package had; a difference is audited (`backup.key_kept`) and shown in the result | `RecoveryWorker::keepAccess`, `carryBookkeeping`, `RecoveryView`, `recovery-summary.tsx` | FT-RECOVERY-01 (RecoveryWorkerTest) |
| KASIR-NEW-03 | P1 | 2 | DONE | After a recovery no session or "remember me" cookie from before it is accepted: sessions are not in a package and every remember token is cleared | `RecoveryWorker::keepAccess`, `BackupEngine::EXCLUDED_DATA` | FT-RECOVERY-01 (RecoveryWorkerTest) |
| KASIR-NEW-08 | P1 | 2 | DONE | A package proves it was made by this installation (manifest HMAC under a key derived from APP_KEY, previous keys still verify); any other package runs only after the Owner confirms its origin, audited and checked again before the restore; a dump whose script changes the role or the session user, manages or grants roles, uses ALTER SYSTEM or COPY PROGRAM is refused before any database is touched | `PackageSignature`, `PackageWriter::finish`, `RecoveryWorker::checkOrigin`, `RecoveryDatabase::checkScript`, `RecoveryController::confirm`, `pages/admin/recovery.tsx`; docs/09 §6.2, §9 | FT-BACKUP-02 (BackupPackageTest), FT-BACKUP-03 (RecoveryWorkerTest) |
| KASIR-GAP-001 | P0 | 2 | DONE | Every Backup & Pemulihan warning of docs/09 §6.4 (no key, failed, overdue, no external copy, disk high, worker stale) reaches the Owner's Beranda as one attention item that names them and opens Backup & Pemulihan; never for a role without backup.manage | `Dashboard::backupQueue` (HOME-ATTN-BACKUP), `contracts/actions.json`, `dashboard.example.json`, `home-parts.tsx` | FT-RPT-02 (ReportTest), E2E-RPT-01, Vitest `reports.test.ts` |
| KASIR-DEF-004 | P0 | 3 | DONE | Until a shift is counted, the person counting it sees none of the figures the expected cash is made of: cash sales, cash refunds, cash in, cash out, the sales total and the non-cash split are withheld by the server ("Muncul setelah dihitung"); a supervisor (shift.manage) still sees them on someone else's shift; a resumed shift is blind again | `ShiftSummary::for`, `shift-figures.tsx` (`Hidden`), `pages/shifts/show.tsx` | FT-SHIFT-01 (ShiftCashTest), E2E-SHIFT-01 |
| KASIR-NEW-05 | P0 | 3 | DONE | The cash-movement reply never carries the expected cash; it carries only `drawer_negative`, which drives the CASH-SUBMIT warning | `ShiftCash::move`, `cash-movement-dialog.tsx`, `contracts/actions.json` CASH-SUBMIT | FT-SHIFT-01 (ShiftCashTest) |
| KASIR-GAP-005 | P0 | 3 | DONE | Laporan has a "Kas masuk/keluar" tab: Σ per reason and direction per day (the shift's business date), Σ per reason over the period equal to Σ cash in and cash out of those shifts, the movements with their notes (latest 500, opening the shift), and a CSV export with the same figures and notes (formula-guarded) | `ReportController::cash`, `ReportCsv::cash`, `report-tabs.tsx` (`CashTab`), `lib/navigation.ts`, `contracts/actions.json` RPT-TAB, docs/01 BR-30 | FT-RPT-01 (ReportTest), E2E-RPT-01 |
| KASIR-DEF-005 | P0 | 4 | DONE (option B); accounting option A MISSING-DECISION | No sequence of receiving, selling, issuing or counting produces a negative cost or a server error: a removal from a positive balance with a negative value takes the last purchase cost (or 0) and is flagged; `kasir:integrity` reports such balances and any negative cost (COST-01); a CHECK constraint refusal (23514) answers `DATA_CHECK` 409 instead of 500. Clearing the leftover value (option A) awaits an owner decision | `Valuation::removal`, `KasirIntegrity` (COST-01), `ErrorRenderer::isCheckViolation`, `contracts/actions.json` DATA_CHECK, docs/01 BR-15, docs/03 | UT-MONEY-01 (ValuationTest), FT-SALE-02 (SaleTest) |
| KASIR-DEF-006 | P0 | 4 | DONE | Two counts of the same product never apply the same difference twice: each line records the latest movement it has seen (under a share lock on the balance); posting refuses, with nothing written, a line whose product another count or one-line correction adjusted after that point, and the sheet marks it to be counted again; re-saving the same quantity keeps the snapshot unless the line was recounted | `StockCount::upsert`, `StockCount::post`, `StockCount::recounted`, `StockCountController::show` (`recounted`), `use-count-sheet.ts`, migration `add_stock_count_line_basis`, docs/01 BR-16, docs/03 | FT-INV-02 (IssueCountTest) |
| KASIR-GAP-002 | P0 | 4 | DONE | **Batal penerimaan**: a posted receipt is reversed whole by a BK `batal_penerimaan` at its own quantities and values while none of its stock has left; quantity, value and last cost return to their state before the receipt; refused with `RECEIPT_USED` after any outgoing movement of its products; Owner only, an Admin Operasional with the Owner's PIN; idempotent, audited, one cancellation per receipt (unique index), race with a sale serialised on the balance. **Retur ke pemasok**: a BK reason that names a posted receipt, takes only its products up to what it received less earlier returns, valued at the receipt's cost within the balance. Both documents link to the receipt in Riwayat dokumen and show on the stock cards | `ReceiptCancel`, `Issue` (`retur_pemasok`), `ReceiptCancelController`, `StockDocumentController::show`, `StockIssueController::create`, `receipt-cancel-dialog.tsx`, `pages/stock/document.tsx`, `pages/stock/issue.tsx`, `lib/issuing.ts`, migration `add_stock_document_source`, `contracts/actions.json` DOC-CANCEL, DOC-SUPPLIER-RETURN, DOC-SOURCE, RECEIPT_USED, `contracts/permissions.json` `stock.receive_cancel`, docs/01 BR-18, docs/03 C-18 | FT-INV-01 (ReceiptCancelTest, ReceiptCancelRaceTest), FT-ACL-01 (AclTest), E2E-INV-01 |
| KASIR-GAP-003 | P0 | 4 | DONE | A product's unit cannot change once it has a stock movement, sale line, stock document line or count line: 422 on `unit_id` in Indonesian, nothing written or audited; the check holds a FOR UPDATE lock so a concurrent first movement cannot slip past; the form disables the select with a helper; a product without history still changes unit | `ProductWriter::update`, `ProductWriter::unitLocked`, `ProductController::edit` (`unitLocked`), `pages/products/form.tsx`, `contracts/actions.json` PF-SAVE, docs/03 | FT-PROD-01 (CatalogTest) |
| KASIR-GAP-014 | P0 | 4 | DONE | A product holding stock in any outlet cannot be deactivated or switched to untracked stock (422 in Indonesian, nothing written; checked under a FOR UPDATE lock on the product); a count to 0 leaves the ledger entry first. Balances of inactive or untracked products that already exist are listed apart in the Stok report and CSV ("Di luar nilai stok"); stock value + excluded value = Σ balance values of the outlet | `ProductWriter::holdsStock`, `update`, `toggle`; `ReportController::stock` (`excluded`, `excludedValue`), `ReportCsv::stock`, `report-tabs.tsx` (`ExcludedStock`); docs/01 BR-21, BR-30; `contracts/actions.json` PROD-TOGGLE, PF-SAVE | FT-PROD-01 (CatalogTest), FT-RPT-01 (ReportTest) |
| KASIR-DEF-007 | P1 | 4 | DONE | Removing a pack, used or not, deactivates it (never a DELETE, which the production role may not run); its barcodes are released; its name can be reused; FT-DB-01 maps every delete call site of the code to its table | `ProductWriter::syncPacks`, `config/kasir.php` (unchanged list), docs/09 §2.1, docs/03 | FT-DB-01 (DatabaseRolesTest, as `kasir_app`), FT-PROD-02 (ProductPackTest) |
| KASIR-DEF-002 | P0 | 5 | MISSING | | | |
| KASIR-DEF-003 | P0 | 5 | MISSING | | | |
| KASIR-DEF-008 | P0 | 5 | DONE | Every report figure is an SQL aggregate over all rows, never a count of the listed rows: Stok shows **Produk terlacak**, **Stok menipis** and the stock value over every active tracked product; Kasir & shift and Retur & batal show counts and totals from the server. A list cut on screen (500 rows; 1.000 for Stok) carries its full count in `more` and says "Menampilkan N dari M …. Unduh CSV untuk daftar lengkap." The CSV export takes every row of every list, streamed in chunks | `ReportController` (`capped`, `slice`, `more`, aggregates), `ReportCsv` (generator, *Produk terlacak* row), `report-tabs.tsx` (`CutNotice`, `ReportMore`) | FT-RPT-01 (ReportTest: 1.102 tracked products, 520 cash movements, server totals) |
| KASIR-DEF-001 | P0 | 6 | MISSING | | | |
| COMMON-GAP-002 | P0 | 6 | MISSING | | | |
| KASIR-GAP-011 | P1 | 6 | MISSING | | | |
| KASIR-GAP-023 | P1 | 6 | MISSING | | | |
| KASIR-DEF-010 | P1 | 7 | MISSING | | | |
| KASIR-DEF-011 | P1 | 7 | MISSING | | | |
| KASIR-NEW-06 | P1 | 7 | MISSING | | | |
| KASIR-NEW-07 | P1 | 7 | MISSING | | | |
| KASIR-DEF-009 | P2 | 7 | MISSING | | | |
| KASIR-GAP-022 | P2 | 7 | MISSING | | | |
| COMMON-GAP-001 | P1 | 7 | MISSING | | | |
| KASIR-GAP-007 | P2 | — | MISSING-DECISION | Build default stays | | |
| KASIR-GAP-008 | P0 | — | MISSING-DECISION | Build defaults D-02…D-10 and A-7 stay | | |
| KASIR-GAP-009 | P2 | — | MISSING-DECISION | Build default stays | | |
| KASIR-GAP-006, -012, -013, -015, -016, -017, -018, -019, -021, -024 | P2 | — | OPTIONAL | | | |
| COMMON-GAP-003, COMMON-GAP-004 | P2 | — | OPTIONAL | | | |
| KASIR-DEF-012 | — | — | Closed by the coordinator | | | |
| COMMON-DEF-001 | P1 | — | Coordinator | | | |

## 2. Business rules

Filled per batch; the full BR-01…BR-32 mapping is completed with COMMON-GAP-002 (batch 6).

| Rule | Status | Implementation | Tests |
|---|---|---|---|
| BR-25 Approval | DONE | `app/Support/Approvals/Approvals.php`; definitions in `contracts/permissions.json` → `approvals`. A token is single-use, valid 300 s, bound to the action, the requester, the outlet and the canonical content (`binds` scalars and `list_binds` rows, at most 200 rows); the approver is eligible when granting and when the token is used | FT-APPR-01, FT-RET-01, FT-PROD-02, E2E-POS-03, E2E-POS-05, E2E-SALES-01 |
