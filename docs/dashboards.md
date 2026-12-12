# Module dashboards and the Today board (DB1)

Built after the owner shared screenshots of another manufacturing ERP's dashboards (a "Today" board of late and waiting work, and production, purchase and inventory dashboards). This follows the **design idea**, not that product: every figure is one this system already works out, and figures it cannot work out honestly are left off (see *Not built*).

**Read-only.** Nothing here writes, orders, reserves or moves anything. No new permission: each screen opens for whoever may open the list it summarises.

## Screens

| Screen | Address | Who | Built on |
|---|---|---|---|
| Today board (top of the home dashboard) | `/dashboard` | everyone; each tile only for whoever may open its list | `Analytics\Services\TodayBoard`, `Livewire\TodayPanel` |
| Production dashboard | `/production/dashboard` | `production_order.view` (policy `viewAny`) | `Production\Services\ProductionDashboard` |
| Purchase dashboard | `/procurement/dashboard` | `purchase_order.view` | `Procurement\Services\PurchaseDashboard` |
| Inventory dashboard | `/inventory/dashboard` | `stock.view` | `Inventory\Services\InventoryDashboard`, `StockClassification` |

The three dashboards are the first line of their menu sections. Production and purchase take a **period** (the analytics presets: this / last month, this quarter, this / last financial year, last 12 months) and a **branch**; inventory is a position today and takes a branch only. Both live in the address and are re-checked on every render (`ModuleDashboardFilters`): an unknown period falls back to this month, a branch the person does not work in to all their branches.

## Today board

One tile per kind of late or waiting work. A tile is shown only when the person may open the list it links to, and **its number is the number of rows that list shows behind the link** — the count and the list share one rule:

| Tile | Rule (one place) | Opens | Shown with |
|---|---|---|---|
| Waiting for your approval (+ "2 × Quotation · 1 × Purchase Order") | `ApprovalService::pendingFor()` | Approvals | everyone |
| Production orders past their planned end | `ProductionOrder::scopeLate` (draft / released / in progress, end date before today) | Production orders, *Past the planned end* | `viewAny` production orders |
| Maintenance work orders past due | `MaintenanceOrder::scopeLate` (the query form of `isOverdue()`) | Work orders, *Past due* | `viewAny` work orders |
| Job work past its expected return | `JobWorkOrder::scopeLate` (with the job worker, expected date before today) — the order's own date, **not** the GST one-year limit | Job work, *Past the expected return* | `viewAny` job work |
| Supplier deliveries overdue (+ "on N orders") | `ReorderSuggestions::openLines()` with an expected date before today | Purchase dashboard, *Overdue from suppliers* | `viewAny` purchase orders |
| Items to reorder | `ReorderSuggestions::forCompany()` at the person's branches | Reorder suggestions | `viewAny` purchase orders |
| Requisitions to order | `PurchaseRequisition::scopeToOrder` (approved, open, something still open) | Requisitions, *Approved, to order* | `viewAny` requisitions + `purchase_order.create` |
| Supplier quotations to decide | `Rfq::scopeToDecide` (sent, someone quoted, reply-by passed or nobody left to answer) | Supplier quotations, *Ready to decide* | `viewAny` requests + `rfq.award` |
| Batches expiring within N days / Expired batches still in stock | `Batch::scopeInStock` + `scopeExpiringWithin` / `scopeExpired`, N = `ExpiryWatch::windowDays()` | Batches & expiry, *expiring* / *expired* | `viewAny` batches (`stock.view`) |
| Failed inspections waiting for a decision | inspections in state `failed` | Inspections, *failed* | `viewAny` inspections |
| Follow-ups overdue | `FollowupAgenda::query()` pending, before now | Follow-ups, *Overdue* | `viewAny` follow-ups |
| Your tasks overdue | `TaskAccess::restrict()`, assigned to you, live, due before now | Tasks, *mine*, *overdue* | `viewAny` tasks |
| Support tickets nobody has taken | live tickets with no owner | Tickets, *Unassigned* | `viewAny` tickets |
| Leakage findings to review | open Radar findings | Leakage radar | `radar_finding.view` |

A tile with nothing in it is grey; a late one red, a "soon / waiting" one amber, approvals blue. Beside the tiles, **My notifications**: the latest six, *Mark all read*, and a click opens a notification's link (only a relative one, as the header bell does) and marks it read. The header bell's count follows (`notifications-read` event). The old three cards on the home page (approvals, branches, unread notifications) are folded into the board.

## Production dashboard

* **Cards**: open orders (draft, released, in progress); past their planned end (`scopeLate`); completed in the period (`completed_at`); output reports in the period; orders with rejects in the period; material issued to production orders in the period (the stock ledger's value of `production_issue` issues, as `ProductionFigures::materialValue` reads it per order).
* **Orders by state** (all orders; a slice opens the list in that state) and **released and completed by month** (six months to the end of the period, counts).
* **Late orders** (the longest late first, with what each still has to make: planned − good reported).
* **Yield by item** in the period: good ÷ (good + rejected) × 100, **per item** — quantities of different items are never added together, so there is no single "plant yield" or OEE figure.
* **Deliveries coming up for items you make** (only with `sales_order.view`, through `SalesOrderAccess`): approved, uncancelled sales orders due in the next 30 days whose item has a usable bill of materials, beside the stock on hand at the order's branch and what open production orders there will still make (`MaterialPlanner::stillToMake`, now public). It does not say whether an order is covered: sales take no stock yet (assumption 5), so that is the planner's call.

## Purchase dashboard

* **Cards**: lines overdue from suppliers (and on how many orders), lines due today, orders with goods still due, purchase orders waiting for approval, value ordered in the period (approved, not cancelled, by `po_date`, before tax), value received in the period (accepted base quantity × the receipt's cost, approved receipts by `grn_date`).
* **Ordered and received by month** (six months to the end of the period) and **top suppliers by value ordered** in the period.
* **Overdue from suppliers**: the oldest first — order, supplier, item, still due (base units), expected date, days late. "Still due" is only `ReorderSuggestions::openLines()` (the reorder list, the material plan and the vendor scorecard read the same lines); its rows now also carry the order id and number and the item name.
* **Order prices against standard cost** (also needs `item.view`, as the item page shows the standard cost): order lines in the period priced away from the item's **current** standard cost — price per base unit (amount ÷ base quantity), standard, difference per unit and on the line (amount − standard × base quantity), the largest difference in value first, 20 at most. Items with no standard cost are left out, as in the Radar's price detector and the vendor scorecard.

## Inventory dashboard

* **Cards**: stock value (on hand at moving average); items in stock; to reorder (the reorder list at the person's branches — at or below reorder level counting what is on order); out of stock (item × branch with stock levels set, an approved active item, nothing on hand); batches expiring within the window and their exposure (`StockQuery::expiryExposure`, which includes what has already expired); expired batches still in stock.
* **Stock in and out**: value moved in and out each day of the last 30 days (a transfer is out of one branch and into another).
* **ABC classes** and **fast, slow and non-moving** (FORMULAS.md `abc_class`, `fsn_class`, worked out only by `StockClassification`), counts and value per class.
* **Batches by expiry** (expired, within 30, 31–60, 61–90, over 90 days, no expiry date — batches with stock), **stock value by branch**, **stock by age** (`StockAging` buckets: the stock on hand is the newest arrivals), **the top 10 items by value** with their classes, and the first reorder lines.

New settings (Company settings → Inventory): `inventory.abc_a_percent` (80), `inventory.abc_b_percent` (95), `inventory.fsn_days` (90), `inventory.fsn_fast_percent` (100).

## Lists that gained a filter

*Past the planned end* on production orders, *Past due* on maintenance work orders, *Past the expected return* on job work (`?state=late`, the model's `scopeLate`). The batch list's *expiring* / *expired* now use the batch scopes and `ExpiryWatch::windowDays()`, so it and the board cannot disagree.

## Not built (said here, not shown as zero)

* **Warehouses inside a branch.** Stock is kept per branch (`stock_balances`: branch × item × batch); a branch is the "warehouse". Stores within a branch (raw material, finished goods, quality hold…) change the stock ledger's key and every posting service — a separate phase if the owner wants it.
* **OEE, machine utilisation, availability and performance**: no machine run time or ideal cycle time is recorded (KPIs say "Not measured yet" for the same reason).
* **Sales orders past their delivery date, customer invoices past due, vendor bills past due**: there is no delivery note, no payment and no supplier bill in the system, so "late" cannot be known.
* **Negative stock**: refused by `StockService`, so there is never any to show.
* **Vendor quote comparison**: there are no supplier quotations.
* A dashboard **settings / layout** choice per person, and an inquiry (lead) trend by month on the sales dashboard.

## Open for the owner

* The ABC and fast / slow / non-moving lines (80 / 95 %, 90 days, 100 %) are common defaults, not the company's policy.
* What counts as movement for fast / slow / non-moving: issues and transfers out of the branch (not scrap, write-offs or count adjustments).
* Whether a draft order past its planned end should count as late (it does: it is late being planned).
* "Job work late" uses the order's expected return date; the GST one-year limit stays on the job work page and the ITC-04 working.
