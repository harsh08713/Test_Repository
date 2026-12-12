# Formulas & Calculation Rules

> Single source of truth for every financial, loss and KPI calculation. Each formula maps to one method in a service class and has a unit test with hand-calculated fixtures. When a formula changes, bump its **version**, keep the old version for records already calculated under it, and log the change at the bottom of this file.

Conventions: amounts `decimal(18,2)`, unit cost/rate `decimal(18,4)`, quantity `decimal(18,3)`. Use PHP `bcmath` (or brick/math) — never floats. Round only at the final stored amount (half-up, 2 dp). All period filters use the document date in the company timezone.

---

## 1. Sales documents

| Key | Formula | Service |
|---|---|---|
| `line.base_qty` | qty × UOM conversion factor to base UOM | `UomService::toBase()` |
| `line.gross` | qty × rate | `GstCalculator` |
| `line.discount` | gross × discount % ÷ 100 (or fixed discount amount) | `GstCalculator` |
| `line.taxable` | gross − discount | `GstCalculator` |
| `line.tax` | intra-state: CGST = SGST = taxable × (GST % ÷ 2) ÷ 100 · inter-state: IGST = taxable × GST % ÷ 100. Intra-state when place-of-supply state = company location state. | `GstCalculator` |
| `line.total` | taxable + tax | `GstCalculator` |
| `doc.total` | Σ line.total + freight/other charges ± round-off | `GstCalculator` |
| `rate.lookup` | latest **approved** Rate Master row where item, location, UOM match and `effective_from ≤ date ≤ COALESCE(effective_to, ∞)`; tie-break: latest `effective_from`, then highest id. No row → validation error (no silent zero). | `RateService::getRate()` |
| `credit.exposure` | outstanding invoices + approved-not-invoiced SOs + this SO total | `CreditLimitService` |
| `credit.check` | exposure > credit limit → warn or block (company setting) | `CreditLimitService` |
| `grn.max_qty` | PO qty × (1 + item PO tolerance % ÷ 100) − already received | `StockService` |

---

## 2. Revenue & profitability (approved documents only)

| Key | Formula |
|---|---|
| `gross_sales` | Σ invoice `line.gross` (pre-tax) for approved invoices in period |
| `discounts` | Σ invoice `line.discount` |
| `returns` | Σ approved sales return / credit note taxable value in period |
| **`net_revenue`** v1 | gross_sales − discounts − returns |
| `cogs` | Σ invoice `line.cost_amount` − Σ returned `line.cost_amount` |
| `line.cost_amount` | base_qty × unit cost at posting (moving average or standard per company setting) — snapshot, never recalculated |
| **`gross_profit`** v1 | net_revenue − cogs |
| **`gross_margin_pct`** v1 | net_revenue = 0 → `null` (display "—"); else gross_profit ÷ net_revenue × 100 |
| `brand_profitability` | net_revenue, cogs, actual_loss, gross_profit, margin grouped by `items.brand_id` |
| `top_brand` | brand with the highest net_revenue in the period (tie → higher gross_profit) |
| `total_products` | count of **approved, active** items in scope |
| `active_templates` | count of industry templates enabled for the company |

Tax is excluded from all revenue figures.

---

## 3. Loss values (kept separate — never added together silently)

| Key | Formula |
|---|---|
| `impact_line.amount` | quantity × unit_cost (or formula key result) — stores `formula_key`, `formula_version`, assumptions |
| **`actual_loss`** | Σ `amount` of impact lines with `impact_type = actual` and `validation_state = validated`, on incidents not Rejected |
| **`estimated_exposure`** | Σ `amount` with `impact_type = exposure` (unconfirmed) |
| **`recoverable_opportunity`** | Σ `amount` with `impact_type = opportunity`; must carry assumptions, confidence %, target period |
| **`realised_savings`** | Σ `verified_result_amount` of CAPA with status Verified — improvement vs approved baseline, adjusted for volume/mix where configured |
| `loss_rate` | loss ÷ configured denominator (output qty, net revenue, material input, operating hours); denominator = 0 → `null` |
| `recurrence` | count of incidents with same category + location + item within rolling 90 days |

**Double-counting rules**
1. Totals sum impact **line ids** (DISTINCT), never incident × line joins.
2. Incidents linked to the same `source_type + source_id` are de-duplicated: only the primary incident's lines count; duplicates are linked and excluded.
3. Recalculation supersedes old lines (`superseded_at` set); only non-superseded lines count.

---

## 4. Default impact formulas (by formula key)

| Formula key | Calculation |
|---|---|
| `material_cost` | qty_lost × item unit cost |
| `scrap_net` | qty_scrapped × unit cost − salvage value |
| `expiry` | expired qty × unit cost |
| `downtime` | downtime hours × cost per hour (location setting) + lost output × contribution margin per unit |
| `rework` | rework hours × labour rate + extra material cost |
| `warranty` | claim count × average claim cost |
| `markdown` | (original price − markdown price) × qty sold |
| `shrinkage` | (book qty − physical qty) × unit cost |
| `billing_leakage` | billable value − billed value |
| `energy_excess` | (actual units − standard units) × tariff |
| `sla_penalty` | penalty per breach × breaches |
| `manual` | user-entered amount with mandatory assumption note |

---

## 5. KPI definitions (seeded per industry template)

Formula: **value = numerator ÷ denominator × multiplier**; thresholds green / amber / red by `direction` (higher-is-better or lower-is-better).

| KPI | Numerator / denominator |
|---|---|
| OEE % | availability × performance × quality × 100 |
| Availability % | run time ÷ planned production time × 100 |
| First-pass yield % | units passed first time ÷ units started × 100 |
| Process yield % | good output qty ÷ input qty × 100 |
| Fabric utilisation % | fabric used in garments ÷ fabric issued × 100 |
| Expiry exposure | Σ (qty × unit cost) of batches expiring within N days |
| Fill-weight variance % | (avg actual − target) ÷ target × 100 |
| Recovery rate % | metal recovered ÷ metal in feed × 100 |
| Energy per tonne | kWh (or fuel) ÷ tonnes produced |
| Distribution loss % | (energy input − energy billed) ÷ energy input × 100 |
| Cost variance % | (actual cost − budget) ÷ budget × 100 |
| On-time delivery % | on-time deliveries ÷ total deliveries × 100 |
| Damage rate % | damaged units ÷ units shipped × 100 |
| Yield per acre | harvest qty ÷ acres |
| Shrinkage % | shrinkage value ÷ net revenue × 100 |
| Bed / room occupancy % | occupied bed/room-nights ÷ available × 100 |
| Billable utilisation % | billable hours ÷ available hours × 100 |
| SLA compliance % | tickets within SLA ÷ total tickets × 100 |
| CAPA overdue | count of open CAPA past due date |

Any denominator = 0 → `null`, shown as "—" with tooltip "No data for period".

---

## 6. CRM metrics

| Key | Formula |
|---|---|
| Lead conversion % | leads converted to deal ÷ leads created in period × 100 |
| Quotation conversion % | quotations converted to SO ÷ approved quotations × 100 |
| Target achievement % | approved SO value (or qty) ÷ target × 100 |
| Route adherence % | planned stops visited (within geofence) ÷ planned stops × 100 |
| Geofence distance | haversine(lat1, lng1, lat2, lng2), Earth radius 6,371,000 m; inside if distance ≤ stop radius |

---

## Change log

| Date | Key | Old → new version | Reason | Approved by |
|---|---|---|---|---|
| | | | | |

---

## Implementation notes (added as built)

| Key | Rule as built | Version | Where |
|---|---|---|---|
| KPI status (green / amber / red) | Higher-is-better: value ≥ green → green; else value ≥ amber → amber; else red. Lower-is-better: value ≤ green → green; ≤ amber → amber; else red. No value, or no green/amber threshold → no status. `threshold_red` is stored for display and ordering only (green is the good side of amber, amber of red; the service refuses thresholds out of order). Comparisons use bcmath at 4 decimals. The thresholds in the 15 seeded templates are **starting examples, not industry standards**; a company sets its own. | 1 | `IndustryTemplateService::status()` / `setKpiThresholds()` |
| Template field validation | `number` whole (≤15 digits), `decimal` ≤4 decimals, optional `min`/`max` (bcmath), `date` `YYYY-MM-DD` and a real calendar date, `datetime` `YYYY-MM-DD HH:MM`, `select`/`multiselect` only from the listed options, `boolean` yes/no, `text` ≤ `max_length` (default 500). An unknown key is refused, not dropped. | 1 | `IndustryTemplateService::validateFields()` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-10-18 | KPI status | – → v1 | first implementation (Loss Intelligence L1) | pending owner review |

| Key | Rule as built | Version | Where |
|---|---|---|---|
| `line.cost_amount` | quantity × `unit_cost`, half-up paise, where `unit_cost` = the item's standard cost per base unit × the line unit's conversion factor (4 decimals, half up), copied once when the invoice is made. No item cost → empty, never zero. | 1 | `CostResolver::unitCost()`, `InvoiceGenerator` |
| Return line figures | `TaxService::line()` on the returned quantity with the invoice line's rate, discount % and GST rate and the invoice's supply type; so a whole line returned equals the invoice line. Cost = returned quantity × the invoice line's `unit_cost`. | 1 | `SalesReturnService::preview()` |
| `net_revenue`, `cogs`, `gross_profit`, `gross_margin_pct` | As §2 above, over issued invoices and **approved** returns dated in the period; margin `null` at zero revenue (2 decimals, half up away from zero); lines with no cost are counted, not read as zero. | 1 | `NetRevenueCalculator::forPeriod()` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-10-18 | cost, return and net-revenue figures | – → v1 | first implementation (Loss Intelligence L2) | pending owner review |

| Key | Rule as built | Version | Where |
|---|---|---|---|
| `grn.max_qty` | per order line: base quantity × (1 + tolerance % ÷ 100), **truncated** to 3 decimals (the tolerance never rounds in the supplier's favour), less the base quantity received (accepted + rejected) on receipts that are pending or approved; never below zero. The tolerance is the item's, copied onto the order line when the order is made. | 1 | `PurchaseOrderService::remaining()` |
| GRN unit cost | order line rate ÷ the line unit's conversion factor, half up to 4 decimals (cost per base unit) | 1 | `GrnService` |
| Moving average (per pool = branch × item × batch) | in: value += round2(quantity × unit cost); out: value −= round2(pool value × quantity ÷ pool quantity), and the **whole** remaining value when the pool empties; unit cost shown = pool value ÷ pool quantity (4 decimals). A transfer arrives at the value that left. | 1 | `StockService::apply()` |
| Moving-average cost of a sale | Σ value ÷ Σ quantity of the item's pools with stock at the invoice's branch, else in the whole company; else the standard cost (half up, 4 decimals), × the sold unit's factor | 1 | `StockQuery::averageCost()`, `CostResolver` |
| `expiry_exposure` | Σ value of balances whose batch expires within N days of today, **or has already expired** (still in stock) | 1 | `StockQuery::expiryExposure()` |
| Reorder suggestion | when on hand + due on approved open orders ≤ reorder level: maximum − (on hand + due); due = Σ max(0, ordered base − received base) | 1 | `ReorderSuggestions` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-10-18 | grn.max_qty, moving average, expiry_exposure, reorder | – → v1 | first implementation (Loss Intelligence L3) | pending owner review |

| Key | Rule as built | Version | Where |
|---|---|---|---|
| §4 impact formulas | as the table in §4; inputs: quantity 3 dp, cost 4 dp, money 2 dp, counts whole; bcmath at 8 dp, rounded once, half up to paise; a negative result is refused. `downtime` without lost output is hours × cost per hour; `shrinkage` quantity is book − physical | 1 | `LossCalculationService::calculate()` |
| §3 `actual_loss`, `estimated_exposure`, `recoverable_opportunity` | current (not superseded) lines of incidents that are not duplicates and not rejected, occurred in the period; actual = validated only; exposure and opportunity = not rejected. Summed from the lines table by incident id | 1 | `LossFigures::forPeriod()` |
| §3 `realised_savings` | Σ `verified_result_amount` of actions **verified** in the period, on incidents that are not duplicates and not rejected | 1 | `LossFigures::forPeriod()` |
| Loss Pareto | validated actual by category, largest first; cumulative % = running total ÷ total × 100 (2 dp, half up); none when the total is 0 | 1 | `LossFigures::pareto()` |
| Budget variance | variance = actual − budget; variance % = variance ÷ budget × 100 (2 dp, half up away from zero), none when budget = 0. Budget = approved budgets for the months in the period; actual = validated current actual lines of incidents charged to the cost centre (not duplicates, not rejected), by category, or all categories for a no-category budget | 1 | `BudgetVsActual::forPeriod()` |
| `brand_profitability` / profitability by product, brand, site | §2 per row: net revenue = gross − discounts − approved returns; cost = invoiced − returned line cost; profit = net − cost; margin = profit ÷ net × 100 (none at 0); actual loss beside, not subtracted; rows with an unknown cost are flagged | 1 | `Profitability::by()` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-10-18 | §3, §4, Pareto | – → v1 | first implementation (Loss Intelligence L4) | pending owner review |
| 2026-10-18 | budget variance, profitability | – → v1 | first implementation (Loss Intelligence L5) | pending owner review |

## Stock counts (I1)

| Key | Rule as built | Where |
|---|---|---|
| `stock_count.difference` | counted − book, per line, in the item's base unit (3 dp); none until counted | `StockCountFigures::DIFFERENCE_SQL` |
| `stock_count.value` | difference × the line's unit cost (the pool's average when the line was made — value ÷ quantity, half up to 4 dp — else the standard cost, else a typed cost), `ROUND(…, 2)`: half away from zero; none without a cost. An estimate: a shortage is posted at the pool's average when posted | `StockCountFigures::VALUE_SQL` |
| `stock_count.gross_variance` | Σ shortage values (as positive) + Σ excess values — what a value-based approval level compares | `StockCountFigures::summary()`, `StockCount::approvalAmount()` |
| `stock_count.accuracy` | (counted lines − lines with a difference) ÷ counted lines × 100, half up to 1 dp; none before a line is counted | `StockCountFigures::summary()` |
| Recount suggestion | a counted line where book = 0 and counted > 0, or \|difference\| × 100 > book × `stock_count.recount_percent` | `StockCountFigures::needingRecount()` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-11-24 | stock_count.* | – → v1 | first implementation (I1) | pending owner review |

## Maintenance (M1)

| Figure | Formula | Where |
|---|---|---|
| Downtime of a breakdown | minutes from `stopped_at` to `restored_at` (an open one: to now) | `MaintenanceFigures::forOrder` |
| Breakdowns (an asset, a period) | completed breakdown work orders with both moments, completed in the period | `MaintenanceFigures::forAsset`, report *Asset downtime* |
| Mean time to repair (MTTR) | total downtime ÷ number of those breakdowns (blank with none) | `MaintenanceFigures::forAsset` |
| Next due date of a schedule | the day the job was done + N days / weeks / months (month ends: 31 Jan + 1 month = 28 Feb) | `MaintenancePlan::dueAfter` |
| Spare-part value | what the stock ledger says the part issues were valued at (moving average at the time) | `MaintenanceFigures::partsValue` |

## Module dashboards (DB1)

| Figure | Formula | Where |
|---|---|---|
| `abc_class` | items with stock on hand ranked by its value, most valuable first (ties by item id); an item is **A** while the value of the items ranked before it is below `inventory.abc_a_percent` (80) % of the total, **B** below `inventory.abc_b_percent` (95) %, otherwise **C** — so the item that crosses a line stays in the class above; nothing has value → all C | `StockClassification::abc()` |
| `fsn_class` | out = Σ \|quantity\| of issues and transfers out in the last `inventory.fsn_days` (90) days; out = 0 → **non-moving**; out × 100 ≥ on hand × `inventory.fsn_fast_percent` (100) → **fast**; otherwise **slow** | `StockClassification::fsn()` |
| Yield by item (a period) | Σ good ÷ (Σ good + Σ rejected) × 100 of the output reported in the period, per item (2 dp, half up); never added across items | `ProductionDashboard` |
| Order price against standard | price per base unit = line amount ÷ base quantity; per unit = price − the item's current standard cost; on the line = amount − standard × base quantity (2 dp, half away from zero); lines of items with no standard cost are left out | `PurchaseDashboard` |
| Received value (a period) | Σ accepted base quantity × the receipt line's cost per base unit, approved receipts dated in the period | `PurchaseDashboard` |
| Late (production / maintenance / job work) | not finished and planned end / due date / expected return before today | `scopeLate` on each model |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-11-24 | abc_class, fsn_class, dashboard figures | – → v1 | first implementation (DB1) | pending owner review |

## Calls (CL1)

| Figure | Formula | Where |
|---|---|---|
| Talk time | Σ seconds of connected calls (a call that did not connect is kept with 0) | `CallFigures::totals` / `byPerson` |
| Average call | talk time ÷ connected calls that lasted any time (whole seconds, rounded down); none → blank | `CallFigures` |
| Missed | received calls missed or rejected; an outgoing call that did not connect is "not answered" (not answered, busy, rejected) | `CallFigures` |
| To call back | a received call missed or rejected in the last `calls.missed_window_days` (3) days with no later **connected** call with the same number by anyone in the company, as of now | `PhoneCall::scopeToReturn` |
| Time between calls (the brochure's "idle time") | per person and day: end of the last call (start + talk time) − start of the first call − talk time that day, never below 0; summed over the days | `CallFigures::byPerson` |
| Review score | Σ(weight × factor) ÷ Σ(weight of the checks that applied) × 100, factor done 1 / partly 0.5 / not done 0, "does not apply" left out; 2 dp, half up; nothing applied → blank | `CallFigures::score` |
| Check done % | average of 100 / 50 / 0 over the reviews that rated the check (not "does not apply") | `CallFigures::quality` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-11-25 | call figures, review score | – → v1 | first implementation (CL1) | pending owner review |

## Purchase returns (PR1)

| Figure | Formula | Where |
|---|---|---|
| Returnable of a receipt line | accepted (or rejected) quantity − Σ quantity of that line and kind on returns that are **pending or approved** (drafts and sent-back returns reserve nothing); goods from stock also ≤ what is on hand at the branch in that batch | `PurchaseReturnService::returnable` / `preview` |
| Line value (the debit) | base quantity × the receipt line's cost per base unit (the order's rate ÷ the unit factor), half up to the paisa; before GST | `PurchaseReturnService::preview` |
| Value leaving stock | the pool's moving average × quantity, like every outflow — it can differ from the debit when other receipts moved the average | `StockService::returnToSupplier` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-11-26 | purchase return value | – → v1 | first implementation (PR1) | pending owner review |

## Supplier quotations (PQ2)

| Figure | Formula | Where |
|---|---|---|
| Valid quotation | the supplier quoted and its valid-until date (if any) is today or later | `RfqComparison::compare` |
| Line amount | quantity of the line × the quoted rate, half up to the paisa (the purchase order's rounding) | `RfqComparison::amount` |
| Lowest valid rate | the smallest rate among valid quotations of the line (ties: every supplier at it is lowest); kept on the line when it is decided | `RfqComparison::compare`, `rfq_items.lowest_rate` |
| % above the lowest | (rate − lowest) ÷ lowest × 100, one decimal | `RfqComparison::compare` |

## Deliveries (DL1)

| Figure | Formula | Where |
|---|---|---|
| Time to deliver | delivered − dispatched, in hours (one decimal) and as days + hours; only a delivered shipment that was dispatched | `ShipmentFigures::hours` / `took`, `HOURS_SQL` |
| On time | delivered on or before the promised date (the date, not the hour) | `ShipmentFigures::onTime`, `ON_TIME_SQL` |
| Late | still on its way (booked … failed attempt) and the promised date is before today; days late = days since the promised date | `Shipment::scopeLate`, `ShipmentFigures::daysLate` |
| Carrier on-time share | on time ÷ delivered, of shipments dispatched in the period, one decimal | `ShipmentFigures::byCarrier` |

| Date | Key | Old → new | Reason | Approved by |
|---|---|---|---|---|
| 2026-11-28 | supplier quotation comparison | – → v1 | first implementation (PQ2) | pending owner review |
| 2026-11-30 | delivery time and on time | – → v1 | first implementation (DL1) | pending owner review |
