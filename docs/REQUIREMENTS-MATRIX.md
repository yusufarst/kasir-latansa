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

**Last updated:** 2026-12-12 (batch 1: approvals)

## 1. Audit items (Kasir and shared)

| ID | Priority | Batch | Status | Requirement (correct behaviour) | Implementation | Tests |
|---|---|---|---|---|---|---|
| KASIR-GAP-004 | P0 | 1 | DONE | An approval token covers the content it was given for: the discount and every cart line (product, quantity, price) for `pos.discount`; the sale, every return line (line, quantity, restock) and the refund method for `sales.return`. Lines are compared regardless of order; any other content is refused with `APPROVAL_INVALID` and the token stays unused | `contracts/permissions.json` (`binds`, `list_binds`), `app/Support/Approvals/Approvals.php`, `Checkout`, `SaleReturn` | FT-APPR-01 (ApprovalTest, DiscountTest), FT-RET-01 (SaleAfterTest), Vitest `discount.test.ts` |
| KASIR-GAP-010 | P0 | 1 | DONE | A quick-registration approval covers the mode, the code, the product or pack, the name, unit, selling price and opening quantity that were approved | `QuickRegistration::approvalBinds`, `resources/js/lib/quick-register.ts` | FT-PROD-02 (QuickRegistrationTest), Vitest `quick-register.test.ts` |
| KASIR-NEW-04 | P1 | 1 | DONE | The approver is checked again when the token is used: still active, PIN set, `approvals.give`, the target permission, outlet access and not the requester; otherwise `APPROVAL_INVALID` | `Approvals::consume` | FT-APPR-01 (ApprovalTest) |
| KASIR-GAP-020 | P1 | 1 | DONE | The approval dialog shows the approver what is being approved (discount and totals, return lines and method, void number and cash out, new product, price and quantity); a token is reused only for unchanged content | `components/approvals/approval-dialog.tsx` (`summary`, `bindsSignature`), POS, return, void and quick-registration screens | E2E-POS-03, E2E-POS-05, E2E-SALES-01 (`approval-summary`), Vitest `discount.test.ts` |
| KASIR-NEW-01 | P0 | 2 | MISSING | | | |
| KASIR-NEW-02 | P0 | 2 | MISSING | | | |
| KASIR-NEW-03 | P1 | 2 | MISSING | | | |
| KASIR-NEW-08 | P1 | 2 | MISSING | | | |
| KASIR-GAP-001 | P0 | 2 | MISSING | | | |
| KASIR-DEF-004 | P0 | 3 | MISSING | | | |
| KASIR-NEW-05 | P0 | 3 | MISSING | | | |
| KASIR-GAP-005 | P0 | 3 | MISSING | | | |
| KASIR-DEF-005 | P0 | 4 | MISSING; accounting option MISSING-DECISION | | | |
| KASIR-DEF-006 | P0 | 4 | MISSING | | | |
| KASIR-GAP-002 | P0 | 4 | MISSING | | | |
| KASIR-GAP-003 | P0 | 4 | MISSING | | | |
| KASIR-GAP-014 | P0 | 4 | MISSING | | | |
| KASIR-DEF-007 | P1 | 4 | MISSING | | | |
| KASIR-DEF-002 | P0 | 5 | MISSING | | | |
| KASIR-DEF-003 | P0 | 5 | MISSING | | | |
| KASIR-DEF-008 | P0 | 5 | MISSING | | | |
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
