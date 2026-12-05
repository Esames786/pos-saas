# DASHBOARD-CASH-RETURNS-1 — Cash / Card tiles and Top 5 keep a partly returned bill (5 Dec 2026)

## The finding (business developer, 3 Dec, read-only)

The dashboard's **Cash Today** and **Card/Bank Today** tiles, and the **Top 5 Products Today** card, count only
bills whose status is `paid`. Any return turns a bill into `partially_returned` or `returned`, so the WHOLE bill
leaves the tile instead of just the money handed back.

Live proof (a restaurant tenant, business day 3 Dec): Cash tile 5,84,784. Correct figure = cash taken on
paid + partially_returned + returned bills 5,90,954 − cash refunds 3,780 = **5,87,174**. The gap 2,390 is exactly
the part customers kept on 3 partly returned bills (600 + 1,050 + 740). The Today's Sales tile
(`SalesReportService::todayStats`) already gets this right (net 5,87,173.5).

Same class of fault as DASHBOARD-7DAY-POPULATION-1 (2 Sep), which fixed the "Last 7 Days" card.

## The rule (one answer for the whole dashboard)

- Population = `SalesReportEngine::POPULATION` (paid, partially_returned, returned) — the one every report uses.
- **Cash Today** = cash payments on those bills today − posted refunds today whose `refund_method = cash`.
- **Card/Bank Today** = card + bank_transfer payments − posted refunds today by `card` or `bank_transfer`.
  (`other` refunds touch neither tile, the same as `other` payments.)
- Refunds use the same window as the Today's Sales tile: posted returns by their business day
  (`COALESCE(business_date, DATE(return_date))`), branch filter, user scope (`UserDataScope::applyToReturns`).
  The refund figure is `refund_amount` — the money that actually left — as the report engine's cash refunds do.
- **Top 5** = same population; each line counts only what was kept: quantity × (1 − returned/qty), revenue
  pro-rata the same way. A fully returned line counts nothing; a product that nets to nothing drops off the list.

One authority: the refund query lives in `SalesReportService` (`todayReturnsQuery()`), shared by `todayStats()`
and the new `todayRefundsByMethod()`, so the tile and the cash/card split can never use different windows.

## Impact (from the system map, `docs/system-map/system-map.json`)

- **Tables read (no writes):** `sales_orders`, `sale_payments`, `payment_methods`, `sales_returns`,
  `sales_order_lines`. Nothing is written; no ledger, journal, stock or shift is touched.
- **Screens:** `tenant.dashboard` only (Cash Today, Card/Bank Today, Top 5 Products Today). The Today's Sales
  tile keeps its figure (same arithmetic, now through a shared helper). Reports, shift close, cash book: untouched.
- **Code:** `DashboardController::__invoke` (3 queries), `SalesReportService` (helper + new method).
- **No route, migration, permission or Master switch.** No Edge package impact (the appliance has no dashboard).
- **Tests:** new `DashboardCashReturnsMySqlTest` (through the real `/dashboard` route); re-run
  `DashboardSevenDayPopulationMySqlTest`, `DashboardOpenBillsMySqlTest`, `DashboardSalesScopeMySqlTest`,
  `DashboardOperatingBusinessDateMySqlTest`, `DashboardDetailsScopeMySqlTest`, `DashboardCardsWhenUsedMySqlTest`,
  `DashboardCategoryTodayMySqlTest`.

## Results

**New test** `DashboardCashReturnsMySqlTest` (MySQL, through `GET /dashboard`, figures read from the view data):
**7/7 green, 21 assertions.**

| # | Case | Expected |
|---|------|----------|
| 1 | Cash bills 1,000 + 500 (partly returned, 120 refunded in cash) | Cash 1,380 |
| 2 | Cash bills 1,000 + 740 (fully returned, 740 refunded in cash) | Cash 1,000 |
| 3 | All-cash day: 1,000 + 600 (200 back) + 300 (all back) | Cash 1,400 = Today's Sales net |
| 4 | Card bills 2,000 + 900 (150 refunded to card) | Card 2,750, Cash 0 |
| 5 | Cash bill 1,000, 100 refunded by bank transfer | Cash 1,000, Card −100 |
| 6 | Cancelled cash refund 100 + `other` refund 50 | Cash 1,000, Card 0 |
| 7 | Top 5: Rice 4 + 2 (1 back), Tea 3 (all back) | Rice qty 5, revenue 1,250; Tea not listed |

**Sabotage proof:** with the old `DashboardController` put back over the fix, **6 of 7 go red**
(1,000 vs 1,380 · 1,000 vs 1,400 · 2,000 vs 2,750 · 0 vs 1,000 · 0 vs 1,000 · Rice 4 vs 5).
Case 2 passes on the old code by coincidence (a fully refunded bill drops out either way); it stays as the guard
that the fix never counts a fully returned bill. Fix restored → 7/7 green.

**Related suite** (Dashboard*, HideAmountsFromOperators, DealSplitReport, CateringCalendarEntitlementHttp,
SalesReport*, SalesAnalytics, ReportCenter*): **131/131 green, 672 assertions** (1 PHPUnit deprecation from an
existing file; the new test runs clean with `--display-phpunit-deprecations`).

**Read-only production proof** (the restaurant tenant from the finding, business day 3 Dec, run as `www-data`,
probe file removed afterwards, zero writes):

| | Old tile (paid only) | Payments on the population | Refunds by that method | New tile |
|---|---:|---:|---:|---:|
| Cash | 6,12,013.50 | 6,18,183.50 | 3,780.00 (6 cash returns) | **6,14,403.50** |
| Card/Bank | 0.00 | 0.00 | 0.00 | 0.00 |

New Cash tile − old = **2,390**, exactly the gap in the finding. New Cash tile = Today's Sales for the same day
(6,18,183.50 − 3,780.00 = 6,14,403.50). The finding's 5,84,784 / 5,87,174 were a mid-day snapshot; the day closed
higher and the gap stayed the same.

**System map** rebuilt: 250 tables / 441 FKs / 262 links / 762 screens, unchanged (no table, route or screen added).

**For a decision:** Top 5 revenue is cut pro-rata on the sale line (`line_total × kept share`), not taken from
the return lines' own amounts. The two agree unless a return was priced differently from the sale line.

## Live — 5 Dec 2026 ~14:30 UTC (7:30 PM PKT), prod `ffa571bf`

- Owner's word ("han kardo deploy"); origin == HEAD checked before `bash deploy.sh`, exit 0
  (log `/root/deploy-dashboard-cash-returns-2026-12-05-1430.log`), 13 tenants ok, 0 skipped.
- Permissions: 14 snapshots (master + 13 tenants) before = after, 0 lost, 0 gained. Smoke 13/13 the same (`tb_diff=0`,
  `neg_on_disallowed=0`, `department_negative=0`). Chart of accounts identical on all 13. Log ERRORs today 22 → 22
  (all the known tenant `jobs` table insert, see open items).
- Proof on the live dashboard (controller + Blade rendered as each Owner, read-only, probe removed): the restaurant
  tenant from the finding had 4 returned / partly returned bills on business day 5 Dec and 2,810 handed back in cash —
  Cash tile **3,41,847.50 = Today's Sales 3,41,847.50**. Three other live tenants render 200-equivalent with no return
  today (tile unchanged by design).
