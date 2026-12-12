# Electronics manufacturer demo – presentation guide

Demo company **Navtej Electronics Pvt Ltd** (code `NEL`), built by `ElectronicsDemoSeeder` through the real services and approvals, at the moments things
"happened", so every screen has history. It makes power electronics in its own factory at Sanand (online UPS, hybrid solar inverters, LiFePO4 battery
packs, LED street lights and drivers, smart energy meters; the control boards on its own SMT line), buys in six products to sell alongside them, and sells
through branches in Mumbai, Delhi and Bengaluru. Every firm, person, GSTIN, PAN, bank account and document number is fictitious. GST rates and HSN codes
are examples.

Load it: `php artisan db:seed --class="Database\Seeders\ElectronicsDemoSeeder"` (about 2 minutes; skipped if the company already has items; also part of
`migrate:fresh --seed` in development). The story is dated back from the day it is seeded (the last ~3 months), so load it shortly before a presentation.

Loaded into `zenvanta` on 2026-12-05 after a backup (`storage/app/backups/zenvanta-20261205-001022.sql.gz`), as company 5. That database's roles were made
before HC2, so the installed base was skipped at first. Later that day, with the owner's go-ahead and after a second backup (`zenvanta-20261205-080706.sql.gz`),
`RolePermissionSeeder` created the installed-base and upgrade-offer permissions, and each standard role was given its default HC2 rights. Every role now matches
`PermissionRegistry::defaultRoles()` exactly. Running the seeder again then added the 15 machines. Running it on a company that is already seeded adds the
installed base only if it is missing, and otherwise changes nothing.

**One owner over every company:** `OwnerAccessSeeder` (also run by `DatabaseSeeder`) makes the main demo's owner logins members of every active company, with
all branches: `admin@zenvanta.test` (Super Admin), `companyadmin@zenvanta.test` (Company Admin) and `management@zenvanta.test` (Management). From any of them,
pick Navtej Electronics in the company switcher; there is no need to sign in again. The `elx.*` logins stay in Navtej Electronics only.

The MD's login (Management + Finance Controller + Approver) sees approvals, orders, money and dashboards but not individual leads, deals, quotations, calls or
tasks — those belong to the sales roles, so show the pipeline from `elx.sales`.

## Logins (password `password`)

| Job | Login | Roles | What they find waiting |
|---|---|---|---|
| **Managing Director** | `elx.md@zenvanta.test` | Management, Finance Controller, Approver | ChargeGrid sales order at level 2 (₹10 lakh+), transformer PO at level 2 (₹5 lakh+), 2 payment vouchers |
| **Head – Sales** | `elx.sales@zenvanta.test` | Sales Manager | Navjeevan quotation and Konkan repeat order to approve, team pipeline, call reviews |
| Sales – Gujarat & OEM | `elx.bde.ahd@zenvanta.test` | BDE | Leads, Pinnacle Tower follow-up, Suryodaya installation ticket |
| Sales – Maharashtra | `elx.bde.mum@zenvanta.test` | BDE | Konkan, Skyline (lost), ChargeGrid |
| Sales – North | `elx.bde.del@zenvanta.test` | BDE | Capital Electricals, NCR Smart Infra quotation, Ganga Solar draft |
| Sales – South | `elx.bde.blr@zenvanta.test` | BDE | Deccan Power, Silicon Valley Tech Park delivery tomorrow |
| Inside sales | `elx.telecaller@zenvanta.test` | Tele-caller | My calls, call-backs, reviewed calls |
| Purchase | `elx.purchase@zenvanta.test` | Purchase User | Cell RFQ to decide, a draft PO, late lines, the reorder list |
| Stores & dispatch | `elx.store@zenvanta.test` | Inventory User | Shipments, transfers, batches, stock count |
| Production | `elx.production@zenvanta.test` | Production Manager | Two orders on the line, a planned lot, the material plan |
| SMT line lead | `elx.operator@zenvanta.test` | Production Operator | Issue material and report output |
| Quality | `elx.qa@zenvanta.test` | Quality/Loss Manager, Quality Inspector | An open meter inspection, two NCRs, losses |
| Accounts | `elx.accounts@zenvanta.test` | Accounts User | A goods receipt to check, PO at level 1, books, commission |
| Plant head | `elx.plant@zenvanta.test` | Operations User | Indent for spares to approve |
| Service manager | `elx.service@zenvanta.test` | Operations User | Tickets, the installed base and AMC cover ending |
| Maintenance | `elx.maintenance@zenvanta.test` | Maintenance Manager | Pick-and-place breakdown today, preventive schedules |
| HR | `elx.hr@zenvanta.test` | HR Manager | 25 employee files, one person serving notice |
| Delivery van | `elx.driver@zenvanta.test` | Delivery Staff | Tomorrow's delivery to Silicon Valley Tech Park |
| ERP administrator | `elx.admin@zenvanta.test` | Company Admin | Approves masters, BOMs, inspection plans, rates |

## What the demo contains

- **5 branches:** Ahmedabad head office & sales; the Sanand factory (main store); Mumbai (Bhiwandi), Delhi (Okhla) and Bengaluru (Peenya) warehouses, each
  outside Gujarat with its own GSTIN.
- **Masters:** 19 suppliers (distributors, PCB, magnetics, cells, VRLA, sheet metal, powder coater, packaging, OEMs) and 16 customers (distributors, solar EPCs, a
  power distribution company, a hospital, IT parks, an EV OEM, a tower company) with GSTIN, PAN, contacts and bank details; 2 banks; 68 items through the
  three-stage workflow — 14 finished goods (lot-tracked), 5 PCBAs, 47 components and spares; cells, VRLA batteries, solder paste and coating with a shelf life;
  a price list for every branch (70 approved rates); 10 cost centres.
- **Approval chains:** purchase orders — Accounts, then the MD from ₹5 lakh; sales orders — Head of Sales, then the MD from ₹10 lakh; every master and document
  by a second person.
- **Sales:** 37 leads from every source and in every stage, 15 deals (won, lost, negotiating, waiting), 13 quotations (sent, revised, accepted, declined,
  waiting for approval, draft), 13 sales orders (11 invoiced, one waiting for the MD, one for the Head of Sales), 11 invoices (CGST + SGST and IGST across
  states), 12 shipments (courier, transporter, our van, customer pick-up — delivered, in transit, booked, one late), a goods return and a credit note.
- **Purchase:** 4 indents, 2 supplier RFQs (one awarded to the dearer supplier with a reason, one waiting for a decision), 26 purchase orders (approved, waiting
  for level 1 or 2, draft, cancelled, late), 22 goods receipts with rejections, 3 debit notes.
- **Production:** 13 bills of materials in two levels (PCBA → product), 21 production orders — completed with yield and rejects, two in progress, one planned,
  one released without material; an IGBT shortage that held the inverter line.
- **Inventory:** stock moved from the factory to the branches, batch / lot tracking, an expired trial lot of solder paste (part scrapped), reorder levels, a
  posted stock count (two cartons short) and a blind cycle count in progress.
- **Job work:** UPS enclosures sent to a powder coater on a challan, received back in two lots, five still with the coater.
- **Quality:** 5 approved inspection plans (incoming cells and batteries, AOI, final test of UPS and meters); 10 inspections with lots held and released; two NCRs
  (solder bridging, UPS backup time) with rework, and a passed re-test.
- **Maintenance:** 9 factory assets, 5 preventive schedules, a reflow oven breakdown and a compressor repair (spares from stock), a pick-and-place breakdown open today.
- **Losses:** 4 incidents under the Electronics template (component shortage, assembly defect, test failure, an exposure) with loss budgets.
- **Service:** 7 tickets with SLAs (warranty, delivery, installation, complaint, AMC, billing), 15 machines at customers' sites with warranty and AMC cover,
  including another make's UPS and a charger not working.
- **CRM extras:** a field and an inside-sales team, 32 calls with two reviews, an assignment rule, 8 tasks; a commission scheme with last month's run approved.
- **HR:** 25 employee files with the reporting line (6 without a login), one on probation, one serving notice.
- **Books:** opening balances, every invoice and supplier bill as a journal (IGST from suppliers in other states), customer receipts, supplier payments, job
  work, freight, power, salaries and rent by cost centre, a reversal, 2 vouchers waiting for the MD and a draft — the trial balance balances.

## Modules to demonstrate

| # | Area | Where | What to show |
|---|---|---|---|
| 1 | Today board | `/` | Approvals waiting, late lines, reorder, expired stock, tickets, deliveries |
| 2 | Leads → deals | `/crm/leads`, `/crm/deals` | Sources, stages, follow-ups; Suryodaya's deal and its history |
| 3 | Quotations | `/sales/quotations` | Suryodaya: revision 0 superseded, revision 1 accepted; Skyline declined |
| 4 | Sales orders & invoices | `/sales/orders`, `/sales/invoices` | Two-level approval, invoice made on approval, IGST to Jaipur / Gurugram |
| 5 | Deliveries | `/deliveries` | Courier tracking steps, the late Delhi shipment, tomorrow's van |
| 6 | Returns | `/sales/returns` | DOA UPS returned; SMPS credit note |
| 7 | Purchase chain | `/procurement/requisitions` → `/procurement/rfqs` → `/procurement/orders` → `/procurement/receipts` → `/procurement/returns` | IGBT indent → RFQ (not lowest, reason) → PO → GRN; cells RFQ waiting |
| 8 | Production | `/production/boms`, `/production/orders`, `/production/planning`, `/production/dashboard` | Two-level BOM, required vs issued, yield, material plan for the planned lot |
| 9 | Inventory | `/inventory/stock`, `/inventory/batches`, `/procurement/reorder`, `/inventory/counts`, `/inventory/dashboard` | Lots per branch, expired paste, count with a shortage |
| 10 | Quality | `/quality/inspections`, `/quality/non-conformances` | Held and released lots, failed UPS lot → NCR → re-test |
| 11 | Job work | `/job-work` | Challan, receipts, material with the coater |
| 12 | Maintenance | `/maintenance/orders` | Today's breakdown, completed repairs with spares |
| 13 | Losses & finance | `/losses`, `/finance/budgets`, `/industries/electronics` | Electronics template, budget against actual |
| 14 | Service | `/support/tickets`, `/installed-base` | SLA clocks, AMC cover ending, a charger not working |
| 15 | Calls & commission | `/calls`, `/commission` | Call dashboard and reviews; last month's commission run |
| 16 | Books | `/accounts/vouchers`, `/reports/trial-balance` | Invoices and bills in the books, receipts, reversal, trial balance |
| 17 | Executive view | `/executive`, `/reports` | Revenue, margin, losses; 70+ reports |

## Not in the system (say so if asked)

1. **Serial numbers** per unit (warranty by serial) — products are tracked by production lot.
2. **Invoices and receipts do not post to stock or the books automatically** (assumption 5, until A3): sales do not reduce finished-goods stock, and the books
   here were entered as journal vouchers per invoice and per bill.
3. **Receivables / payables ageing and bill-wise settlement** (A2), GST returns (A5), bank reconciliation (A6).
4. **Routing, work centres, capacity and labour / overhead costing** — products are valued at material cost.
5. E-mail / WhatsApp to customers, courier-platform tracking, an e-way bill from the shipment, live e-invoice upload.

## Presentation flow (about 30 minutes)

1. **MD** (`elx.md`): switch to Navtej Electronics; Today board; approve the ChargeGrid order (level 2) and look at the transformer PO waiting.
2. **Sales** (`elx.sales`): pipeline by branch; open Suryodaya — lead → deal → quotation revision → order → invoice → shipment → installation ticket.
   Approve the Navjeevan quotation.
3. **Purchase** (`elx.purchase`): the IGBT story (indent, RFQ, dearer supplier chosen with a reason, late arrival) and the open cell RFQ; reorder list.
4. **Production** (`elx.production`): BOMs in two levels; a completed order's yield; lot 2 of the meters in progress; the material plan.
5. **Quality** (`elx.qa`): UPS lot 2 failed backup time → NCR → re-test passed; the loss records and the budget.
6. **Stores** (`elx.store`): transfers to the branches, the expired solder paste, the stock count; deliveries.
7. **Service** (`elx.service`): tickets with SLAs, installed base and AMC cover ending.
8. **Accounts** (`elx.accounts`): approve the waiting goods receipt; books, trial balance, commission run.
9. Back as **MD**: executive dashboard; close with the list above as the next phase.

Tip: `php artisan radar:sweep` before the meeting adds Profit Leakage Radar findings (expired paste, scrap, rejected receipts) for every company.
