# ERP expansion — audit, gap analysis and tracker

The owner's third brief, [ZenVanta_ERP_Expansion_Brief.md](../ZenVanta_ERP_Expansion_Brief.md) (received 2026-12-01), asks to extend the existing ERP with twelve
modules from two ERP brochures (accounting, inventory, manufacturing, purchase, sales/POS/outstanding, GST, branches, facilities, banking, maker–checker,
security, integrations) and to feed them into the Profit Leakage Radar. It asks for this audit **before** any code or table is changed. This file is that
audit (brief §12, items 1–10) and the feature tracker the brief asks to keep (§11). Nothing in the application was changed to write it.

Audited on 2026-12-01 from the code, the migrations and the demo database (`zenvanta`, read-only queries). The brochure images were not attached to the
message; the module lists of the brief (which transcribe them) were used.

---

## Progress

| Slice | State |
|---|---|
| A0 GST registration per branch | **built** (2026-12-01) — [accounts.md](accounts.md); awaiting owner review |
| A1 Books of account | **built** (2026-12-01), after the owner chose our own books over Tally — [accounts.md](accounts.md); awaiting owner review. Of module 1 this covers double entry, vouchers (payment, receipt, contra, journal), cash / bank / day book, ledger statement, trial balance, opening balances, financial years, reversals, approval, voucher numbering, account and date freeze. It does **not** cover bills, automatic posting, final accounts, closing a year |
| A2 Receivables and payables | **built** (2026-12-08) — [accounts.md](accounts.md#a2--receivables-and-payables-bill-by-bill); awaiting owner review. Bills from invoices, opening bills and voucher lines; receipts / payments set against named bills, oldest first (FIFO) or on account, reserved while waiting, undone by a reversal; credit notes from approved returns; money on account set against bills later and undone with a reason; outstanding and ageing by party / branch / salesperson / city; payment history; collection letters (PDF / e-mail) and overdue notices to salespeople; `CreditCheck` reading the real outstanding; four reports (73 in all). **Not covered:** area / territory filters, WhatsApp letters, reminders to customers on a schedule, interest on late payment |
| A3a Automatic posting of sales | **built** (2026-12-09) — [accounts.md](accounts.md#a3a--sales-posted-to-the-books-automatically); awaiting owner review. Posting rules (sales / sales returns per company, item group or item; output CGST / SGST / IGST; round-off), a start day per company; an issued invoice → sales voucher, an approved return → credit note voucher, a cancelled invoice → automatic reversal (or the unposted voucher withdrawn); once, approved already, posted by `VoucherPoster`; waits with a reason and is swept by `accounts:auto-post`. **Not covered:** cost centres on sales lines, purchase side (A3b) |
| A3b onwards | not started — supplier bills (3-way match), purchase returns, stock / COGS, TDS / TCS, buyback |

The tables below are the audit as it was **before** A0 and A1.

## 1. Architecture summary

| Aspect | What the repository is |
|---|---|
| Stack | **Laravel 13**, PHP 8.3, **Livewire 4** (full-page components), Tailwind 4, Alpine; **MariaDB 10.4**; DomPDF, Maatwebsite Excel 4, Sanctum 4, spatie/permission 8, spatie/activitylog 4, picqer barcode, bacon QR |
| Shape | A **modular monolith**: 27 modules under `app/Modules/*` (≈1,170 PHP files, ≈118,000 lines), each with its own service provider, routes, models, services, policies, Livewire screens |
| Database | One database; **68 migrations create 205 tables**; every company-owned table carries `company_id` (`TenantModel` + a global scope), branch-owned ones `location_id` (`BelongsToLocation`); money `decimal(15,2)`, quantities `decimal(15,3)`, bcmath everywhere, never floats |
| Tenancy | Multi-company, multi-branch: a user belongs to companies (`company_user`) and works in branches (`location_user`); queries are scoped by company and branch; a job runs inside one company (`RunsInCompanyContext`) |
| Authorisation | Explicit permissions only (`PermissionRegistry`, `{form}.{action}`), policies per model, **no Super Admin bypass**; record reach through access classes (`LeadAccess`, `SalesOrderAccess`, `ShipmentAccess`…), never role names |
| Workflow | One approval engine (`ApprovalService`): levels per document type and company, sequential or parallel, **value-based levels**, maker–checker, override audited, re-open with reason, notifications, inbox; 20 document types implement it |
| Data doors | Each kind of data has one service that writes it (`StockService`, `InvoiceGenerator`, `QuotationService`…), row lock first, number taken first, unique keys as the backstop, posters retried by commands |
| Audit | `Auditable` (activitylog): every create/update/delete with old and new values, user and company; append-only; evidence tables refuse updates |
| API | `/api/v1` (47 routes): Sanctum device tokens (14 days, 5 devices), `Idempotency-Key`, throttles, OpenAPI contract held equal to the routes by a test, an offline-sync endpoint |
| UI | Shared Tailwind utilities (`card`, `btn-*`, `input`, `data-table`), design tokens, responsive (checked at 375 / 768 / 1024 px), installable PWA, phone tabs, `<x-filters>` |
| Reports | `Reports\Report` classes (64 reports) over the same access rules as the screens, queued Excel / PDF exports, scheduled e-mailed reports |
| Quality gates | Pint, Larastan level 6, Pest (169 test files incl. real-process race tests in `tests/Concurrency`), `npm run test:browser`, `responsive.mjs` |
| Gate status today | **Pint passed, Larastan passed (0 errors)** — run for this audit. The full Pest suite was **not** run by this audit: another session was running it against the same test database at the time (two runs spoil each other); its result is the baseline. |

## 2. Module inventory

| Module | What it holds (tracker rows in [CLAUDE.md](../CLAUDE.md)) |
|---|---|
| Shared | companies, branches, users, roles/permissions, number series, approvals, settings, comments, audit viewer, user activity, imports, backups, health |
| Masters | account groups (chart of accounts), **ledgers** (customer / supplier / bank / cash / expense / general, with addresses, contacts, encrypted bank details), items (3-stage approval, up to 10 units, aliases, branch min / reorder / max), item groups, units, brands, geography, price lists, rates |
| CRM | leads, inquiries, deals, follow-ups, sales teams, targets, route plans, field attendance, territories, lead score, lead assignment |
| Sales | quotations (revisions), sales orders, credit check, **sales invoices (post nothing)**, sales returns / credit notes, GST e-invoice and e-way bill files, `TaxService` |
| Procurement | purchase requisitions, RFQ / supplier quotations, purchase orders, goods receipts (partial, tolerance), purchase returns / debit notes, reorder list, vendor performance |
| Inventory | stock ledger + balances (moving average) per branch × item × batch, batches, expiry, stock entries (adjust, scrap, transfer), stock counts, labels and scanning, aging, ABC / FSN |
| Production | multi-level BOMs (approval), production orders, issues, output, yield, material variance, material plan (MRP) |
| Quality | inspection plans, inspections with batch hold / release, non-conformance reports |
| Maintenance | assets, preventive schedules, work orders, spare parts from stock, downtime / MTTR |
| JobWork | job work **outward**, challans, receipts, losses, ITC-04 working |
| Delivery | carriers, shipments of an invoice, tracking steps, proof of delivery |
| Finance | cost centres, loss budgets, budget vs actual loss, item cost history, profitability (revenue − cost of goods) |
| Loss / Industry | industry templates, loss incidents, RCA, CAPA, **Profit Leakage Radar** (5 detectors), **verified savings ledger** |
| Analytics / Reports | executive dashboard, six analytics pages, Today board, module dashboards, header search, 64 reports, exports, schedules |
| Marketing | templates, campaigns, consent, workflows, e-mail; WhatsApp / SMS adapters (not live-verified) |
| Integrations | IndiaMART, Just Dial, website form (connections, inbound log, retries) |
| HR | employees, org chart, leave, attendance, recruitment, performance, training, checklists (no payroll) |
| Workspace / Support / Calls | Customer 360, tasks, SLAs; support tickets; call log, call-backs, reviews |
| Commission / Portal / Documents / Tenders | commission runs; customer portal; documents on records; government tenders (healthcare vertical) |
| Api | the mobile / offline API |

## 3. Brochure feature mapping and 11. tracker

**Exists** = Yes (built and tested, awaiting owner review), Part (some of it is built — the remainder is what the Status and Phase are about), No.
**Status** uses the brief's words: *Completed* (already built and covered by tests), *Pending Integration* (built, needs a live provider to be verified),
*Not Started*, *Blocked* (waits for an owner decision or a provider account). **Phase** is the build slice proposed in §9. The brief's other tracker columns
(database, API, UI, permission changes, testing status) are filled in for a feature when its phase is planned — inventing them now would be guesswork.

### Module 1 — Accounting and financial management

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Double-entry accounting system | No | Not Started | `ledgers` + `account_groups` (with nature asset/liability/income/expense, standard Tally-style chart seeded) are an account **master** that posts nothing | A1 |
| Cash and bank management | Part | Not Started | cash and bank ledgers exist (bank details encrypted); no balances, no transactions | A1, A6 |
| Cash book, bank book, day book | No | Not Started | — | A1 |
| Quick voucher entry | No | Not Started | — | A1 |
| Payment, receipt, contra, journal vouchers | No | Not Started | — | A1 (bill allocation A2) |
| Sales voucher | Yes | Completed | A3a: an issued invoice posts itself as a sales voucher once the company switches automatic posting on (posting rules, start day) | A3a |
| Purchase voucher | No | Not Started | **no supplier bill / purchase invoice document exists** | A3 |
| Debit note and credit note | Part | In Progress | A3a: an approved sales return / credit note posts a credit note voucher; debit notes (purchase returns, PR1) still post nothing, no GST on the debit note, no price-difference (non-goods) notes | A3b |
| Interest calculation | No | Not Started | needs outstanding bills | A4 |
| Depreciation calculation | No | Not Started | assets exist in Maintenance with a cost centre; no value / life / schedule | A4 |
| Order management | Yes | Completed | sales orders (Phase 12), purchase orders (L3) | — |
| Delivery challan | Part | Not Started | job-work challan only; no sales delivery challan (shipments track an invoice) | W1 |
| Quotation management | Yes | Completed | quotations with revisions (Phase 11); supplier quotations (PQ2) | — |
| TDS and TCS | No | Not Started | — | A3 |
| General ledger, trial balance | No | Not Started | — | A1 |
| Multiple trading accounts | No | Not Started | — | A4 |
| Profit and loss account | Part | Not Started | `Profitability` = net revenue − cost of goods by product / brand / site (a management figure, not a P&L) | A4 |
| Balance sheet | No | Not Started | — | A4 |
| Financial analysis reports | Part | Not Started | profitability, budget vs actual loss | A4 |
| Tax audit / Clause 44 | No | Not Started | needs expenses split by registered / unregistered supplier — from purchase bills and journals | A4 |
| *Req.* Configurable financial years | Part | Not Started | `companies.financial_year_start_month`; number series reset per year; no year master, no closing | A1 |
| *Req.* Voucher numbering | Yes | Completed | `NumberSeriesService` (prefix per document type, branch, year) — reuse | A1 |
| *Req.* Opening balances | No | Not Started | — | A1 |
| *Req.* Cost centres and categories | Part | Not Started | `cost_centers` (L5) used to charge losses; no cost categories | A1 |
| *Req.* Period closing, reversal, adjustment entries | No | Not Started | — | A1 (lock), A4 (closing) |
| *Req.* Approval-based voucher posting | Part | Not Started | the engine exists; vouchers are not yet a document type | A1 |
| *Req.* Complete transaction history | Yes | Completed | audit log with old / new values | — |

### Module 2 — Inventory and stock

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Multiple units (up to 5) + conversion | Yes | Completed | up to **10** units per item (`ItemService::MAX_UOMS`), exact `UomConverter` | — |
| Product groups | Yes | Completed | item group tree | — |
| Product categories | No | Not Started | brands and industries exist; no category dimension | W1 |
| Warehouse management | Part | Blocked | **a branch is the warehouse**; stores within a branch change the stock ledger's key (owner decision, recorded in DB1) | W1 |
| Location-wise stock | Yes | Completed | balances per branch × item × batch | — |
| Rack and bin | No | Blocked | same key change as stores | W1 |
| Serial numbers | No | Not Started | serials only on maintenance assets | W1 |
| Batch-wise stock, expiry tracking | Yes | Completed | batches, `ExpiryWatch`, expiring-batches report | — |
| Physical stock vouchers | Yes | Completed | stock counts (I1): blind, recounts, approval by value, posted once | — |
| Stock adjustment | Part | Not Started | stock entry posts at once — **no approval** (module 10 asks for one) | W1 |
| Stock transfer | Part | Not Started | immediate out / in between branches; no transfer document, no approval, **no stock-in-transit** | W1 |
| Non-moving, slow-moving, expiry, valuation, aging reports | Yes | Completed | `StockClassification` (ABC / FSN), stock movement analysis, stock valuation, inventory aging (FIFO), expiring batches | — |
| Reorder level, minimum / maximum | Yes | Completed | per item × branch, reorder list | — |
| Stock reservation | No | Not Started | the material plan nets but reserves nothing | W1 |
| Barcode, QR, product identification | Yes | Completed | labels (Code 128 / QR), scan lookup (S2) | — |
| Stock movements update financial accounts | No | Blocked | needs the books (A1) and an accounting policy (perpetual vs periodic — owner) | A3 |

### Module 3 — Production and manufacturing

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Production orders, BOM (multi-level), raw material, finished goods, consumption, completion, reports | Yes | Completed | P1 | — |
| Production planning / MRP | Yes | Completed | material plan, buy or make, order-by date (S1); not time-phased | — |
| Wastage and scrap | Yes | Completed | rejects, scrap report, Radar scrap detector | — |
| Quality inspection | Yes | Completed | Q1 | — |
| Production variance | Part | Not Started | material variance only | P2 |
| Actual / standard costing | Part | Not Started | material only; standard cost on items, BOM cost sheet | P2 |
| Multi-stage production, semi-finished goods | Part | Not Started | sub-assemblies on their own orders; no routing / operations / WIP stages | P2 |
| Work centres, machines, scheduling | Part | Not Started | maintenance assets exist; not linked to production | P2 |
| Labour costing, manufacturing overhead | No | Not Started | (owner chose material-only in P1) | P2 |
| Rework management | Part | Not Started | an NCR can be disposed of as *rework*; no rework order | P2 |
| Automatic production | No | Not Started | orders are made by hand (not from sales orders or the plan; no backflush) | P2 |
| Job work outward, material tracking, costing / reconciliation | Yes | Completed | J1, ITC-04 working J2; no job worker invoice / TDS | — (TDS A3) |
| Job work inward (processing for others) | No | Not Started | — | P2 |

### Module 4 — Purchase, GRN and quality control

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Requisition, PO, supplier management, GRN, partial GRN, supplier returns | Yes | Completed | PQ1, L3, ledgers + vendor scorecard, PR1 | — |
| Quality inspection, QC approve / reject, rejected material tracking | Yes | Completed | Q1 inspections on a batch, rejected at GRN, return of rejected goods | — |
| Material acceptance (QC as a step of receiving) | Part | Not Started | inspection is started by hand; no automatic hold on receipt (open owner question in Q1) | GT1 |
| Gate pass, material inward / outward | No | Not Started | a half-built gate register is parked from an earlier session | GT1 |
| Purchase invoice matching (PO → GRN → bill) | No | Not Started | no supplier bill | A3 |
| Supplier outstanding | Yes | Completed | A2: payable bills (from journals and opening balances), payments set against them, *Payables ageing* | A2 |

### Module 5 — Sales, POS and outstanding

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Customers, quotation, order, invoice, sales return, credit note | Yes | Completed | ledgers, Customer 360, portal; Phases 11–12, L2 | — |
| Multiple price lists | Yes | Completed | price lists + rate master | — |
| Salesperson commission | Yes | Completed | C1 (invoice basis; collection basis after A2) | — |
| Credit limits | Yes | Completed | `CreditCheck` warn / block / override; since A2 "already out" is the customer's net outstanding + orders not yet invoiced once the books have begun (the old assumption before that) | A2 |
| Delivery challan | No | Not Started | — | W1 |
| POS entry | No | Not Started | — | W2 |
| Debit note to a customer | No | Not Started | — | A3 |
| Customer-specific pricing | Part | Not Started | price list chosen per quotation, not set on the customer | W2 |
| Discount management | Part | Not Started | line discount %; no schemes / approval by discount (HC3 planned) | W2 |
| Due dates | Yes | Completed | A2: every bill has a due date (invoice's, typed, or bill date + credit days); days overdue and ageing buckets | A2 |
| Bill-to-bill, FIFO, age-wise, salesperson-, city-, area-wise outstanding; payment history; collection letters; overdue reminders | Yes | Completed | A2: named / oldest-first / on account, ageing by party, branch, salesperson and city (no area or territory filter yet), *Payment history* report, collection letter PDF / e-mail, overdue notices to the salesperson once per bill | A2 |

### Module 6 — GST and tax

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| CGST / SGST / IGST, place of supply | Yes, **with a fault** | Not Started | `TaxService` is right; **the supplier GSTIN is the company's one GSTIN while the supply type uses the branch's state** — see risk R1 | **A0** |
| ITC-04 | Yes | Completed | J2 (the working, not the offline tool's upload file) | — |
| HSN / SAC | Part | Not Started | HSN on items, checked on e-invoice; no HSN master, no SAC services | A5 |
| Configurable tax rates and categories | Part | Not Started | GST rate per item; no exempt / nil / non-GST / cess categories | A5 |
| Input GST, ITC management | No | Not Started | purchase orders carry no GST; no supplier bill | A3, A5 |
| Reverse charge | No | Not Started | — | A3, A5 |
| GST summary, tax liability register, CN / DN reporting | No | Not Started | — | A5 |
| GSTR-1, GSTR-3B (files to download) | No | Not Started | — | A5 |
| GSTR-2B import + reconciliation, mismatch | No | Not Started | — | A5 |
| GSTR-9 (annual working) | No | Not Started | after a year of books | A5 |
| GSTR-7 | No | Blocked | only for government / notified deductors — ask whether any client is one | A5 |
| Tax-period locking | No | Not Started | — | A5 |
| Filing through a GSP | No | Blocked | no GSP chosen; nothing may ever be called "filed" without the provider's confirmation | X2 |

### Module 7 — Branches

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Multiple branches; branch-wise sales, purchases, inventory, permissions | Yes | Completed | `location_id` + branch scope on every branch document | — |
| Centralised management dashboard | Yes | Completed | executive dashboard, Today board, module dashboards | — |
| Branch-wise profitability | Part | Not Started | revenue − cost of goods by site; no branch P&L | A4 |
| Inter-branch transfer / stock-in-transit | Part | Not Started | see module 2 | W1 |
| Branch-wise accounting, financial reports | No | Not Started | — | A1, A4 |
| Branch-wise GST reports | No | Not Started | needs a GST registration per branch (A0) | A5 |
| Consolidated financial reporting | No | Not Started | across branches A4; across companies — ask | A4 |

### Module 8 — Advanced facilities

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Global M-Search | Yes | Completed | header search over screens, items, ledgers, leads, orders, POs, incidents (each through its list's access rule); extend as modules land | — |
| Barcode / QR, multiple price lists, document management, Excel / PDF export | Yes | Completed | S2, rates, D1, reports | — |
| Print management | Part | Not Started | a PDF per document; no original / duplicate copies, templates or print log | W2 |
| Document watermarking | No | Not Started | e.g. DRAFT / CANCELLED / COPY on PDFs | W2 |
| Invoice sharing | Part | Not Started | the customer portal shows invoices; no e-mail / WhatsApp of an invoice | W2 |
| Digital signature | No | Blocked | needs a provider (DSC signer utility or Aadhaar eSign ASP) | X2 |
| Amazon, Flipkart | No | Blocked | seller API accounts; the brief forbids simulating them | X2 |

### Module 9 — Banking and utilities

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| E-invoice, e-way bill | Part | Blocked | JSON made from the invoice, checked, kept, IRN typed back (G1); **one click needs a GSP** | X2 |
| E-mail reports | Yes | Completed | scheduled reports (L8b) | — |
| Bank statement import, matching, unmatched, automatic / payment reconciliation | No | Not Started | — | A6 |
| Connected banking, ICICI | No | Blocked | corporate API-banking agreement (certificates, whitelisted IP) | X2 |
| PIN-to-PIN kilometres | Part | Not Started | straight-line distance for route plans; e-way bill accepts 0 so the portal works it out; a road distance needs a provider or PIN coordinates | W2 |
| Invoice / ledger / outstanding by WhatsApp | Part | Pending Integration | WhatsApp adapter built, not verified on a live account; nothing sends documents yet | W2, A2 |
| E-mail invoice delivery | No | Not Started | quotations are e-mailed; invoices are not | W2 |

### Module 10 — Maker–checker

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| Maker, checker, multi-level, limits, pending dashboard, notifications, rejection reasons, resubmission, history, document-level | Yes | Completed | `ApprovalService` + value-based levels + inbox + Today tile + pending-approvals report | — |
| Approval hierarchy (maker's manager) | Part | Not Started | levels by role or user; the reporting line is used only for leave | later, if asked |
| Purchase orders, sales orders | Yes | Completed | — | — |
| Customer credit limits | Yes | Completed | the limit is on the ledger (an approval document); an over-limit order needs `credit_limit.override` + reason | — |
| Payments, receipts, journals, supplier payments | No | Not Started | arrive with the vouchers | A1, A2 |
| Stock adjustments, stock transfers | No | Not Started | stock entries post at once | W1 |
| Production orders | No | Not Started | not an approval document today | P2 |

### Module 11 — Security and audit

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| RBAC, module- / action- / CRUD-wise rights, branch restriction | Yes | Completed | permission matrix, policies, branch scope | — |
| User activity, audit trail reports | Yes | Completed | user activity (S2), audit viewer, audit report | — |
| Login history | Part | Not Started | only `last_login_at`; no per-sign-in row, no failed attempts | X1 |
| Device management, device lock, session management | Part | Not Started | API devices (5 a person, revoke); web sessions not shown or ended | X1 |
| IP restriction | No | Not Started | — | X1 |
| Sensitive transaction monitoring | Part | Not Started | overrides are audited; nobody is alerted | X1 |
| Account freeze | Part | Not Started | a ledger can be made inactive; no "no postings to this account" | A1 |
| Date freeze, financial period locking | No | Not Started | — | A1 |
| Controlled account / product merging | No | Not Started | must re-point history without losing it — after the books exist | X1 |

### Module 12 — Integrations

| Feature | Exists | Status | Today / what is missing | Phase |
|---|---|---|---|---|
| CRM, HRMS | Yes (inside) | Completed | both are modules of this application; an *external* HRMS / CRM needs a named system | ask |
| Mobile application | Yes | Completed | `/api/v1`, offline sync endpoint (the app's own offline queue is not built) | — |
| WhatsApp Business, e-mail | Part | Pending Integration | adapters, delivery reports, STOP replies; WhatsApp not live-verified | — |
| GSP, e-invoice, e-way bill, ICICI, Amazon, Flipkart, digital signature, production systems | No | Blocked | each needs the owner's provider account and a sample of its API | X2 |
| Webhooks in, retries, failure log, rate limits, idempotency, background jobs | Yes | Completed | integration hub for lead providers and channels (dead-letter log, retry commands, signatures) | — |
| API keys for partner systems, outbound webhooks, one request / response log and health page for every integration | Part | Not Started | the hub serves lead providers only; channels and GST files have their own logs | X2 |

### Section 4 — Profit Leakage Radar sources

The Radar today has five detectors (expired stock, scrap, rejected receipts, production material variance, price above standard); a finding is valued by
`LossCalculationService`, becomes a loss incident only when a person reports it, and its savings are verified by Finance (R2).

| Loss source | Exists | Phase | Data it needs |
|---|---|---|---|
| Scrap, material wastage, purchase price variance | Yes | — | — |
| Inventory discrepancies | Yes | — | stock-count shortages reach it as stock adjusted out |
| Manufacturing cost overruns | Part | P2 | labour and overhead |
| Production downtime | Part | R3 | `MaintenanceFigures` has downtime; no detector, no cost per hour yet |
| Quality failures, rework | Part | R3 | NCRs exist; linked to incidents by hand only |
| Excess inventory | No | R3 | `StockClassification` non-moving × value — data exists |
| Delivery delays | No | R3 | `Shipment::scopeLate` — data exists |
| Unprofitable orders | No | R3 | invoice lines carry their cost — data exists |
| Emergency procurement | No | R3 | RFQ "arrives after it is needed", short-lead POs — data exists |
| Freight cost variance | No | R3 | shipments record freight; no expected freight to compare |
| Delayed collections | No | after A2 | receipts |
| Billing leakage | No | after W1 | delivered but not invoiced needs delivery challans |
| Overtime | No | Blocked | payroll (H3) waits for the owner's statutory rules |
| Energy consumption variance | No | Blocked | no meter data is recorded |

Per finding the brief wants category, source, evidence, calculation, verified savings (all present), approval and recovery (present through the incident
and CAPA), and **confidence level, responsible department / user and recommended action** — not stored today (R3).

### Section 8 — Management dashboards

Present: inventory valuation, stock ageing, production, sales, purchase, Radar, verified savings, branch profitability (revenue − cost only).
Missing: financial position, cash flow, receivables and payables, GST liabilities, manufacturing cost beyond material — all wait for the books (A1–A5).

## 4. Already available (counted from the tables above)

The brief's features that the application already does, with tests: orders, quotations (sales and supplier), units and conversions, groups, branch stock,
batches and expiry, stock counts, stock reports (non-moving, slow, expiry, valuation, aging), reorder / min / max, barcodes and QR, production orders,
multi-level BOMs, MRP, scrap and yield, quality inspection, job work outward with ITC-04, requisitions, purchase orders, partial receipts, purchase returns,
rejected material, customers, sales invoices, sales returns / credit notes, price lists, commission, CGST / SGST / IGST arithmetic, branches and branch
permissions, the central dashboards, global search, document management, Excel / PDF exports, e-mailed reports, the approval engine with value limits and
notifications, RBAC, the audit trail, user activity, the mobile API, the inbound integration hub, and the Radar with verified savings.

## 5. Missing — the one big gap

Almost everything missing hangs on **one gap: there are no books of account and no money movements.** No voucher, payment, receipt, supplier bill or bank
line exists, so there can be no general ledger, trial balance, P&L, balance sheet, outstanding, ageing, collections, interest, input GST, GSTR-3B, bank
reconciliation, cash-flow dashboard, delayed-collection detector or real credit check. Building the books first unblocks modules 1, 5, 6, 7, 9 and part of 4,
10 and 11.

The other gaps are independent of each other: warehouse depth (stores / bins, serials, reservation, in-transit, challans, approved stock entries), the sales
counter (POS, customer prices, discount schemes, sharing invoices), manufacturing depth (routing, labour, overhead, rework, job work inward), the gate register,
security extras (login history, sessions, IP rules, merges), new Radar detectors, and the provider-dependent integrations.

## 6. Duplicate functionality

**In the brief** (build once, not twice): delivery challan (modules 1 and 5), quotation and order management (1 and 5 — both exist), credit / debit notes (1 and 5 —
goods notes exist), barcode / QR (2 and 8 — exist), price lists (5 and 8 — exist), quality inspection (3 and 4 — exist), e-invoice (6 and 9), CRM and HRMS
"integration" (both are modules of this application).

**Already in the repository — reuse, do not rebuild:**

| The brief asks for | Reuse |
|---|---|
| a chart of accounts / account master | `account_groups` (natures, standard chart) + `ledgers` — vouchers post to the existing ledgers; **no second account table** |
| cost centres | `cost_centers` (L5) |
| voucher numbering | `NumberSeriesService` + `DocumentType` prefixes |
| voucher approval, payment approval | `ApprovalService` (a voucher becomes an `ApprovableDocument`; value-based levels give "approval limits") |
| debit / credit notes | `sales_returns` and `purchase_returns` documents gain postings; a non-goods note is a new type beside them |
| GST arithmetic | `TaxService` (the only place GST is worked out) |
| stock postings | `StockService` (the only door to the stock ledger) |
| integration hub | `IntegrationConnection`, `LeadApiLog`, `ChannelRegistry` — generalise, do not start a second hub |
| documents, global search, reports, exports | D1, `GlobalSearch`, `Reports\Report`, `ReportExporter` |

Housekeeping found: `CLAUDE (1).md` at the root is a stale copy of the second (Loss Intelligence) brief, already analysed in
[loss-intelligence.md](loss-intelligence.md); Larastan's cache is tracked by git (3,820 files under `storage/framework/phpstan`).

## 7. Database modification requirements

All of it **additive**: new tables, new nullable columns, no column dropped or retyped, no existing row rewritten (the brief's rule and the repository's —
every phase ships a `down()` that drops only what it added). Existing documents (invoices, receipts, returns made before the books exist) are **not** back-posted;
the books start from **opening balances at a cut-over date** (see risk R4).

| Phase | New tables (indicative) | Columns added to existing tables |
|---|---|---|
| A0 | — | `locations.gstin` (a branch's GST registration) |
| A1 | `financial_years`, `vouchers`, `voucher_lines` (ledger, branch, cost centre, debit / credit, one of them zero), `ledger_balances` (per ledger × branch × month, for fast trial balances), `book_locks` | `ledgers.opening_*` or opening vouchers; `ledgers.posting_frozen` |
| A2 | `bills` (an amount due on an invoice / supplier bill / opening bill), `bill_allocations` (receipt / payment ↔ bill), `collection_letters` | — |
| A3 | `purchase_invoices`, `purchase_invoice_items` (matched to GRN lines), `tax_sections` (TDS / TCS), `posting_rules` (which ledger each kind of entry hits) | `sales_invoices.voucher_id`, `sales_returns.voucher_id`, `purchase_returns.voucher_id` + GST columns, `grns.voucher_id` |
| A4 | `asset_depreciation_*`, `year_closings` | `assets.purchase_value`, `useful_life` |
| A5 | `gst_returns` (period, GSTIN, state, locked), `gstr2b_imports`, `gstr2b_lines`, `tax_categories` | `items.tax_category_id` |
| A6 | `bank_statements`, `bank_statement_lines`, `bank_matches` | — |
| W1 | `stores` / `bins` (**changes the stock pool key — owner decision**), `serial_numbers`, `stock_reservations`, `stock_transfers` (+ in-transit), `delivery_challans` (+ items), `item_categories` | `items.category_id` |
| W2 | `pos_sessions`, `pos_sales`, `discount_schemes`, `print_logs` | `ledgers.price_list_id` |
| P2 | `work_centres`, `routings`, `routing_operations`, `production_operations`, `labour_entries`, `overhead_rates`, `job_work_inward_*` | `production_orders.approval_*` |
| GT1 | `gate_entries`, `gate_passes` | — |
| X1 | `login_events`, `ip_rules`, `merges` | — |
| X2 | `integration_logs` (generic request / response), `api_clients` (keys) | — |

## 8. Integration dependencies (what only the owner can provide)

| Integration | Needs from the owner | Until then |
|---|---|---|
| GSP (GSTR filing, e-invoice IRN, e-way bill API) | a GSP account (sandbox + production credentials) and its API documents | files made and checked here, uploaded by hand |
| ICICI connected banking | ICICI corporate API-banking agreement, certificates, whitelisted server IP | statement **import** (CSV / Excel / MT940) and reconciliation |
| Amazon (SP-API), Flipkart (Seller API) | seller accounts with developer / API access | not built (the brief forbids simulation) |
| Digital signature | a choice between a DSC token signer utility and an Aadhaar eSign service provider | not built |
| WhatsApp Business | a Meta Business account, a number, approved templates | adapter in sandbox mode |
| Road distance PIN to PIN | a distance provider, or a PIN-code coordinate table | portal works it out (distance 0) |
| External HRMS / CRM / production systems (MES, machine data) | which systems, if any | the API and outbound webhooks of X2 |

## 9. Implementation sequence

The books first: they unblock the most. Each slice is built, tested, documented and reported, then stops for review (the repository's rule).

| Order | Slice | Scope | Why here |
|---|---|---|---|
| 1 | **A0 GST registration per branch** | `locations.gstin`; the supplier GSTIN and supply type taken from the **same** registration; the e-invoice / e-way checks refuse CGST + SGST when the seller's GSTIN state ≠ place of supply; demo branches get their state's GSTIN | a correctness fault in what exists (R1), and returns are filed per GSTIN, so A5 needs it |
| 2 | **A1 Books of account** | financial years, vouchers (payment, receipt, contra, journal) with balanced lines enforced in the service **and** by a check, approval through `ApprovalService`, posting once, reversal (never edit), opening balances at a cut-over date, ledger statement, day / cash / bank book, trial balance, account freeze, date / period lock, cost centre on lines, reports | the spine |
| 3 | **A2 Receivables and payables** | bills (from invoices, opening bills), receipts / payments allocated bill-to-bill or on account (FIFO), outstanding and ageing by customer / salesperson / city / area / territory, payment history, collection letters and overdue reminders (e-mail; WhatsApp when live), `CreditCheck` reading the real outstanding | the credit assumption of Phase 12 is replaced by facts |
| 4 | **A3 Automatic posting** | supplier bills matched to PO + GRN (3-way, tolerance), posting rules per company, sales invoice / return / purchase bill / return / stock movements to the books (perpetual or periodic — owner), input GST, reverse charge, TDS / TCS, price-difference notes | closes PO → GRN → QC → invoice |
| 5 | **A4 Final accounts** | P&L, trading accounts, balance sheet, branch-wise and consolidated, financial ratios, interest on overdue bills, depreciation, year closing, Clause 44 working | needs A1–A3 |
| 6 | **A5 GST returns** | GSTR-1 and GSTR-3B workings and files, ITC register, GSTR-2B import and reconciliation, tax liability register, tax-period lock, HSN summary, tax categories, GSTR-9 working | needs A0 + A3 |
| 7 | **A6 Bank reconciliation** | statement import, matching (amount, date window, reference), unmatched lists, reconciliation statement | needs A1–A2 |
| 8 | **W1 Warehouse and dispatch** | approved stock adjustments and transfers with in-transit, serial numbers, reservations, categories, sales delivery challans, stores / bins if the owner agrees | independent; can run beside A2+ |
| 9 | **GT1 Gate register and receiving QC** | gate entries / passes, inward and outward register, optional QC hold on receipt | independent; half-built plan exists |
| 10 | **R3 Radar detectors** | excess inventory, delivery delays, unprofitable orders, emergency procurement, downtime, quality failures; confidence, responsible department / person and recommended action on a finding; then delayed collections after A2 | data exists for six now |
| 11 | **W2 Sales counter and sharing** | POS, customer price lists, discount schemes (with HC3), invoice e-mail / WhatsApp, print copies and watermarks | independent |
| 12 | **P2 Manufacturing depth** | work centres from assets, routing and multi-stage orders, labour and overhead, standard vs actual costing, rework orders, job work inward, orders from sales orders, production orders approved | independent |
| 13 | **X1 Security extras** | login history (success + failure), web sessions and devices (end a session), IP rules, sensitive-action alerts, controlled ledger / item merge | merge after A1 |
| 14 | **X2 Provider adapters** | generic integration log and health page, API keys, outbound webhooks, then each provider as its account arrives (GSP first) | waits for the owner |

The healthcare vertical (HC2–HC6) and the open Phase 16–18 items stay on their own plan; HC3 (discounts) and W2 should be built together.

## 10. Risks and compatibility

| # | Risk | What was found | Handling |
|---|---|---|---|
| R1 | **Wrong GSTIN on a branch's sales in another state** | `OrderPricer::supply()` / `QuotationPricer` take the supply type from the **branch's** state but record the **company's** single GSTIN. Run read-only for the healthcare demo company's Mumbai branch (company GSTIN of Gujarat, 24): a Maharashtra customer gets **CGST + SGST** with `supplier_gstin` 24… — a Gujarat registration charging Maharashtra's CGST + SGST, which an e-invoice portal refuses and a return cannot carry. `InvoiceFacts` then sends the seller's state as 24 with intra-state tax and **no check catches it**. Both demo companies with branches in two states are affected (company 1: a Maharashtra branch; MSH: nine branches outside Gujarat). No such document exists in the demo data yet (0 of 5 quotations, 3 orders, 1 invoice). | A0, first |
| R2 | **The brief reverses recorded owner decisions** | Decision 33 (2026-10-22): *finance by integrating with Tally — no general ledger of our own*. Assumption 5: *a sales invoice posts nothing to stock or accounts*. The brief asks for our own double-entry books with automatic posting. | read as the owner's new instruction; **to be confirmed** before A1 (Tally can still receive an export later) |
| R3 | Stores / bins within a branch change the stock ledger's key (branch × item × batch) | every stock service, count, report and the moving average are keyed on it | owner decision before W1; alternative: bins as a location *inside* a pool, not a new pool |
| R4 | Existing documents have no postings | invoices, returns and receipts made before A1 | books start from opening balances at a cut-over date; nothing is back-posted (back-posting would invent entries nobody approved) |
| R5 | Double posting under concurrency | a voucher posted twice, a bill over-allocated | the repository's own pattern: number first, row lock, locking read, unique source key, poster retried by a command, race tests in `tests/Concurrency` |
| R6 | Trial balance speed over many lines | sums over `voucher_lines` grow with time | a `ledger_balances` table updated in the same transaction, held equal to the lines by a test and a rebuild command (as `stock_balances` is) |
| R7 | Statutory detail changes (TDS / TCS rates, GSTR schemas, e-invoice versions) | values in code would go stale | rates and sections as company data; file schemas versioned; "not verified against the portal" said until it is |
| R8 | Work not committed | the last commit is 2026-10-28; about 3,500 paths are uncommitted, including every phase since Phase 16's second slice | the owner's call — commit before a large phase (not done by this audit) |
| R9 | Several sessions share this checkout | another session was running Pest during this audit | message before Pest, `migrate:fresh`, `npm run build`, `zenvanta:docs` |
| R10 | Provider-dependent features cannot be finished here | GSP, bank, marketplaces, e-sign | built to the documented shape, marked *Pending Integration* / *Blocked*, never "verified" |
| R11 | Compatibility | new modules must not change existing behaviour | additive migrations only; existing screens keep working without the books (a company without opening balances still sells, buys and makes); the full suite + browser checks run every slice |

## Decisions needed from the owner (defaults used if not answered)

1. **Own books instead of Tally?** Default: yes — build our own double-entry books as the brief asks; a Tally export stays possible later.
2. **Should invoices and delivery challans post to stock and accounts?** Default: yes once A3 exists — stock leaves on the delivery challan (or the invoice when there is no challan), and the books get the invoice.
3. **Inventory accounting:** perpetual (each movement posts to the books) or periodic (closing stock at the period end)? Default: perpetual for manufacturing companies.
4. **Cut-over date** for opening balances: default the start of the current financial year (1 April 2026).
5. **Stores and bins inside a branch** (changes the stock key)? Default: not until confirmed.
6. **GSTR-7**: is any client a government / notified TDS deductor? Default: not built.
7. **Providers**: GSP, bank, marketplaces, e-sign, WhatsApp — which and when.
