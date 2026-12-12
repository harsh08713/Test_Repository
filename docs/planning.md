# Supply planning and analysis (S1)

Added after comparing the product with another ERP's brochure (modules, key features and its list of MIS reports). The comparison showed the build already had most of what the brochure lists (CRM, sales and returns,
multi-level BOM, production, quality, maintenance, cost centres, scrap, tasks, WhatsApp / e-mail, Excel / PDF export, HR). What it lacked was the **planning and analysis layer on top of stock, purchasing and production**.
This slice adds it. Everything here is **read-only**: it proposes and reports; it orders, reserves and changes nothing.

Code: `app/Modules/Production/Services/MaterialPlanner.php`, `BomCosting.php`; `app/Modules/Procurement/Services/VendorPerformance.php`; `app/Modules/Inventory/Services/StockAging.php`;
seven reports in `app/Modules/Reports/Reports` (40 → 47 reports). No migration: nothing new is stored.

## Material plan (`/production/planning`)

*Material requirements planning and material shortage analysis, single order or cumulative.* Needs `production_order.view` **and** `stock.view`.

**Demand** — what the open production orders (draft, released, in progress) still need of each component: the quantity the order copied from its bill, less what has been issued. Optionally a **"what if we make…"**
quantity of a finished item that has an approved bill (up to five rows).

**Supply**, per item and branch — stock on hand that **can be used** (an expired batch or one in quarantine cannot; it is shown as "on hold"), what is still due from suppliers on approved, open purchase orders
(`ReorderSuggestions::dueOnOrders()`, the one place that is worked out; the reorder list reads it too), and what open production orders will still make of the item (planned less the good output reported).

**shortage = required − usable stock − due on orders − still to be made**, never below zero. All in each item's base unit, three decimals, bcmath.

**Multi-level** — a short item that has an approved, active bill of its own is *made*, so what it takes (`BomService::requirements()`, wastage included — the same formula as the explosion and the cost sheet) becomes demand for
its components, level by level, down to raw materials (at most `BomService::MAX_DEPTH` levels). Everything at a branch is netted against that branch's stock only.

**What it tells you per short item**: *Buy* or *Make*; the date it is **needed by** (the earliest start date of the orders that need it); the supplier last used and its lead time; the date to **order by** (needed-by less lead time) and
"already late" when that has passed; "arrives after it is needed" when what is due on order lands after the need date; an estimated purchase value at current cost (`CostResolver`); and **what it is needed for** (the orders and the
sub-assemblies, with quantities). A short item with **no cost** is counted and said so ("no cost"), never valued at zero.

**Scope**: every open order together, one order, or what-if. A branch can be chosen. A person sees only the branches they work in.

*Not time-phased.* It compares the whole requirement with everything on hand, due and being made; it does not forecast when stock will run out or schedule purchases by week. There is no reservation: two orders needing the same
stock are both shown as covered by it only when it covers them together (the plan adds their requirements first).

## Vendor performance (`/procurement/vendor-performance`, report `vendor-performance`)

Needs `purchase_order.view`. Each supplier over a period (default: the last twelve months): three marks out of 100, a weighted score and a grade (**A–D**, or *Not rated*).

| Mark | Worked out as |
|---|---|
| **Delivery** | receipt lines received on or before the order's expected date ÷ (receipt lines + lines still owing past their expected date). A line still open past its date counts as late, so a supplier is not rated well for the few things it did bring. |
| **Quality** | value of goods accepted ÷ value of everything received (accepted + rejected), at the order's cost. Valued, not counted, so a kilogram of one thing is never added to a box of another. |
| **Price** | value ordered ÷ the same quantities at the items' **standard cost** (only items that have one). At or below standard: 100; each 1 % above takes off `vendors.price_penalty` points (2), never below 0. |

**Score** = the weighted average (`vendors.weight_delivery` 40, `weight_quality` 40, `weight_price` 20) of the marks that could be worked out; a mark with nothing to measure is left out and the others share its weight; with none, the
supplier is *Not rated* (never zero). **Grade**: A from `vendors.grade_a` (85), B from `grade_b` (70), C from `grade_c` (50), else D. All of these are company settings (group *Vendor rating*).

Only **approved** receipts and **approved, uncancelled** orders count. Receipts are dated by their receipt date, orders by their order date, overdue lines by their expected date. It rates figures; it decides nothing about a supplier
(nothing is blocked, no order is held). Marks are strings with one decimal (half up); `VendorPerformance::marks()` and `grade()` are pure, so a figure can be checked by hand (`VendorPerformanceTest`).

## The seven new reports (Reports page; Excel / PDF export like the others)

| Report | Group | Needs | What it shows |
|---|---|---|---|
| **Material shortage** (`material-shortage`) | Production | `production_order.view` + `stock.view` | The material plan's own figures, cumulative over every open order; "only what is short" or "everything the orders need". |
| **Vendor performance** (`vendor-performance`) | Procurement | `purchase_order.view` | The scorecard above. |
| **Purchase rate analysis** (`purchase-rate-analysis`) | Procurement | `purchase_order.view` | Lowest, highest, quantity-weighted average and latest rate of each item from each supplier **per base unit** (a rate per box and per piece are comparable) and how the latest moved from the one before. |
| **Stock movement analysis** (`stock-movement-analysis`) | Inventory | `stock.view` | By item and branch: opening, received, found, transferred in, issued, returned to supplier, scrapped, lost, transferred out, closing — straight from the stock ledger, so they add up. |
| **Inventory aging** (`inventory-aging`) | Inventory | `stock.view` | The value of stock in each age band (0–30, 31–60, 61–90, 91–180, over 180 days) and the age of the oldest stock. |
| **Scrap analysis** (`scrap-analysis`) | Production | `stock.view` | Scrap by origin (scrapped from stock, rejected in production, rejected on receipt), item, branch and reason, with quantity and value. The three never overlap: a rejected unit never reaches stock. |
| **Product BOM costing** (`bom-cost-sheet`) | Production | `bom.view` + **`bom.view_cost`** | The material cost of each approved, active bill, the cost per unit and the variance against the item's standard cost. |

### Inventory aging — how age is worked out
Stock on hand is taken to be **the most recent arrivals** (first in, first out): 70 on hand after 140 arrived is the newest 70. An arrival is a receipt, stock found, or a transfer in (a transfer arrives as new stock on the day it is
booked). Each branch × item × batch pool is valued at its average cost and its bands add up to the balance **exactly** (rounding goes to the oldest part), so the total agrees with *Stock valuation*. A pool with no arrival on record (it
cannot normally happen) is shown as the oldest, never dropped.

### Product BOM costing and the cost sheet
Also shown as a **Cost sheet** panel on a bill's page. Component by component: raw materials are costed by `CostResolver` (the company's costing method: the stock's moving average, else the item's standard cost); a component that has a
bill of its own is **rolled up from that bill**, level by level. A component with no cost at all is left out of the total and counted — the bill is marked *incomplete* ("at least"), never understated by a zero. **Material only**:
labour and overhead are not on a bill, so they are not in the figure.

`bom.view_cost` is a new permission (the cost of every component is more than knowing the bill): default for Production Manager, Accounts User, Finance Controller, Management and Company Admin.

## Access, in one place

* A new permission, `bom.view_cost`. **Nothing else new**: the plan and the reports use existing permissions, so existing roles work at once — except that **a database that already has roles gets no `bom.view_cost`** until it is
  granted on the Roles screen (or the database is re-seeded): see the permission gotcha in `CLAUDE.md`.
* Every figure is limited to the branches the person works in (the models' scopes; `Location::query()` for the branch lists).
* The sidebar gets *Material plan* (Production) and *Vendor performance* (Procurement).

## Open for the owner

* **Time-phased MRP** (weekly buckets, planned orders with release dates, safety stock in the netting) and **reservation** of stock for an order.
* A purchase **requisition** or draft purchase order made from a shortage (today the page links to *New purchase order*; nothing is created for you).
* **Labour and overhead** in the cost sheet (needs routing and work centres, not built).
* Vendor rating: whether price should compare against the **last paid rate** instead of standard cost; a rejected receipt's **seriousness**; ISO-style supplier **evaluation forms** and re-evaluation dates; blocking a poor supplier.
* Aging by **FIFO layers from the actual consumption** (needs the issue to name the arrival it took) rather than the newest-arrivals assumption.
* Who should see the cost: `bom.view_cost` is a separate right on purpose; say if Production Operators should have it.
