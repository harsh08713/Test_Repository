# ZenVanta ERP — documentation index

| Document | What it covers | Kept in sync |
|---|---|---|
| [../README.md](../README.md) | Setup, demo accounts, quality gates, deployment | by hand |
| [../CLAUDE.md](../CLAUDE.md) | Conventions, commands, gotchas, phase tracker for the next working session | by hand |
| [roadmap.md](roadmap.md) | The 20 phases, where each new CRM skill lands, owner decisions still open | by hand |
| [accounts.md](accounts.md) | Books of account (A1), receivables and payables (A2) and the GST registration per branch (A0): which GSTIN a branch supplies under, financial years, vouchers, posting once, reversals, book locks and frozen accounts, bills and what is set against them, outstanding and ageing, collection letters, overdue notices, the credit check, the reports, who may do what, what is not built | by hand |
| [erp-expansion-audit.md](erp-expansion-audit.md) | The third brief ([../ZenVanta_ERP_Expansion_Brief.md](../ZenVanta_ERP_Expansion_Brief.md), 2026-12-01) against the code: architecture, module inventory, every brochure feature mapped (exists / part / missing), duplicates, database changes, provider dependencies, the A0–X2 build order, risks (a branch-GSTIN fault), decisions needed, and the feature tracker | by hand |
| [loss-intelligence.md](loss-intelligence.md) | The Loss Intelligence ERP brief compared with what exists: what was skipped as already built, what is missing, conflicts and decisions, the L1–L8 phase plan | by hand |
| [returns-and-costs.md](returns-and-costs.md) | Brand and standard cost on items, the cost copied onto an invoice line, sales returns and credit notes (how much can come back, approval, locking), and the net revenue / profit figures they feed, known gaps | by hand |
| [operations.md](operations.md) | What must be running, backups, proving a backup restores, restoring for real, the security review (verified vs advice vs not done), what is not done before launch | by hand |
| [maintenance.md](maintenance.md) | Assets, preventive schedules (generated once per due date), work orders (breakdown / preventive / corrective, tasks, spare parts from stock, hours, downtime), figures worked out not stored, safety, who may do what, what is not built | by hand |
| [quality.md](quality.md) | Inspection plans (approval, lock), inspections (batch hold and release, pass / fail worked out from the limits, reject or deviation), non-conformance reports (disposition, links to loss incidents and corrective actions), safety, who may do what, what is not built | by hand |
| [planning.md](planning.md) | Supply planning and analysis (S1): the material plan (multi-level MRP, shortage, buy or make, order-by date), the vendor scorecard (delivery, quality, price, grade), stock aging, stock movement, purchase rate, scrap and BOM cost reports, the `bom.view_cost` right, what is not built | by hand |
| [stock-counts.md](stock-counts.md) | Stock counts (I1): physical inventory and cycle counts — the snapshot of the books, scopes, one open count per stock pool, blind counting, scanning, recounts, approval graded by the value of the differences, posting the difference once, the figures, the report, what is not built | by hand |
| [job-work.md](job-work.md) | Job work / sub-contracting (J1): orders, sending on a delivery challan (GST s.143 / rule 45), receiving at material + job charge, returns and losses, material with job workers and due back, the race test, what is not built (and J2, the ITC-04 working: Table 4, Table 5A against the original challans, inputs out past a year) | by hand |
| [commission.md](commission.md) | Incentives and commission (C1): schemes and immutable versions, which rate wins, what is counted (taxes, cancellations, returns), versioned runs with approval and adjustments, who sees payouts, the report | by hand |
| [customer-portal.md](customer-portal.md) | Customer portal (CP1): a separate sign-in for a customer's people, invitations and links, what a customer sees (their own quotations, orders, invoices, tickets — never an internal note), answering a quotation, tickets and preferences from the portal, revoking access, what is not built | by hand |
| [support-tickets.md](support-tickets.md) | Support tickets (T1): raising, categories, where a ticket stands, who may work / assign / note, replies against internal notes, the two SLA kinds, Customer 360, the report, what is not built | by hand |
| [documents.md](documents.md) | Documents on records (D1): which records hold them, who may see / add / change / remove (the record decides), versions, nothing deleted, "valid until" and the reminder, the documents page and report, what is not built | by hand |
| [gst-einvoice.md](gst-einvoice.md) | GST e-invoice and e-way bill files (G1): what is made and from what, the portals' checks (the 16-character invoice number), making / registering / cancelling, the status report, not verified against the portals | by hand |
| [labels-and-scanning.md](labels-and-scanning.md) | Barcode (Code 128) and QR labels for items and batches (A4 sheet or roll), the scan lookup by code / alias / `CODE\|BATCH`, camera reading where the browser has it, what is not verified | by hand |
| [user-activity.md](user-activity.md) | The user activity page: sign-ins, changes per person, dormant and never-signed-in accounts, what counts as a change | by hand |
| [production.md](production.md) | Bills of materials (approval, lock, multi-level, loop check), production orders (plan, release, issue, output, rejects, complete, cancel), material-only costing, yield and variance, safety, who may do what, what is not built | by hand |
| [inventory-and-procurement.md](inventory-and-procurement.md) | Batch tracking, the stock ledger and balances (moving average, no negative stock), stock entries, purchase orders, goods receipts with the PO tolerance, posting to stock once, expiry watch, reorder suggestions, who may do what, known gaps | by hand |
| [loss-management.md](loss-management.md) | Loss incidents: reporting (and from a record), escalation, the workflow and its conditions, the four values kept apart, figures and their validation, root cause, CAPA, roles, known gaps | by hand |
| [radar.md](radar.md) | Profit Leakage Radar: daily sweep, three detectors, findings as proposals (report as incident / dismiss), settings, rules, open items, the owner answers for the 2026 brief | by hand |
| [savings.md](savings.md) | Verified Savings Ledger: a measurement per corrective action (baseline and window from the loss records, volume or day normalisation, cost), Finance verification (not the maker or the action owner), no double counting, recurrence, what is not built | by hand |
| [hr.md](hr.md) | HR & workforce: phases H1–H4, the employee file, history, notice and exit, access rules, what is not stored | by hand |
| [analytics.md](analytics.md) | Executive dashboard, the six analytics pages, KPI snapshots, header search, filters, what is not measured yet | by hand |
| [purchase-returns.md](purchase-returns.md) | Purchase returns and debit notes (PR1): goods sent back against an approved goods receipt — from stock or rejected at the receipt — at the receipt's cost, approval takes them out of stock once, a return note / debit note PDF, held batches may go back | by hand |
| [purchase-requisitions.md](purchase-requisitions.md) | Purchase requisitions (PQ1): a department asks, another person approves, Purchase orders it in parts; only what is still open can be ordered | by hand |
| [supplier-quotations.md](supplier-quotations.md) | Requests for quotation (PQ2): several suppliers price the same lines, the quotations are compared, a supplier is chosen per line (a reason when not the lowest) and the purchase orders are made from the choice | by hand |
| [healthcare.md](healthcare.md) | The healthcare equipment dealership vertical (HC1–HC6): the request, the phase plan (tenders, installed base and buyback, discount schemes, sales expenses, booking and delivery schedule, dealer network), the healthcare demo company and what it holds, open questions | by hand |
| [upgrade-offers.md](upgrade-offers.md) | Installed base, upgrade offers and buyback (HC2): machines at customers' sites (warranty, AMC / CMC, cover ending), offers of new machines at the list rate against a buyback valued from age and condition, approval by the buyback value, send / accept (an enquiry) / decline / expire / cancel, collecting the old machines, the PDF, reports, what is not built | by hand |
| [construction-demo.md](construction-demo.md) | Construction contractor demo company (Vastukar, `ConstructionDemoSeeder`): logins for Procurement / Billing / Planning / MD, what the data holds, the modules to demonstrate with their status (available / partial / to build), missing features, the presentation flow | by hand |
| [tenders.md](tenders.md) | Tenders (HC1): government and private hospital bids — the register, priced lines with GST, the papers checklist, EMD and fee, approval by value before submission, technical and price evaluation, competitors, won (supply order, PBG) or lost, figures, Today tiles, reports, what is not built | by hand |
| [deliveries.md](deliveries.md) | Deliveries (DL1): an invoice's goods booked on a courier, transporter, platform or our own vehicle, tracked step by step to the customer's place, delivered (to whom, when, the phone's position), time to deliver and on time, My deliveries for our delivery staff, the customer's view in the portal | by hand |
| [calls.md](calls.md) | Calls and lead assignment (CL1): My calls for tele-callers, the call-back list for missed calls and its alerts, the call dashboard, recordings, call reviews against the company's checklist, `POST /api/v1/calls` for a phone app, and rules that give new pool leads out in turn or by fewest open leads | by hand |
| [dashboards.md](dashboards.md) | Module dashboards (DB1): the Today board on the home page (late and waiting work, each tile counting the list it opens), the production, purchase and inventory dashboards, ABC and fast / slow / non-moving classes, what is not built (warehouses within a branch, OEE, payment-based figures) | by hand |
| [finance.md](finance.md) | Cost centres, monthly budgets (approved), budget against actual loss, the item cost history, profitability by product / brand / site, roles, known gaps | by hand |
| [FORMULAS.md](FORMULAS.md) | Every financial, loss and KPI formula, with a change log; implementation notes for what is built | by hand — each formula has a test |
| [DATA_DICTIONARY.md](DATA_DICTIONARY.md) | The new brief's starting schema for Loss Intelligence (not all built — [schema.md](schema.md) is the truth for built tables) | by hand |
| [schema.md](schema.md) | Phase 1–15 tables, relationships (ER diagrams), integrity rules, conventions | by hand — extend each phase |
| [integrations.md](integrations.md) | IndiaMART and Just Dial: how a delivery becomes a lead (or a note), what the providers require and limit, setting a connection up, the webhook contract and signing, failures and retries, privacy and retention, what is still unverified | by hand |
| [api.md](api.md) | The mobile API (`/api/v1`): signing in and devices, the envelope and every error code, the field day and the geofence, leads, follow-ups, reference data, syncing with `updated_since`, idempotency keys, logging, what is not built yet | by hand; a test keeps it in step with the code |
| [pwa.md](pwa.md) | Phones, tablets and the installable app: what fits where, touch rules, the manifest, the service worker (what it keeps and never keeps), offline behaviour, what is not built (saving offline), rules for the next screen | by hand |
| [lead-scoring.md](lead-scoring.md) | The lead score (six signals, company weights, hot / warm / cold), the next-step advice and the summary, and the deal forecast (chance of winning from the company's own closed deals by stage, with its formula and limits): fixed rules, no AI, advice only; what is not built (an AI provider, a score / forecast on the lists, API and reports) | by hand; tests keep the rules |
| [offline-sync.md](offline-sync.md) | An offline app's queue: `POST /api/v1/sync` (ordered changes run through the real endpoints, `@ref` between them), the seven outcomes and what the app does with each, the conflict policy (duplicates, stale edits, stale master data, position-checked changes), what the app should show, what is not built | by hand; tests keep the behaviour |
| [territories.md](territories.md) | Territories (coverage by state / district / block / PIN code / customer, one territory per unit, most specific wins, owner), the *Territory* line on a lead, advisory route suggestions (straight-line, never longer, windows warned not forced), who may do what, what is not built | by hand |
| [api/openapi.yaml](api/openapi.yaml) | The API as OpenAPI 3.0: every operation, parameter, request body and response | by hand; `tests/Feature/Api/ApiSpecTest.php` fails if it differs from the routes |
| [sales-orders.md](sales-orders.md) | Sales orders (from a quotation, a deal or directly), the credit check, approval that makes exactly one invoice (and how a retry or a race cannot make two), cancelling, targets, who sees what, settings, known gaps | by hand |
| [workspace.md](workspace.md) | Customer 360, tasks (list/board/calendar, repeats, reminders, assignment history) and SLAs (policies, business hours, the sweep, the breach log, escalation), settings, permissions, known gaps | by hand |
| [channels.md](channels.md) | WhatsApp (Meta Cloud API) and SMS (Twilio): off / sandbox / live, consent, delivery reports, STOP replies, the webhook, what is unverified and what the owner must arrange | by hand |
| [marketing.md](marketing.md) | Campaigns, message templates, consent and the frequency cap, the message log, attribution, the workflow builder, what is not built (WhatsApp/SMS until Phase 16) | by hand |
| [reports.md](reports.md) | Dashboards and reports: the sixteen baseline reports and the sales dashboard, who sees what, actual vs forecast, the queued Excel/PDF exports and how a download is authorised, known gaps | by hand |
| [quotations.md](quotations.md) | Quotations: revisions that never change once sent, pricing from the rate master and the audited override, GST by place of supply, approval, PDF and e-mail with the dispatch log, answers, expiry, the deal following its quotations, the conversion guard for orders, settings and permissions, known gaps | by hand |
| [deals.md](deals.md) | Inquiries from existing customers (a lead of a second kind, with approval), converting a qualified lead to a deal (once, every line across), a deal's lines, value, stages, approval and hand-over, who sees what, what is not built yet | by hand |
| [leads.md](leads.md) | Leads and follow-ups: fields, the duplicate warning, stages, who sees which lead, follow-ups and outcomes, the calendar, reminders and escalation, hand-overs, importing leads | by hand |
| [field-sales.md](field-sales.md) | Sales teams, targets and what counts as achieved, route plans, attendance ("no route plan, no attendance"), the geofence rules and the violation log | by hand |
| [rates.md](rates.md) | Rate master: what a rate is, overlap rules, how `RateService` picks one, overrides, using rates from other modules | by hand |
| [items.md](items.md) | Item master: the three stages, who may do what, unit conversions, routing, what is recorded, using items from other modules | by hand |
| [ledgers.md](ledgers.md) | Ledger master: types and fields, who may do what, approval and re-opening, the look-up, bank-data handling | by hand |
| [client-onboarding-audit.md](client-onboarding-audit.md) | Check of the architecture and plan documents against the code (2026-12-09), the first-client set-up step by step (install → company → branches → users → masters → opening position → go-live checks), what can and cannot be imported and exported today, and recommendations (onboarding imports, an install command) | by hand |
| [imports.md](imports.md) | Spreadsheet import framework: using it, mapping a file's own columns, the geography (Tent Studio) rules, adding an importer | by hand |
| [approvals.md](approvals.md) | Approval state machine, configuration guide, events, using it in a module | by hand |
| [permission-matrix.md](permission-matrix.md) | Every form × action, special permissions, default role grants | `php artisan zenvanta:docs` |
| [route-inventory.md](route-inventory.md) | Every application route with its handler and middleware | `php artisan zenvanta:docs` |

## Architecture in one paragraph

Code is organised by module under `app/Modules/{Shared,Masters,CRM,Sales}`; `Shared` is the platform every module
builds on. **Tenancy** (`TenantContext` + global scopes + write guards) isolates companies and branches at query,
model and policy level, and queued jobs carry their company through `RunsInCompanyContext`. **Approvals**
(`ApprovalService`) are a reusable state machine with sequential or parallel levels, a content fingerprint and
explicit, audited overrides. **Numbering** (`NumberSeriesService`) issues locked, gap-free
`PREFIX/BRANCH/FY/00001` numbers. **Permissions** are `{form}.{action}` with no implicit bypass. **Audit** is an
append-only, company-stamped trail with old/new values and no secrets. In the CRM module, **whose records a person may
touch** is always answered by `SalesScope` (their own, their teams', or everyone's by an explicit permission) and, for
leads, `LeadAccess`. The **mobile API** (`app/Modules/Api`) owns no business rule: it authenticates a device (Sanctum),
settles the company, throttles and de-duplicates (`Idempotency-Key`), and then calls the same services the screens use —
`FieldPositionGate` decides whether a position is inside today's geofence for both attendance and a lead saved from the field.

## What the tests cannot see

The Pest suite drives every screen on the server. It cannot see what only happens in a browser — a script error, a
button that does nothing, a calendar that draws the wrong dates. Phase 7 therefore also checked the screens in a real
(headless) browser: every page opened without script or HTTP errors, and the flows that depend on JavaScript were walked
through (the follow-up calendar with a drag, the lead form's live checks, a real spreadsheet upload, attendance from a
position). Two faults that had passed every test since Phase 2 were found and fixed this way; they are now guarded by
`tests/Feature/LivewireConventionsTest.php` and `tests/Feature/NoticesTest.php`. Repeat that check after any change to a
screen's JavaScript or to the layout.

## Regenerating the generated docs

```powershell
$env:Path = "C:\Users\Sagar\tools\php-8.3.35;" + $env:Path
php artisan zenvanta:docs
```
