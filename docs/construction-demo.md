# Construction contractor demo – presentation guide

Demo company **Vastukar Infraprojects Pvt Ltd** (code `VKI`), built by `ConstructionDemoSeeder` through the real services and approvals. Every firm, person,
GSTIN, PAN, bank account and work order number is fictitious. GST rates are examples.

Load it into a database: `php artisan db:seed --class="Database\Seeders\ConstructionDemoSeeder"` (it is skipped if the company already exists; it is also part of
`migrate:fresh --seed` in development). It was loaded into `zenvanta` on 2026-12-02 after a backup (`storage/app/backups/zenvanta-20261202-184908.sql.gz`).

## Logins (password `password`)

| Client role | Login | Roles in the system | What they find waiting |
|---|---|---|---|
| **MD** | `con.md@zenvanta.test` | Management + Finance Controller | a ₹8.8 lakh PO at level 2, an indent, 4 vouchers (RA bill 10, a payment, a receipt) |
| **Procurement** | `con.procurement@zenvanta.test` | Purchase User | an RFQ with two quotes to decide, a draft PO, late lines |
| **Billing** | `con.billing@zenvanta.test` | Accounts User | a PO at level 1, a goods receipt to check, a draft payment, 3 tasks |
| **Planning** | `con.planning@zenvanta.test` | Production Manager + Tender Executive | work packages, material plan, tenders, enquiries, 3 tasks |
| Site stores (supporting) | `con.store@zenvanta.test` | Inventory User | receipts, transfers |
| QA/QC (supporting) | `con.qa@zenvanta.test` | Quality/Loss Manager + Quality Inspector | open cube test, NCR, losses |
| Plant & machinery (supporting) | `con.plant@zenvanta.test` | Maintenance Manager | breakdown, preventive orders |
| ERP admin (supporting) | `con.admin@zenvanta.test` | Company Admin | approves masters |

The supporting logins exist so that maker and checker are always different people. The four client users can also hold these roles.

## What the demo contains

- **6 branches = 5 projects + head office:** Ahmedabad HO & central store; Shela (G+14 residential towers, private developer); Vadodara (district hospital block,
  PWD); Sanand (pharma warehouse); Rajkot (water reservoir + DI rising main); Nashik (commercial complex, its own Maharashtra GSTIN).
- **Masters:** 18 suppliers / sub-contractors with GSTIN, PAN and bank; 5 clients; 2 banks; 3 cash books; 40 construction materials (cement batch-tracked with a
  90-day shelf life, TMT bought per tonne and stocked per kg); 13 BOQ work items; 8 project cost centres.
- **Client work orders:** 5 won tenders (one per project) with BOQ lines, work order number, contract value, completion date and PBG; 5 tenders in the pipeline
  (identified, preparing, submitted, technical evaluation, lost).
- **Procurement:** 11 indents, 3 RFQs (2 awarded, 1 awaiting a decision), 23 purchase orders (approved, pending level 1, pending MD, draft, cancelled, late lines),
  22 goods receipts with rejections, 2 debit notes, 31 stock transfer lines, a job-work order to a bar-bending yard, expired cement, a reorder list.
- **Work packages:** 8 bills of materials holding material constants per BOQ unit (cement bags per m³ of RCC, steel per tonne…) and 10 work packages per site
  showing **required vs issued** material.
- **Books:** opening balances, RA bills, client receipts with TDS / GST-TDS / retention, supplier bills against GRNs, sub-contractor bills, payments, site petty cash,
  a reversal; every project line carries its cost centre. 50 vouchers; the trial balance balances.
- **Others:** 9 plant & machinery assets with preventive schedules and breakdowns; steel and concrete cube inspections with an NCR; 4 losses under the
  Construction template with budgets; 6 new-project enquiries; 6 tasks.

## Modules to demonstrate

| # | Module | What it does | Construction need it supports | Screens / workflow to show | Status |
|---|---|---|---|---|---|
| 1 | Branches & users | Multi-company, multi-branch, roles, maker–checker | Several projects; 4 users with separate rights | Company/branch switcher; log in as each user | **Available** (a project = a branch) |
| 2 | Masters | Suppliers, clients, items, units, GST/HSN, approvals | Vendor and material master | Masters → Ledgers, Items (cement batch + expiry, TMT ton/kg) | **Available** |
| 3 | Tenders | Bid with BOQ lines + GST, papers, EMD, approval, result, work order | Client work order / PO per project, contract value, completion date, PBG | `/tenders` → a won tender (BOQ, WO no., value, PBG) | **Partial** (labels say "supply order"; papers list starts medical; no RA billing from it) |
| 4 | Indent (requisition) | Site asks for material, MD approves, ordered in parts | Material requisition per project | `/procurement/requisitions` | **Available** |
| 5 | Supplier quotations | RFQ to suppliers, comparison, award → PO | Rate comparison | `/procurement/rfqs` → open RFQ (Sanand M30) | **Available** |
| 6 | Purchase orders | PO with value-based approval (Billing, MD ≥ ₹5 lakh), ordered vs received | Material procurement per PO | `/procurement/orders`, approvals inbox, a late PO | **Available** |
| 7 | Goods receipt & returns | GRN against PO, rejections, debit note | Receipt of material at site | `/procurement/receipts`, `/procurement/returns` | **Available** |
| 8 | Inventory | Stock per site, transfers, batches/expiry, reorder, dashboard | Central store → sites, cement shelf life | `/inventory/stock`, `/inventory/batches`, `/procurement/reorder`, `/inventory/dashboard` | **Available** |
| 9 | Work packages (Production) | BOM = material per BOQ unit; order = work package; issue material | Material requirement & consumption vs BOQ | `/production/orders` → required vs issued; `/production/planning` | **Partial** (workaround; screen labels say "Production") |
| 10 | Job work | Material sent out on challan, received processed | Bar bending / fabrication by sub-vendor | `/job-work` | **Available** |
| 11 | Books of account | Vouchers, approval, trial balance, ledger, day book, cost centre per line | Billing entries, receipts, payments, project costs | `/accounts/vouchers`, `/reports/trial-balance`, `/reports/ledger-statement` | **Partial** (RA bills are journal vouchers; no outstanding / ageing yet) |
| 12 | Finance | Cost centres, budgets vs actual loss | Project cost control | `/finance/cost-centres`, `/finance/budgets`, `/finance/variance` | **Partial** (budgets for losses only) |
| 13 | Loss management | Incidents under the Construction template, impact, workflow | Material wastage, rework, delay, contractor overrun | `/losses`, `/industries` → Construction | **Available** |
| 14 | Quality | Inspection plans, inspections, NCR | Steel test, concrete cube test | `/quality/inspections`, `/quality/non-conformances` | **Available** |
| 15 | Maintenance | Assets, preventive schedules, breakdowns, spares | Plant & machinery (crane, batching plant, mixers) | `/maintenance/orders`, `/maintenance/assets` | **Available** |
| 16 | Dashboards & reports | Today board, executive, purchase/inventory/production dashboards, 70+ reports | MD's overview | `/` (Today), `/executive`, `/procurement/dashboard`, `/reports` | **Available** (revenue figures empty: no sales invoices) |
| 17 | CRM & tasks | Enquiries, follow-ups, tasks | New project enquiries, to-dos | `/crm/leads`, `/tasks` | **Available** |

## Missing features (need new development)

1. **Project master** – project with client, site, contract value, dates (today a branch stands in).
2. **Client work order with BOQ** as its own document, and **BOQ revision / variation orders**.
3. **RA (running account) billing** – measurement book, cumulative quantity billed vs BOQ, RA bill document, retention, mobilisation advance recovery, TDS / GST-TDS, escalation.
4. **Supplier bill (purchase invoice) matched to PO + GRN** – 3-way match, rate / quantity difference (planned as A3).
5. **Receivables & payables** – outstanding, ageing, bill-wise settlement (planned as A2).
6. **Sub-contractor work orders and their bills** (labour / works contract), with TDS.
7. **Material issue to work / consumption report** per project and BOQ item (today via work packages), and theoretical-vs-actual reconciliation report.
8. **Project cost report** – cost by project and cost head from the books (cost centres are recorded, no report groups them yet), budget vs actual cost.
9. **Planning** – project schedule / bar chart, progress %, material forecast from BOQ.
10. **MD project dashboard** – WO value vs billed vs received vs cost per project.
11. Small fixes: construction labels on tenders ("work order", "completion date"), a works-contract papers checklist.

## Presentation flow (about 30 minutes)

1. **Sign in as MD** (`con.md`). Show the company switcher (Vastukar) and the 6 branches = projects. Open the **Today board**: approvals waiting, late
   deliveries, reorder, expiring cement. Open **Approvals** → approve the ₹8.8 lakh finishing-materials PO (level 2 after Billing).
2. **Tenders / work orders** (`/tenders`): open the Vadodara hospital tender – BOQ lines with GST, EMD, papers, competitors, **won** with work order no., value,
   completion date and PBG. Show the pipeline (submitted, technical, lost).
3. **Sign in as Planning** (`con.planning`). **Bills of materials** = material per BOQ unit (RCC M25: 8 bags cement, sand, aggregate). **Work packages**: Tower A
   floors 6–7 – cement required 1,550 bags vs issued 1,470. **Material plan** (`/production/planning`, Shela): shortage for the next slab → raise an indent.
4. **Sign in as Procurement** (`con.procurement`). Indent → **RFQ** (Sanand M30: two RMC plants, compare, award) → **purchase order** → approval chain. Show a
   late PO line (Rajkot DI pipes, 40 still due) and vendor performance.
5. **Stores** (`con.store` or as Procurement): goods receipts with rejected bricks → **debit note**; **transfers** central store → sites; **stock by site**;
   **batches** – expired cement at Vadodara; **reorder list**.
6. **Sign in as Billing** (`con.billing`). Approve the waiting GRN (stock posts). **Vouchers**: RA bill journal, client receipt with TDS/retention, supplier bill
   against GRN, payments; **trial balance**; ledger statement of a client (billed vs received).
7. **Back as MD**: approve vouchers; **budgets vs actual** and **losses** (cement wastage, rework, delay) by project; **quality** (failed cube → NCR);
   **maintenance** (concrete pump breakdown); **executive dashboard**.
8. Close with the **missing features** list as the proposal for phase 2.

Tips: say clearly which items are workarounds (project = branch, work package = production order, RA bill = journal voucher). Run `php artisan radar:sweep`
once before the meeting if you want Profit Leakage Radar findings (it runs for every company).
