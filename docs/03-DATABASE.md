# 03 — Database

Status: planning baseline v1.3 (2026-12-05), owner-approved 2026-12-05. This file is authoritative for tables, constraints, locking, idempotency, numbering and integrity checks. Business rules (BR-xx) live in [01 §6](01-PRODUCT.md#6-business-rules); this file says how the data enforces them. Routes and permissions: [contracts](../contracts/actions.json).

## 1. Conventions

| Topic | Rule |
|---|---|
| Engine | PostgreSQL 18; one database used only by Kasir Latansa, in its own container ([07](07-DEPLOYMENT.md)) |
| Keys | `id bigint` identity primary keys; foreign keys `ON DELETE RESTRICT`; rows referenced by history are deactivated, never deleted (BR-21) |
| Money | `bigint` whole rupiah (BR-01): columns `price`, `amount`, `total`, `value`, `cost`, `cash_*` |
| Quantity | `bigint` thousandths of the product's base unit, suffix `_milli` (1 pcs = 1000; 0,25 m = 250) (BR-02) |
| Percent | `bigint` basis points (12,5 % = 1250) |
| Time | `timestamptz` in UTC (app timezone UTC); every dated document stores `business_date date` = WIB date of the transaction (BR-23) |
| Enumerations | `text` with `CHECK` constraints (no enum types: simpler expand-only migrations) |
| Text | `text` with validated lengths; case-insensitive uniqueness through a unique index on `lower(column)` |
| Outlet scope | every outlet-owned table has `outlet_id`; policies and query scopes enforce R1 (no row-level security) |
| Edit conflicts | tables several people edit carry `version integer not null default 1` and `updated_by`; an update sends the version it loaded, the server compares and increments it in the same statement, and a stale save returns 409 `STALE_VERSION` naming the other editor (COMMON-STANDARD §3.4) |
| Laravel | plural snake_case tables, `timestampsTz()`, migrations in `database/migrations` |

Notation below: `pk` primary key · `fk` foreign key (`→ table` when not obvious) · `uq` unique · `ix` index · `ck` check · `= x` default · `null` nullable (columns are `NOT NULL` unless marked).

## 2. Entity overview

```mermaid
erDiagram
  outlets ||--o{ user_outlets : "assigns"
  users ||--o{ user_outlets : "works at"
  outlets ||--o{ shifts : "has"
  users ||--o{ shifts : "opens"
  shifts ||--o{ shift_counts : "counted as"
  shifts ||--o{ cash_movements : "holds"
  shifts ||--o{ sales : "records"
  sales ||--|{ sale_lines : "contains"
  sales ||--o{ sale_payments : "paid by"
  payment_methods ||--o{ sale_payments : "used in"
  sales ||--o{ sale_returns : "returned by"
  shifts ||--o{ sale_returns : "refunds from"
  sale_returns ||--|{ sale_return_lines : "contains"
  sale_lines ||--o{ sale_return_lines : "returned as"
  categories ||--o{ products : "groups"
  units ||--o{ products : "measures"
  products ||--o{ product_packs : "packed as"
  products ||--o{ product_barcodes : "identified by"
  products ||--o{ sale_lines : "sold as"
  outlets ||--o{ stock_balances : "holds"
  products ||--o{ stock_balances : "balanced in"
  products ||--o{ stock_movements : "moves in"
  outlets ||--o{ stock_documents : "has"
  stock_documents ||--o{ stock_document_lines : "contains"
  stock_documents ||--o{ stock_count_lines : "counts"
  products ||--o{ stock_count_lines : "counted in"
  users ||--o{ approvals : "approves"
  users ||--o{ audit_logs : "acts in"
```

Not drawn: `document_sequences`, `system_counters`, `idempotency_keys` and the Laravel tables `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`.

## 3. Tables

### 3.1 Identity and access

```text
users
  id                          pk
  name                        text 1–80
  username                    text, uq lower(username); [a-z0-9._-]{3,30}, stored lowercase
  password                    text (hash)
  role                        text ck in (owner, admin, cashier)   one role (BR-24); UI labels Owner, Admin Operasional, Kasir
  is_active                   boolean = true
  must_change_password        boolean = true                 forced change at next sign-in (CAP-01)
  pin_hash                    text null                      approver PIN, hashed (BR-25)
  pin_failed_attempts         smallint = 0
  pin_locked_until            timestamptz null
  two_factor_secret           text null                      Fortify, encrypted
  two_factor_recovery_codes   text null                      Fortify, encrypted
  two_factor_confirmed_at     timestamptz null
  remember_token              varchar(100) null              rotated on deactivate, reset and role change
  last_outlet_id              fk → outlets, null
  last_login_at               timestamptz null
  version                     integer = 1
  updated_by                  fk → users, null
  created_at, updated_at
  removed from the starter kit: email, email_verified_at; table password_reset_tokens dropped

user_outlets      pk (user_id fk, outlet_id fk); owners need no rows (all outlets, R1)
sessions          Laravel database sessions, ix user_id; deleting a user's rows ends their sessions (BR-24)
cache, cache_locks                Laravel database cache: rate limiters, import previews (30 min), migration lock
jobs, job_batches, failed_jobs    starter-kit tables kept unused (QUEUE_CONNECTION=sync, 02)
system_identity   one row (docs/09 §4): app = 'kasir-latansa', instance_id uuid, environment ck in (production, disposable), numbering_blocked boolean = false, created_at,
                  generation uuid = gen_random_uuid() (VS15: new on every restored database, so a recovery can tell its own restore from the old data, docs/09 §9)
                  written by kasir:install, DemoSeeder and the test harness, never by a migration; a unique index on (true) refuses a second row and a trigger refuses any change of
                  app, instance_id, environment or created_at and every DELETE and TRUNCATE (only numbering_blocked may be updated)
```

### 3.2 Outlets and settings

```text
outlets
  id                       pk
  code                     text uq, ck '^[A-Z0-9]{2,6}$'; fixed after the first document (BR-22)
  name                     text 1–80
  address, phone           text null
  receipt_header           text null ≤ 200
  receipt_footer           text null ≤ 200
  allow_negative_stock     boolean = false                (BR-14, D-06)
  is_active                boolean = true
  version                  integer = 1
  updated_by               fk → users, null
  created_at, updated_at

payment_methods
  id pk · name text uq lower(name) 1–40 · kind text ck in (cash, noncash)
  requires_reference boolean = false · sort_order smallint = 0 · is_active boolean = true
  version integer = 1 · updated_by fk → users null · created_at, updated_at
  uq (kind) where kind = 'cash': exactly one cash method, never deactivated

units
  id pk · code text uq lower(code) 1–10 · name text 1–30 · allows_decimal boolean
  version integer = 1 · updated_by fk → users null · created_at, updated_at
  allows_decimal is fixed once a product uses the unit

system_counters
  name text pk · value bigint
  row 'catalog' = catalog version (04 §9.9), incremented in every catalog-changing transaction

document_sequences
  pk (outlet_id fk, doc_type text ck in (SALE, RT, TB, BK, SO), business_date date) · last_no integer

number_floors                                              VS15 (A1)
  pk (doc_type ck in (SALE, RT, TB, BK, SO), outlet_code text (upper case), business_date date) · last_no integer ≥ 0 · updated_at
  the highest number known per printed prefix, whichever outlet id issued it; never lowered (section 7)

product_imports                                            VS15 (D1)
  id pk · fingerprint char(64) uq ck hex (ImportValidator::fingerprint) · outlet_id fk · user_id fk · rows · products
  document_number text null (the TB of the opening stock) · created_at
  one row per successful import; the unique fingerprint refuses the same content twice (section 7, import)
```

### 3.3 Catalog

```text
categories
  id pk · name text uq lower(name) 1–60 · is_active boolean = true
  version integer = 1 · updated_by fk → users null · created_at, updated_at

products
  id                  pk
  code                text 1–30, uq lower(code); 'P' + 6 digits from sequence product_code_seq when empty (BR-19)
  name                text 1–120, ix lower(name)
  category_id         fk, null
  unit_id             fk; fixed after the first stock movement, sale line, stock document line or count line
                      (ProductWriter::unitLocked under FOR UPDATE, KASIR-GAP-003)
  price               bigint = 0, ck >= 0 and <= 999999999 (KASIR-DEF-009), ix (list sort); 0 = unpriced and not sellable (BR-20, R6)
  min_stock_milli     bigint = 0, ck >= 0
  track_stock         boolean = true
  is_sellable         boolean = true                  false = store supply (not sold)
  photo_sha256        char(64), null, ck ~ '^[0-9a-f]{64}$'
                      stored image key: products/{sha256}.webp, -thumb.webp and -card.webp (COMMON-STANDARD §3.7, §14)
  is_active           boolean = true
  version             integer = 1
  created_by          fk → users
  updated_by          fk → users, null
  created_at, updated_at

product_packs
  id pk · product_id fk · name text 1–20 (e.g. Dus) · factor_milli bigint ck > 1000
  whole base units when the unit has no decimals · is_active boolean = true (a removed pack is deactivated,
  never deleted; renaming an active pack to its name renames it to "#id")
  uq (product_id, lower(name)) · created_at, updated_at

product_barcodes
  id pk · product_id fk · pack_id fk → product_packs null (a pack of the same product)
  code text uq: exact as scanned after trimming, case-sensitive, 1–64 printable characters (BR-19);
    never equal to a product code (checked in the service)
  created_by fk → users · created_at
  removal deletes the row (history keeps product_code snapshots, not barcodes)
```

### 3.4 Selling and cash

```text
shifts
  id pk · outlet_id fk · user_id fk (cashier) · status text ck in (OPEN, COUNTED, CLOSED)
  opening_float bigint ck >= 0 · opened_at timestamptz · business_date (WIB date of opening)
  first_counted_cash bigint null · counted_cash bigint null (latest count) · counted_at timestamptz null
  frozen at close: cash_sales, cash_refunds, cash_in, cash_out, expected_cash, difference (bigint null)
  close_note text null; ck status <> 'CLOSED' or difference = 0 or close_note is not null (BR-09)
  closed_at timestamptz null · closed_by fk → users null (R4) · created_at, updated_at
  uq (user_id, outlet_id) where status in ('OPEN','COUNTED')   (BR-09)
  ix (outlet_id, status) · ix (outlet_id, business_date)

shift_counts                                               append-only
  id pk · shift_id fk · seq smallint (1 = first count) · counted_cash bigint ck >= 0
  expected_cash bigint (at that moment) · denominations jsonb null (CAP-36) · counted_by fk → users · created_at
  uq (shift_id, seq)

cash_movements                                             append-only
  id pk · shift_id fk · outlet_id fk · user_id fk · direction text ck in (in, out) · amount bigint ck > 0
  reason text ck in (tambah_modal, setor_owner, beli_keperluan, lainnya) · note text null (required for lainnya)
  created_at

sales
  id pk · outlet_id fk · shift_id fk · user_id fk (cashier)
  number text uq (BR-22) · business_date · status text ck in (COMPLETED, VOIDED)
  subtotal bigint ck >= 0 (sum of line_amount)
  discount_type text null ck in (amount, percent) · discount_input bigint null (rupiah or basis points)
  discount_amount bigint = 0, ck 0 <= discount_amount <= subtotal · discount_approved_by fk → users null
  grand_total bigint, ck grand_total = subtotal - discount_amount
  cash_tendered bigint null · change_amount bigint = 0, ck >= 0
  voided_at timestamptz null · voided_by fk null · void_approved_by fk null · void_note text null
  void_reason text null ck in (salah_input, pelanggan_batal, pembayaran_gagal, lainnya)
  ck (status = 'VOIDED') = (voided_at is not null)
  receipt_printed_at timestamptz null — set once by the selling cashier's first receipt of a COMPLETED sale (conditional update `where receipt_printed_at is null`); every later receipt is SALINAN (KASIR-DEF-003, BR-27)
  created_at (sale time), updated_at
  ix (outlet_id, business_date) · ix (shift_id) · ix (user_id, business_date)

sale_lines
  id pk · sale_id fk · line_no smallint · product_id fk
  uq (sale_id, line_no) · uq (sale_id, product_id): the cart merges a product into one line
  snapshots: product_code, product_name, unit_code (text) · track_stock (boolean)
  qty_milli bigint ck > 0 · unit_price bigint ck > 0
  line_amount bigint (BR-03) · discount_amount bigint ck >= 0 (BR-04)
  net_amount bigint, ck net_amount = line_amount - discount_amount
  cost_amount bigint ck >= 0 (BR-15; 0 when untracked) · cost_missing boolean = false
  returned_qty_milli bigint = 0, ck 0 <= returned_qty_milli <= qty_milli
  ix (product_id)

sale_payments
  id pk · sale_id fk · payment_method_id fk · method_name, kind (text snapshots) · amount bigint ck > 0 (applied)
  reference text null ≤ 60 · uq (sale_id) where kind = 'cash'   (BR-07)

sale_returns
  id pk · outlet_id fk · sale_id fk · shift_id fk (initiator's OPEN shift, BR-11) · user_id fk
  number text uq · business_date · note text null
  reason text ck in (rusak, salah_barang, berubah_pikiran, kedaluwarsa, lainnya)
  refund_method_id fk → payment_methods · refund_method_name, refund_kind (text snapshots)
  refund_amount bigint ck >= 0 (sum of line amounts) · approved_by fk → users null · created_at
  ix (outlet_id, business_date) · ix (sale_id) · ix (shift_id)

sale_return_lines
  id pk · sale_return_id fk · sale_line_id fk · qty_milli bigint ck > 0
  amount bigint ck >= 0 · cost_amount bigint ck >= 0 (BR-12) · restock boolean
  uq (sale_return_id, sale_line_id)
```

### 3.5 Stock

```text
stock_balances
  pk (outlet_id fk, product_id fk) · qty_milli bigint = 0 · value bigint = 0 (BR-15)
  last_cost_value bigint null · last_cost_qty_milli bigint null (last receiving line with a cost, BR-15, BR-17)
  updated_at
  qty_milli < 0 only while the outlet allows negative stock: checked in the service under the row lock
  ix (outlet_id, qty_milli) for the stock list sort and the low-stock filter

stock_movements                                            append-only
  id pk · outlet_id fk · product_id fk · type text ck in (SALE, SALE_VOID, RETURN, RECEIVE, ISSUE, COUNT, REVALUE)
  qty_milli bigint ck (type = REVALUE) = (qty_milli = 0) · value bigint · qty_after_milli bigint · value_after bigint
  (REVALUE: a value-only row right after the increase it corrects, with the same source and number; KASIR-DEF-005 option A, BR-15)
  source_type text ck in (sale_line, sale_return_line, stock_document_line, stock_count_line) · source_id bigint
  document_number text · user_id fk · business_date · created_at
  ix (outlet_id, product_id, id) · ix (source_type, source_id) · ix (outlet_id, business_date)

stock_documents
  id pk · outlet_id fk · type text ck in (TB, BK, SO) · number text uq (BR-22) · business_date
  status text ck in (DRAFT, POSTED, CANCELLED): TB and BK are created POSTED, SO starts as DRAFT
  source text = 'manual', ck in (manual, import, correction, quick_register)
  supplier_name text null ≤ 80 · reference_no text null ≤ 40 (TB delivery note)
  reason text null ck in (dipakai, rusak, kedaluwarsa, hilang, sampel, retur_pemasok, batal_penerimaan, lainnya) (BK) · note text null ≤ 200
  source_document_id fk → stock_documents null: the TB a BK `retur_pemasok` or `batal_penerimaan` refers to; set exactly
    for those two reasons (ck); uq (source_document_id) where reason = batal_penerimaan (a receipt is cancelled once)
  scope_category_id fk → categories null (SO)
  created_by fk · posted_by fk null · posted_at null · approved_by fk null · cancelled_by fk null · cancelled_at null
  created_at, updated_at
  ix (outlet_id, type, business_date) · ix (outlet_id, status)

stock_document_lines                                       (TB, BK)
  id pk · stock_document_id fk · line_no smallint · product_id fk
  pack_id fk null · pack_name text null (snapshot) · factor_milli bigint (1000 = base unit)
  entered_qty_milli bigint ck > 0 · qty_milli bigint ck > 0 (base = mulDiv(entered, factor, 1000))
  unit_cost bigint null ck >= 0 (TB, per entered unit) · value bigint (TB added, BK removed) · cost_missing boolean = false
  uq (stock_document_id, line_no)

stock_count_lines                                          (SO)
  id pk · stock_document_id fk · product_id fk · uq (stock_document_id, product_id)
  counted_qty_milli bigint ck >= 0 · system_qty_milli bigint (balance at the latest upsert, BR-16)
  counted_by fk → users · counted_at timestamptz · version integer = 1
  basis_movement_id bigint null (highest stock_movements.id of the product at the snapshot; KASIR-DEF-006)
  delta_qty_milli bigint null · value_delta bigint null (set when posted) · created_at, updated_at
```

### 3.6 Approvals, idempotency and audit

```text
approvals
  id pk · token_hash char(64) uq (SHA-256 of a random 32-byte token that is returned once)
  action text (key of permissions.json approvals.actions) · binds jsonb (canonical) · binds_hash char(64)
  requester_id fk → users · approver_id fk → users · outlet_id fk
  expires_at timestamptz (created + ttl_seconds) · used_at timestamptz null · created_at

idempotency_keys
  key uuid pk (client_uuid) · user_id fk · outlet_id fk null · action text (route name)
  payload_hash char(64) · result_type text null · result_id bigint null · response jsonb · created_at
  ix (user_id, created_at)

audit_logs                                                 append-only
  id pk · occurred_at timestamptz = now() · event text (section 13)
  user_id fk null · outlet_id fk null · approver_id fk null
  subject_type text null · subject_id bigint null · subject_label text null (number, username or product code)
  data jsonb = '{}': old and new values, reasons, amounts; never passwords, PINs, tokens or secrets
  ip inet null · user_agent text null ≤ 200
  ix (occurred_at) · ix (event, occurred_at) · ix (subject_type, subject_id) · ix (user_id, occurred_at)
```

The approval token is returned once by `approvals.store`. The PIN is hashed and checked outside the transaction; a wrong PIN is counted in its own committed transaction, so failures survive the error response. A resubmitted key replays the same token from the idempotency response, where it is stored encrypted with the application key, never in plain text. Expiry follows the database clock (`expires_at > now()` in the consuming `UPDATE`).

**Append-only tables** (`stock_movements`, `audit_logs`, `cash_movements`, `shift_counts`) get a trigger function `forbid_change()` that raises an exception on row UPDATE or DELETE and on TRUNCATE. The triggers stop application bugs, not a compromised database owner; backups (07) cover the rest.

## 4. Invariants

| ID | Invariant | Enforced by | Verified by |
|---|---|---|---|
| INV-01 | Balance quantity and value = sum of the product's movements at the outlet; the latest movement's `*_after` = balance | Stock ledger service under row locks | `kasir:integrity`, FT-INV-01 |
| INV-02 | `subtotal` = Σ `line_amount`; `discount_amount` = Σ line discounts; `grand_total` = Σ `net_amount` = Σ payments; change = tendered − cash applied | Checkout service; column checks | `kasir:integrity`, FT-SALE-01 |
| INV-03 | Σ returned quantities per sale line = `returned_qty_milli` ≤ `qty_milli`; `refund_amount` = Σ return line amounts | Return service under the sale lock; checks | `kasir:integrity`, FT-RET-01 |
| INV-04 | Each tracked line of a COMPLETED sale has one SALE movement; a VOIDED sale also has the matching SALE_VOID movement | Checkout and void services | `kasir:integrity`, FT-SALE-03 |
| INV-05 | At most one OPEN or COUNTED shift per user and outlet | Partial unique index | FT-SHIFT-01 |
| INV-06 | A CLOSED shift's frozen totals equal their recomputation (BR-09) and never change | Close service; voids need an OPEN shift; returns refund through the initiator's open shift | `kasir:integrity`, FT-SHIFT-02 |
| INV-07 | A sale belongs to an OPEN shift of the same outlet and cashier when created | Checkout service under the shift lock | `kasir:integrity` |
| INV-08 | At most one cash payment per sale | Partial unique index | FT-SALE-01 |
| INV-09 | Document numbers are unique and never reused | Unique index; sequence in the same transaction | FT-SALE-02 |
| COST-01 | No cost is negative; a positive balance whose value went negative (sold into negative stock, then received cheaper) is reported, and every removal from it takes the last purchase cost, flagged | `Valuation::removal`; `cost_amount` checks | `kasir:integrity`, UT-MONEY-01, FT-SALE-02 |
| INV-10 | Ledger and audit rows never change | `forbid_change()` triggers | FT-AUDIT-01 |
| INV-11 | Balances stay ≥ 0 while the outlet blocks negative stock | Ledger service check under the lock | FT-INV-01 |
| INV-12 | Every commit applies at most once per `client_uuid` | `idempotency_keys` primary key | FT-SALE-02, FT-IDEM-01 |

## 5. Commit transactions and locking

Every commit runs one database transaction:

1. Validate the request outside the transaction and compute its payload hash (section 6).
2. `BEGIN`; `SET LOCAL lock_timeout = '5s'`; `SET LOCAL statement_timeout = '15s'`.
3. Claim the idempotency key (section 6); a replay or conflict ends here.
4. Lock rows in this global order: **(a)** the subject document (`sales` or `stock_documents`) `FOR UPDATE` → **(b)** the shift: `FOR SHARE` when writing into it, `FOR UPDATE` when changing its state → **(b2)** the sold `products` `FOR SHARE` in ascending `id` (checkout and quick registration only: price, sellability and tracking cannot change until commit) → **(c)** `stock_balances` `FOR UPDATE` in ascending `product_id` (missing rows inserted first with `ON CONFLICT DO NOTHING`) → **(d)** the approval token, consumed with a conditional `UPDATE … RETURNING` → **(e)** numbering: the numbering fence in shared mode (an advisory lock a recovery takes exclusively, docs/09 §8), then the `number_floors` row of the printed prefix, then the `document_sequences` row; a product code takes the fence before `nextval` → **(f)** the `system_counters` catalog row (catalog changes only). A product import (C-16) first takes its own advisory lock (`ProductImporter::LOCK_KEY`) right after the key claim, so import commits run one at a time and each re-checks the catalog the previous one committed.
5. Re-check the business rules against the locked state; on a violation roll back and return the error code.
6. Write rows, movements, balances and the audit entry; store the replay response in the key; `COMMIT`.
7. Deadlock (SQLSTATE 40P01) or serialization failure (40001): `App\Support\Tx` rolls back and runs the **whole** transaction again, key claim included, with the same key and payload, at most 3 attempts with a short jittered pause; detection is by SQLSTATE anywhere in the exception chain (`PostgresConcurrencyErrorDetector`, bound over Laravel's message-based detector). Inside an outer transaction Tx runs once as a savepoint and leaves retrying to the outermost call. Lock or statement timeout (55P03, 57014), or a deadlock still failing after the last attempt: `BUSY` (503; a form keeps its input and key). `lock_timeout` applies to each lock wait, so a request queued behind another waiter can wait about twice as long; `statement_timeout` bounds every statement at 15 s; the client resubmits the same `client_uuid`. Business-rule failures and lost connections are never retried.

**Lock rules** (checked in review and by the concurrency tests of docs/06 §4):

- Rows of one kind are locked in ascending canonical id. Repeated lines and packs of one product are aggregated to one quantity per product before the stock check, so a product is locked once.
- No lock upgrade: a row read for a decision that leads to a write is locked in its final mode at first read. No table locks and no global serialisation of sales. The advisory locks are the photo-processing lock (outside any transaction), the numbering fence (shared by every allocation, exclusive only during a recovery) and the import lock (product imports only).
- Edits of master rows (`products`, `categories`, `users`) take `FOR NO KEY UPDATE`: they exclude other edits and checkout's `FOR SHARE`, but not the `KEY SHARE` that foreign-key inserts take, so sales lines, barcodes and movements referencing the row are not blocked by an edit.
- Implicit locks are part of the order: foreign keys take `KEY SHARE` on the referenced row (compatible with everything above), unique indexes make a concurrent duplicate insert wait for the first transaction, the missing balance-row insert happens inside step (c), and catalog changes touch the counter row last (f). The audit table has no triggers that take row locks beyond its append-only guard.
- No HTTP, PDF, printing, image processing or file work while holding locks; files and other side effects run after commit (`DB::afterCommit`) and tolerate a duplicate run.

| ID | Commit (route) | Locks after the key | Writes | Rejects with |
|---|---|---|---|---|
| C-01 | Checkout (`pos.checkout`) | own shift share; sold products share (ascending id); balances of tracked lines; discount token if needed; sequence SALE | `sales`, `sale_lines` (snapshots, BR-03, BR-04, BR-15 cost), `sale_payments`, SALE movements, balances, audit | SHIFT_NOT_OPEN, SHIFT_COUNTED, PRICE_CHANGED (all differing lines), PRODUCT_NOT_SELLABLE, INSUFFICIENT_STOCK (all short lines), APPROVAL_INVALID, VALIDATION |
| C-02 | Void (`sales.void`) | sale; its shift share (must be OPEN); balances; token | status VOIDED with void fields; SALE_VOID movements (+qty, +line cost); audit | VOID_NOT_ALLOWED (not COMPLETED, has returns, shift not OPEN), APPROVAL_INVALID |
| C-03 | Return (`sales.returns.store`) | sale; initiator's shift share; balances of restocked tracked lines; token; sequence RT | `sale_returns`, lines (BR-12), `returned_qty_milli`, RETURN movements for restocked lines, audit | RETURN_EXCEEDS, SHIFT_NOT_OPEN, APPROVAL_INVALID, DOCUMENT_STATE (voided sale) |
| C-04 | Receive (`stock.receive.store`) | balances; sequence TB | document POSTED, lines, RECEIVE movements, balances and last cost (BR-15, BR-17), audit | VALIDATION |
| C-05 | Issue (`stock.issue.store`) | balances; sequence BK | document POSTED, lines with removed value, ISSUE movements, audit | INSUFFICIENT_STOCK |
| C-06 | Count start (`stock.counts.store`) | sequence SO | document DRAFT (number reserved), audit | — |
| C-07 | Count line upsert or delete | document share (must be DRAFT); balance read without lock | line with `system_qty_milli` = current balance, `counted_by`, `counted_at` | DOCUMENT_STATE |
| — | Count review (`stock.counts.review`) | document (must be DRAFT with a line) | audit `stock_count.reviewed` once: the mark of the review stage (BR-16) | DOCUMENT_STATE |
| C-08 | Count post (`stock.counts.post`) | document (reviewed); balances of its lines; token | per line delta and value (BR-16), COUNT movements, POSTED, audit | DOCUMENT_STATE, INSUFFICIENT_STOCK, APPROVAL_INVALID |
| C-09 | Count cancel | document | CANCELLED, audit | DOCUMENT_STATE |
| C-10 | One-line correction (P2) | balances; sequence SO | SO document POSTED with one line, source `correction` | as C-08 |
| C-11 | Cash in or out | own shift share (OPEN) | `cash_movements`, audit | SHIFT_NOT_OPEN, SHIFT_COUNTED |
| C-12 | Open shift (`shifts.store`) | none: the partial unique index decides | shift OPEN, audit | SHIFT_ALREADY_OPEN (unique violation) |
| C-13 | Count cash (`shifts.count`) | shift update (OPEN or COUNTED) | `shift_counts` row with expected cash; COUNTED; first and latest counts; audit | SHIFT_NOT_OPEN |
| C-14 | Resume (`shifts.resume`) | shift update (COUNTED) | OPEN, audit | DOCUMENT_STATE |
| C-15 | Close (`shifts.close`) | shift update (COUNTED) | frozen totals, CLOSED, `closed_by`, note, audit | VALIDATION (note), DOCUMENT_STATE |
| C-16 | Product save, quick registration, import | product no-key update when editing; catalog counter; sequence SO for a quick registration on the Kasir screen | product, packs, barcodes, balance rows, catalog version + 1, audit; on the Kasir screen also an SO document POSTED with one line (system 0, counted = *Jumlah di toko sekarang*), source `quick_register`, its COUNT movement and balance (BR-32) | BARCODE_TAKEN, VALIDATION |
| C-17 | Grant approval (`approvals.store`) | approver user row update | `approvals` row, or failure counter and lock; audit | PIN_INVALID, PIN_LOCKED, FORBIDDEN |
| C-18 | Cancel a receipt (`stock.documents.cancel`, KASIR-GAP-002) | the TB; its products share (ascending id); balances; Owner's token; sequence BK | BK POSTED with reason `batal_penerimaan` and `source_document_id`, lines copied from the TB, ISSUE movements (−qty, −value), TB CANCELLED with `cancelled_by`/`cancelled_at`, last cost from the latest costed line of a TB still POSTED, audit `stock.receipt_cancelled` | RECEIPT_USED (an outgoing movement of a product after the receipt, or a balance below what it received), DOCUMENT_STATE, APPROVAL_INVALID |

Expected cash for C-13 and C-15 (BR-09): `opening_float` + Σ cash payments of COMPLETED sales of the shift − Σ `refund_amount` of cash returns in the shift + Σ cash in − Σ cash out. Voided sales are excluded, which is how their payments are reversed into the original shift (BR-10); no negative payment rows exist.

## 6. Idempotency

- **Covered routes:** every commit or create whose action says "idempotent client_uuid" in [actions.json](../contracts/actions.json): checkout, void, return, receive, issue, count post, correction, cash movement, shift count, shift close and quick registration, and the creates shift open, stock count start, product, category, unit, payment method, user and approval grant. Import uses its preview token as the key; because one file can be previewed into several tokens, an import whose normalized content already succeeded is refused by the `product_imports` fingerprint (D-11), checked at the preview and again under the import lock at commit.
- **Client:** `crypto.randomUUID()` at the first activation (CS-04), not when the form opens; the UUID is stored with the pending payload (cart or draft) until a definitive answer; a new UUID only after a success or a rejection that requires changes.
- **Claim:** `INSERT INTO idempotency_keys … ON CONFLICT (key) DO NOTHING RETURNING key` as the first statement. A parallel duplicate waits for the first transaction: if it commits, the duplicate reads the stored row; if it rolls back, the duplicate proceeds as new.
- **Replay:** same key, user, action and `payload_hash` → stored `response` with HTTP 200 and `replayed: true`. Any difference, or another user's key → `IDEMPOTENCY_CONFLICT`. Rejections are never stored, because their transaction rolled back.
- **Payload hash:** SHA-256 of canonical JSON of the validated input (sorted keys, integers only, without the key itself).
- **Status:** `pos.checkout.status` reads the key for the current user and action: recorded (with number and change) or not recorded. "Not recorded" means nothing is committed **yet**: the first request may still be in flight. The client resubmits the **same** key (which waits for and replays an in-flight commit) and never generates a new one for the same cart; a new key only follows a definitive success or a rejection that requires changes. Reprinting a receipt reads the recorded sale and never creates one.
- **Ambiguous failures:** a timeout, a lost connection or a `BUSY` keeps the pending payload and its key on the client; the server treats the resubmission as a replay if the first commit landed, or as the first commit if it did not.
- **Retention:** keys are kept; pruning keys older than 90 days is a NEXT maintenance command.

## 7. Numbering and business day

- **Formats (BR-22):** sale `{KODE}-{YYMMDD}-{NNNN}`; other documents `{TYPE}-{KODE}-{YYMMDD}-{NNNN}` with TYPE RT, TB, BK or SO. NNNN is zero-padded to four digits and grows past 9999.
- **Allocation:** inside the business transaction, as the last lock (step e). The number is printed with the outlet **code**, so it must be unique per printed prefix (type, code, date), not per outlet id (VS15 A1): the allocation creates or locks the `number_floors` row of the prefix (`INSERT … VALUES (…, 0) ON CONFLICT DO UPDATE … RETURNING last_no`), then increments the outlet's `document_sequences` row to at least floor + 1 (`GREATEST(last_no, floor) + 1`), then raises the floor to the new number. Every allocation of one printed prefix, through whichever outlet id, waits on the same floor row, so an outlet re-created with an earlier code or a code moved to another outlet continues after the highest number that prefix ever printed. A rolled-back transaction releases its number, so committed numbers have no gaps from failures and are never reused; the unique `number` columns refuse a duplicate in any case.
- **Business day:** the WIB date of the server time when the transaction runs. A sale at 00:10 WIB on 6 December is `…-261206-…` even if its shift opened on 5 December; shift reports group by shift, period reports by `business_date`.
- **Counts** reserve their number at draft creation; a cancelled count keeps it.
- **Lookup** by number is exact after trimming and uppercasing; the receipt code (CAP-25) encodes the sale number.
- **After a production database restore** ([COMMON-STANDARD §3.4, §12.5](../COMMON-STANDARD.md#125-backups-and-restore)) the app stays in maintenance mode, so no number is issued, until the numbering is reconciled. The restore guard covers every `document_sequences` counter (sale, RT, TB, BK, SO) and the product code sequence `product_code_seq`; a restore drill's temporary database is outside it.
  - Receipts and documents issued after the backup time are gone from the database but exist on paper, so their numbers must never be issued again.
  - The owner reads the last number of each outlet and type for the affected business days from the last printed receipts, shift recaps and documents.
  - `php artisan kasir:numbering-floor {outlet} {type} {date} {last_no}` raises that counter and the floor of the code to at least the given number and never lowers them; each change is audited as `numbering.raised`. With `--no-outlet` it raises only the floor of a code whose outlet row is gone (a restore removed it), so the code can never print those numbers again when the outlet is created anew.
  - `php artisan kasir:numbering-floor product-code` moves `product_code_seq` forward by 1,000 (sequence gaps are allowed), so a code that reached a label after the backup is never given to another product; it is audited the same way.
  - A raised counter is also appended to the issuance register, so a later recovery cannot lower it.
  - `php artisan kasir:numbering-floor --unblock` clears `system_identity.numbering_blocked` after a recovery that could not reconcile the numbering (docs/09 §8): it first appends every counter the register does not cover, then clears the block; audited as `numbering.unblocked`.
  - `kasir:integrity` must then pass before maintenance mode ends.

## 8. Valuation arithmetic

All arithmetic uses integers through `Money`/`Qty` helpers backed by `brick/math` (`mulDiv` with HALF_UP, which rounds halves away from zero). Rules come from BR-03, BR-04, BR-12, BR-15 to BR-17; this table only fixes the formulas.

| Case | Quantity effect | Value effect |
|---|---|---|
| Sale line amount | — | `mulDiv(qty_milli, unit_price, 1000)` |
| Discount allocation | — | floor of each exact share, leftover rupiah by largest fractional part, ties to the earlier line |
| Removal of r (sale, issue, count decrease) with balance q > 0 | −r | r < q: `mulDiv(value, r, q)`; r = q: `value`; r > q: `value` + `mulDiv(last_cost_value, r − q, last_cost_qty_milli)` |
| Removal with q ≤ 0 (negative allowed) | −r | `mulDiv(last_cost_value, r, last_cost_qty_milli)`, or 0 with `cost_missing` |
| Receiving line | +`mulDiv(entered, factor, 1000)` | `mulDiv(entered_qty_milli, unit_cost, 1000)`; without cost as BR-17; a costed line sets `last_cost_*` |
| Count increase d | +d | q > 0 and value > 0: `mulDiv(value, d, q)`; else last cost; else 0 with `cost_missing` |
| Void | +line qty | +line `cost_amount` |
| Restocked return of r of Q | +r | `mulDiv(cost_amount, r, Q)`; the return reaching Q takes the remainder (BR-12) |

Untracked products (`track_stock = false`) create no movements and have cost 0 without the flag.

## 9. Report sources

Definitions are BR-30; periods filter `business_date`; voided sales count only in the returns-and-voids list.

**Scope and comparison (Beranda and Laporan).** The scope is the active outlet; a user assigned to more than one outlet (owners: all, R1) may choose **Semua outlet**, which sums the assigned outlets. Stock figures stay per outlet: Beranda lists one low-stock item per outlet. Beranda periods are Hari ini, 7 hari and 30 hari ending today. The comparison baseline is the preceding period of the same length; for Hari ini it is kemarin up to the same WIB time, and the running hour or day is marked not final. A comparison is shown only when the baseline has data; otherwise the figure stands alone. Beranda reads bounded aggregates on page load and on a period or scope change, without polling or a cache layer, and every figure equals the report for the same period and scope (FT-RPT-02).

| Metric | Source |
|---|---|
| Penjualan kotor | Σ `sale_lines.line_amount` of COMPLETED sales |
| Diskon | Σ `sales.discount_amount` of COMPLETED sales |
| Retur | Σ `sale_returns.refund_amount` by return date |
| Penjualan bersih | kotor − diskon − retur |
| Transaksi, rata-rata | count of COMPLETED sales; Σ `grand_total` ÷ count |
| Per kategori (Beranda) | Σ `sale_lines.net_amount` of COMPLETED sales by the product's category − Σ return amounts by category and return date; adds up to penjualan bersih |
| Selisih kas (Beranda) | Σ `shifts.difference` of shifts CLOSED in the period (BR-09) |
| Shift berjalan (Beranda) | OPEN and COUNTED shifts in scope; the expected cash only of the COUNTED ones (BR-09) |
| Per metode | Σ `sale_payments.amount` of COMPLETED sales by method − Σ `refund_amount` by refund method and return date, of shifts that are not OPEN (`sales.shift_id`, `sale_returns.shift_id`; BR-09) |
| HPP, laba kotor (costing only) | Σ `sale_lines.cost_amount` of COMPLETED sales − Σ `sale_return_lines.cost_amount` where `restock`; lines with `cost_missing` flagged |
| Kasir dan shift | shifts with BR-09 figures; open and counted shifts listed first |
| Stok, stok menipis, nilai stok | `stock_balances` joined to active tracked products; low = minimum > 0 and qty ≤ minimum; value only with `reports.costing` |
| Produk terlaris | Σ `qty_milli` and Σ `net_amount` of COMPLETED sale lines minus returned quantities and amounts, by product |

## 10. Reference data and installation

- **`php artisan kasir:install`** (idempotent, run once in the application container after the first deployment, [07](07-DEPLOYMENT.md)): asks for or accepts `--outlet-code`, `--outlet-name`, `--owner-username`, `--owner-name`; creates the outlet if none exists, the reference data and the first owner with a generated temporary password printed once (`must_change_password`). It never prints or overwrites an existing owner. It also writes the `system_identity` row when none exists ([09 §4](09-DATA-PROTECTION.md)): `production` when `APP_ENV=production` or the database already holds a sale, otherwise `disposable`.
- **Reference data:** ATK units `pcs` Pcs, `rim` Rim, `pak` Pak, `ktk` Kotak, `lsn` Lusin, `btl` Botol, `rol` Rol, `lbr` Lembar (no decimals) and `m` Meter (decimals, for goods sold by length such as plastik sampul); payment methods Tunai (cash), QRIS, Transfer, Debit, Kartu kredit (no reference required by default; the Owner can change); `system_counters` row `catalog` = 1.
- **Demo data:** `DemoSeeder` for CI and the preview Codespace only (refuses to run in production; [COMMON-STANDARD §12.6](../COMMON-STANDARD.md#126-preview-environment)); fixtures are defined in [06](06-TEST-SECURITY.md).
- **Database defaults** (migration): database-level `statement_timeout = 30s` and `idle_in_transaction_session_timeout = 60s` as a safety net under the per-transaction limits of section 5.

## 11. Migrations, integrity and reconciliation

- **Forward-only** in production; `down()` exists for local use only. Rollback = previous image plus a forward fix; restoring a backup is for data loss only ([07](07-DEPLOYMENT.md)).
- **Expand, then contract:** old and new containers overlap during a rolling update, so a release may only add tables, nullable or defaulted columns and indexes; renames and removals ship one release after the code stops using them. Large indexes use `CREATE INDEX CONCURRENTLY` in a non-transactional migration.
- **Production migrations run only through `php artisan kasir:migrate --expect=<hash>`** ([09 §5](09-DATA-PROTECTION.md#5-schema-changes)), as `kasir_migrator` acting as `kasir_owner`, after the owner authorizes them; plain `migrate` is refused on a production database. CI and the image smoke migrate disposable databases with `migrate --force --isolated`. `/up` answers 503 while migration files exist that the database lacks.
- **`php artisan kasir:integrity`** runs read-only in one `REPEATABLE READ` snapshot and checks INV-01 to INV-04, INV-06, INV-07, COST-01, sequence ≥ highest used number, that the outlet code matches all its document numbers, and that every `photo_sha256` has its three files on the volume. Output is a pass/fail line per check; exit code 1 on any failure; `--json` for machines; `--db-url=` checks another database and `--files=` another file folder (restore drills). It runs after every deployment (result in the deploy log) and before and after any data-changing migration or restore.
- **Reconciliation:** `kasir:integrity --snapshot` adds row counts and money and quantity totals per table; the release checklist compares the snapshots before and after a data-changing migration (they must match except for intended changes).

## 12. Limits

| Item | Limit |
|---|---|
| Any money input (price, cost, payment, discount, float, cash in/out) | Rp 0 to Rp 999.999.999: one constant, `App\Support\Money::MAX` (front end `MAX_MONEY` in `resources/js/lib/money.ts`), used by every validation and the import; the database checks it on `products.price`, `shifts.opening_float` and `cash_movements.amount` (KASIR-DEF-009). The counted cash of a shift is a drawer total, not an input amount: up to Rp 999.999.999.999 |
| Line quantity | ≤ 99.999 base units, ≤ 3 decimals (decimals only for units that allow them) |
| Cart lines | ≤ 200 |
| Receiving or issue lines | ≤ 300 |
| Count lines | ≤ 5,000 (A-4) |
| Discount percent | 0,01–100,00 |
| Import file | ≤ 2 MB, ≤ 5,000 rows |
| Product photo | One per product; JPG, PNG or WebP; the file the server receives, after the browser shrink, ≤ 10 MB and ≤ 24 megapixels (COMMON-STANDARD §3.7) |

Computed totals stay far below the `bigint` range within these limits; intermediate products use `brick/math` (server) and `BigInt` (browser).

## 13. Audit event catalog

| Area | Events (BR-26) |
|---|---|
| Sign-in | `auth.login`, `auth.login_failed` (username tried, no password), `auth.logout`, `auth.password_changed`, `auth.two_factor_changed` |
| Users | `user.created`, `user.updated` (role and outlet changes in `data`), `user.password_reset`, `user.deactivated`, `user.activated`, `user.pin_changed` |
| Catalog | `product.created`, `product.updated`, `product.price_changed` (old, new), `product.deactivated`, `product.activated`, `product.barcode_added`, `product.barcode_removed`, `product.pack_added`, `product.pack_updated`, `product.pack_removed` (name, factor, deactivated), `product.photo_set`, `product.photo_removed`, `product.quick_registered` (mode), `category.created`, `category.updated`, `category.deactivated`, `category.activated`, `import.completed` |
| Selling | `sale.completed`, `sale.discounted` (approver), `sale.voided`, `sale.returned` |
| Shift and cash | `shift.opened`, `shift.counted`, `shift.recounted`, `shift.resumed`, `shift.closed` (difference), `cash.moved` (direction, reason) |
| Stock | `stock.received`, `stock.issued`, `stock.receipt_cancelled`, `stock_count.started`, `stock_count.reviewed`, `stock_count.line_changed` (after the review: old and new quantity), `stock_count.posted`, `stock_count.cancelled` |
| Settings | `outlet.updated`, `payment_method.created`, `payment_method.updated`, `payment_method.toggled`, `unit.created`, `unit.updated`, `numbering.raised` (after a restore: outlet, type, date, old and new number), `schema.migrated` (`kasir:migrate`: migration names and their hash) |
| Backup | `backup.key_set` (key id, previous key id; never the code), `backup.requested` (kind), `backup.downloaded` (package name), `backup.transfer` (stage, method, drive label) |
| Recovery | `backup.uploaded` (name, size, key id), `recovery.requested` (mode, source, key id; never the code), `recovery.confirmed` (mode, key id, package origin and whether the Owner confirmed an unsigned origin), `recovery.cancelled`, `recovery.completed` (previous database and files folder, numbering result, backup key kept), `backup.key_kept` (the package's active key differed: the key active before the recovery stays active; both key ids), `recovery.drill_passed`, `recovery.failed` (reason), `numbering.unblocked` (`kasir:numbering-floor --unblock`: who ran it and the register state) |
| Approvals | `approval.granted`, `approval.failed` (attempts left or locked) |
