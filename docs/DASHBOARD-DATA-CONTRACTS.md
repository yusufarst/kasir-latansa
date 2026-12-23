# Dashboard data contracts (Beranda)

The data that `GET /dashboard` gives the page, for the frontend overhaul (owner reset 2026-12-11, REV-07, REV-08, REV-12). The server owns every figure; the page only formats and arranges it. Types: `resources/js/lib/reports.ts` (`ExecutiveProps`, `OperationalProps`, `DateRangeProps`, `StockHealth`). Example with synthetic data: [`contracts/dashboard.example.json`](../contracts/dashboard.example.json), checked against the real response by `tests/Feature/DashboardContractTest.php` and against the types by `tests/js/dashboard-contract.test.ts`.

Sources of truth stay where they are: metric definitions in `docs/01-PRODUCT.md` BR-30 and `docs/03-DATABASE.md` §9, permissions in `contracts/permissions.json`, the route in `contracts/actions.json`. This file explains how they reach the page.

## 1. Request, composition and permissions

| | |
|---|---|
| Route | `GET /dashboard` (`dashboard`), permission `reports.view`, Inertia page `dashboard` |
| Query | `period` (one of §2), `from`, `to` (`YYYY-MM-DD`, WIB, for `custom`). Anything else is ignored. |
| Scope | The current outlet only (`ResolveOutlet`; the outlet switcher changes it). Every figure is for that outlet. |
| Owner | `composition: "executive"` (W-12): figures, trend, mix, top products, attention, stock health, costing |
| Admin Operasional | `composition: "operational"` (W-12A): today's work queues, open shifts, recent documents; no period and no sales figures (the only amount is today's cash difference on `HOME-ATTN-CASH`, with `shift.manage`) |
| Kasir | No Beranda; the start page is the counter (`pos.index`) |

Props present only with a permission are `null` or `[]` otherwise, never a placeholder: `costing` (`reports.costing` and flag `KASIR_COSTING`), `stock` (`stock.view`), `stock.value` (costing), `openShifts` and the cash item (`shift.manage`), `recent` (`sales.view_all`), queues per the permission of the list they open. `can` lists what the viewer may open, so a figure links only where its target is allowed.

BR-09, blind count: `openShifts[].expectedCash` is `null` for every viewer while the shift is OPEN; it is sent once the shift is counted. `mix.payments` leaves out the shifts still OPEN for the same reason.

## 2. Periods and ranges

Calendar dates are WIB (Asia/Jakarta), inclusive on both ends, filtered on each sale's `business_date`. `range` (type `DateRangeProps`) is the resolved period; `period` keeps the earlier short form for compatibility.

| `period` | Range | Comparison baseline | Trend buckets |
|---|---|---|---|
| `today` (default) | today | yesterday **up to the same time** (`baselineUntil`) | hour |
| `yesterday` | yesterday | the day before | hour |
| `7d`, `30d` | the last 7 or 30 days including today | the 7 or 30 days before | day |
| `this_month` | 1st of the month to today | the previous month, same number of days (clamped to its end) | day |
| `last_month` | the previous calendar month | the month before | day |
| `this_quarter` | first day of the quarter to today | the previous quarter, same number of days (clamped) | day |
| `this_year` | 1 January to today | the previous year to the same date (29 February clamped) | month |
| `last_year` | the previous calendar year | the year before | month |
| `custom` | `from` to `to` | the same number of days right before `from` | hour for 1 day, day up to 92 days, month above |

Custom ranges: both dates required, valid calendar dates, `to` not before `from`, not after today, `from` not before 2020-01-01, at most 366 days. A refused request still answers 200 with today's data and `range.error = { field, message }` in Indonesian (for example `{"field":"to","message":"Rentang paling lama 366 hari."}`); show the message beside the field and keep the user's input. `period` without dates and with `from`/`to` present is read as `custom`.

`range.partial` is true when the range ends today (figures still move). `range.query` is the query string that reproduces the range: keep it on links that should stay in the same period. `range.presets`, `range.maxDays` and `range.earliest` are what a range picker needs; do not hard-code them.

The Laporan page (`GET /reports`) accepts the same `period` presets when no `from`/`to` is given, so a drilldown can pass the range on.

## 3. Executive figures (`kpis`, `summary`, `costing`)

All money is integer rupiah; display only through `formatMoney`. No figure is computed in the browser.

| Key | Definition (BR-30) | Unit |
|---|---|---|
| `gross` | Penjualan kotor: Σ line amounts (`sales.subtotal`) of completed sales dated in the range | Rp |
| `discount` | Diskon: Σ allocated discounts (`sales.discount_amount`) of those sales | Rp |
| `returns` | Retur: Σ refund amounts of returns dated in the range (by the return's business date) | Rp |
| `net` | `gross − discount − returns` (Penjualan bersih) | Rp |
| `transactions` | count of completed sales | sales |
| `average` | Σ grand totals ÷ `transactions`, exact integer rounding (`Money::mulDiv`); 0 without sales | Rp |
| `cash` | Σ cash differences of shifts closed in the range (+ over, − short); `closed` = shifts closed | Rp |
| `summary.voided`, `voidedTotal` | voided sales and their totals; never inside any sales figure | sales, Rp |
| `costing.cost` | HPP: Σ sale-line cost snapshots minus restocked return costs | Rp |
| `costing.profit` | `net − cost` (Laba kotor) | Rp |
| `costing.missingLines`, `missingProducts` | lines sold without a cost snapshot; never estimated | count |

Each `kpis.*` is `{ value, baseline }`. `baseline` is `null` when the comparison period has no sale and no return (no meaningful comparison: show no percentage), and a number otherwise, including 0. A percentage is display-only (`percentChange` in `lib/reports.ts`). `kpis.average.baseline` is `null` without baseline sales. `kpis.cash.baseline` is `null` when no shift closed in the baseline. `costing.baseline` holds the baseline's costing, or `null`.

Zero versus none: `value: 0` is a real zero for the range. An empty range has `summary.transactions = 0` and `summary.returns = 0`: show the empty state of the period with its next step, not a chart of zeros.

## 4. Series (`trend`, `mix`, `top`)

`trend = { unit, points[] }`, `unit` one of `hour`, `day`, `month`. Each point: `label` (`"09:00"`, `"2026-12-04"` or `"2026-12"`), `value` (net sales of the bucket; `null` for an hour that has not started yet today), `baseline` (the same position in the baseline; `null` where the baseline has no such position, for example day 31 against a 30-day month), `final` (false for the bucket still running). Points are aligned by position, so a chart draws `value` and `baseline` on the same axis; Σ of the `value`s equals `kpis.net.value`.

`mix.payments[] = { method, kind, amount }`: payments of completed sales minus refunds by refund method, of the shifts whose cash is counted; `mix.uncounted` is the number of shifts left out, and with 0 the payments add up to `net`. `mix.categories[] = { category, amount }`: net line amounts minus returns by the product's current category; they add up to `net` ("Tanpa kategori" for none). `top[]`: the five best products by net amount, `{ productId, code, name, photo, unit, qtyMilli, amount }`; `qtyMilli` is thousandths of the unit (`formatQtyUnit`), `photo` a hash for `thumbUrl`, or `null`.

## 5. Stock health (`stock`)

Counted with exactly the base and filters of the stock list (`StockController`), so each number equals the list it opens: tracked products that are active or still hold stock. `empty` qty = 0; `negative` qty < 0; `low` active with a minimum and qty ≤ minimum (includes empty and negative ones, as the list does). `inStock = { numerator, denominator }` = products with qty > 0 out of `tracked`: show it as a fraction or a bar, never as a recomputed figure. `value`: stock value at moving-average cost (Σ positive balances), only with costing, else `null`. `drilldown`: `stock.index` with `filter=low|empty|negative`.

## 6. Attention and queues

`attention[]` (executive, most serious first) and `queues[]` (operational) share one shape: `{ id, count, route, params, outlet?, total?, warnings? }`. `id` is the contract action (`HOME-ATTN-BACKUP`, `HOME-ATTN-CASH`, `HOME-ATTN-NEG`, `HOME-ATTN-VOIDS`, `HOME-ATTN-LOW`, `HOME-ATTN-COUNT`, `HOME-ATTN-UNPRICED`, `HOME-ATTN-NOPIN`, `HOME-OPS-NOPHOTO`); `queueText()` in `lib/reports.ts` gives its Indonesian text. `route` and `params` open the list that shows the same `count`. An item exists only when its count is above zero and the viewer may open its list. `HOME-ATTN-CASH` carries `total`, the signed sum of the cash differences (period for the Owner, today for Admin Operasional), and opens the shift itself when there is only one. `HOME-ATTN-BACKUP` (Owner, `backup.manage`) comes first: `warnings` holds the codes Backup & Pemulihan shows (docs/09 §6.4, §11), `count` is their number, and it opens `admin.backup.index`.

`openShifts[] = { id, status, openedAt, cashier, outlet, expectedCash }` (BR-09 above). `recent[]`: the last five completed sales `{ number, total, at, cashier }`. `setup[]`: the setup checklist, only items the viewer can act on; `done: null` means the browser decides (device test).

## 7. Performance and freshness

Each request runs a fixed number of aggregate queries, whatever the number of sales (FT-RPT-02); no polling. The page is fresh on each visit; a partial reload (`router.reload({ only: [...] })`) is the way to refresh figures without losing state. Changing the period is an Inertia visit with `preserveState` and `preserveScroll`, never a full page load (REV-10).

## 8. Drilldowns

| Figure | Opens (as linked today) |
|---|---|
| net, gross, discount, average | `reports.index` `tab=summary` with the same range |
| transactions | `sales.index` with the same range (`salesHref`, `sales.view_all`) |
| returns, voided | `reports.index` `tab=returns` |
| payments mix | `reports.index` `tab=payments` |
| categories mix, top products | `reports.index` `tab=products`; a product opens `products.edit` |
| costing | `reports.index` `tab=profit` (costing only) |
| cash | `shifts.index` `status=CLOSED` with the range (the attention item opens the shift when there is one) |
| stock health | `stock.index` with its filter |
| recent sale | `sales.show` |

Report tabs: `summary`, `products`, `payments`, `shifts`, `returns`, `stock`, `profit` (Owner with costing). Reports links come from `reportHref()` in `lib/report-links.ts`; keep them, they encode the range the same way the server reads it.

## 9. Example

[`contracts/dashboard.example.json`](../contracts/dashboard.example.json) holds an executive and an operational response for a synthetic stationery shop (no real people, prices or data). The PHP test compares the real response's keys and JSON types with it, so a change of shape fails CI until this file and the types follow.
