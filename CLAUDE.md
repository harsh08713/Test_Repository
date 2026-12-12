# ZenVanta ERP — working notes for the next session

Laravel 13 / PHP 8.3 / Livewire 4 / Tailwind 4 / MariaDB. Masters + CRM-Marketing, multi-company and multi-branch.

**The product is ZenVanta by ZenixWeb Infotech** (the owner had "Industrial ERP" removed from the name; do not add it back) (owner confirmed the spelling with a V on 2026-12-01; it was briefly typed as "Zen" + "wanta", and before
2026-11-30 was FormEzy). `config/zenvanta.php` (`brand` holds the product, vendor and tagline), `zenvanta:*` commands, `@zenvanta.test` demo users, `X-ZenVanta-*` webhook
headers, databases `zenvanta` / `zenvanta_test` (`zenvanta` was copied with its data from the earlier database; the older ones were left in place). The folder is still
`industrial_crm`. **Branding:** vector sources in `brand/`, the portal's copies in `public/brand/` and `public/icons/`, colour tokens in `resources/css/app.css`. Product
branding is on the app, sign-in and *report* files; documents a company sends its customers carry the company's own identity. There is no dark theme.

**The authoritative brief is [ZenVanta_ERP_Master_AI_Coding_Prompt.md](ZenVanta_ERP_Master_AI_Coding_Prompt.md)**
(20 phases; it supersedes the earlier 14-phase brief). Build **one phase at a time**: inspect, implement, run the gates,
report (scope, migrations, routes, permissions, tests actually run, gaps, commands, next phase), then stop for review.
Never report a check as passed unless it was run. Setup and deployment: [README.md](README.md). Docs index: [docs/index.md](docs/index.md).

**A third brief arrived on 2026-12-01: [ZenVanta_ERP_Expansion_Brief.md](ZenVanta_ERP_Expansion_Brief.md)** (twelve ERP modules from two brochures: books of account,
GST returns, outstanding, banking, warehouse depth, POS, manufacturing costing, security, integrations — all feeding the Radar). Its audit, gap analysis, feature
tracker and proposed slices (A0 GST registration per branch → A1 books → A2 receivables / payables → A3 automatic posting → A4 final accounts → A5 GST returns → A6 bank
reconciliation, then W1 / GT1 / R3 / W2 / P2 / X1 / X2) are in [docs/erp-expansion-audit.md](docs/erp-expansion-audit.md). **The owner confirmed our own books on 2026-12-01 ("continue with A0 and build our own books"); A0, A1, A2 and A3a (sales posted automatically) are built ([docs/accounts.md](docs/accounts.md)),
A3b (the purchase side: supplier bills, purchase returns, stock) is next.** Assumption 5 now holds only for stock: an invoice posts to the books once the company switches automatic posting on (A3a). Keep that file's tracker current as slices are built.

## Phase tracker

| # | Phase | State |
|---|---|---|
| 1 | Foundation | **done** — aligned to the 20-phase brief; awaiting owner review |
| 2 | Masters (Company UI, Chart of Accounts, Location/Department/Designation/Unit, Item Group, State→PIN + Tent Studio import) | **done** — owner said to continue after the Phase 2 report |
| 3 | Ledger master | **done** — owner said to continue after the Phase 3 report |
| 4 | Item master (3-stage workflow) | **done** — owner said to continue after the Phase 4 report |
| 5 | Rate master + `RateService` | **done** — owner said to continue after the Phase 5 report |
| 6 | Sales team, targets, route plan, attendance | **done** — owner asked to carry on through Phases 7 and 8 |
| 7 | New lead: manual, Excel, follow-ups, calendar, transfer | **done** — owner asked to carry on into Phase 8 |
| 8 | Mobile API (Sanctum) + geofencing | **done** — owner said to continue after the Phase 8 report |
| 9 | IndiaMART / Just Dial | **done** — owner asked to continue into Phase 10; **not verified on a live account** |
| 10 | Existing lead & Deal | **done** — owner asked to continue into Phase 11 |
| 11 | Quotation | **done** — owner asked to continue into Phase 12 |
| 12 | Sales order → idempotent Sales Invoice | **done** — owner asked to continue into Phase 13 |
| 13 | Dashboards & reports | **done** — owner asked to continue into Phase 14 |
| 14 | Customer 360 + Tasks + SLA | **done** — its review gaps were closed together with Phase 15 |
| 15 | Campaigns + marketing automation | **built** — awaiting owner review |
| L1 | **Loss Intelligence** foundation: Brand master + industry template engine (15 templates) — see [docs/loss-intelligence.md](docs/loss-intelligence.md) | **built** — awaiting owner review (L2–L8 planned there; the CRM phases below are untouched) |
| L2 | Brand + standard cost on items, cost copied onto invoice lines, sales returns / credit notes, `NetRevenueCalculator` — [docs/returns-and-costs.md](docs/returns-and-costs.md) | **built** — awaiting owner review |
| L3 | Inventory & procurement: batch tracking, stock ledger + balances (moving average), stock entries, purchase orders, goods receipts with tolerance, posting once, expiry watch, reorder — [docs/inventory-and-procurement.md](docs/inventory-and-procurement.md) | **built** — awaiting owner review |
| L4 | Loss management: incidents under a template version, escalation, workflow with conditions + maker–checker, impact lines (4 values apart, superseded not edited, validated by another), RCA, CAPA, duplicates — [docs/loss-management.md](docs/loss-management.md) | **built** — awaiting owner review (L5 finance next) |
| L5 | Finance & costing: cost centres, approved monthly budgets, budget against actual loss, item cost history, profitability by product/brand/site — [docs/finance.md](docs/finance.md) | **built** — awaiting owner review |
| L6 | Executive dashboard, six analytics pages, KPI snapshots, header search, new layout — [docs/analytics.md](docs/analytics.md) | **built** — awaiting owner review |
| L8 | Loss, finance, returns and HR **reports and exports** (nine more, 28 in all), service-backed reports, an export cap per person — [docs/reports.md](docs/reports.md) | **built** — awaiting owner review (L7 industry pilots wait for the owner's choice of industries) |
| L8b | **Stock and procurement reports** (expiring stock, valuation, open PO lines, receipts, reorder list — 33 reports in all) and **scheduled, e-mailed reports** (relative date ranges, claimed once, pauses itself when the owner loses the right) — [docs/reports.md](docs/reports.md) | **built** — awaiting owner review |
| H5 | HR **onboarding and exit checklists**: a standard list per company, copied onto a person when they join or give notice, ticked by HR / the manager / the person — [docs/hr.md](docs/hr.md) | **built** — awaiting owner review |
| H1 | **HR & workforce** core: employee file, org chart, dated job history, notice/exit, papers, HR dashboard — [docs/hr.md](docs/hr.md) | **built** — awaiting owner review (H2 leave & attendance, H3 payroll, H4 recruitment/performance are planned there) |
| H2 | HR **leave and attendance** for all staff: leave ledger + accrual, requests decided by the manager, shifts, punches, day-close, corrections — [docs/hr.md](docs/hr.md) | **built** — awaiting owner review |
| H4 | HR **recruitment, performance and training**: openings to hire, review cycles with goals and reviews, training programs; notices for leave, corrections and these — [docs/hr.md](docs/hr.md) | **built** — awaiting owner review (H3 payroll still waits for the owner's statutory rules) |
| P1 | **Production**: bills of materials (approval master, multi-level), production orders (plan, release, issue material, report output and rejects, complete), material-only cost, yield and variance — [docs/production.md](docs/production.md) | **built** — awaiting owner review (Q1 Quality management is next) |
| Q1 | **Quality management**: inspection plans (approval master), inspections with batch hold / release, non-conformance reports linked to loss incidents and corrective actions — [docs/quality.md](docs/quality.md) | **built** — awaiting owner review |
| M1 | **Maintenance**: assets, preventive schedules, work orders (breakdown / preventive / corrective) with tasks, spare parts from stock, hours and downtime — [docs/maintenance.md](docs/maintenance.md) | **built** — awaiting owner review |
| R1 | **Profit Leakage Radar** (first slice of the "ZenVanta 2026" brief): daily sweep proposes findings from expired stock, scrap and rejected receipts; a person reports or dismisses them; nothing automatic — [docs/radar.md](docs/radar.md) | **built** — awaiting owner review (verified-savings ledger, Tally integration + cash flow, AI copilot are next; pilot = plastics / packaging) |
| R2 | **Verified Savings Ledger**: a savings measurement per verified corrective action (actual loss before / after from the loss records, volume or day normalisation, cost), Finance verifies it (not the maker or the action owner), overlapping windows refused, recurrence flagged — [docs/savings.md](docs/savings.md) | **built** — awaiting owner review (Tally integration + cash flow and the AI copilot are next) |
| S1 | **Supply planning and analysis** (from a comparison with another ERP's brochure): the **material plan** (multi-level MRP — shortage, buy or make, order-by date, what-if), **vendor performance** (delivery, quality, price → score and grade), stock aging, stock movement, purchase rate, scrap and BOM cost reports (47 reports in all), `bom.view_cost` — [docs/planning.md](docs/planning.md) | **built** — awaiting owner review (read-only; barcode / QR, sub-contracting, document store, e-invoice, configurator are not built) |
| S2 | **Labels, scanning, value-based approval, user activity** (same brochure comparison): **barcode (Code 128) and QR labels** for items and batches (A4 sheet / roll, HTML or PDF) and a **scan lookup** — [docs/labels-and-scanning.md](docs/labels-and-scanning.md); approval levels that apply **from an amount** — [docs/approvals.md](docs/approvals.md); a **user activity** page — [docs/user-activity.md](docs/user-activity.md) | **built** — awaiting owner review (not verified with a real scanner, label printer or phone camera) |
| J1 | **Job work / sub-contracting**: orders to an outside processor, material sent on a numbered delivery challan (PDF, GST s.143 / rule 45 wording), receipts at material used + job charge, unused material back at cost, losses written off, material with job workers and its one-year due date, two reports (49 in all), `job_work.*` + `job_work.move_stock` — [docs/job-work.md](docs/job-work.md) | **built** — awaiting owner review (no job worker invoice / TDS, ITC-04 file or e-way bill) |
| J2 | **ITC-04 working** (`/job-work/itc-04`): Table 4 (challan lines sent: job worker GSTIN or state, UQC, value, IGST or CGST + SGST rates), Table 5A (received back against the original challans, **first in, first out**, used + returned unused + losses, agreeing with `JobWorkFigures`), inputs still out past `job_work.return_days` (deemed supplied), the problems the form would trip on; half-yearly / yearly periods; two reports (55 in all); demo forging job — [docs/job-work.md](docs/job-work.md) | **built** — awaiting owner review (the working, **not the offline tool's upload file**; not checked against the tool; the FIFO reading is an assumption) |
| I1 | **Stock counts** (physical inventory and cycle counting): a count of one branch copies the books (every stock pool in scope: all / an item group and its sub-groups / a cycle of items not on a posted count for N days / chosen items) at the pool's average cost, **one open count per pool** (branch row lock + locking reads + `unique(…, open_flag)`), **blind** by default (books hidden until counting is finished), scan or search to count and to add what is found, finish → review with recounts (first figure kept) → approval graded by the value of every difference (maker–checker) → the difference **posted once** (`StockCountPoster`, retried by `stock:post-counts`), cancel with a reason, a count-sheet PDF, `StockCountFigures`, a report (56 in all), `stock_count.*`, demo counts — [docs/stock-counts.md](docs/stock-counts.md) | **built** — awaiting owner review (no freeze while counting, a counter may approve, no ABC classes or bin locations; not verified with a real scanner or phone) |
| G1 | **GST e-invoice and e-way bill files**: made from the invoice's own copies, checked against the portals' rules first (16-character number, GSTINs, PIN codes, HSN, totals, transport), kept byte for byte, IRN / e-way bill number recorded by hand, cancelled, the portal's **signed QR code** checked against the IRN / number / GSTIN and printed with the IRN on the invoice PDF, a status report, `sales_invoice.gst_file` — [docs/gst-einvoice.md](docs/gst-einvoice.md) | **built** — awaiting owner review (**no portal connection; not verified on the portals' sandbox**; QR signature not verified; default invoice numbers are too long) |
| D1 | **Documents on records**: files on 16 kinds of record (ledgers, items, leads, deals, orders, invoices, POs, receipts, inspections, NCRs, BOMs, job work, assets, work orders, loss incidents, tickets) with versions, a kind, "valid until" + a reminder, removed with a reason (never deleted), a virus-scanner point (none connected), a documents page and a report, `document.*` — [docs/documents.md](docs/documents.md) | **built** — awaiting owner review (no real scanner, retention policy, full-text search, preview, portal sharing or e-signature) |
| T1 | **Support tickets** (brief §6.10): numbered per branch, categories (a master, 7 seeded), priority, take / assign / move / resolve / close / reopen / cancel with append-only history, replies to the customer kept apart from internal notes, two SLA kinds (first reply, resolution) in `SlaSweep`, Customer 360 section, report (52 in all), `ticket.*`, `ticket_category.*` — [docs/support-tickets.md](docs/support-tickets.md) | **built** — awaiting owner review (no portal, no e-mail to the customer, no auto-assignment) |
| C1 | **Incentives and commission** (brief §6.11): schemes with immutable published versions (rates by person / team / product group, most specific wins), runs on the taxable value of issued invoices less approved returns, versioned per period (draft superseded, approved adjusted by the difference), maker–checker approval, own statement, report (53 in all), `commission.*` + `commission.view_all` — [docs/commission.md](docs/commission.md) | **built** — awaiting owner review (no payout posting, slabs, splits or collections basis) |
| CP1 | **Customer portal** (brief §6.8): a separate `portal` guard and `portal_users` table (never a staff user), invitations and reset links (hashed, single-use, never shown to staff), every request re-checked (revoked / customer closed / portal off ends the session at the next click), a customer sees only their own sent quotations, approved orders, invoices and tickets (never an internal note), may accept / decline a quotation (`portal.quotation_answers`), raise and write on tickets, set contact preferences; `portal_events` + `portal_account.*` — [docs/customer-portal.md](docs/customer-portal.md) | **built** — awaiting owner review (no e-mail of ticket replies, no documents shared, no ordering or payments, no 2FA; not verified with a real mail server) |
| DB1 | **Module dashboards** (from the owner's screenshots of another ERP): a **Today board** on the home page (late and waiting work across modules — each tile shown only to who may open its list and counting exactly that list's rows: `scopeLate` on production / maintenance / job work orders, the batch scopes, `openLines`, the reorder list, follow-ups, tasks, tickets, failed inspections, Radar, the approval queue — plus *My notifications*), and **production, purchase and inventory dashboards** (`/production/dashboard`, `/procurement/dashboard`, `/inventory/dashboard`; yield per item, deliveries coming up for made items, overdue supplier lines, prices against standard cost, ABC and fast / slow / non-moving classes, expiry, branches, age), no new permission — [docs/dashboards.md](docs/dashboards.md) | **built** — awaiting owner review (no stores within a branch, OEE or payment-based figures) |
| CL1 | **Calls and lead assignment** (from a call-tracking brochure, set up by role): **My calls** for tele-callers (missed calls to call back, today's call follow-ups, new leads not contacted, `tel:` links, log a call), calls logged on a lead's page (a connected call is contact: `last_contacted_at`, New → Contacted), the **call-back list** (`PhoneCall::scopeToReturn`, live) + alerts and a manager's escalation (`calls:missed`), the **call dashboard** (talk time, got through, missed, per person with time between calls, by hour, review quality — `CallFigures`), **recordings** (`phone_call.listen`), **call reviews** against the company's **call checklist** (`phone_call.review`, never one's own, score worked out), `POST /api/v1/calls` (a phone's call log, `device_call_id` kept once), two reports (58 in all), a Today tile, and **lead assignment rules** (`/crm/lead-assignment`: one branch, sources, in turn / fewest open, skip people on leave; `crm:assign-leads` every minute through `LeadTransferService` as the rule's owner, pool only) — [docs/calls.md](docs/calls.md) | **built** — awaiting owner review (**no app reads a phone's call log yet**, no AI call audit, no WhatsApp calls, no Facebook lead ads) |
| PR1 | **Purchase returns and debit notes** (left open in L3): a return against one **approved, posted goods receipt** — **from stock** (accepted goods, leave stock when approved, from the batch the receipt brought in) and/or **rejected at the receipt** (never in stock, only debited) — at most what was accepted / rejected less pending + approved returns (drafts reserve nothing) and what is on hand, checked at save and under the receipt's row lock at submission; valued at the **receipt line's own cost** (before GST); maker–checker (value-based levels); approval posts the stock **once** (`PurchaseReturnPoster`, all or nothing, retried by `procurement:post-returns`); a held or expired batch may go back; return note / debit note PDF, *Return to supplier* on the receipt, a report (59 in all), `purchase_return.*`, demo return — [docs/purchase-returns.md](docs/purchase-returns.md) | **built** — awaiting owner review (no GST on the debit note, no replacement on the order, vendor rating unchanged) |
| PQ1 | **Purchase requisitions**: a department's indent for a branch (typed, or from the reorder list / material plan), approval (value-based levels), ordered in parts on purchase orders, never beyond what is open, close / cancel, `purchase_requisition.*`, a Today tile (added with PQ2) — [docs/purchase-requisitions.md](docs/purchase-requisitions.md) | **built** — awaiting owner review (no report or API; the phone/tablet/desktop audit of its screens passed, `npm run test:browser` not run) |
| PQ2 | **Supplier quotations (RFQ)**: a request for one branch (typed, or from a requisition's open lines) to up to ten suppliers, a request PDF per supplier, quotations recorded per line (rate, lead time, validity), the comparison (lowest valid price, % above, arrives after it is needed, vendor grade, cost on the books, last rate — `RfqComparison`), a supplier chosen per line (a reason when not the lowest), **one draft purchase order per supplier through `PurchaseOrderService`**, once (row lock; race test), the choice shown on the order, a Today tile, a report (60 in all), `rfq.*` + `rfq.award` — [docs/supplier-quotations.md](docs/supplier-quotations.md) | **built** — awaiting owner review (nothing e-mailed to suppliers, no GST / freight in the comparison, the choice is not itself approved) |
| DL1 | **Deliveries and shipment tracking**: carriers (courier / transporter / platform / own vehicle / customer collects, a tracking-link pattern), shipments of an issued invoice (address and contact from the invoice, tracking number once per carrier, packages, weight, value, freight, promised date, our own vehicle's delivery person), the journey as append-only steps (never back, never earlier, nothing after finished), delivered with receiver and the phone's position, time to deliver and on time (`ShipmentFigures`), **My deliveries** + `/api/v1/shipments` for delivery staff, labels PDF, proof of delivery as documents, the journey in the customer portal, a Today tile, two reports (62 in all), `shipment.*`, `carrier.*`, `shipment.view_all`, `shipment.deliver`, role *Delivery Staff* — [docs/deliveries.md](docs/deliveries.md) | **built** — awaiting owner review (**no courier-platform integration**: steps are typed in or sent by our own staff's phones; not verified on a real phone; no customer e-mail / WhatsApp) |
| HC1 | **Tenders** (healthcare vertical, from the owner's request for a surgical-equipment dealer — plan HC1–HC6 in [docs/healthcare.md](docs/healthcare.md)): government and private hospital bids (GeM / CPPP / state portal / hospital / e-mail), priced lines with GST through `TaxService` by place of supply, a papers checklist, EMD (DD / BG / online / exempt) and tender fee, **approval by value before submission** (maker–checker, `DocumentType::Tender`, prefix `TN`), submission only when approved + papers ticked + EMD / fee paid + not after closing, technical → price bids (rank, L1, L1 rate per line) → won (supply order, delivery date, PBG) / lost / disqualified / no bid / cancelled, append-only stage history, competitors, `TenderFigures` (win rate), Today tiles, two reports (64 in all), `tender.*`, role *Tender Executive*; and the **healthcare demo company** `MSH` (`HealthcareDemoSeeder`: 10 branches, 5 logins, 5 principals, 2 banks, 60 hospitals, 35 products, 350 rates, 80 leads, 60 tenders, two-level tender approval) — [docs/tenders.md](docs/tenders.md) | **built** — awaiting owner review (no sales order from a won tender yet — HC5; not verified with a real GeM tender) |
| HC2 | **Installed base, upgrade offers and buyback** (healthcare vertical): `app/Modules/InstalledBase` — machines at customers' sites (ours or another make; serial unique per product / make; installed, price paid, warranty, AMC / CMC; in use / not working / replaced / scrapped / bought back), cover ending (`installed_base.cover_notice_days`) and old machines; **upgrade offers** (`DocumentType::UpgradeOffer`, `UO`) of new machines priced only from `RateService` (special rate = `rate.override` + reason, `recordOverride`) with GST by `GstRegistrations` + `TaxService`, against a **buyback** of the customer's machines valued by `BuybackValuer` (price paid or list rate × residual % by age × condition %, settings `buyback.*`; more needs a reason; one live offer per machine — unique `live_flag`), buyback ≤ new total, approval graded by the **buyback total**, sent → accepted (an existing-customer enquiry through `LeadService`) / declined / expired (`installed-base:expire-offers`) / cancelled, old machines collected → bought back, offer PDF, two Today tiles, two reports (69 in all), `installed_machine.*`, `upgrade_offer.*`; demo: ≈90 machines and 40 offers in `MSH` — [docs/upgrade-offers.md](docs/upgrade-offers.md) | **built** — awaiting owner review (no accounting for the exchange yet — A2 / A3; bought-back machines do not enter stock; HC3 discounts next) |
| A0 | **GST registration per branch** (expansion brief, [docs/accounts.md](docs/accounts.md)): `locations.gstin`; `GstRegistrations::forBranch()` decides the GSTIN and state a branch supplies under (its own; the company's in that GSTIN's state; **refused** in another state with none; a company with no GSTIN as before) — used by quotations, orders, tenders, the GST file checks and the challan / debit note / RFQ PDFs; the e-invoice / e-way check refuses CGST + SGST across states and IGST within one | **built** — awaiting owner review |
| A1 | **Books of account** (the owner chose our own books over Tally on 2026-12-01 — [docs/accounts.md](docs/accounts.md)): `app/Modules/Accounting` — financial years (the first = where the books begin), payment / receipt / contra / journal / opening-balance vouchers (each its own document type, number series, approval levels and rights), always balanced (service + DB `CHECK`), posted **once** on approval to the append-only `ledger_entries` (`VoucherPoster`, retried by `accounts:post-vouchers`), reversals (one live at a time), cancelled drafts, book locks, frozen accounts, `BookFigures` → trial balance, ledger statement / cash & bank book, day book (67 reports), *Books and controls*, demo books | **built** — awaiting owner review (no bills / outstanding (A2), no automatic posting (A3), no P&L / balance sheet (A4)) |
| A2 | **Receivables and payables, bill by bill** ([docs/accounts.md](docs/accounts.md)): `bills` from invoices once the books have begun (made and cancelled with the invoice, swept by `accounts:sync-bills`), opening bills and any voucher line that charges a party as *a new bill*; a line that pays a party is set against **named** bills, the **oldest first** (default for receipts / payments) or left **on account** when posted (`BillBook::applyPosting` inside `VoucherPoster`), named bills reserved while a voucher waits, a reversal undoes it; an approved return is a **credit note** against its invoice's bill; money on account set against bills later and **undone with a reason** (`outstanding.edit`); allocations append-only; `Outstanding` = outstanding / overdue / ageing / on account / net as on a day at the person's branches; **Outstanding** list + a party's page, the voucher form's bill choice, the **collection letter** (PDF / e-mail, `outstanding.remind`), overdue notices to salespeople once per bill (`accounts:collection-notices`), `CreditCheck` reading the real outstanding, four reports (73 in all), `outstanding.*`; demo bills in ZEN, NEL and VKI | **built** — awaiting owner review (no area / territory filter, WhatsApp letters, scheduled reminders to customers or interest; automatic posting is A3) |
| A3a | **Automatic posting of sales** ([docs/accounts.md](docs/accounts.md)): *Automatic posting* (`/accounts/posting`): posting rules (sales / sales returns for the company, an item group or an item — the most specific wins, up the group tree; output CGST / SGST / IGST; round-off; only an approved account of the right nature) and a **start day** per company (`posting_setups`, on or after the books begin; off by default); an **issued invoice → a sales voucher**, an **approved return → a credit note voucher**, a **cancelled invoice → an automatic reversal** (`-REV`, or the unposted voucher withdrawn) — under the document's own number, **approved already**, made **once** (document row lock + locking read + `unique(source_type, source_id, source_event)`, `SalesPostingConcurrencyTest`), posted by `VoucherPoster`; what cannot be posted waits with its reason (*Not in the books yet*, *Post now / Post all*, `accounts:auto-post` every 15 minutes); the customer's line never makes a second bill (`bill_mode` `source` on a credit note); `sales_voucher.*` / `credit_note_voucher.*` (view only) + `posting_rule.view/edit`; *In the books* on the invoice and return pages; ZEN and NEL post their sales this way | **built** — awaiting owner review (no cost centre on sales lines, no purchase side / stock / TDS — A3b) |
| M0a | **Onboarding imports** (from the client-onboarding audit, [docs/client-onboarding-audit.md](docs/client-onboarding-audit.md) R1): **ledgers, items and rates** from Excel / CSV through the existing import framework — `/masters/ledgers/import`, `/masters/items/import`, `/masters/rates/import` (`ledger.import` / `item.import` / `rate.import`), each row through the screen's own service (`LedgerService`, `ItemService` + `ItemWorkflow`, `RateMaintenance`) as the uploader's own rights, **drafts only**, add-only (a record that exists is *unchanged*); `import_batch_records` remembers what a batch made; **Send for approval** on the finished import (each record through `ApprovalService`, one digest notice per approver — `ApprovalNoticeDigest`) and **Approve all N** per import in *Pending approvals* (each still approved on its own: maker–checker, levels, amounts) — [docs/imports.md](docs/imports.md) | **built** — awaiting owner review (opening balances / bills, opening stock and employees are M0b; stock levels per branch, price lists, groups, units and brands are not imported; not run with a real client file) |
| 16 | Omnichannel integrations | **second slice built**: WhatsApp + SMS sending, delivery reports, STOP replies, sandbox mode ([docs/channels.md](docs/channels.md); **not verified on a live account**) and **website lead capture** (the company's own form posts across origins; allowed sites, trap field, per-visitor throttle, UTM/campaign, opt-in consent — [docs/integrations.md](docs/integrations.md); checked in a real browser, not yet on a live site); voice/telephony still to do (needs the owner's provider choice) |
| 17 | Advanced field sales + PWA sync | **first slice built, the PWA shell** — every page fits a phone, a tablet and a desktop (`tests/Browser/responsive.mjs` opens all of them at 375 / 768 / 1024 px), touch-sized controls, and the app installs (manifest, a service worker that keeps only build files and icons, an offline page, install and update notices) — [docs/pwa.md](docs/pwa.md); **nothing can be saved offline yet and it is not verified on a real iPhone or Android**. **Second slice built: territories and advisory route suggestions** ([docs/territories.md](docs/territories.md)). **Third slice built, server side only: `POST /api/v1/sync` and the offline conflict policy** ([docs/offline-sync.md](docs/offline-sync.md)); **the app's own offline queue and its pending / conflict / failed screens are not built**; none of it is verified on a real phone (see [docs/roadmap.md](docs/roadmap.md)). **Fourth slice built, the phone layout** ([docs/pwa.md](docs/pwa.md)): **tabs at the bottom** under 1024 px (Home + three screens of the person's everyday work, or their own four on *Phone tabs*, `users.app_tabs`), a one-row header with company and branch moved into the menu drawer, the drawer as a dialog, a Back button in the installed app, and every list with a search and two or more other filters behind a **Filters** button — awaiting owner review, **not verified on a real phone** |
| 18 | AI assistance + forecasting | **two slices built, no AI involved**: a lead's explainable, configurable **score**, **next-step advice** and **summary** from fixed rules over stored data, and an advisory **deal forecast** from the company's own closed deals ([docs/lead-scoring.md](docs/lead-scoring.md)). **Not built:** an AI provider and its governance layer (waiting for the owner to name a provider and a data policy), a score / forecast on the Leads and Deals lists, the API, reports |
| 19 | Optional extensions (portal, documents/e-sign, tickets, commission) | **four of five built** (D1, T1, C1, CP1 above) — e-signature waits for a provider |
| 20 | Hardening and launch (CI, restore test) | **first slice built** — security headers, `zenvanta:backup` / `zenvanta:restore-check` (run for real), a CI workflow (not yet run on GitHub), [docs/operations.md](docs/operations.md); **no load test, no off-site backup** yet |

Where each new CRM skill lands and which owner decisions are open: [docs/roadmap.md](docs/roadmap.md).

## Owner decisions on record

Confirmed by the owner on 2026-10-12 (Phase 1 sign-off) — treat as settled, do not revisit without being asked:

1. **Super Admin is an ordinary role holding every permission explicitly.** No `Gate::before` / `isSuperAdmin()` shortcut.
   Pending and approved documents are locked for Super Admin too. `approval.override` lets someone decide a level they
   were not designated for (recorded as an override) but never bypasses maker–checker. The demo admin therefore cannot approve
   what it submitted itself — use the seeded Approver or Accounts user for that.
2. `lead.transfer` is now `lead.assign`; the Approval Levels and Number Series screens need `setting.configure`.
   The Phase 1 migrations were edited in place (nothing deployed).
3. Demo accounts keep the password `password` (the seeder bypasses the policy); creating users through the app enforces
   the password policy.

## Open questions to the owner (defaults in force until answered)

1. **Tent Studio file layout** — we use our own template (State, District, Block, PIN Code, Locality); if theirs differs only the
   importer's column list changes.
2. **Who sees geography** — only Purchase, Accounts (added in Phase 3 for ledger addresses) and Company Admin hold `geography.view`,
   which guards the Geography *screens*. Address pickers (ledgers, leads) load states, districts and blocks on the server without
   it, so the Sales roles did not need the permission in Phase 7 and still cannot open the Geography master.
3. **Changing an approved record (decided by me in Phase 3, easy to change)** — approved records stay locked; a user who may edit
   them can **re-open** one (reason required, audited, back to draft, unusable until approved again) or switch it active/inactive.
   Ledgers use this now; Items and Rates will too. The alternative is a "pending revision" that keeps the approved version in use
   while the change is reviewed — more complete, much more work.
4. **Purchase creates suppliers only** (via `ledger.create` + no `ledger.manage_all_types`); Accounts/Company Admin handle every
   ledger type and are the only ones (besides Super Admin) who see full bank account numbers.
5. **Rates (Phase 5)** — one branch per rate (no company-wide fallback); live periods may not overlap, so a new price means ending
   the old rate first; customers are not linked to a price list yet (Phase 11 decided: chosen **per quotation**, default standard rates).
6. **Field sales (Phase 6)** — attendance is one check-in a day against *any* stop of the day's published plan; a reading less
   accurate than 150 m is refused; a manager's override (off by default) accepts a logged refusal within 7 days and never the
   manager's own; a manager's reach is their teams, everyone's is the explicit `sales.scope_all`; a person is on one team at a
   time; target achievement = approved sales orders, net of tax, cancellations out, returns in the period recorded
   ([docs/field-sales.md](docs/field-sales.md)).
7. **Leads (Phase 7)** — a new lead is *not* an approval document (`lead.approve` decides an inquiry from an existing customer, Phase 10);
   a duplicate mobile number on another open lead **warns and asks** rather than blocks; a typed-in or imported lead needs a
   mobile number; a lead's branch is fixed and its owner changes only through a hand-over; anyone with a *planned* follow-up on
   a lead may open it (not edit or hand it over) for as long as it is planned; only managers and administrators import and hand
   over; reminders go out 30 minutes before and the team's manager is told once when a follow-up is 24 hours overdue (both
   company settings). Leads cannot be exported yet ([docs/leads.md](docs/leads.md)).
8. **Mobile API (Phase 8)** ([docs/api.md](docs/api.md), contract [docs/api/openapi.yaml](docs/api/openapi.yaml)) — `/api/v1`, Sanctum
   device tokens (14 days, 5 devices a person), signing in needs the named permission `api.access` (sales roles + administrators),
   checked on every request. A person holding `attendance.create` enters leads **from the field only**: position required, checked
   by `FieldPositionGate` against today's published plan, branch = the plan's, refusal = 422 + a `lead_save` violation; everyone else
   enters typed-in leads. Entry on the *web* form and editing an existing lead are **not** geofenced (owner decision pending: close
   the web form to field staff?). A refused lead cannot be "accepted" by a manager. Deals (Phase 10) and a read-only quotation list/show (Phase 11) are in the API;
   attachment upload is not (Phase 19).
9. **Lead marketplaces (Phase 9)** ([docs/integrations.md](docs/integrations.md)) — IndiaMART pulled (and/or pushed), Just Dial pushed;
   every delivery is logged first and de-duplicated by provider lead id; **a second enquiry from a mobile number that is on an open
   lead becomes a note on that lead** (a closed lead does not block a new one); a lead with no mobile or only the placeholder name is
   kept and **incomplete**; new leads wait in the pool (or go to one named person) in one chosen branch, entered *as* the person who
   saved the connection (who must hold `lead.create` and `lead.assign`). Unsigned pushes rely on the secret address (the providers
   cannot sign). Log kept 90 days. **Built against documented shapes only — live verification pending**: IndiaMART needs a paid-seller
   Pull API key; Just Dial needs its account manager to switch the push on and send a sample payload.

10. **Inquiries and deals (Phase 10)** ([docs/deals.md](docs/deals.md)) — an *inquiry from an existing customer* is a **lead of a second kind**
    (`lead_type = existing`, an approved customer ledger fixed at entry and copied onto the lead, priced item lines, the approval
    workflow; it is locked while pending/approved and re-opened with a reason). A **deal** is made only by converting a **qualified lead
    that has an owner** (`DealService::convert`), once (`deals.lead_id` unique + the lead's row lock + a locking read), with **every line of
    the lead** across (adjusted, never dropped or swapped); the lead then sits at the Deal stage and follows its deal (lost with it). A
    deal's value and amounts are the server's; its customer and lines lock when it is pending/approved, where it stands (close date,
    probability 1–99, remarks) does not; Quotation/Won are set only by documents (`setStageBySystem`, approved deals only); re-opening a
    lost deal is `deal.reopen`; deals are never deleted; follow-ups stay on the lead. **Open reading to confirm:** the brief says an
    inquiry "once approved, may convert to Quotation" — built as a gate on a quotation made *directly* from it (Phase 11), not on
    converting it to a deal.

11. **Quotations (Phase 11)** ([docs/quotations.md](docs/quotations.md)) — a quotation is a number plus **revisions, one row each**
    (`unique(company, number, revision)`); a revision is a **draft** until it is approved and sent, and then **never changes** (the models
    refuse it; a change is a new revision, the old one *superseded*). Made from an **approved, open deal**, or directly from an **approved,
    open inquiry** that has no deal; a deal needs no quotation to be ordered. Prices **only** from `RateService` (price list chosen **per
    quotation**, standard fallback; unchanged lines keep their saved price; override = `rate.override` + reason + audit on the rate); GST
    by **place of supply** (`TaxService`: CGST+SGST within the supplier's state, IGST otherwise, half-up paise, grand total rounded to the
    rupee). Approval before sending; sending claims the revision first, then e-mails the PDF (a refusal puts it back to draft); the deal
    is in *Quotation* while a quotation of it is sent/accepted and back in *Negotiation* when none is; a follow-up call is planned
    `quotation.followup_days` after sending; `sales:quotation-expiry` (daily) expires and warns. Ordering from a quotation (Phase 12) must
    ask `QuotationConversionGuard`: hard "no" (draft, declined, superseded, withdrawn, unapproved, deal closed) is never waived; soft "no"
    (only sent, or out of date) needs `quotation.convert_exception` + a reason, audited. **Open for the owner:** plain A4 PDF (no logo /
    amount in words), e-mail only (no WhatsApp until Phase 16), no discount-approval threshold, a lost deal does not withdraw its quotations.

12. **Sales orders and invoices (Phase 12)** ([docs/sales-orders.md](docs/sales-orders.md)) — an order is made from an **accepted quotation**
    (cleared by `QuotationConversionGuard`; an unaccepted or out-of-date one only by `quotation.convert_exception` + a reason), an **approved
    deal** (no quotation needed), or **directly** for a *regular customer* (≥ `sales_order.direct_min_orders` approved orders, default 1). One
    **live** order per quotation and per deal (row lock + locking read + unique keys on the virtual `live_quotation_id` / `live_deal_id`).
    Prices: **copied as quoted** from a quotation (setting `sales_order.quotation_pricing`), otherwise the rate master. The **credit check**
    (`CreditCheck`) is warn/block/ignore by `credit_limit.behaviour`; a blocked order needs `credit_limit.override` + a reason. *Open
    assumption to confirm:* with no payments recorded, "already out" = the customer's other orders still inside their **credit days**.
    **Approving an order makes exactly one invoice** (`InvoiceGenerator`: number first, order row lock, locking existence read, rollback gives
    the number back, `unique(sales_order_id, source_key)`; retried by `sales:generate-invoices`; a failure is kept on the order as
    `invoice_error`) and wins the deal. An invoice is a **copy**, never changes, posts nothing to stock or accounts, is made in full only (the
    table is ready for parts), and is cancelled with its order. Targets are achieved by approved orders (`SalesOrderAchievement`). Accounts
    and Operations see every order via the new `sales_order.view_all`; BDEs may create and edit orders. **Open for the owner:** the credit
    assumption, "regular customer" as an order count, a won deal is not put back when its order is cancelled, no partial invoicing / API /
    e-mail of orders and invoices.

13. **Dashboards and reports (Phase 13)** ([docs/reports.md](docs/reports.md)) — sixteen baseline reports (`app/Modules/Reports`, one class each, listed by
    `ReportCatalog`) and a sales dashboard on the home page. A report needs `report.view` **and** the right to see its records (`lead.view`…); its
    rows are restricted by the same access classes as the screens (never a role name); filters are validated against what the person could have
    picked (`ReportInput::resolve`). **Actual** (approved, uncancelled orders net of tax, follow-ups done) is labelled and kept apart from
    **forecast** (open deals × probability); orders not yet approved are listed but never counted. Exports (`report.export`) are queued
    (`ReportExporter` → `GenerateReportExport`), made **as the person who asked**, kept 7 days on the private disk and downloadable only by them
    (re-checked at download); Excel ≤ 50,000 rows, PDF first 1,000. *Not built, said so on the page:* campaign performance (Phase 15), SLA
    compliance (Phase 14), AI activity (Phase 18). **Open for the owner:** the row caps, a 7-day keep, no cache, no scheduled/e-mailed reports,
    "won" per lead source meaning the deal was won, pending approvals showing a non-administrator only their own queue, BDE and Operations
    now holding `report.view`.
14. **Customer 360, tasks and SLAs (Phase 14)** ([docs/workspace.md](docs/workspace.md)) — `app/Modules/Workspace`. **Customer 360** (`/crm/customers/{ledger}`):
    a customer ledger only, for anyone with `ledger.view`; every section read through its own access class and left out when the person has no right to it;
    no bank details; records found by link (customer ledger id), not by name or phone. **Tasks**: list/board/calendar, one door `TaskService`, seen/worked through
    `TaskAccess` (own + made-by-me + the people you manage), `task.assign` to give one to somebody in reach, append-only assignment history, a repeating task makes
    the next on completion, reminders claimed with a conditional UPDATE. **SLA**: policies by source/team/priority (most specific wins, only for things made after the
    policy), optional working hours + holidays (`BusinessClock`), clocks and breaches kept by `SlaSweep` (`sla:check`, every 5 minutes) — it starts, settles from facts
    (contact, done, closed, handed over, moved) and notices; each breach logged once, told once, audited; **nothing is reassigned automatically**. **Open for the owner:**
    no pause, salespeople do not see the breach log (`sla_policy.view`), no SLA for quotations/approvals, a follow-up SLA policy runs beside Phase 7's 24-hour escalation,
    no attachments on tasks, "Add a task" only from a record's page.
14a. **Phase 14 gaps, closed with Phase 15** ([docs/workspace.md](docs/workspace.md)) — SLA clocks are made and settled by `SlaSweep` from facts (never observers), a breach is claimed by a conditional UPDATE and recorded
    once; a clock can be paused (`sla.pause`, reason, audited); quotations and approvals can be timed; the 24-hour Phase 7 follow-up alert stands down
    when a follow-up SLA policy covers the follow-up. `schedule:heartbeat` + `/admin/health` say whether the scheduler is alive.

15. **Marketing (Phase 15)** ([docs/marketing.md](docs/marketing.md)) — **e-mail is the only channel that can be handed over**; WhatsApp/SMS are
    `not_connected` until Phase 16. A message is made only by `CommunicationService` (approved + active template, `unique(company, idempotency_key)`,
    consent and frequency cap checked and the refusal *kept* as `suppressed`); `sent` = accepted by the mail server, never "delivered". Consent is an
    append-only history, the newest event wins, opt-out always wins; a marketing e-mail template must contain `{{unsubscribe_url}}` (signed link, GET
    shows, POST records). A campaign's audience is a definition worked out with the **owner's own reach** and frozen into members at launch; steps are
    sent by `CampaignRunner` (message first, then a conditional UPDATE moves the member on). Workflows are fixed triggers/conditions/actions, versions
    immutable, run **as a named person with that person's rights**, once per event (`unique(workflow_id, trigger_key)` claimed first), dry-run available,
    and no action can approve, skip consent or fire another trigger. **Open for the owner:** the lawful basis for consent is the company's, attribution is
    last-touch within 30 days (a credit, not proof), no delivery/bounce tracking until Phase 16.

16. **Loss Intelligence L1** ([docs/loss-intelligence.md](docs/loss-intelligence.md), `app/Modules/Industry`) — a second brief (Loss Intelligence ERP) was merged
    into this app; what it repeats is skipped, the rest is phased L1–L8 beside the CRM phases. **Industry templates are system data** (no `company_id`,
    seeded in every environment by `IndustryTemplateSeeder`); a company *enables* one (`company_industry_templates`, version pinned) and keeps its own KPI
    thresholds in `industry_settings`. Child rows carry a `version`; `publishNewVersion()` copies forward and a company moves on purpose. The
    default loss workflow is the rows with a NULL template id. **Brands are a plain master** (the brief wants approval — open for the owner). Money in new
    tables follows the repo (`amount()` 15,2), not the brief's 18,2. Decisions 1–8 of loss-intelligence.md are in force until answered. Thresholds in the
    seeds are examples, not standards; pharma/healthcare templates make no compliance claim.

17. **Returns, costs and net revenue (L2)** ([docs/returns-and-costs.md](docs/returns-and-costs.md)) — a return and a credit note are **one document** (`sales_returns.return_type`),
    against one *issued* invoice, one `SR/…` series, approval by anyone holding `sales_return.approve` (maker–checker on). A line's returnable quantity = invoiced − what
    *pending or approved* returns have taken (a draft reserves nothing), checked at save and again under an invoice lock at submission. An item's `standard_cost` (per base
    unit, optional) is copied onto each invoice line **once**, when the invoice is made; **no cost = null, never zero**; invoices made before L2 have none. `costing.method`
    exists but moving average waits for stock (L3), so both methods read the standard cost today. A return counts in net revenue in the period of its `return_date`, once
    **approved**. **Open for the owner:** date by approval instead of the form's date; a separate credit-note series; PDF/e-mail/API for returns.

18. **Inventory and procurement (L3)** ([docs/inventory-and-procurement.md](docs/inventory-and-procurement.md)) — stock is a **ledger** (`stock_movements`, append-only, base units, signed)
    plus **balances** per branch × item × batch (`batch_key` 0 = none), moving average per pool, no negative stock, expired/quarantined batches can be scrapped but not
    moved. Goods arrive only through an **approved goods receipt** against an **approved, open purchase order**, within the line's copied PO tolerance (accepted + rejected
    count; pending + approved receipts reserve), posted **once** by `GrnPoster` (retry `procurement:post-grns`). `costing.method` = moving average is live (branch, else
    company, else standard cost). **Sales still post nothing to stock** (assumption 5). **Open for the owner:** should an invoice/delivery issue stock and a goods return
    bring it back; GST/discounts on POs; purchase returns; cycle counts.

19. **Loss management (L4)** ([docs/loss-management.md](docs/loss-management.md)) — an incident keeps the **template version** it was made under (fields, categories,
    workflow); its state moves only through `LossWorkflowService` (transition permission, comment, approval by **someone other than the reporter**, and conditions:
    investigator → root cause → actions done → all verified and figures decided before closing). Money is impact lines of **one kind each** (actual / exposure /
    opportunity), **never added together**, superseded rather than edited, validated by someone other than the person who entered them; only validated actual is
    actual loss. A record reported twice is linked as a **duplicate** and not counted. Savings = verified CAPA results. New roles: Quality/Loss Manager, Investigator,
    CAPA Owner. **Open for the owner:** automatic incidents from scrap/expiry/rejection; a timer on untriaged incidents; attachments; multi-currency.

20. **Finance (L5)** ([docs/finance.md](docs/finance.md)) — a loss incident is *charged* to a cost centre; a budget is cost centre × month × optional loss category, an approval
    document (Accounts makes, Finance Controller approves); budget against actual compares **approved** budgets with **validated actual** loss only. Profitability = net revenue
    less cost of the lines' copied cost, with actual loss **beside** it, never subtracted; industries became a revenue dimension in L6 (by the item's industry). Every change of an item's cost is in
    `item_cost_history`. **Open for the owner:** budgets for revenue/expenses/accounts (losses only today), quarterly/yearly budgets, roll-up to parent cost centres,
    overhead allocation, a Plant/Site Head role.

21. **Analytics (L6)** ([docs/analytics.md](docs/analytics.md)) — `/executive`, six `/analytics/{page}` pages (`?format=json` gives the same data), an industry dashboard, the header
    search and KPI snapshots. Needs the new `analytics.view` plus the right to the figures (`profitability.view` for money, `loss_incident.view` for loss); a person without one
    simply does not get that section. Revenue by industry = the **item's** industry (`items.industry_template_id`; "Unassigned" otherwise). Only KPIs the system holds data for
    are measured and snapshotted (`KpiCalculator::SUPPORTED`); the others say "Not measured yet". A change on a card is blank when there was no earlier figure. **Open for the
    owner:** no revenue targets (so no target line), `/dashboard` left as the sales dashboard, snapshots stored but not charted as history.

22. **HR (H1)** ([docs/hr.md](docs/hr.md)) — `app/Modules/HR`; the brief did not specify HR, so it is planned H1–H4 in that file and built one phase at a time. An employee file is never deleted: a person
    leaves through notice → exit (`employee.record_exit`), and on the last working day (`hr:sync-exits`, daily) the **login is switched off and API tokens revoked**. Who sees a file is `EmployeeAccess`:
    `employee.view_all`, otherwise their own file and everyone below them in the reporting line; date of birth, personal e-mail, address, contacts and papers need `employee.view_sensitive` (not on one's
    own file). Job changes are dated history (`employment_events`, append-only). PAN, Aadhaar and bank details are deliberately **not** stored until payroll (H3). **Open for the owner:** statutory
    payroll rules (PF, ESI, PT, TDS), leave policy, an employee import.

23. **Leave and attendance (H2)** ([docs/hr.md](docs/hr.md)) — a leave balance is the append-only **leave ledger** (one line per `period_key` under a unique key); a request counts **working days only** and reserves its days
    while it waits; it is decided by the person's manager line (`leave.approve`) or HR (`leave.approve_all`), **never by the person themself**, on its own screen (not the approval inbox: the approver is the manager,
    which per-document-type levels cannot express). Attendance is append-only punches + a nightly, idempotent day-close; a correction adds punches marked "regularised". Field-sales attendance (Phase 6) is separate and
    unchanged. **Open for the owner:** the leave policy (types and quotas are samples), notifications, comp-off / encashment, biometric punches.

24. **Recruitment, performance and training (H4)** ([docs/hr.md](docs/hr.md)) — recruitment is HR's; an application reaches *offer* and *hired* only through `makeOffer` and `hire` (never by moving the stage); only the
    interviewer writes an interview's feedback; a hire makes the employee file through `EmployeeService` on a six-month probation and never fills more positions than the opening has. A review runs person → manager
    (never the person themself) → HR (`performance.finalise`) and is then immutable; goals are fixed once the manager has rated. Training seats are taken under the program lock. **Open for the owner:** salary in
    offers (payroll H3), a rating framework beyond 1–5, training cost and certificates. Leave, correction, interview, review and training **notices** go through `HrNotifier`
    (a failed mail never undoes the change).

25. **Loss, finance and HR reports (L8)** ([docs/reports.md](docs/reports.md)) — a report whose figure is worked out by a service (the loss Pareto, budget against actual, profitability) overrides `collection()` and reads that
    service, never a second copy of the formula; the register keeps the four loss values apart and shows a duplicate or rejected incident as not counted; HR reports leave out personal details and leave reasons; an export is limited to five waiting per
    person. **Open for the owner:** which industries to pilot (L7), scheduled/e-mailed reports, stock-expiry and procurement reports.

26. **Scheduled reports (L8b)** ([docs/reports.md](docs/reports.md)) — a report is e-mailed **only to the person who schedules it**, made as them with their access, as an attachment from the private disk; the date range is
    relative and resolved on the day it runs; a due schedule is claimed by a conditional update of `next_run_at` (one file however many runs overlap); it pauses itself, once, when the owner is inactive or can no longer export. At most
    10 per person; monthly on day 1–28. **Open for the owner:** sending to colleagues or outside addresses (a file would leave the person's own access), a per-company time zone.

27. **Onboarding and exit checklists (H5)** ([docs/hr.md](docs/hr.md)) — a person's list is a **copy** of the company's standard list, made once (`ChecklistService::start`: employee row lock + `unique(employee, kind, source line)`),
    automatically on hire and on notice; HR ticks any line, the manager (never for themself) the manager's lines, the person their own; a ticked line never changes. **Open for the owner:** reminders for late lines, blocking an
    exit until HR's lines are done, lists per department or employment type, undoing a tick. Late lines are reminded once a week (`hr:checklist-reminders`, a digest per person, claimed by a conditional update of `reminded_at`).
    A candidate has one **résumé** on the private disk (`ResumeService`, HR only, downloaded through `CandidateResumeController`).

28. **WhatsApp and SMS (Phase 16, first slice)** ([docs/channels.md](docs/channels.md)) — each channel is `off` (default: messages kept as *not connected*), `sandbox` (nothing leaves; `sandbox-…` reference) or `live` per company
    (`ChannelRegistry`); `CommunicationService::deliver()` hands a message to the provider adapter and keeps its reference (`provider_ref`); reports come back on the secret company webhook (`ChannelWebhookController`, signature
    required when live), are applied once and never backwards (`ChannelDelivery`), and a reply of STOP is an opt-out. **Built against the documented Meta Cloud API and Twilio shapes; live verification pending.** **Open for the
    owner:** WhatsApp needs Meta-approved templates outside the 24-hour window (we send text), India SMS needs DLT registration, the provider choice itself (Twilio is the assumption), voice/telephony and website lead capture.

29. **Production (P1)** ([docs/production.md](docs/production.md)) — the owner chose *core production* (no routing/capacity, no labour/overhead costing) and then Quality management. A **bill of materials** is an approval master (maker–checker,
    locked once waiting/approved; a change is a new bill and the old one is made inactive); a **production order** copies what it requires from the bill when planned; material is issued and good output received **only through
    `StockService`**, once per entry key, under the order's row lock, within the plan plus a company allowance (10% each by default); finished goods are valued at **material cost only**. Entries are append-only. **Open for the
    owner:** labour and overhead costing, routing/work centres/capacity, returning unused material, MRP/reservation, by-products, production from sales orders.

30. **Quality (Q1)** ([docs/quality.md](docs/quality.md)) — the owner chose *inspections + non-conformances + release* (no SPC, calibration or supplier quality). An **inspection plan** is an approval master (maker–checker, locked once waiting/approved);
    an **inspection** copies the plan's checks, **holds the batch** (quarantine) until it is decided, and works out **pass / fail from the limits** (never typed); a failed one is **rejected** (raises an NCR, batch stays held) or **accepted with a
    deviation** (reason ≥ 10 characters, never by the inspector, batch released). A **non-conformance** is decided (rework / scrap / use as is / return / sort — *use as is* is a deviation and releases the batch), linked to a loss incident and corrective
    action, and closed (a critical one only with an action). Holds are append-only (`batch_holds`). **Open for the owner:** an automatic hold on goods receipt / production output, sampling (AQL) tables, SPC, calibration, supplier quality.

31. **Maintenance (M1)** ([docs/maintenance.md](docs/maintenance.md)) — the owner chose *assets + preventive schedules + work orders* and a *loss incident linked by hand* (no meter triggers, no calibration). A schedule makes its work order
    `lead_days` before it falls due, **once for each due date** and never while one is open (`maintenance:generate-orders`, daily); completing it moves the schedule on from the day it was done. A work order is worked only by someone who holds
    `maintenance_order.execute` **and** the order is unassigned, theirs, or they may assign; completion needs every task ticked and a note (a breakdown also when the asset was running again); parts come only through `StockService::issue`,
    once per entry key. Downtime, MTTR, hours and parts value are **worked out by `MaintenanceFigures`**, never stored. **Open for the owner:** meter-based triggers, a calibration register, labour cost, notifications.

32. **Hardening (Phase 20, first slice)** ([docs/operations.md](docs/operations.md)) — every response carries `SecurityHeaders` (global middleware; no CSP on purpose); `zenvanta:backup` dumps the database to gzip (one snapshot, password only in the tool's
    environment) and `zenvanta:restore-check` loads it into a scratch database and compares it table by table (OK / WARN / FAIL, scratch dropped always) — scheduled only when `BACKUP_ENABLED=true`. **Verified once on the demo data (167 tables).** The
    CI workflow exists but has not run on GitHub. **Open for the owner:** acceptable data loss and recovery time, where off-site copies go, a load test with realistic volume, two-factor sign-in.
33. **Radar and the 2026 brief (R1)** ([docs/radar.md](docs/radar.md)) — owner answers on 2026-10-22: pilot **plastics / packaging**; finance by **integrating with Tally / another package** (no general ledger of our own); AI through a **self-hosted / other provider** behind a provider-independent interface (disabled until configured, provider and data policy not yet named); the Radar only **proposes** (findings become incidents only when a person reports them, never automatically). Detectors: expired stock, scrap, rejected receipt, **production material variance**, **price above standard** (`radar.price_variance_percent`); a new **high** finding, a savings measurement sent and a saving that recurs each tell people once through `LossNotifier` (a failed notice is logged, never undoes the work). A finding is valued only by `LossCalculationService` through `LossSources`; the sweep is claimed by a unique key per detector and source record; findings are written only by `RadarService`. **Open:** real plastics thresholds, a Tally data contract, the AI provider.
34. **Verified savings (R2)** ([docs/savings.md](docs/savings.md)) — a **savings measurement** (one per verified corrective action, `SavingsService` is its one door) compares the validated actual loss of the action's category
    at its branch before and after, scaled by volume or days, less cost; **Finance** verifies it (`savings_measurement.approve`, never the maker or the action's owner); once submitted the model refuses any change; two live
    measurements of the same loss may not have overlapping windows; `savings:check-recurrence` flags a loss that came back. Finance-verified savings (`LossFigures::financeVerifiedSavings`) are **never added to** the action's own
    `verified_result_amount` (`realised_savings`). Losses are read only through `LossFigures::actualFor()`. The executive dashboard shows the Radar backlog (as an *estimate*) and Finance-verified savings (`DashboardAnalytics::leakage`); reports `radar-findings` and `verified-savings` (40 reports in all). **Open:** API presence, price/mix normalisation, a multi-process race test of the branch lock.

35. **Website lead capture (Phase 16, second slice)** ([docs/integrations.md](docs/integrations.md)) — a third provider, `website` (`WebsiteProvider`, `BrowserForm`), through the same webhook, log and `LeadIntake` as the marketplaces; the sender is
    a **visitor's browser**, so the form address is public by nature. Protection is layered and said so: the company's **allowed websites** (`integrations.website_allowed_origins`, exact scheme+host+port, nothing listed = no browser; `WebsiteFormCors`
    answers the preflight and puts the site's `Access-Control-Allow-Origin` even on a refusal or a 429), a hidden **`_gotcha`** trap (a robot is told 202 and nothing is written), **10 posts a minute per visitor**; a script or server sends no `Origin`
    and is not stopped by the list. A form's tick is **consent only when the form sends the wording and the channels**, is recorded after the lead (source `website`), and **never undoes an opt-out**; no double opt-in (a claim, not proof). The page's
    `utm_*` and `campaign` code become link attribution; `CampaignAttribution::tag` no longer wipes an inferred campaign when only UTM values arrive. `config/cors.php` now covers `api/v1/*` only. **Open for the owner:** a CAPTCHA provider, double
    opt-in, one form per site/campaign, a first live page; voice/telephony still needs a provider choice.

36. **Phones, tablets and the installable app (Phase 17, first slice)** ([docs/pwa.md](docs/pwa.md)) — the app is one responsive site, installable from the account menu (*Install app*; iPhone: Share → Add to Home Screen) and needing **HTTPS or `localhost`**. `public/sw.js` keeps
    **only** `/build/assets/*` (named by content), `/icons/*` and `offline.html`; **it never stores a page, a Livewire update, an API answer or an export, and never touches a non-GET** (a stored page would show somebody's customers on a shared phone after they sign out); only a *navigation*
    that fails gets `offline.html`. A new worker waits until the person presses **Update now**. The manifest (`GET /manifest.webmanifest`, public) holds nothing about a user or company. **Nothing can be saved offline yet** — the bar says so. **Open for the owner:** the offline queue (a lead
    entered with no signal, replayed through the same idempotent API and the same geofence / permission / approval rules), push notifications, a native app, a real-device pass on an iPhone and an Android phone (only Chrome/Edge with a phone-sized window and a cut network were used), moving the other list screens (deals, quotations, orders,
    invoices, attendance, rates, employees…) onto `<x-filters>` — only **Leads** has the phone filter button so far.

37. **Territories, route suggestions and offline sync (Phase 17, second and third slices)** ([docs/territories.md](docs/territories.md), [docs/offline-sync.md](docs/offline-sync.md)) — **a territory advises, it never moves work**: coverage by state / district / block /
    PIN code / customer, **one territory per unit** (unique key on the virtual `ref`), **the most specific cover wins** (`TerritoryResolver`), only active territories are looked up, coverage is removed for real and audited, the lead page shows a *Territory* line to
    holders of `territory.view`. **Route suggestions** (`RouteSuggestion`, pure, straight-line, nearest-neighbour + 2-opt) are shown on the plan form, never longer than the planner's order, windows warned not forced, forgotten when the stops change, applied only
    through the form's ordinary Save. **`POST /api/v1/sync`** runs an offline app's queue (≤ 25) **through the real endpoints via the router** — its own `Idempotency-Key` per change (= the operation id), `@ref` between operations, seven outcomes (`SyncOutcome`:
    applied / replayed / conflict / rejected / retry / failed / skipped); the server **never merges** — a stale edit is a `conflict` the person settles; a position-checked change is judged when received against today's plan; a 401, a refused device or a 429 stops the
    rest. **Open for the owner:** assigning leads by territory (and territory targets / reports), GPS consent and purpose notice (brief 6.13), a mapping provider for road distances, `captured_at` (how far to trust a device clock), whether a queue may be all-or-nothing,
    and the offline queue **client** (nobody has built it). **New permissions do not reach existing roles** — see the gotcha: on a database that already has roles, grant `territory.*` on the Roles screen.

38. **Lead score and advice (Phase 18, first slice)** ([docs/lead-scoring.md](docs/lead-scoring.md)) — **rules, not AI**: six signals (source, details filled in, conversations that reached the person, recency, stage, value), each with a company weight
    (`scoring.*` settings), the score = points earned ÷ points available × 100, hot / warm / cold by two company cut-offs, every point explained on the lead page; closed leads are not scored; `scoring.enabled` switches it off. `LeadAdvisor` offers at most three
    next steps and a contact-by date and a summary with no name or number. It **only advises** — it never moves, assigns, plans or sends. **Deal forecast (second slice):** an open deal's page shows a chance of winning from the company's own *closed* deals that ever reached its stage,
    `(won + weight × usual) ÷ (deals + weight)` (weight 10, usual = the stage's starting probability, kept 1–99), with the counts, a thin / fair / good history label and a warning when it differs from the salesperson's figure by 20 points — **beside** that figure, never replacing it
    (the deal's probability, pipeline totals and dashboards still use the person's figure). **Open for the owner:** the AI provider and data policy (nothing calls a provider yet), a score / forecast on the Leads and Deals lists, API and reports, whether either predicts winning (not measured).

39. **Supply planning and analysis (S1)** ([docs/planning.md](docs/planning.md)) — **read-only**: it proposes and reports, it orders, reserves and changes nothing. The **material plan** (`MaterialPlanner`, `/production/planning`, needs `production_order.view` + `stock.view`)
    nets demand (what open production orders still need: copied requirement − issued; or a typed "what if we make…") against usable stock (not expired / quarantined), what is due on approved open orders (`ReorderSuggestions::dueOnOrders()`) and
    what open orders will still make; **shortage = required − usable − due − still to be made**, never below zero; a short item with an approved active bill is *made* and its components added (`BomService::requirements()`, level by level), otherwise *bought*
    (supplier last used, lead time, order-by date, estimated value at `CostResolver` cost — **no cost is counted, never zero**). Not time-phased, no reservation. **Vendor performance** (`VendorPerformance`): delivery (on-time lines ÷ lines received + lines overdue and
    still open), quality (value accepted ÷ value received), price (value ordered ÷ the same quantities at standard cost, `vendors.price_penalty` points lost per 1 % above) → weighted score (`vendors.weight_*`, a mark that cannot be measured is left out) and grade
    A–D (`vendors.grade_*`); only approved receipts and approved uncancelled orders count; it rates, it blocks nothing. **Stock aging** (`StockAging`): the stock on hand is the newest arrivals (FIFO), buckets add up to the balance exactly. **Product BOM costing** (`BomCosting`):
    material only, sub-assemblies rolled up from their own bills, missing cost left out and flagged, **new permission `bom.view_cost`** (Production Manager, Accounts, Finance Controller, Management, Company Admin) — a database that already has roles gets no grant until it is
    given on the Roles screen. **Open for the owner:** time-phased MRP and reservation, a requisition / draft PO from a shortage, labour and overhead in the cost sheet, last-paid-rate price rating, supplier evaluation forms, blocking a poor supplier, FIFO from real consumption.

40. **Labels and scanning (S2)** ([docs/labels-and-scanning.md](docs/labels-and-scanning.md)) — a label's payload is the item's code, or `CODE|BATCH` for a batch (`LabelCodes`); Code 128 only for plain printable ASCII ≤ 60, the QR always; pictures are SVG shown through a data-URI `<img>`.
    **An item with no code is left out and said so**; at most 200 labels a print; `GET /inventory/labels/print` validates its shape (422), finds ids through the company-scoped models (404 for another company's), is throttled, and **changes nothing**. Items need `item.view`, batches `stock.view`
    (so a salesperson may print an *item* label). `CodeResolver` reads a scan back by code (case-insensitive), alias or `CODE|BATCH`; stock shown is the person's branches only. The camera button uses `BarcodeDetector` where it exists — **never run: no camera in the headless browser**.
    Rendered from the PDF and **read back with ZXing** (Code 128 and QR both gave the right code, sheet and roll); **not verified with a real scanner, printer or camera**. **Open for the owner:** GS1 / EAN-13, serial numbers, a scan that receives / issues / counts, labels from a goods receipt, a barcode on printed documents.
41. **Value-based approval (S2)** ([docs/approvals.md](docs/approvals.md)) — `approval_levels.amount_from` (nullable): a level applies only to a document worth **at least** that; worked out at submission in `ApprovalService::levelsFor` from `ApprovableDocument::approvalAmount()` (purchase order `total_amount`, sales order /
    quotation / sales return `grand_total`, budget `amount`; null for everything else, which **never meets an amount level**). If no level applies, the single default approval stands — a threshold never switches approval off. Existing levels have no amount and behave as before. `DocumentType::hasValue()` decides who is offered the field.
42. **User activity (S2)** ([docs/user-activity.md](docs/user-activity.md)) — behind `audit_log.view`; read from the audit log and `users.last_login_at`; **a change is an audit entry written by a person** (system entries are not counted anywhere on the page); status: switched off → never signed in → active → signed in, no changes → dormant.
    Viewing leaves no trace, so "signed in, no changes" is the closest the system can say. **Open for the owner:** page views, an alert for a dormant account, failed sign-ins per person.

43. **Job work (J1)** ([docs/job-work.md](docs/job-work.md)) — `app/Modules/JobWork`. An order's inputs carry `per_output` (planned ÷ expected, fixed at save); **sending** issues stock (`StockService::issue`, keyed on entry + line) up to plan × (1 + `job_work.tolerance_percent`, 5 %) on challan `<order>-n`;
    a **receipt** puts good units in at (material used at each input's average sending cost + rate × good) ÷ good, rejects use material and go nowhere, returns come back at sending cost into a batch they were sent from, losses are written off without a stock movement;
    output is capped by what the material out can make (scarcest input) × tolerance. "With the job worker" = sent − used − returned − lost, **worked out only in `JobWorkFigures`**; due back = first dispatch + `job_work.return_days` (365). Completing needs everything accounted for or a write-off with a reason.
    Order row lock first (race test fails without it), entry keys, entries append-only. **Open for the owner:** the job worker's invoice / TDS 194C and payment, ITC-04, e-way bill, capital goods (3 years), direct supplier-to-job-worker shipments, job work as a production step, acting as a job worker for others.

44. **GST e-invoice and e-way bill (G1)** ([docs/gst-einvoice.md](docs/gst-einvoice.md)) — **no connection to the government portals**: the system makes the JSON the portals take (e-invoice schema 1.1 as a one-invoice list; e-way bill bulk file 1.0.0621), **from the invoice's own copies**,
    refuses to make one the portal would refuse (every reason listed), keeps it byte for byte (`gst_documents.payload` + SHA-256), and a person uploads it and types back the IRN (64 hex) / e-way bill number (12 digits). One live document of each kind per invoice (unique virtual `live_key`);
    a registered one changes only to be cancelled, a cancelled one never; nothing deleted. Making, downloading, recording and cancelling need `sales_invoice.gst_file` (Accounts, Finance Controller, Company Admin); the salesperson only sees where it stands. **The default invoice number
    `SI/AHD/26-27/00001` is 18 characters and the portals take 16** — the check says so; the series must be shortened before the first e-invoiced sale. **Built against the published schemas, not verified on the portals' sandbox.** **Open for the owner:** the invoice number format, a GSP
    for a live connection, credit-note e-invoices, exports / SEZ / reverse charge, e-way bills for job work challans and branch transfers. The portal's **signed QR code** may be pasted with the IRN (or added once later): `SignedQr` reads
    it and it must name this IRN, invoice number and seller GSTIN — **its signature is not verified**; it is printed with the IRN and acknowledgement on the invoice PDF (`SalesPdf::invoiceData`, picture by `LabelCodes`).

45. **Documents on records (D1)** ([docs/documents.md](docs/documents.md)) — `app/Modules/Documents`. **The record decides**: seeing a document is `document.view` + the right to open its record (its own policy); adding is `document.create` + opening the record
    (also an approved / locked one — a document is not part of what was approved); changing (details, a new version) is `document.edit` or the person who added it with `document.create`; removing is `document.delete` with a reason. A version is
    append-only; a removed document is hidden and **keeps its files**; nothing is deleted. Files: `AcceptedFiles` (also used by task files), 20 MB, ≤ 50 documents a record, ≤ 50 versions, private disk under a random name, handed over only as a download.
    *Valid until* → a reminder to the person who added it `documents.expiry_notice_days` (30) before, once per date (`documents:expiry-reminders`, conditional update of `expiry_notified_at`). The list and the report restrict through
    `DocumentAccess::restrict()` (each kind of record's own access class or its scoped model + view right) and ask each row's record again. **Open for the owner:** which records besides the 15, full-text search, preview, approval of
    documents, sharing with customers / suppliers, e-signature, a storage quota, purging removed files, CAD files. Every upload is put to a `FileScanner` (default `NoFileScanner`: nothing connected, recorded `not_scanned`, said on the form; `infected` is refused).

46. **Support tickets (T1)** ([docs/support-tickets.md](docs/support-tickets.md)) — `app/Modules/Support`. A ticket is for an **approved customer**, numbered `TK` per branch, with a category (plain master, seeded), priority, optional links to the
    customer's own order / invoice / enquiry that the person may open. Seeing is `ticket.view` at the person's branches (a desk is shared by its branch); **working** (reply, move, resolve, close, cancel, edit) is `ticket.edit` on a ticket that is
    unassigned, one's own, or with `ticket.assign`; assigning is `ticket.assign` to an active person with `ticket.edit` in the branch; an internal note is `ticket.comment`; reopening a resolved one is `ticket.edit`. States: open ⇄ in progress ⇄
    waiting for the customer → resolved (resolution ≥ 10 chars) → closed, or reopened (reason); cancel (reason). Closed / cancelled never change; history and notes append-only. A **reply** is marked for the customer, an **internal note** never is;
    **nothing is sent** to the customer. The first reply (or the resolution) is the first response. SLA kinds `ticket_response` / `ticket_resolution` (narrowed by team and priority) — the resolution clock is met from the history (a resolve
    followed by a reopen between sweeps still counts), a reopen starts a new clock. **Open for the owner:** portal, e-mailing replies, tickets from e-mail / WhatsApp, auto-assignment, pausing while waiting for the customer, satisfaction surveys.

47. **Commission (C1)** ([docs/commission.md](docs/commission.md)) — `app/Modules/Commission`. A scheme's **published version never changes** (dates and rates; the models refuse); versions of a scheme may not overlap. The base is the **taxable value**
    (net of discount, **no GST**) of lines of **issued** invoices dated in the period, credited to the invoice's `assigned_to`; **approved** returns dated in the period count **negative** (unless the version ignores returns); a cancelled invoice counts
    for nothing. The **most specific rate** wins (person > team on the document's date > everyone; nearer product group > parent > any). A run is calculated only for a period that has **ended**; recalculating supersedes a draft / rejected run,
    is refused while one waits for approval, and after approval makes an **adjustment** that pays only the difference (per person too). A run is an approval document (maker–checker; value = what it pays). **Payout figures are
    `commission.view_all` only** (Accounts, Finance Controller, Management); everyone else — the Sales Manager included — sees only their own. **Open for the owner:** posting payouts, slabs / accelerators, split credit, a
    manager's override, collections as the basis (no payments recorded).

48. **Customer portal (CP1)** ([docs/customer-portal.md](docs/customer-portal.md)) — `app/Modules/Portal`. A portal account is **one person at one approved customer ledger of one company**, in `portal_users` with its own `portal` guard — never a staff
    `User` (no roles, branches or membership). **One account per e-mail address, ever**; the address is fixed (proved by the invitation). Links are hashed, single-use and expire (invite `portal.invite_days` = 7, reset 1 hour) and are **only e-mailed,
    never shown to staff** (whoever sets the password could answer quotations as the customer). `PortalAuthenticate` re-reads the account on **every** request and asks `PortalAccess::problem()` (revoked, not set up, company inactive, portal off,
    customer not approved/active → signed out at the next click), `Auth::shouldUse('portal')` **for that request only**, and runs it in the account's company. A customer sees only **sent** quotations (`sent_at`), **approved** orders, their
    invoices and tickets with **customer-visible notes only**; another customer's id is a 404. Answering a quotation is **off by default** (`portal.quotation_answers`) and goes through `QuotationService::answerForCustomer()` (history names
    `portal_user_id`); tickets through `TicketService::raiseForCustomer()` / `customerReply()` (the account's own customer and branch whatever the browser sends; a customer message is **not** a first response; *waiting for the customer* goes back to
    work). Preferences: the proved e-mail both ways, the unproved mobile **only off**. `HasAuditColumns` stamps `created_by` / `updated_by` **only for a staff `User`**. **Open for the owner:** e-mailing ticket replies, sharing documents, credit notes,
    statements / payments, ordering from the portal, 2FA, proving a mobile number, one person at several customers, the portal's own address / branding.

49. **ITC-04 working (J2)** ([docs/job-work.md](docs/job-work.md)) — **read-only**, worked out only by `Itc04Statement::build()` from the job work entries (the page and both reports read it). It is the form's tables, **not the GST offline tool's upload
    file**, and is not verified against the tool. Table 4 = every challan line sent in the period (taxable value = sending cost; IGST when the job worker's state — GSTIN prefix, else the default billing address — differs from the branch's
    `state_code`, else CGST + SGST at half each). Table 5A = per receipt, each input's quantity used (`JobWorkFigures`' rule, cumulatively, so the totals agree) and returned unused plus losses, **allocated to the original challans oldest
    first** (an assumption — the records do not say which challan material came from). Challan lots still out past `job_work.return_days` at the end of the period are listed as deemed supplied. Tables 5B / 5C are empty (not recordable).
    **Open for the owner:** confirm FIFO, the upload file (JSON) once a sample from the offline tool is available, capital goods (three years), e-way bills for challans, one GSTIN per company (the system holds no per-branch GSTIN).

50. **Stock counts (I1)** ([docs/stock-counts.md](docs/stock-counts.md)) — `app/Modules/Inventory`. A count is an approval document of **one branch**; starting it copies the book stock of every **pool** in scope (item × batch, `stock_balances`) with
    the pool's average cost onto lines — the snapshot it is compared with (a line added later takes the books **at that moment**). **A pool is on at most one open count** (left out of a new count and said so; `open_flag` 1 → NULL when posted or
    cancelled; the unique key is the backstop). **Blind** by default: book figures are not on the page, the sheet or the report until counting is finished (a screen rule — *Stock on hand* still shows stock). Every line must be counted (0 for nothing)
    before **review**; a recount keeps the first figure and needs a note; a line with a difference needs a cost before submission. Approval is graded by the **gross value of the differences**; approval posts one `adjustment_in` / `adjustment_out` per
    differing line through `StockService::countDifference` (found at the line's cost, lost at the pool's average when posted), **all or nothing**, once (row lock + `posted_at` + the ledger key; retried by `stock:post-counts`). A shortage reaches the
    Leakage radar as stock adjusted out. **Open for the owner:** freezing stock while counting, keeping counters off the approval, ABC classes, bin locations, serial numbers, counting in another unit.

51. **Module dashboards and the Today board (DB1)** ([docs/dashboards.md](docs/dashboards.md)) — the owner sent screenshots of another ERP's dashboards; the *design idea* was built from figures this system already works out, nothing copied. **Read-only, no new permission**: the Today board shows a tile only to who may open the list it links to (that list's policy / permission), and **its number is that list's row count by the same rule** (`scopeLate`, the batch scopes + `ExpiryWatch::windowDays()`, `ReorderSuggestions::openLines()` / `forCompany()` at the person's branches, the follow-up and task tabs, the ticket queue); the production / purchase / inventory dashboards open with `production_order.view` / `purchase_order.view` / `stock.view` and read through the branch scope or the person's branches. Yield is **per item** (never added across items); the purchase price table needs `item.view` too and compares with the item's **current** standard cost; upcoming deliveries need `sales_order.view` and only *show* stock and what is being made beside an order (sales take no stock). ABC and fast / slow / non-moving are only `StockClassification` (new settings `inventory.abc_a_percent` 80, `abc_b_percent` 95, `fsn_days` 90, `fsn_fast_percent` 100). **Not built:** stores within a branch (a branch is the warehouse: changing it changes the stock ledger's key), OEE / machine utilisation (no run time recorded), orders past delivery / invoices or bills past due (no delivery notes, payments or supplier bills), negative stock (refused), vendor quotations. **Open for the owner:** the class lines, what counts as movement, whether a late draft counts as late.

52. **Calls and lead assignment (CL1)** ([docs/calls.md](docs/calls.md)) — `app/Modules/Calls`. A call is the **actor's own** and is **evidence** (what happened never changes, never deleted; only the recording, `returned_at` and the alert stamps are added later). Whose calls a person sees is `CallAccess` (own / the teams they manage / `sales.scope_all`; a call has no branch); its lead is shown only to who may open it. Direction and outcome must fit, talk time only on a connected call, not in the future or more than 90 days back; the number is a mobile's ten digits (`PhoneNumber`). **A connected call with a lead is contact** (`last_contacted_at` forward, New → Contacted). *To call back* is live (`scopeToReturn`: missed / rejected, within `calls.missed_window_days`, no later connected call with the number by anyone); the person is told once, the team manager after `calls.missed_escalate_minutes` once (`CallSweep`, conditional updates). **Listening** to someone else's recording is `phone_call.listen`; a **review** (`phone_call.review`) is of a connected call of someone one manages, never one's own, once, score worked out from the copied checklist. **No app reads a phone's call log yet** — `POST /api/v1/calls` waits for one; calls are typed in until then. **Lead assignment rules** hand pool leads of one branch (optionally some sources) **that arrive after the rule is switched on** in turn or to the fewest open leads, skipping inactive people and people on approved leave, **through `LeadTransferService` as the person who saved the rule, `onlyFromPool`**, under the rule's row lock. **Open for the owner:** the window and escalation time, whether a call moves a New lead to Contacted, recording retention and consent, assignment by capacity / territory, an Android call-log app, an AI provider for call audits, Facebook lead ads.

53. **The phone layout (Phase 17, fourth slice)** ([docs/pwa.md](docs/pwa.md)) — the owner asked for the mobile / responsive / installable layout to be "best set". Under 1024 px every signed-in page has **tabs at the bottom**: four items **of the person's own menu** (`NavigationMenu::tabs()`, so a tab never leads where the menu would not) and *Menu*. The standard four are Home + the first kit of `config('zenvanta.mobile_tabs.kits')` whose `when` **permission** the person holds (never a role name), topped up from `fill`; a person may choose their own on **Phone tabs** (`/account/tabs`, `AppTabs`), stored as menu keys (`NavigationMenu::keyOf`) in `users.app_tabs` (nullable JSON, a display preference: not audited, only one's own) and re-checked every time the bar is drawn. The bar hides while the on-screen keyboard is up (`<html class="typing">`, `ui.js`); anything fixed to the bottom uses `var(--app-bottom)`. The phone header is one row: **company and branch moved into the drawer** (`ContextSwitcher` `prefix` / `stacked`; the header copy only from 1024 px). The open drawer is a **dialog** (`role` bound while open, focus on `[data-dialog-focus]`). An installed app gets a **Back** button (`pwaShell().installed && canGoBack`). `<x-filters>` takes `:values` (counts the set ones) and is on every list with a search and two or more other filters. The menu now reads the person's permission names once (`NavigationMenu::holds`, the same answers as `can()`, held equal by a test for every role): every signed-in page was spending ~0.4 s on ~126 Gate checks, now ~10 ms. **Open for the owner:** counts on the tabs, tabs per device, a dark theme, real-device checks on an iPhone and an Android phone.

54. **Purchase returns and debit notes (PR1)** ([docs/purchase-returns.md](docs/purchase-returns.md)) — a return is made **from one goods receipt that is approved and in stock**, in its branch, to its supplier, numbered `PR`. A line goes back **from stock** (accepted goods; at most what was accepted) or as **rejected at the receipt** (never in stock, only debited; at most what was rejected), less what **pending or approved** returns took (a draft reserves nothing); goods from stock must be **on hand** in the receipt's batch — checked at save and again under the receipt's row lock at submission. Every line is valued at the **receipt line's own cost per base unit**, before GST (purchase orders carry none). An approval document (maker–checker, value-based levels on `total_value`); **approval takes the goods out of stock once** (`PurchaseReturnPoster`: row lock + `posted_at` + the ledger's unique key; all or nothing; a failure is kept as `post_error` and retried by `procurement:post-returns`); goods leave at the pool's moving average while the supplier is debited at the receipt's cost. **A batch on quality hold or expired may go back** (`StockService` no longer blocks `purchase_return` for it; issue and transfer still are). **Open for the owner:** re-opening the order line for a replacement, returns lowering the supplier's quality mark, GST and an e-way bill on the debit note.

55. **Purchase requisitions (PQ1)** ([docs/purchase-requisitions.md](docs/purchase-requisitions.md)) — data has one door, `PurchaseRequisitionService`; ordered / open quantities come **only from `RequisitionFigures`** (every order line whose order is not cancelled holds its quantity, drafts too); a purchase order line links by `purchase_requisition_item_id`, checked by `PurchaseOrderService` under the requisition's row lock with a locking read — and a line counts **unless its order is seen to be cancelled** (inside a transaction a competing order's header is invisible; the race test found five orders of one line when it was skipped). **Open for the owner:** whether every purchase order must come from a requisition, who approves (default: Operations User / Finance Controller), budget check.

56. **Supplier quotations (PQ2)** ([docs/supplier-quotations.md](docs/supplier-quotations.md)) — a request for quotation (`Rfq`, number `RFQ`) is **not an approval document**: draft → sent (lines and terms fixed: the suppliers have them) → awarded, or cancelled. A quotation is **valid** while quoted and not past its valid-until date; an expired one is shown, never chosen, never the lowest. Choosing a price above the **lowest valid** one needs a reason (10–500); the decision (supplier, rate, the lowest valid rate then, the reason) is **written once on the line** and is what the report and the order page show. Awarding makes **one draft purchase order per chosen supplier through `PurchaseOrderService::create`** (quoted rates, requisition links, expected = today + the longest quoted lead time), all or nothing, under the request's row lock (`RfqConcurrencyTest` makes five orders without it). Prices are before GST, as on purchase orders. Nothing is e-mailed: *Request PDF* per supplier. **New permissions `rfq.*` and `rfq.award`** (Purchase User; Accounts, Finance Controller, Operations, Management see) — a database that already has roles gets no grant. **Open for the owner:** approval of a not-lowest choice, a minimum number of quotations, e-mailing requests / a supplier portal, GST and freight in the comparison.

57. **Deliveries (DL1)** ([docs/deliveries.md](docs/deliveries.md)) — `app/Modules/Delivery`. A shipment is made only of an **issued** invoice (several per invoice allowed), at its branch, numbered `SH`, by someone with `shipment.create` who may ship it (`shipment.view_all` or seeing the invoice). The ship-to address and contact are **copied** from the invoice when booked (correctable while booked); a **tracking number is unique per carrier among live shipments** (virtual `live_tracking` unique key; a cancelled one frees it), and a courier / transporter / platform needs it before the goods leave. Progress is **append-only steps** (`shipment_events`) under the shipment's row lock: never a lower rank (out for delivery ⇄ failed attempt are one step), never earlier than the last step, never in the future, nothing after delivered / returned / lost / cancelled (`ShipmentConcurrencyTest` records five deliveries without the lock); the first step after booking sets `dispatched_at`; a failed attempt / return / loss needs a note, our own vehicle's or a collection's delivery the receiver. **Who sees** is `ShipmentAccess` (view_all; the invoice's reach; the assigned delivery person). Our delivery staff (`shipment.deliver`, role *Delivery Staff*) record only picked up / out for delivery / could not deliver / delivered, from **My deliveries** (the browser's position, HTTPS) or `POST /api/v1/shipments/{id}/events`. The customer sees steps, times and places in the portal — never notes, the driver or the position. Carriers *Our own vehicle* and *Customer collects* are company defaults; couriers and their tracking links are the company's (none guessed). Nothing moves stock (assumption 5). **Open for the owner:** which courier platforms to connect (Shiprocket, Delhivery, Blue Dart, DTDC… each needs an API account and a sample payload), customer e-mail / WhatsApp on dispatch and delivery, whether dispatch should issue stock, the e-way bill from the shipment.

58. **Tenders and the healthcare vertical (HC1)** ([docs/tenders.md](docs/tenders.md), [docs/healthcare.md](docs/healthcare.md)) — the owner asked (2026-12-01) for a surgical / hospital equipment dealer: branches across India, private and government hospitals, the tender process, offers and buyback to old clients, discounts, timely delivery, sales expenses, booking, approval at every level, and 50–100 demo entries a module, 4–5 accounts, 35 products. Planned as **HC1–HC6**; HC1 built: **tenders** and a second demo company (`MSH`, Medisurge Healthcare Solutions). A tender is an **approval document graded by its total with GST**; it is approved **before** it is submitted and is then locked (re-open with a reason to change it); submission needs the approval, every required paper, the EMD paid or exempt and the fee paid, and is never after closing; moves only forward along `TenderStage::next()`; nothing moves while it waits for approval; the EMD comes back only after the result; an EMD never paid is dropped when the tender ends. A tender is seen at the person's branches. **"4,5 account details" was read as** five supplier principals with full GST / bank details, two company bank accounts and five new logins — **confirm with the owner**. The existing demo seeder's sample rates now start **last month** (they started this month, so on the 1st of a month the backdated deals had no price and `migrate:fresh --seed` failed). **Open for the owner:** real principals and catalogue, approval values (demo: Management from ₹25 lakh), who records the EMD and a win, buyback valuation (HC2), discount limits (HC3), the expense policy (HC4).

59. **GST registration per branch (A0)** ([docs/accounts.md](docs/accounts.md)) — GST is registered per state, so a branch supplies under its **own GSTIN** (`locations.gstin`), else the company's GSTIN only when it is in that GSTIN's state (or has no state set); a branch in another state with no GSTIN is **refused**, never guessed (it used to record the company's GSTIN with the branch's CGST + SGST — a portal rejection); a company with no GSTIN behaves as before. Only `GstRegistrations::forBranch()` answers it. A branch GSTIN must be valid, of the branch's state and carry the company's PAN. `InvoiceFacts::commonProblems` refuses an invoice whose tax does not fit its seller's state (old documents are caught, not changed). **Open for the owner:** ITC-04 and the GST returns per registration (A5), a branch's own address on the printed documents.
60. **Books of account (A1)** ([docs/accounts.md](docs/accounts.md)) — **the owner chose our own double-entry books on 2026-12-01; this replaces decision 33's "no general ledger of our own"** (a Tally export can come later). The accounts are the existing ledgers under `account_groups`. A voucher is the whole double entry, always balanced; it reaches the books only when **approved** (maker–checker) and is posted once; the books (`ledger_entries`) are append-only; a posted voucher is put right only by a **reversal** approved like any other; a draft is cancelled, never deleted; nothing is dated before the books begin, in the future, in a year not opened, or on or before a **book lock**; a **frozen** account takes no new entries; a lock or freeze set after approval stops the posting (the reason stays on the voucher). Defaults used (the owner answered only "build our own books"): the books begin with the first year the company opens (demo: this year), Accounts User makes, Finance Controller approves, locks and freezes. Assumption 5 (invoices post nothing) still stands until A3. **Open for the owner:** perpetual vs periodic stock accounting and posting from invoices / challans (A3), post-dated cheques, inter-branch accounts, voucher printing.

61. **Installed base, upgrade offers and buyback (HC2)** ([docs/upgrade-offers.md](docs/upgrade-offers.md)) — the owner said "continue with HC2" without answering the buyback question, so the defaults are: **the salesperson values** a buyback (`BuybackValuer` suggests: the price paid, else the list rate, × 60 % − 8 points a year (floor 5 %) × condition A 100 / B 80 / C 60 / D 35 / not working 15 %; a higher value or one with no suggestion needs a reason), the offer is **approved by its buyback total** (demo: Sales manager, Accounts from ₹1 lakh), and the buyback is **a separate credit against payment, never a discount on the invoice** (GST stays on the full price of the new machine). A machine is on **one live offer** at most; declined / expired / cancelled offers free it; collected, it leaves service as **bought back** — it does not enter our stock and nothing is posted to the books yet. An accepted offer becomes an **existing-customer enquiry** (`makeEnquiry`, once) so the normal deal → quotation → order pipeline takes it. **Open for the owner:** the residual percentages and conditions, who may value a buyback, how the old machine enters the books (purchase from a registered / unregistered hospital) and stock (refurbish / resell / scrap), reminders to the customer before the cover ends.

62. **Receivables and payables (A2)** ([docs/accounts.md](docs/accounts.md)) — the owner asked to carry on with the pending work; the slice is the audit's A2. A **bill** is an amount a party owes or is owed (customer = receivable, supplier = payable, from the ledger's type): every invoice dated on or after the books' start, and a voucher line that charges a party and says *a new bill* (a purchase bill, an opening bill); **a charging line that does not say so makes no bill**, so an invoice journalled by hand is not counted twice. A bill never changes and is never deleted, only cancelled with its invoice; a party's live bill numbers are unique. A line that **pays** a party is set against **named** bills, the **oldest first** (default for receipts and payments) or **on account** (default for journals; the only choice on opening balances) **when the voucher is posted**; naming reserves the amount while the voucher waits, checked again at submission under the party's lock. A reversal undoes what its voucher set; an approved return is a credit note against its invoice's bill up to what is due. Money on account is set against bills later or undone with a reason by `outstanding.edit` (Accounts User, Finance Controller); **settling never changes the books**. Payables need `books.view` as well (a Sales Manager sees customers only, sends letters, never settles). The credit check reads the net outstanding + orders not yet invoiced once the books have begun. **Open for the owner:** interest on late payment, reminders e-mailed to customers on a schedule, WhatsApp letters, an area / territory filter, a supplier's bill from a goods receipt (A3), whether an order's credit check should count only the branch's bills.
63. **Automatic posting of sales (A3a)** ([docs/accounts.md](docs/accounts.md)) — the owner said "continue with A3"; the slice built is the sales side. Defaults used (no answer on perpetual vs periodic stock): **only the accounts move** — stock still moves only through its own documents, and no cost of goods sold is posted. Posting is **off until a company sets a start day** (on or after the books begin); documents dated before it are never posted, so a company that journalled its sales by hand chooses the day the hand journals stop. An automatic voucher is approved already (approver = the order's, or the return's), is never entered, approved, edited or reversed by hand, and follows its invoice (cancelled → reversed, or withdrawn while unposted). Its customer line never makes a bill (the invoice's own bill is the only one; a credit note's line is `source`). A missing account, a lock, a frozen account or no open year **makes the document wait, never guesses an account**. Finance Controller sets the rules and the start (`posting_rule.edit`); Accounts sees them. **Open for the owner:** cost centres / branch accounts on sales lines, perpetual stock and COGS, re-posting when a rule changes, the purchase side (A3b).
64. **Onboarding imports (M0a)** ([docs/imports.md](docs/imports.md)) — the owner said "continue with M0 onboarding imports" without answering the audit's question whether imported records arrive approved, so the default is the safe one: **drafts, never approved**; the uploader sends them for approval in one click and an approver approves a whole import in one click, but **every record still goes through `ApprovalService` on its own** (a person never approves what they sent; levels and amounts apply). Importers add only: a match on name / GSTIN / code / alias / the rate's key is *unchanged*, never an update. The session asks the policies **for the uploader** (Purchase: suppliers only, no bank details, no Inventory part; a rate only in the uploader's branches). A customer or supplier with no billing address or contact stays a draft and is named when the batch is sent. Default grants: Accounts User `ledger.import` + `rate.import`, Purchase User `ledger.import` + `item.import`, Company Admin all three — **a database that already has roles gets none of it until it is granted on the Roles screen**. **Open for the owner:** whether an import should arrive approved for a trusted uploader, M0b (opening balances and bills through `VoucherService`, opening stock through a stock count, employees), an update-existing mode.

## Commands

PHP here is **not** XAMPP's (8.2). Put the portable 8.3 first on PATH in every shell:

```powershell
$env:Path = "C:\Users\Sagar\tools\php-8.3.35;" + $env:Path
```

```bash
composer check                       # Pint + Larastan level 6 + Pest incl. tests/Concurrency (all must pass)
php vendor/bin/pest --colors=never   # tests only (MariaDB must be up; DB zenvanta_test)
php artisan migrate:fresh --seed
php artisan zenvanta:docs             # regenerate docs/permission-matrix.md and docs/route-inventory.md
npm run build                        # needed after any CSS/JS/Blade class change for real browsers
php artisan serve --port=8731        # ports 8000 and 8080 are used by other projects on this machine
npm run test:browser                 # headless Edge/Chrome against the running server + freshly seeded demo data (~1 min); re-seed after
php artisan crm:followup-reminders   # one round of follow-up reminders/escalations (the scheduler runs it every 5 minutes)
```

A phase's gates are: Pint, Larastan, the full Pest suite (never two Pest runs at once: each rebuilds the test database),
`npm run build`, `zenvanta:docs`, `migrate:fresh --seed`, **and `npm run test:browser`** — the last because three faults
that passed every server-side test were found only in a real browser (see Gotchas).

## Architecture rules

- Modules live in `app/Modules/{Shared,Masters,CRM,Sales}/…`; module routes are loaded from the module's service provider.
- Every company-owned model extends `TenantModel`; add `Approvable` + `implements ApprovableDocument` for workflow
  documents and `BelongsToLocation` for branch-owned ones. `approval_status`, `approved_*`, `company_id` and
  `location_id` are never mass-assignable — set them with `forceFill()` in trusted code only.
- Schema: `$table->masterColumns()`, `locationColumn()`, `amount()` (15,2), `quantity()` (15,3). Never floats.
  `masterColumns(withStatus: false)` leaves out the active/inactive `status` for a table with a state of its own (route plans,
  team memberships, stops) — the model must then also reset `protected $attributes = []` (or give its own default), because
  `TenantModel` defaults `status` to `active` and would try to insert a column that is not there.
- **Records that are evidence are append-only**: attendance, the geofence violation log and item stage history are plain
  `Model`s with `BelongsToCompany` (+ `BelongsToLocation`), no soft deletes, and `updating` / `deleting` guards that throw. A
  correction is a new row that points at the old one (an accepted attendance points at the refused attempt), never an edit.
- New permission forms go in `PermissionRegistry`; new document types in `DocumentType`; new morph aliases in
  `SharedServiceProvider` (the morph map is enforced — an unregistered model throws). Then run `zenvanta:docs`.
- Approve through `ApprovalService`, number through `NumberSeriesService` inside the same transaction as the save.
  Documents whose content includes child rows must override `approvalFingerprintParts()`. Take the number **first**, before
  the transaction writes anything else: requests then queue on the series instead of deadlocking on each other.
- **Leads and follow-ups** ([docs/leads.md](docs/leads.md)): lead data has one door, `LeadService` (`create` / `update` /
  `changeStage` / `delete`) — the form, the import and Phase 8's API all send it the same input, and it checks the branch against
  the *actor* explicitly because an import runs where nobody is signed in. "Which leads may this person see or work" is always
  `LeadAccess` (`works()` / `sees()` / `manages()`, `restrict($query, $user)` for lists, `openable($user, $leads)` for a page of
  rows); a filter may only narrow what `restrict()` allows. Ownership changes only through `LeadTransferService` (all or
  nothing, history kept); follow-ups only through `FollowupService`, and are read through `FollowupAgenda`. Stage and ownership
  history are append-only evidence. A follow-up hangs on a morph (`subject`), so deals and quotations reuse the table.
- **The mobile API owns no business rule** (`app/Modules/Api`, [docs/api.md](docs/api.md)). It authenticates a device, settles the
  company (`X-Company-Id` is honoured only for a company the person belongs to — otherwise 403, never a silent fallback), throttles,
  de-duplicates and shapes answers, then calls the services the screens use. Records are found through the caller's own reach
  (`LeadAccess::restrict()`, `FollowupAgenda::query()`) so another person's or company's id is **404**; only then do the policies
  decide (403). A refusal the person should understand (a lost lead, a follow-up already done) is checked first and answered
  `409 state_conflict` with the service's wording, not a bare policy 403. Never put a rule in a controller or a Form Request:
  requests check *shape* (types, lengths, bounds) only. Attendance and a field lead share one geofence decision,
  `FieldPositionGate::verify()` — extend that, never a second copy. Creates take `Idempotency-Key` (`idempotent:required`); the
  database's `unique(user_id, idempotency_key)` is what makes a race safe. Every route must be in `docs/api/openapi.yaml`, and
  every error code in `docs/api.md`: `ApiSpecTest` fails otherwise. Wire times are ISO 8601 with offset, money a decimal string.
- **Marketplace leads** (`app/Modules/Integrations`, [docs/integrations.md](docs/integrations.md)): a provider **adapter** (`LeadProvider`)
  knows only its wire format and limits and never touches data; `LeadApiLogStore` writes every delivery down *first* (redacted by
  `PayloadRedactor`, unique per company + provider + provider lead id); `LeadIntake` turns it into a lead through `LeadService`, the same
  door as every channel (new providers add a class, not a code path); `ProviderSync` pulls within the provider's limits. Provider
  secrets (API key, signing secret) are **company settings only** — never a column, a log line, an error message or an audit entry
  (the key is in IndiaMART's *URL*: catch `ConnectionException` and never pass its message on). A failure that only a person can fix is
  an `IntakeProblem` (not retried); the delivery stays `failed` as the dead-letter queue. The webhook answers 404 identically for every
  wrong address and 202 for anything stored, even if the lead later fails.
- **Website form** (same module): `WebsiteProvider` is an adapter like the others (reads its own documented format, touches nothing); what only a browser needs lives outside it — `WebsiteOrigins` (the allowed sites, the only place an origin
  is normalised), `WebsiteFormCors` (preflight, headers, thank-you redirect) and the robot test through `BrowserForm`. A visitor's tick reaches `ConsentService` only through `LeadIntake` (plan before the lead, write after it; never over an opt-out).
  `LeadApiLogStore`/`IntegrationList` must not assume every provider has an API key.
- **Inquiries and deals** (`app/Modules/CRM`, [docs/deals.md](docs/deals.md)): lead data still has one door, `LeadService` — an
  inquiry is `create()` with `lead.customer_ledger_id` (the customer snapshot and the line rules live there); **deal data has one door,
  `DealService`** (`convert` / `update` / `updateProgress` / `changeStage` / `reassign` / `setStageBySystem`). Which deals a person sees is
  `DealAccess`; an approver's read-only reach is `ApproverReach` (used by both `LeadAccess` and `DealAccess`) — never a role name.
  A lead's system stages (Deal, Quotation, Won, Lost-with-its-deal) are set only through `LeadService::setStageBySystem()`. The web
  forms share `EditsItemRows` + `crm/partials/item-rows.blade.php`; the API's deal endpoints ask the state-free abilities
  (`DealPolicy::work` / `assign`) first so what the *state* forbids is a 409 with the reason, not a bare 403.
- **Quotations** (`app/Modules/Sales`, [docs/quotations.md](docs/quotations.md)): quotation data has one door, `QuotationService`
  (`create` / `update` / `revise` / `send` / `accept` / `decline` / `cancel`; the scheduler uses `expire`); `QuotationPricer` turns typed
  input into a priced, taxed quotation and saves nothing (the form's live preview and the save share it); `TaxService` is the only place
  GST is worked out; `QuotationDelivery` makes the PDF and sends the e-mail; `QuotationAccess` says whose quotations a person sees (the
  owner of the lead it comes from — never a copy of the owner on the quotation); `QuotationConversionGuard` is what an order asks. A
  revision that has left draft is immutable **in the model**, not only in the service; history and dispatch rows are append-only. Take
  the QT number first in the transaction; `revise` locks the revision it copies. The deal's stage follows its quotations only through
  `DealService::setStageBySystem()`.
- **Sales orders and invoices** (`app/Modules/Sales`, [docs/sales-orders.md](docs/sales-orders.md)): order data has one door,
  `SalesOrderService` (`createFromQuotation` / `createFromDeal` / `createDirect` / `update` / `overrideCredit` / `cancel`); `OrderPricer`
  prices and taxes typed input and saves nothing (the form's live preview and the save share it); `CreditCheck` is the only place a credit
  answer is worked out; `SalesOrderAccess` says whose orders and invoices a person sees (the salesperson stored on the order — never a copy of
  the lead's owner — plus `sales_order.view_all`). **The invoice has one door, `InvoiceGenerator::generateFor()`**: ask it as often as you like,
  from a listener, a command or a button — it takes the number first, locks the order, re-reads with a locking read and lets the unique key be
  the backstop; never insert a `SalesInvoice` anywhere else. An order that is waiting/approved/invoiced/cancelled, and every invoice, is
  immutable **in the model**. The deal is won only through `DealService::setStageBySystem()`. Achievement comes from `SalesOrderAchievement`.
- **Reports and the dashboard** (`app/Modules/Reports`, [docs/reports.md](docs/reports.md)): they are read-only and own no business rule. A report is
  one class extending `Reports\Report` — `query()` returns a builder **already restricted** through `LeadAccess` / `DealAccess` / `QuotationAccess` /
  `SalesOrderAccess` / `FollowupAgenda` / `SalesScope` (never a role name), ends in a unique order key (an export reads it page by page), and the
  page, the dashboard and the export all call it. Filters go through `ReportInput::resolve()`; never read a request value into a query. Money comes out as
  decimal strings, formatted only by `ReportColumn`. An export is made by `ReportExporter::generate()` signed in as the requester; hand a file over only through
  `ReportExportDownloadController` (owner + right re-checked). Anything shown as a forecast says so (`note()`, column label); only approved results are "actual".
- **Tasks, SLAs and Customer 360** (`app/Modules/Workspace`, [docs/workspace.md](docs/workspace.md)): task data has one door, `TaskService` (`create` / `update` / `start` /
  `complete` / `cancel` / `reassign`); who sees and works a task is `TaskAccess` (never a role name); a label of the record a task is about goes through `TaskService::about($task, $viewer)`
  so it is shown only to someone who may open the record. **SLA clocks are written only by `SlaSweep`** (start, settle from facts, notice breaches — each step idempotent and claimed by a
  conditional UPDATE or a row lock); never insert a `SlaClock` or `SlaBreach` anywhere else, and never reassign work from an escalation. Customer 360 reads every section through the access
  class of its own screen (`Customer360::build`) — add a section the same way, never query another module's table directly for it.
- **Marketing** (`app/Modules/Marketing`, [docs/marketing.md](docs/marketing.md)): a message to a person has one door, `CommunicationService::queue()`
  (campaigns, workflows and people all use it); consent is `ConsentService` (never read `contact_consents` any other way); templates render only through
  `TemplateRenderer` (fixed placeholders, no code); campaign data has one door, `CampaignService`, and the audience is `AudienceBuilder` with the owner's
  reach; who sees which message is `CommunicationAccess`; workflow data has one door, `WorkflowService`, and the engine acts through the services the
  screens use as the workflow's `run_as` person. The sweeps (`marketing:run`, `automation:run`) are **data-driven and idempotent** (unique keys + conditional
  UPDATE claims), not observers. A campaign's steps and a workflow version are immutable once the campaign leaves draft / once saved.
- **Industry templates** (`app/Modules/Industry`, [docs/loss-intelligence.md](docs/loss-intelligence.md)): template data has one door, `IndustryTemplateService`
  (`enabled` / `enable` / `disable` / `resolve` / `setKpiThresholds` / `status` / `validateFields` / `moveToCurrentVersion`; `publishNewVersion` is for operators). Read a
  template through `resolve()` (pinned version + the company's thresholds), never by querying the child tables for a screen. Incident custom fields are validated by
  `validateFields()` against the version the incident was created under — never trust the browser's field list. Never write a shared template row from a company request.
- **Returns and revenue** (`app/Modules/Sales`): return data has one door, `SalesReturnService` (`create` / `update` / `returnable` / `preview`; `problemBeforeSubmit` is what the
  model's `beforeSubmitForApproval` asks); whose returns a person sees is `SalesOrderAccess::seesReturn()` / `restrictReturns()` (the invoice's salesperson — never a role name).
  Cost comes only from `CostResolver` and is written only by `InvoiceGenerator` (invoice lines) and copied from the invoice line by `SalesReturnService` — never read an item's cost to
  value a past sale. **Net revenue, COGS, profit and margin are worked out only in `NetRevenueCalculator`** — dashboards and reports call it, they do not re-sum invoices.
- **Stock** (`app/Modules/Inventory`): stock has one door, `StockService` (`receive` / `adjustIn` / `adjustOut` / `scrap` / `transfer` / `rebuildBalances`) — never insert a
  `StockMovement` or touch `stock_balances` anywhere else. Quantities reach it in base units (`UomConverter`). Reads for people go through the scoped models / `StockQuery`;
  a system valuation (`StockQuery::averageCost`) filters by the item's company explicitly. **Purchasing** (`app/Modules/Procurement`): `PurchaseOrderService` and `GrnService`
  are the doors; what was received is always *worked out* from receipts (`PurchaseOrderService::received()`), never stored; stock is posted only by `GrnPoster`.
- **Loss** (`app/Modules/Loss`): incident data has one door, `LossIncidentService`; state only `LossWorkflowService::transition()`; money only `LossCalculationService`
  (`calculate` is the only place a formula is worked out); actions only `CapaService`; the four values and the Pareto only `LossFigures` — never re-sum impact lines elsewhere.
  A workflow move's permission is the one its transition row names (seeded by `IndustryTemplateSeeder`); never hard-code who may move an incident.
- **Finance** (`app/Modules/Finance`): budgets only through `BudgetService`; **budget against actual only `BudgetVsActual`**; **profitability only `Profitability`** (it must agree with
  `NetRevenueCalculator`: a test holds them equal); never re-sum invoices, returns or impact lines for a finance screen. Cost history is written only by the `Item` model event
  (standard cost) and `StockService` (moving average after a receipt).
- **Analytics** (`app/Modules/Analytics`, [docs/analytics.md](docs/analytics.md)): read-only. Dashboard figures only through `DashboardAnalytics` (built on `Profitability` /
  `NetRevenueCalculator` / `LossFigures`), page data only through `AnalyticsPages` (screens and `?format=json` share it), a KPI only through `KpiCalculator` (never a made-up value),
  snapshots only by `KpiSnapshotService`. The filter is always `AnalyticsFilter::fromArray()`. The sidebar and the header search both read `NavigationMenu`. **A Chart.js canvas must sit in a
  `wire:ignore` wrapper** (`analytics/partials/chart.blade.php`) or Livewire's morph blanks it after a re-render.
- **HR** (`app/Modules/HR`, [docs/hr.md](docs/hr.md)): employee data has one door, `EmployeeService` (`create` / `update` / `changeJob` / `confirm` / `linkUser` / `recordNotice` / `withdrawNotice` / `finaliseExit` /
  `rejoin` / contacts / papers); a change of job is only `changeJob` (it writes the history); whose files a person sees is only `EmployeeAccess` (never a role name); the reporting-line cycle check walks the
  chain **without** the branch scope. Papers leave the private disk only through `EmployeeDocumentController`. `finaliseExit` is idempotent and is the only place a login is switched off for leaving.
- **Leave and attendance** (`app/Modules/HR`): leave data has one door, `LeaveService` (`apply` / `approve` / `reject` / `cancel` / `adjust`); the ledger is written only by it and `LeaveAccrual` (`LeaveService::post`) — never
  insert a `LeaveLedgerEntry` anywhere else. Whose requests a person sees and decides is `StaffReach` (own / below them / all; **never their own to decide**). Attendance has one door, `AttendanceService` (`punch` /
  `closeDay` / `sweep` / `recloseRange` / the corrections); `attendance_days` is written only by `closeDay`. Working days come only from `WorkCalendar` (the shared `holidays` table + `hr.weekly_off`). Take the **employee row
  lock** first (`lockForUpdate`) before checking overlap, balance or the last punch — three race tests fail without it.
- **Talent** (`app/Modules/HR`): recruitment has one door, `RecruitmentService` (`saveOpening` / `openOpening` / `closeOpening` / `saveCandidate` / `apply` / `moveStage` / `scheduleInterview` / `recordFeedback` /
  `makeOffer` / `respondToOffer` / `hire`); performance `PerformanceService`; training `TrainingService`. Never move an application to `offer` or `hired` outside them, never insert an `Interview`, `Offer`,
  `PerformanceReview` or `TrainingEnrolment` anywhere else. Take the **row lock** first (opening for hiring, program for enrolling, review for ratings). Notices only through `HrNotifier`. **A Livewire view variable
  must not share its name with a public property** (`$cycle`, `$selected`): the property wins and the page misbehaves silently — pass the view data under another name.
- **Reports** (`app/Modules/Reports`): a report needing a figure that a service works out overrides `Report::collection()` (never re-write the SQL of `BudgetVsActual`, `Profitability`, `LossFigures` or
  `DashboardAnalytics`); a register overrides `query()` and restricts through the access class of its own screen. A column key must not be the name of an Eloquent method on the model (`number` ran `LeaveRequest::number()` as a
  relation). SQL that needs "today" must bind `now()`, not call `curdate()` — the tests (and a clock set for the run) would otherwise disagree with the screen.
- **Scheduled reports** (`app/Modules/Reports`): schedules are made, paused and removed only through `ReportScheduler`; a run is `runDue()` (claim first, then `ReportExporter::request(..., $scheduleId)`), the e-mail is sent by
  `ReportScheduler::deliver()` from `ReportExporter::generate()` and its failure is logged, never thrown. A word that is reserved in MariaDB (`lines`, `rows`, `groups`…) must not be a column alias — quote it or rename it (two
  reports failed on `lines` in L8b).
- **Checklists** (`app/Modules/HR`): a person's onboarding/exit lines are made only by `ChecklistService::start()` and finished only by `tick()` (never insert or update an `EmployeeChecklistItem` elsewhere); the model refuses to
  change a finished line.
- **Channels** (`app/Modules/Marketing/Channels`): a provider adapter (`ChannelProvider`) knows only its wire format and never touches data; whether a channel is connected is only `ChannelRegistry::isConnected()` (never
  `Channel::isConnected()`, which is e-mail's alone); provider credentials are company settings only and never appear in a failure message, a log line or the audit entry (provider text goes through `PlainText::safe`);
  delivery facts are written only by `ChannelDelivery` (conditional updates, never backwards). A new provider adds a class and a registry line, not a code path.
- **Production** (`app/Modules/Production`): bill data has one door, `BomService`; order data and everything that moves stock because of an order has one door, `ProductionOrderService` (`create` / `update` / `release` / `issue` /
  `recordOutput` / `complete` / `cancel`) — take the **order row lock first**, give every issue and output an `entry_key`, and move stock only through `StockService` (`issue`, `receive`). What was issued, produced, the yield and the
  variance are **worked out by `ProductionFigures`** — never stored, never re-summed in a screen or report. Issues and outputs are append-only.
- **Quality** (`app/Modules/Quality`): plan data has one door, `InspectionPlanService`; inspections only through `InspectionService` (`start` / `record` / `complete` / `decide` / `cancel`); reports only through `NonConformanceService`; a batch is held
  or released **only** through `BatchHoldService` (never set `batches.status` elsewhere for quality reasons). Take the inspection's row lock first, and use **locking reads** for any check another transaction may have just changed (a plain read inside a
  transaction is a snapshot). Whether a check passed is **worked out in `InspectionService::record`**, never taken from the browser.
- **Maintenance** (`app/Modules/Maintenance`): asset data has one door, `AssetService`; schedules `MaintenancePlanService`; work orders and everything that moves stock because of them `MaintenanceOrderService` (`create` / `generateDue` /
  `assign` / `start` / `tick` / `issuePart` / `logHours` / `complete` / `cancel` / `linkIncident`) — take the **order row lock first**, give every part and hours entry an `entry_key`, and move stock only through `StockService`. Downtime, MTTR,
  hours and parts value come **only from `MaintenanceFigures`** — never stored, never re-summed in a screen or report.
- **Planning and analysis** (`app/Modules/Production`, `Procurement`, `Inventory`, [docs/planning.md](docs/planning.md)): the shortage of material is worked out only by `MaterialPlanner::plan()`; "due on orders" and "open order lines" only by `ReorderSuggestions::dueOnOrders()` /
  `openLines()` (the reorder list, the plan and the vendor scorecard all read them); what a bill needs of a component only `BomService::requirements()` (explosion, cost sheet and plan share it); a bill's cost only `BomCosting`; a supplier's marks only
  `VendorPerformance::marks()` (pure) over `forPeriod()`; stock age only `StockAging`. They write nothing and ask for nothing from a browser except a branch, a date and a what-if row, each re-checked on the server against what the person may use. A report needing more than one
  right overrides `Report::canRun()`. A plan must see only the branches the person works in — read them from `Location::query()`, never a raw `DB::table()` over every branch.
- **Labels and scanning** (`app/Modules/Inventory`, [docs/labels-and-scanning.md](docs/labels-and-scanning.md)): what a label says is only `LabelCodes` (payload, barcode and QR pictures — never build a barcode elsewhere); a scanned text is read back only by `CodeResolver` (clean, then code / alias / `CODE|BATCH`, through the
  company-scoped models); labels are made only by `LabelController` (shape validated, every id re-looked-up, capped at `LabelCodes::MAX_LABELS`). A scan or a print **changes nothing**. Libraries: `picqer/php-barcode-generator`, `bacon/bacon-qr-code`.
- **Value-based approval** (`app/Modules/Shared`): a document with a value overrides `approvalAmount()` (decimal string, rupees) and the type is added to `DocumentType::hasValue()`; the chain is chosen only in `ApprovalService::levelsFor`. Never branch on an amount anywhere else.
- **User activity** (`app/Modules/Shared/Services/UserActivity.php`): the one place "who did what, who is dormant" is worked out; it counts entries with a person as `causer` only.
- **Job work** (`app/Modules/JobWork`): order data and every stock movement it causes have one door, `JobWorkService` (`create` / `update` / `dispatch` / `receive` / `complete` / `cancel`) — take the **order row lock first** and give every entry an `entry_key`; what was sent, used, returned, lost and is still out comes **only from `JobWorkFigures`**. A received batch is found or made only by `Inventory\Services\BatchMaker` (production uses it too).
- **ITC-04** (`app/Modules/JobWork/Services/Itc04Statement.php`): the only place ITC-04 figures are worked out; it reads orders through the branch scope, walks every entry up to the period's end (so challans sent before the period are allocated correctly) and writes nothing. Never re-allocate receipts to challans elsewhere.
- **Stock counts** (`app/Modules/Inventory`, [docs/stock-counts.md](docs/stock-counts.md)): count data has one door, `StockCountService` (`create` / `addLine` / `removeLine` / `record` / `recount` / `finishCounting` / `backToCounting` / `cancel`; `problemBeforeSubmit` is what the model's `beforeSubmitForApproval` asks) — take the **count's row lock first** (and the branch's row lock + **locking reads** of open lines before putting a pool on a count); the difference, its value, the totals and "moved since" only from `StockCountFigures` (a report reads its `DIFFERENCE_SQL` / `VALUE_SQL`, never a second formula); stock is moved only by `StockCountPoster` through `StockService::countDifference`. Never show a blind count's book figures while it is counting (`StockCount::hidesBook()`).
- **Module dashboards** (`Analytics\Services\TodayBoard`, `Production\Services\ProductionDashboard`, `Procurement\Services\PurchaseDashboard`, `Inventory\Services\InventoryDashboard`, [docs/dashboards.md](docs/dashboards.md)): read-only and own no rule. A Today tile must count with **the same rule as the list it opens** — put the rule on the model (`scopeLate`, `Batch::scopeInStock` / `scopeExpiringWithin` / `scopeExpired`) or in the service the list uses, and have the list's filter call it; never write the condition twice. Show a tile only when `can('viewAny', …)` (or the list's own permission) allows the list. ABC / fast-slow-non-moving only `StockClassification`; what open production orders will still make only `MaterialPlanner::stillToMake()`; supplier lines still due only `ReorderSuggestions::openLines()`. Never add quantities of different items together (no plant-wide yield). A chart of counts passes `money => false` (and `integer => true` for whole numbers) to `analytics.partials.chart`.
- **Calls** (`app/Modules/Calls`, [docs/calls.md](docs/calls.md)): a call is recorded only by `CallService` (`log` / `addRecording` / `review`) — the screens' `LogsCalls` form, the lead panel, the API and the demo all use it; whose calls a person sees, hears and reviews is only `CallAccess`; every call figure only `CallFigures` (dashboard, reports, My calls); *to call back* only `PhoneCall::scopeToReturn` (the list, My calls, the dashboard, the Today tile and the sweep share it); alerts only `CallSweep`; a recording leaves the disk only through `CallRecordingController`. Never update a call's facts (the model refuses) and never read a lead through a call for someone who may not open it. The Livewire form property is `$entry`, not `$call` (`$wire.call` is Livewire's own).
- **Purchase returns** (`app/Modules/Procurement`, [docs/purchase-returns.md](docs/purchase-returns.md)): return data has one door, `PurchaseReturnService` (`create` / `update` / `returnable` / `preview`; `problemBeforeSubmit` is what the model's `beforeSubmitForApproval` asks) — take the **receipt's row lock** first; stock leaves only through `PurchaseReturnPoster` → `StockService::returnToSupplier` (once per line, `purchase_return` source); never insert a `PurchaseReturnItem` elsewhere and never value a return at today's price (the receipt line's `unit_cost`).
- **Supplier quotations** (`app/Modules/Procurement`, [docs/supplier-quotations.md](docs/supplier-quotations.md)): request data has one door, `RfqService` (`create` / `update` / `send` / `addSupplier` / `recordQuote` / `decline` / `award` / `cancel` / `fromRequisition`) — take the **request's row lock first** (`lock()`); the comparison (valid, lowest, % above, arrives late, amounts) only `RfqComparison::compare()` (a report reuses `RfqComparison::amount()`, never its own rounding); orders are made **only through `PurchaseOrderService::create`** (never insert a `PurchaseOrder` from an award). The models refuse a change to a sent request's lines (only the decision columns, once) and any change after it is awarded or cancelled.
- **Deliveries** (`app/Modules/Delivery`, [docs/deliveries.md](docs/deliveries.md)): shipment data and every step have one door, `ShipmentService` (`create` / `update` / `cancel` / `track` / `defaultsFor`) — take the **shipment's row lock first**; never insert a `Shipment` or `ShipmentEvent` elsewhere and never set `shipments.status` outside `track`/`cancel`. Who sees a shipment is only `ShipmentAccess` (`restrict` for lists, reports, the Today tile, documents; through `SalesOrderAccess::restrictInvoices`, never a copy of the salesperson); time to deliver, on time and per-carrier figures only `ShipmentFigures` (a report reads `HOURS_SQL` / `ON_TIME_SQL`); late only `Shipment::scopeLate`. What the customer portal shows is only `PortalAccess::shipments()` (it selects the columns: no remarks, driver or position). A courier platform will be an adapter that writes through `track()`, never a second path.
- **Tenders** (`app/Modules/Tenders`, [docs/tenders.md](docs/tenders.md)): tender data has one door, `TenderService` (`create` / `update` / `preview` / `move` / `recordEmd` / `tick` / `addPaper` / `setRequired` / `addBidder` / `removeBidder` / `reopen`; `problemBeforeApproval` is what the model's `beforeSubmitForApproval` asks) — take the **tender's row lock first**; never insert a `TenderItem`, `TenderChecklistLine`, `TenderBidder` or `TenderStageEntry` elsewhere and never set `tenders.stage` outside `move`; GST only through `TaxService` (the form's preview and the save share the pricing); figures only `TenderFigures`; "due soon" and "EMD to claim" only `Tender::scopeDueSoon` / `scopeEmdToClaim` (list, Today tile, reports). The healthcare demo data is only `HealthcareDemoSeeder` (it forgets any signed-in user first: a second company must be built with nobody acting).
- **Installed base and upgrade offers** (`app/Modules/InstalledBase`, [docs/upgrade-offers.md](docs/upgrade-offers.md)): machines have one door, `InstalledBaseService` (`save` / `setState`; `markBoughtBack` only from `UpgradeOfferService::collect`); offers have one door, `UpgradeOfferService` (`create` / `update` / `preview` / `send` / `accept` / `decline` / `cancel` / `expireDue` / `collect` / `makeEnquiry`; `problemBeforeApproval` is what the model asks) — take the **offer's row lock first**, then the machines' locks and a locking read of their live places before writing buybacks; never insert an `UpgradeOfferItem` or `UpgradeOfferBuyback` elsewhere. A buyback value is suggested only by `BuybackValuer`; prices only by `RateService` (an override only through `recordOverride`); GST only `TaxService` with `GstRegistrations`. "Cover ending" and "to collect" only through `InstalledMachine::scopeCoverEnding` / `UpgradeOffer::scopeToCollect`. A Livewire property must not be named after Livewire's JS helpers — the machine page's date is `$onDate`, not `$on`.
- **Lead assignment** (`app/Modules/CRM/Services/LeadAssigner.php`): rules are saved only by `LeadAssigner::save()` and applied only by `run()` / `runRules()`; a lead changes hands only through `LeadTransferService::transfer(..., onlyFromPool: true)` as the rule's `run_as` person — never set `assigned_to` from a rule directly.
- **GST files** (`app/Modules/Sales/Services/Gst`): the facts of an invoice for GST are read only by `InvoiceFacts` (the invoice's own copies, never today's masters); the files are built only by `EInvoicePayload` / `EWayBillPayload` (pure: they return payload + problems + notes and save nothing); a `GstDocument` is
  written only by `GstFilingService` (`prepare` / `register` / `addSignedQr` / `cancel`, invoice row lock first). The page's live check and the save share the builders. A unit's GST code is only `GstUnitCodes`; a signed QR is read only by `SignedQr`.
- **Documents** (`app/Modules/Documents`): document data has one door, `DocumentService` (`add` / `addVersion` / `update` / `remove` — it checks `DocumentAccess` itself); who may do what is only `DocumentAccess` (always through the record's own policy, never a role
  name); which records hold documents is only `DocumentSubjects` (a new kind = one line there + `<livewire:documents.panel type="…" :id="…" />` on its page); never insert a `Document` or `DocumentVersion` elsewhere, never serve a file except through
  `DocumentDownloadController`. File kinds are only `Shared\Support\AcceptedFiles`. The list of documents is `DocumentAccess::restrict()` plus a per-row `opens()` check.
- **Support tickets** (`app/Modules/Support`): ticket data has one door, `TicketService` (`create` / `update` / `assign` / `take` / `move` / `reply` / `resolve` / `close` / `reopen` / `cancel`) — it asks `TicketPolicy` for the actor itself and takes the
  **ticket row lock first**; never insert a `TicketNote` or `TicketHistory` elsewhere. Ticket clocks are only `SlaSweep` (`startTicketClocks` / `settleTicketClocks`), reading the ticket's stamps and history — never set an SLA clock from the
  ticket screens.
- **Commission** (`app/Modules/Commission`): schemes, versions and rates have one door, `CommissionPlanService`; runs `CommissionRunService` (`calculate` takes the **scheme row lock first**); what a period pays is worked out **only by
  `CommissionCalculator::lines()`** and each person's share of a run **only by `CommissionRunService::people()`** (the run page, *My commission* and the report all read it). Never insert a `CommissionRunLine` elsewhere; never re-sum
  invoices for commission anywhere else.
- **Customer portal** (`app/Modules/Portal`, [docs/customer-portal.md](docs/customer-portal.md)): accounts have one door, `PortalAccountService` (`invite` / `resendInvitation` / `update` / `revoke` / `reopen` / `forToken` / `setPassword` / `requestReset` /
  `changePassword`); events only `PortalLog::record()` (it writes inside the account's company — many events happen before anyone is signed in); **what a customer may see is only `PortalAccess`** (company **and** customer ledger on every query —
  never trust the tenant scope alone, never a route-model binding); writes go through the module's own customer methods (`QuotationService::answerForCustomer`, `TicketService::raiseForCustomer` / `customerReply`, `PortalPreferences`). The portal is
  plain controllers + Blade (`components/portal-layout`), no Livewire: never put a portal page behind the staff `auth` middleware or a staff page behind `PortalAuthenticate`. `PortalUser` has **no tenant scope** (the guard must find it first): a staff
  screen always narrows it with `forCompany()`. Throttle portal routes with the named limiters (`portal-write`, `portal-download`, `portal-password`) or a per-route prefix — never a bare `throttle:N,M`.
- **The installable app** (`public/sw.js`, `public/offline.html`, `resources/js/pwa.js`, `layouts/partials/pwa-*.blade.php`, [docs/pwa.md](docs/pwa.md)): the service worker's `keepable()` is the **only** thing that decides what is stored — build files and icons, nothing else; never add a page, an API
  answer or a Livewire response to it, and bump `VERSION` when its behaviour changes. The manifest is public: no user, company or record data in it. On screens: a control that must be pressed is at least 24 × 24 px (`tests/Browser/responsive.mjs` fails otherwise); **never show something only on
  hover** — Tailwind 4's `hover:` does not apply on a touch screen at all, so hover-only controls use `pointer-fine:`; a table of up to eight columns stacks on a phone by itself (`ui.js`); fields are 16 px under 768 px so iPhone Safari does not zoom.
- **Territories** (`app/Modules/CRM`, [docs/territories.md](docs/territories.md)): territory data has one door, `TerritoryService` (`save` / `addCoverage` / `removeCoverage` / `delete`); "which territory covers this place" is only `TerritoryResolver` (never query
  `territory_areas` for it elsewhere); route order advice is only `RouteSuggestion` (pure: no queries, no permission, saves nothing). A territory never reassigns a lead, a plan or a target. The state a Livewire screen keeps for a suggestion is `#[Locked]` and carries
  a fingerprint of the stops it was worked out for.
- **Offline sync** (`app/Modules/Api`, [docs/offline-sync.md](docs/offline-sync.md)): `SyncController` checks the shape of a queue; `SyncRunner` carries each operation as a sub-request **through the router** to the real endpoint (it owns no business rule — refuse a queued change
  in the endpoint, where the live call is refused too); `SyncOutcome::classify()` is the only place an HTTP answer becomes `applied`/`replayed`/`conflict`/`rejected`/`retry`/`failed`/`skipped`. Only a route that takes an `Idempotency-Key` can be queued. Do not add the
  conflict rules anywhere else: the policy table in the doc is the contract an offline client is built against.
- **Lead score and advice** (`app/Modules/CRM`, [docs/lead-scoring.md](docs/lead-scoring.md)): the score is worked out only by `LeadScorer::score()` (facts from `facts()`, weights from `config()`), next steps and the summary only by `LeadAdvisor` — never score or advise in a screen,
  a report or the API from a second copy of the rules. The deal forecast is only `DealForecaster` (`history()` once, `forecast()` per deal, `estimate()` pure); it reads the **real table `deal_stage_history`** (not "deal_stage_entries" — the model is `DealStageEntry`) and counts closed deals of the company only. They read the lead's **own record by id** (never a relation a screen loaded with a column list) and write nothing. A new signal is a method plus a `scoring.max_*` setting.
- **Design system** (`resources/css/app.css`): colours, corners and shadows are tokens in `@theme` (`brand-*` royal blue for actions, `navy-*` for the sidebar and sign-in, `accent-*` orange for the brand mark / current menu item / focus ring only — never a text background, white on it fails contrast; `bg-canvas` behind cards). Screens use the shared utilities (`card`, `card-header`, `btn-primary|secondary|danger|ghost`, `input`, `label`, `badge`, `data-table`) — restyle there, never per page. Inter is bundled through `resources/js/app.js` (`@fontsource-variable/inter`; importing it from the CSS breaks its font paths). Error pages are `resources/views/errors/minimal.blade.php` (inline styles on purpose). A `whitespace-nowrap` on table cells must stay behind `min-width: 1280px` — below that `responsive.mjs` caught a table pushing the page sideways.
- **GST registration** (`app/Modules/Shared/Services/GstRegistrations.php`): the GSTIN and state a branch supplies under come only from `forBranch()` — never read `companies.gstin` or a branch's `state_code` for a supplier anywhere else (the pricers, tenders, `InvoiceFacts` and the PDFs ask it).
- **Books** (`app/Modules/Accounting`, [docs/accounts.md](docs/accounts.md)): voucher data has one door, `VoucherService` (`preview` / `create` / `update` / `cancel` / `reverse`; `problemBeforeSubmit` is what the model asks) — take the **voucher's row lock first**, the number first; the books are written **only by `VoucherPoster`** (one `ledger_entries` row per line, `unique(voucher_line_id)`), never anywhere else, and never changed; every figure of the books (trial balance, statements, day book, later P&L / balance sheet) **only from `BookFigures`**, which reads `ledger_entries` only; years only `FinancialYears`, locks only `BookLocks`, freezes only `LedgerFreezes`. A later automatic posting (A3: invoices, receipts, stock) must **make a voucher through `VoucherService`** (or a sibling of it) and post it through `VoucherPoster` — never insert entries. A voucher's rights are of its own kind (`VoucherPolicy` asks `{kind}_voucher.*`), never a role name.
- **Bills** (`app/Modules/Accounting`, [docs/accounts.md](docs/accounts.md)): bills and allocations are written **only by `BillBook`** (`syncInvoice` / `applyReturn` / `sync` / `applyPosting` from `VoucherPoster` / `settle` / `settleOldestFirst` / `undo`) — take the **party ledgers' row locks first** (sorted by id), then locking reads of what is due (`Outstanding::dueNow`, `reserved(..., locking: true)`, `unallocatedNow`); every write has an `entry_key`; never insert a `Bill` or `BillAllocation` elsewhere, never update one (append-only; an undoing is a negative row with `undoes_id`). Every figure — outstanding, overdue, ageing, on account, net — **only from `Outstanding`** (screens, letters, reports, `CreditCheck`); a voucher line's bill choice is checked in `VoucherService` (`billPart` on save, `billProblem` at submission). Charging vs paying a party is only `BillBook::roleOf()`; the default choice only `BillBook::modeFor()`. A3's automatic posting must give its party lines a bill choice (an invoice's own bill already exists — never `new` for it).
- **Automatic posting** (`app/Modules/Accounting`, [docs/accounts.md](docs/accounts.md)): the vouchers made from other documents have one door, `SalesPosting` (`postInvoice` / `postReturn` / `cancelInvoice` / `sweep` / `waiting` / `plan`) — the **document's row lock first**, then `madeFor(..., lock: true)`; they are written only by `VoucherService::createAutomatic` (a draft while its lines are written, then approved, in one transaction — `VoucherLine` refuses lines on an approved voucher) and withdrawn only by `withdrawAutomatic`; posted by `VoucherPoster` after the transaction. Which account a line hits is only `PostingRules::resolver()` (item → group → parent groups → company); rules and the start are changed only through `PostingRules` (`posting_rule.edit`). Never insert a sales or credit note voucher elsewhere, never give an automatic voucher's party line a bill choice other than none (invoice) or `source` (return), and an A3b posting (purchase bill, stock) must be a sibling of `SalesPosting` with its own `source_type`.
- **Onboarding imports** (`app/Modules/Masters/Imports`, `app/Modules/Shared/Imports/ImportedRecords.php`, [docs/imports.md](docs/imports.md)): a row is turned into the input the screen's form sends and goes through the one door of its data (`LedgerService`, `ItemService` / `ItemWorkflow`, `RateMaintenance`) — never insert a `Ledger`, `Item` or `Rate` from an importer, and never copy a rule into it. The check and the apply share `process()`. The session asks `Gate::forUser($uploader)` for every row (an import runs where nobody is signed in) and keeps what it made through `ImportedRecords::remember()` (`import_batch_records`, append-only). Sending for approval and approving a batch are only `ImportedRecords::sendForApproval()` / `approveAll()` (each record through `ApprovalService`; at most 200 a click); notices for a batch go through `ApprovalNoticeDigest::gather()`, which `NotifyApprovers` defers to while it is gathering. Shared cell reading (dates, numbers, yes/no, lists, identity folding) is the `ReadsCells` trait.
- **Queued jobs that touch business data** use `RunsInCompanyContext` (`$this->forCompany($id)` in the constructor).
- **There is no implicit Super Admin bypass.** Super Admin is a normal role re-synced to hold every permission; extra
  reach is the explicit `tenant.access_all` / `approval.override` / `comment.moderate` permissions, and their use is audited.
  Never add a `Gate::before` shortcut or an `isSuperAdmin()` shortcut for authorisation.
- Reads that must bypass tenancy use `Model::withoutGlobalScopes(Tenancy::SCOPES)` — **never** a bare
  `withoutGlobalScopes()`, which also drops SoftDeletes and resurrects deleted rows.
- Audit comes free from the `Auditable` trait and is append-only. Never log secrets; `User` already restricts what it logs.
- Business rules are enforced on the server, not in the UI: validate in Form Requests / Livewire `validate()`, authorise
  with policies, and treat anything from the browser (company, branch, rates, prices, ids) as untrusted.
- Integrations are adapters with mock-based contract tests; mark live verification as pending until credentials exist.
- **Field sales** ([docs/field-sales.md](docs/field-sales.md)): "whose records is this person allowed to touch" is always
  `SalesScope` (own / the teams they manage / everyone with `sales.scope_all`) — policies call it and lists use the
  `ScopesToPeople` trait; never compare role names. A position from a device is only a claim: `GeofenceService::check()` decides
  and `AttendanceService` records (or logs the refusal); nothing computed on the client is trusted, and the time is the server's.
  Phase 8's mobile endpoints and lead-save call these same services (through `FieldPositionGate`), they do not re-implement them. Target achievement goes
  through the `AchievementSource` contract (bound to a null source until Sales Orders exist in Phase 12).
- **Prices come only from `RateService::getRate()`** (or `GET /masters/rates/lookup`): approved + active + in-period rates, exact unit, a
  branch the caller works in, and a `RateNotFoundException` that says why — never query `Rate` for a price. A price changed on a document
  goes through `RateService::recordOverride()` (`rate.override` + reason + audit). Live rates for one item/branch/unit/price list never
  overlap; keep that check in `Rate::conflicting()` and in `RateMaintenance` if you touch rate saving.
- **Other modules never query `Ledger` or `Item` directly for pickers or APIs** — use `LedgerLookup` / `ItemLookup` (approved + active
  + current company only) and `UomConverter` for quantities (bcmath, never floats). Item stage and approval status are kept
  in step by the `Item` model itself; do not set `workflow_stage` and `approval_status` independently.
- A document type with no approval levels configured routes to the role its model names in `defaultApproverRole()` (items →
  Accounts via `approvals.item_approver`); return `null` to leave it to anyone holding `{form}.approve`.
- **Anything that picks a ledger goes through `LedgerLookup`** (`search()` / `usable($id)`): it returns only approved, active
  ledgers of the current company and never bank data. Never query `Ledger` directly for a transaction picker or an API, and
  re-check a submitted ledger id with `usable()` on the server. The same rule will apply to Items and Rates.
- **Sensitive fields** (bank account numbers) are encrypted casts, hidden from serialisation, excluded from the audit log
  (log a masked event instead), kept out of approval fingerprints (use a keyed hash) and sent to the browser only for holders of
  the dedicated permission — enforced in the service, not just hidden in the view.
- **Spreadsheet imports** go through `app/Modules/Shared/Imports` (see [docs/imports.md](docs/imports.md)): implement `Importer` +
  `ImportSession`, register it in a module provider, add a page extending `ImportWizard`. The check and the apply share one
  code path; imports are idempotent, a blank cell never erases data, bulk writes get one audit entry, and the job runs through
  `RunsInCompanyContext`. Never hand-roll an upload-and-loop import. An import runs later, in a job where nobody is signed in:
  the session must apply the uploader's own reach (their branches, the people they may assign to) to every row itself, and
  treat the choices stored with the upload as a request. Rows that take a lock other work waits on (a lead takes its branch's
  number series) commit a few at a time (`CommitsInBatches`), not a chunk of thousands.
- **Plain masters are not approval documents** (`masterColumns(withApproval: false)`): departments, designations, units,
  geography, account/item groups, branches. Ledgers and items (Phases 3–4) are. Standard (`is_system`) account groups are locked.
- Geography is per company (each company imports its own); `ValidatesParentCompany` stops a child pointing at another
  company's parent even if a tampered id gets past form validation.

## Gotchas learned the hard way

- **Demo data seeded at fixed clock times breaks when seeded at night.** The deliveries sample booked the van load at *09:00 today* and recorded other steps at 07:45–10:15 today; seeded and checked at ~02:40 the browser check's "Delivered" was earlier than the booking and was refused (found in HC1; fixed: `sampleDeliveries` moves "this morning" back by however much the seeding is before 10:30). Likewise sample rates that start on the 1st of the month left backdated deals with no price on 1 December (fixed: they start last month). Seed and run `npm run test:browser` in the daytime, or anchor demo moments to "now".
- **A new table's auto-generated index name can be longer than MariaDB's 64 characters** (`import_batch_records_import_batch_id_record_type_record_id_unique` is 65): the migration failed with error 1059 and — because every test re-runs `migrate:fresh` — broke the other session's Pest run. Give a composite unique or index on a long table name an explicit short name (`->unique([...], 'ibr_batch_record_unique')`), and run a new migration alone first.
- **An "unknown value" in a test must really be unknown**: the M0 test used the unit "PIECES" as the invented one and the importer rightly found it (the seeded units hold *Pieces*). Pick a word no seeder uses (`FURLONGS`). And a Blade directive glued to a word (`approved@if (…)`) is not compiled — it broke the whole import page until a test rendered it (use `{{ $x ? … : '' }}` inside a sentence).
- **A full-disk run can kill a peer session's work.** Copying the project (`robocopy`, 0.24 GB) to a scratch folder for an isolated test took the last space on C: while another session's full suite was running; it died with "not enough space on the disk" and MariaDB was at risk. Check `Get-PSDrive C` before copying anything large, test on a scratch **database** (`DB_DATABASE=zenvanta_m0 php vendor/bin/pest <file>` — phpunit.xml does not force it) rather than a scratch checkout, and note that `storage/logs/laravel.log` had grown to 684 MB.
- **A second `page.signIn()` in a browser check used to stay the first person**: `/login` sends a signed-in person on to the dashboard, the form is not there, and `signIn` still returned true — the A1 voucher check "approved" as its own maker (no Approve button) and the loss check's Finance step really ran as the manager. `signIn` now signs out through the app's Sign out form first (fixed in A2). `innerText` also reports CSS `uppercase` headings in capitals: match them with `/…/i`. `responsive.mjs` takes `EXTRA=/a/1,/b/2` for pages with a parameter.
- **`offsetParent` is `null` for every `position: fixed` element in Chrome / Edge**: a browser check that reads it to mean "hidden" fails on the phone tab bar although the bar is on screen. Use `el.getClientRects().length === 0` (fixed in the phone check).
- **A peer session can start the full Pest suite while yours runs**: both rebuild `zenvanta_test` and neither result means anything. Check `Get-CimInstance Win32_Process -Filter "Name='php.exe'"` for a `vendor/bin/pest` before starting, and message the other session.

- **`$user->can('some.permission')` costs about 3 ms here** (the permission package searches its whole permission list each time, and there are hundreds). The sidebar asked it ~126 times on every page (0.4 s) until
  `NavigationMenu::holds()` read the person's permission names once. In a loop over many items, read `getAllPermissions()` once, as that method does, and keep a test that it agrees with `can()`.

- **A new constructor parameter on a Blade class component does not reach views compiled before it.** Blade sorts a tag's attributes into constructor data and plain attributes **when it compiles the view that uses the
  tag**, so `<x-shared::context-switcher prefix="nav-ctx" stacked />` compiled a few seconds before the constructor gained `$prefix` kept rendering the defaults (two copies with the same ids), with no error. Touch every view
  that uses the component (or `php artisan view:clear`) after changing a component's constructor; another session's test run can compile the view in between.

- **A file response is public by default.** `response()->file()` and `Excel::download()` return a `BinaryFileResponse` that says `Cache-Control: public` even when you set `private` in its headers — a call recording went out as
  `no-store, public` until a test asserted the header. Build it with `new BinaryFileResponse($path, 200, $headers, false)` or call `->setPrivate()` (the import error report now does). `Storage::download()` is already private.
- **`min-h-6` is not 24 px here**: the root font is 15 px, so 1.5 rem is 22.5 px and `tests/Browser/responsive.mjs` reports the control as too small. Use `min-h-7` for a touch target. Run `responsive.mjs` (not part of `npm run test:browser`)
  after adding a page or a small control: `ONLY='^/calls'` narrows it.
- **A bare `throttle:N,M` keys on the user (or the address) alone, not on the route**: every route with one shares one count, so four preference clicks used up the portal's five-a-minute password limit (a 429 in the test). Give a limit
  its own key — a named limiter (`RateLimiter::for('portal-write', …)->by('portal-write|'.$who)`) or the third parameter (`throttle:5,10,portal-forgot`). The staff routes still use bare throttles (they share a count per person).
- **`actingAs($user, 'portal')` and `Auth::shouldUse()` change the default guard for the rest of the test (and process).** The portal middleware puts the previous default back in `finally`; tests sign a customer in with
  `Auth::forgetGuards(); Auth::guard('portal')->setUser($account)`, never `actingAs(…, 'portal')`. A guard keeps the model it was given: re-read the account in the middleware, or a revoked account in a long-lived worker (or a test) stays signed in.
- **A model method whose name starts with `scope` is an Eloquent local scope** (`scopeLabel()` would answer `StockCount::query()->label()`): name a helper that describes a record's scope something else (`coverageLabel()`).
- **Fixtures for a second company must be built before anyone is acting** — `seedDefaults($beta)` while signed in as the first company's manager throws `TenantAccessException` (the tenant check runs as the acting user).
- **A Livewire panel embedded in other pages must never print `<x-status />`.** It renders the *page's* flash message too: the documents panel made the lead and deal pages say "The lead is now Contacted." twice — every Pest test
  passed, the browser checks caught it. A child component keeps its own `#[Locked] public string $notice` for what *it* did. `DocumentsTest` holds it (the lead page says a flashed message exactly once).
- **This machine's antivirus blocks the EICAR test string**: a file holding it cannot be opened the moment it is written (`finfo::file …: Failed to open stream: Invalid argument`) — and Laravel's
  `UploadedFile::fake()->createWithContent()` hit the same wall. Test a scanner with a marker of your own and a real temp file (`tempnam` + `new UploadedFile($path, $name, null, null, true)`).
- **A CSS selector with `wire\:model` loses its escape inside an evaluated browser script** (`js\`…${selector}…\`` puts it in a JS string literal, where `\:` is just `:`). Select by an id or an id prefix
  (`input[id^=doc-file-]`) instead. And a forbidden page has no `<main>`: read `document.body.innerText` when a check expects a 403.
- **A test fixture that is a B2B customer needs a GSTIN** (`LedgerService` refuses one without); leave `customer_kind` out when the test is not about GST — all seven ticket tests failed on it at once.

- **Render a generated PDF to an image and look at it.** The first label PDF passed every test and a browser check, yet its QR codes were clipped at the page edge (3 × 70 mm does not fit 196 mm of printable width) and a 50 × 25 mm label ran onto three pages (a table cell's height plus its padding
  exceeded the page). DomPDF sizes table cells differently from a browser: give a cell the height *inside* its padding. `pip install --target <scratch> pymupdf zxing-cpp` renders and decodes it (`pymupdf.open(f)[0].get_pixmap(dpi=300)`; `zxingcpp.read_barcodes(image)`).
- **An audit-log count that must agree with a per-person figure has to filter the same way.** The user-activity page counted *where* changes were from every audit row, including entries written with nobody signed in (the fixtures that create a company and a branch), while the per-person
  figures counted only entries with a person as `causer` — the two disagreed and only a test with a hand count noticed. Filter `causer_type` in every query of the page.
- **A role in a test is not always what the screen's name suggests.** The BDE role holds `item.view` (it needs items on a quotation), so "forbidden for BDE" was the wrong expectation for an item label; a role with neither right is `CAPA Owner`. Check `PermissionRegistry::defaultRoles()` before writing "forbidden".
- **`composer require` can run for ten minutes on this machine** (its post-install scripts) and wrote `"*"` as the constraint for both packages (this project sets `minimum-stability: dev`): pin a caret version in `composer.json` and run `composer update --lock --no-scripts` to bring the hash back.
- **A what-if is netted against everything that is already being made.** The first "plan a finished item" test returned no shortage because the two open orders in the same test were already making 600 of the item: scheduled output counts as supply, so a what-if test must have
  no such orders (or ask for more than they make). Likewise the *Production Manager* sees no purchase orders and the *Purchase User* holds no `report.view`: pick the role a test acts as from `PermissionRegistry::defaultRoles()`, not from what the screen is about.
- **A report row holds only its columns.** `Report::present()` returns the declared columns, so a test that groups rows by a helper key (`origin`) finds nothing — key by a column (`origin_label`). Branch names in tests are `"{code} Branch"`.
- **Any rule that reads a relation must not trust how a screen loaded it.** The lead page loads `source:id,name`; the scorer read `$lead->source->code`, got `null`, and the same lead scored 35 on the page and 55 in the unit test (exactly the 20-point source weight). Only the page
  test caught it. Look the thing up by its foreign key (`LeadSource::find($lead->lead_source_id, [...])`) and keep a test that scores the same record with the relation loaded in full, with a column list, and not at all.
- **A shared long-running dependency can be down without telling you.** MariaDB was not running when a full Pest run was started, so the first minutes of results meant nothing (and a second session had to start it). Before a full run: `Test-NetConnection 127.0.0.1 -Port 3306`.

- **`RolePermissionSeeder` gives a default role its permissions only when the role is first created.** A new form's permissions (`territory.*`) are created and given to Super Admin on any re-run, but Sales Manager, BDE and Company Admin of an *existing* database get none of
  them — the admin's edited matrix is never overwritten. So a new screen answers 403 to every demo user until a `migrate:fresh --seed` (or a grant on the Roles screen); check `->can()` as the roles you mean, and say so when a phase adds permissions. A browser check for a
  new screen needs a fresh seed first.
- **A sub-request through the router needs the request rebound.** `SyncRunner` calls `Router::dispatch($sub)` for each queued change; the `request()` helper, the user resolver and the route resolver follow `app()->instance('request', $sub)` (the kernel does the same), so bind it
  for the call and put the original back in `finally`. The sanctum guard keeps its resolved user, so the same device authenticates every operation. Laravel sorts `throttle` ahead of unknown middleware (see the website-form gotcha), so keep the throttle on the real routes.
- **A test that resends a queue must resend it byte for byte.** `nextMobile()` and `Str::uuid()` inside the body make a *different* request under the same `Idempotency-Key`, which is correctly refused (`idempotency_key_reused`); keep the operations in variables.
- **A Livewire view variable and a public property must not share a name — also for what a service returns:** the route-plan form holds `public array $suggestion` and passes its panel as `advice`. And a public property that holds a computed result must be `#[Locked]`.

- **A phone-sized browser window is not a touch device.** Headless Chrome at 375 px still reports `pointer: fine` and `hover: hover`, so a control kept for touch (or hidden until hover) behaves as on a desktop and a responsive audit sees the wrong thing. `Page.viewport(w, h, true)` in
  `tests/Browser/driver.mjs` switches touch emulation on; `responsive.mjs` does so up to 1024 px. The tree on *Item groups* hid its Add / Edit / Delete behind `group-hover` and was unusable on a phone until the audit ran as touch.
- **Network emulation belongs to the session that set it, and a service worker is a separate target from its page.** `Page.offline(true)` must cut the worker as well as the page (else the worker still fetches and no offline page appears), and it must **reuse one session per worker**: a second
  session setting `offline: false` does not undo the first's override, so the worker stayed offline and the check failed in a confusing way (the page stuck on the offline page). Mutation-check the worker's "keeps only build files" rule by widening `keepable()` and watching `run.mjs installable` go red.
- **Markup that sits in the layout on every page must not look like a page's own notice.** The PWA bars (offline, update) were first written with `role="status"`; `NoticesTest` and the browser checks tell "this page said something" from "nothing said" by that role, so
  the one test that asserts a quiet page failed — and only on the full run, because I had only run the PWA tests narrowly. Use `aria-live="polite"` alone for an always-present live region (it needs no role), and **run the full suite before calling a layout change done**.
- **Two sessions can be editing this checkout at once** (a second Claude session built territories while the PWA shell was written). Check `git status` for files you did not write before assuming the tree is yours, agree who runs `migrate:fresh`, the Pest suite (it rebuilds `zenvanta_test`), `npm run build` and `zenvanta:docs`
  (it rewrites two shared docs), and message the other session before each — see the `ListAgents` / `SendMessage` tools.

- **Laravel sorts `throttle` ahead of any middleware it does not know**, whatever order a route group lists them in — so a middleware listed before `throttle:…` still ran *after* it and never saw the 429 (the website form's CORS headers were missing
  from a throttled answer until a test said so). Put it in the priority list: `$middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: …)` in `bootstrap/app.php` (the Router has no such method in this version). An exception thrown
  *inside* a middleware's `$next` is turned into a response by the pipeline, so a middleware placed correctly does see and can decorate a refusal.
- **`SettingsService::get()` throws on a key with no definition.** A provider with no pull API has no `integrations.<provider>_api_key`, so code that loops over providers (`LeadApiLogStore::secrets`, the integrations screen) must ask `canPull()` /
  `definitions()` first — a new provider failed the whole screen until it did.

- **`INSERT IGNORE` then `SELECT … FOR UPDATE` on the same row deadlocks under concurrency**: on an existing row INSERT IGNORE takes a *shared* lock, and two
  transactions both upgrading to exclusive deadlock (found by `tests/Concurrency/StockConcurrencyTest` on `stock_balances`). Take the exclusive lock directly with
  `INSERT … ON DUPLICATE KEY UPDATE` (`DB::table()->upsert()`), then read it.
- **Inside a model's `saved` event a fresh insert is not `wasChanged()`** (changes are synced only on update) but its attributes are still dirty and `getRawOriginal()` still
  holds the old value: use `isDirty()` + `getRawOriginal()` to react to a change on both create and update (the cost-history hook missed every new item until a test said so).
- **`npm run test:browser` found XAMPP's PHP 8.2 on the PATH** and failed with "Composer detected issues in your platform… You are running 8.2.4" (its list of pages comes from `php artisan route:list`). The runner now looks for PHP 8.3+ itself
  (`PHP_BIN`, `php`, then `%USERPROFILE%	ools\php-8.*`) and stops with a clear message if there is none. Every other command here (`artisan`, `composer`, `pest`) still needs the 8.3 first on the PATH — see Commands.
- **A Python helper that runs `php` on Windows must name the binary by full path** (`C:\Users\Sagar\tools\php-8.3.35\php.exe`): `subprocess` resolves a bare
  `php` from the *parent's* PATH (XAMPP's 8.2), not from the `env` it is given — every run failed on the platform check and a mutation script reported
  three safeguards as "missed". Make such a script say when a run did not happen at all, instead of reading it as a pass or a fail.
- **Never edit code, tests or the permission registry while a full Pest run is going**: later tests load the new files against a database seeded at the start
  (old permissions, no new tables), so the run proves nothing either way. Stop it and run again.
- **A browser check must wait for a condition, never a fixed time.** The lead-import check paused 2.5 s after choosing a file; once the dev server took
  ~0.9 s a request (an upload is three round-trips) the click landed on the still-disabled button and nothing happened. It now waits for Livewire's
  `livewire-upload-finish` event and an enabled button (`page.until(...)`). When a check fails, find out what the page did (log its requests) before blaming the app.
- **Replacing a document's child lines must `forceDelete()` the old ones**, not soft-delete: a soft-deleted line still holds its unique key (line number, source line)
  and the new line with the same key fails. Found in L3 (purchase order and receipt edits) — and it was already wrong in L2's return edit, whose test happened to
  change to a different line. Edit tests must re-save with the *same* line too.

- **Never run a policy (or a `Gate::allows`) on a model loaded with a column list** (`with('lead:id,lead_number,…')`): the policy reads
  `assigned_to`, `created_by`, `approval_status`, `company_id`… and gets `null` — it answers wrongly and silently for one kind of record and
  throws a `TypeError` for another (`Lead::approvalStatus()` returned null on the deal page, a 500 found only in the browser; the Pest
  test had only asserted the lead's *number*, which shows either way — assert the link). Load the whole model whenever a policy will see it.
- **`wire:model` is deferred in Livewire 4**: a server-computed preview (an inquiry's total) stays stale until the next request. Use
  `wire:model.live.debounce.600ms` on the fields it depends on; Pest's `->set()` hides this, only the browser check showed it.
- **Inside a transaction a plain read is a snapshot from when the transaction began**: a request that waited for a row lock does not
  see what the winner committed unless it uses a *locking* read (`dealOf($lead, lock: true)`). The unique key is the backstop; the
  locking read is what gives the loser the right message. Mutation-check both (drop the unique key *and* the lock → five deals).
- **Map `ApprovalStateException` in the API renderer** (it is a plain `RuntimeException`: unmapped it is a 500). It is now a 409
  `state_conflict`. A stale `public/hot` file (left by `npm run dev`) makes every page ask a dead Vite server for its assets — delete it.
  A **live** `npm run dev` spoils `npm run test:browser` as well: pages load their scripts from Vite, the PWA check finds no build file cached and clicks land
  before Livewire has booted (territories, deal move). Before blaming a check, look for `public/hot`; if the dev server is the owner's, leave it and say so.
  The runner closes each check's browser context when the check ends (`Page::close()` → `Target.disposeBrowserContext`): `artisan serve` answers one request
  at a time, and forty tabs left open (polls, a service worker) are the likely reason the last check timed out on every page in one full run (not reproduced).
- `Model::value('stage')` returns the **cast** (an enum), so `->toBe('discovery')` fails; compare with the enum. Editing the line-ending of
  a file with a script: read and write with `newline=''` and keep CRLF if the file has it (Pint also normalises line endings).

- **A Livewire action must not be named after a `window` function either** (`open`, `close`, `print`, `stop`, `find`, `alert`,
  `confirm`, `focus`, `fetch`…): `wire:click="open(5)"` runs the browser's `window.open` and the PHP method never runs — a "view
  this delivery" button did nothing in Phase 9 while its Pest test passed (found by `npm run test:browser`). The list is in
  `tests/Feature/LivewireConventionsTest.php`. The same guard then found four older ones (`ImportWizard::confirm/open`,
  `NotificationBell::open`, `LeadShow::moveTo`), now `confirmImport`, `openBatch`, `openNotification`, `moveToStage`.
- **Never patch several files with a PowerShell array of `@(old, new)` pairs when one file has a single pair**: a one-element
  array of arrays is flattened, `$pair[0]`/`$pair[1]` become single *characters*, and `String.Replace` swaps them across the whole
  file (this turned every `b` into `u` in `tests/Browser/run.mjs` in Phase 9). Recovery that worked with no git: replay the file's
  recorded `Write`/`Edit` calls from the session transcript (`scratchpad/replay.mjs`), check by applying the faulty transform to
  the result and comparing. Use the Edit tool for source edits.
- **`Http::fake()` called twice does not replace the first fake — the first registered stub wins.** A test that changes what a
  provider answers must switch the answer inside **one** fake (an `ArrayObject` the closure reads), not call `Http::fake()` again.
- **A model's enum cast is applied to `groupBy` results too**: `->groupBy('status')->get()->pluck('total', 'status')` fails with
  "Cannot access offset of type …Enum on array". Use `->toBase()` for aggregates.
- **A lock across processes needs a cache they share.** `Cache::lock()` on the `array` driver is per process and protects nothing;
  the webhook race test runs its workers on `CACHE_STORE=database`. Production must use `database` or `redis`.
- A `use` forgotten in a new class shows as `Target class [App\Modules\<ThisModule>\…\SalesTeamService] does not exist` — the name
  resolved in the *current* namespace. Larastan reports it; so does the first test that resolves it.
- Mutation-check a race test by removing the safeguard and watching it fail; a unique key that a foreign key uses cannot be
  dropped (add a stand-in index first, drop, test, then restore both). The test database is re-created by the next `RefreshDatabase` run.
- Live-account integrations are **never claimed verified**: say "built against the documented shape, verification pending" in the
  report, the docs and this file until a real key has been used.
- The Phase 8 lesson held: run a new migration alone first (`migrate:fresh --seed --seeder=…RolePermissionSeeder` with
  `APP_ENV=testing DB_DATABASE=zenvanta_test`); it passed first time.

- **A migration that fails makes EVERY test re-run `migrate:fresh` (~50 s each) — the suite then looks hung.** A new migration
  must be run alone first: `php artisan migrate:fresh --seed --seeder="Database\Seeders\RolePermissionSeeder" *> file` with
  `APP_ENV=testing` `DB_DATABASE=zenvanta_test` and read the tail. MariaDB 10.4 refuses a `NOT NULL` `timestamp` without a
  default ("Invalid default value") — use `dateTime()` (only the first `timestamp` may be `useCurrent()`).
- **Sanctum**: `sanctum.guard` is `[]` on purpose (device tokens only; a session cookie must not authenticate the API) and the
  custom token model is `ApiToken` (`Sanctum::usePersonalAccessTokenModel`). `tokenable_type` holds the morph alias `user`.
  In tests use `apiCall()` / `apiToken()` / `idem()` from `tests/Pest.php`: `apiCall` forgets the guards and the tenant memo
  before and after, because the sanctum guard caches its user and `Auth::shouldUse('sanctum')` sticks — fixtures built after a
  request would otherwise run as the last caller.
- **Laravel renders exceptions to `render()` callbacks *after* `prepareException()`**: an `AuthorizationException` arrives as
  `AccessDeniedHttpException`, a `ModelNotFoundException` as `NotFoundHttpException`. `ApiExceptionRenderer` matches on those.
  An unknown `/api/...` path never reaches the route middleware, so the renderer also supplies the request id.
- `Log::withContext()` reaches only channels already opened; use `Log::shareContext()` for something every line must carry.
- Pest's `toHaveKey($key, $value)` and `toContain(...$needles)` take no message: a second argument is a *value/needle*. Use
  `expect(cond)->toBeTrue('message')`. Symfony YAML refuses `: ` inside unquoted text and `, ` inside an unquoted flow-mapping
  value: quote descriptions in the OpenAPI file.
- **PowerShell double-quoted strings bit again** while patching files in a script: `\n` stayed a literal backslash-n (it put code
  inside a comment — Larastan caught it) and `$leads` would have been expanded to nothing. For code use the Edit tool; if a
  scripted patch is unavoidable, use single-quoted strings, then `php -l` and run Larastan.

- **A MySQL/MariaDB multi-column UPDATE assigns left to right**: `SET status = 'x', exit_reason = IF(status = …)` sees the *new* status. Put the columns
  that read `status` before the one that changes it (a campaign member's exit reason was lost until the order was swapped).
- **Blade: do not mix inline `@php(...)` with a `@php … @endphp` block in the same file**, and never glue a directive to the previous one (`@endcan@if`) — both
  compile to broken PHP that only the first page render shows.
- **A morph with a null type** (`subject_type` empty, e.g. a task about nothing) must return early before the morph map is asked for a class.
- **A guard that reads a casted enum in a model event sees the enum, not the string**: read the raw value with `DB::table(...)->value()` (the
  `CampaignStep` guard) and give a model with its own states `protected $attributes = ['state' => 'draft']`.
- **Building a fixture for a locked document**: make it as a draft, add its children, then flip its status with `DB::table()->update()` (the concurrency
  test for campaigns did this) — the model guards rightly refuse the other order.

- **Pest closures stored on `$this` are called as `($this->name)(...)`**, never `$this->name(...)` (that is a call to a method that does not
  exist). A **real SMTP transport pointed at a closed port** (`config(['mail.default' => 'smtp', 'mail.mailers.smtp' => [...port => 1]])` +
  `Mail::purge('smtp')`) is a quick, honest way to test a mail failure. A shell here-document containing `'` in PHP often fails to start
  — write PHP/Python with the Write tool. An `ApprovalService::submit()` of a document whose own `beforeSubmitForApproval()` finds it
  incomplete throws `ApprovalStateException` (map it in the API). **A preview must not stop at the first header error**: let the pricer
  return what it could work out (`preview()`) so each line shows its rate (or why it has none) while the rest is still being typed.

- **A mutation check of a race can need more than one safeguard removed.** The invoice race passed with only the row lock removed (the
  number series' own lock and the unique key still stopped it) and failed only when the lock, the locking existence read *and* the unique
  key were all taken out; the order race the same (quotation lock + locking read + both unique keys). Remove them together, then restore
  each (add a stand-in index first when a foreign key uses the unique key). The unique key on a virtual column
  (`virtualAs("CASE WHEN state = 'cancelled' THEN NULL ELSE quotation_id END")`) works on MariaDB 10.4 and is how "one live order per
  source" is made a database fact.
- **`DocumentApproved` has `->approver`, not `->by`**, and it is dispatched after the approval commits: a listener that fails must not undo the
  approval (log it, record it where somebody sees it, retry it from a command).
- **PHPStan remembers `$keep = $same && …` implies `$basis !== null`**: a later `$keep && $basis !== null` is reported "always true". Test the
  flag alone. A Pest closure stored on `$this` is called `($this->name)(...)`, and `toThrow(SomeInterface::class)` treats an interface as a
  message — name the message or a real class.

- **An aggregate over a report's own query** must drop its columns, grouping and order (`Report::totals()`): `selectRaw` after the report's `select()` mixes
  aggregates with plain columns and fails under `ONLY_FULL_GROUP_BY`. `FollowupAgenda::query()` filters on an unqualified `assigned_to`, so join it only
  through `whereIn('followups.id', …->select('followups.id'))`. A queued job has no signed-in user — `TenantContext` then sees every branch; an export that
  must respect someone's reach has to `Auth::setUser()` them inside the company context (and put the previous user back). A PHPStan docblock with
  `@return` in the middle of a one-line `/** … */` is not read; put it on its own line.

- **A Blade directive glued to the end of another directive is not compiled**: `@endcan@if (…)` leaves the `@if` as text and the page fails with an unbalanced `@endif` (the
  `\B` before `@` needs a non-word character). Put a space between them. Also **never mix the inline `@php($x = …)` with an `@php … @endphp` block in one file**: the block pattern
  starts at the first inline `@php(` and swallows everything up to the first `@endphp`. Use the block form throughout.
- **`Model::query()->update()` does not fire model events**, so an observer never sees `last_contacted_at` being stamped that way (`FollowupService` does). Read the *fact* in the
  sweep (`leads.last_contacted_at`, the stage history) instead of relying on observers; it also works for imports, the API and scripts.
- **A morph relation with a null type** (`$task->subject()->first()` when `subject_type` is null) builds `where '' is null` and fails: return early. And a **Livewire test's
  `withQueryParams()` stays for the next component test in the same Pest test** — clear them (`['type' => '']`) when the next call must start clean.
- **A race test where every process has the same clock cannot tell a real claim from `UPDATE … SET x = <same value>`** (MariaDB reports 0 rows changed, so the loser *looks* beaten). Give each
  worker its own time (`run(now()->addSeconds(random_int(1, 40)))`); then removing the guard fails the test.

- **A green Pest suite does not mean a screen works in a browser.** Pest drives Livewire on the server; it never runs the page's
  JavaScript. Three faults passed every test and were found only by opening the screens in a headless browser (Phase 7):
  1. **A Livewire action must not be named after Livewire's own JS helpers** — `upload`, `set`, `get`, `call`, `dispatch`, `watch`,
     `commit`, `errors`, `refs`, `on`, `el`, `id`, `js`, `hook`, `dirty`, `effect`, `entangle`, `intercept`, `island`,
     `dispatchTo/Self/El/Ref`, `removeUpload`, `cancelUpload`, `uploadMultiple`. In the browser `wire:submit="upload"` runs
     `$wire.upload` instead of the PHP method, so the import wizard's button did nothing from Phase 2 until Phase 7 (it is now
     `uploadAndCheck`). `tests/Feature/LivewireConventionsTest.php` reads the reserved names out of the installed `livewire.js`
     and fails for any component that uses one.
  2. **`session()->flash('status', …)` is only seen if something renders it.** The layout's `<x-flash />` is rendered on a full
     page load only, so a component that flashes and re-renders in place must print the message itself with `<x-status />` —
     seven screens (every plain master list, the trees, the settings pages) had been saying nothing. Pages that print it *and*
     reload showed it twice; the layout's notice now stays quiet when the page has already said it (it looks for
     `<x-status />`'s markup — keep that markup in one place). `tests/Feature/NoticesTest.php` covers both.
  3. **FullCalendar formats are per view**: a global `dayHeaderFormat` with a day and month heads the month view's columns with
     made-up dates. Give each view its own in `views: { … }`.
  Run `npm run test:browser` after touching a screen's JavaScript, the layout or Livewire (`tests/Browser/run.mjs`; add a check
  there for any new behaviour that only exists in the browser). In those checks never hand a DOM element back to Node
  (`!!el`, text or numbers only): Alpine, Livewire and Preact hang objects on elements that cannot be copied.
- **`NumberSeriesService::next()` inside a document's transaction used to deadlock on the first number of a series** (a new
  branch, a new financial year): a locking read of a row that is not there takes a gap lock, two requests holding it block each
  other's INSERT, and a nested transaction cannot retry — the whole document save was lost. Fixed in `lockSeries()` (plain read,
  `INSERT … ON DUPLICATE KEY UPDATE`, and the creator does not ask for the lock again). Each step is there because leaving it
  out deadlocked under `tests/Concurrency`; `SHOW ENGINE INNODB STATUS` ("LATEST DETECTED DEADLOCK") is what explained it.
- **A reminder "claimed" by `UPDATE … SET sent_at = now WHERE id = ?` is not claimed**: MySQL reports 0 rows changed when the
  value is already the same, so runs within the same second looked safe and runs a second apart both sent. The claim needs
  `WHERE sent_at IS NULL`; the race test gives each worker its own clock so that it can tell.
- **Measure before writing a number into the docs.** "A chunk holds the lock for a second or two" was a guess; measured, a lead
  takes ~25 ms to import and a 2,000-row chunk would have held its branch's number series for close to a minute.
- **Livewire keeps the error bag between requests.** A form that hands validation to a service (which throws) must
  `resetErrorBag()` at the start of the action, or a retry that succeeds still carries the last attempt's errors.
- **`Livewire::test(Component::class, ['model' => $stale])` authorises against the instance you pass**, not a fresh one: after
  changing a record through a service, pass `$model->fresh()` (a real request always binds a fresh model).
- **Seeding history through the real services**: `Carbon::withTestNow($moment, fn () => …)` makes "now" a past moment for one
  step, so stages, follow-ups and what is overdue come out as they would have (see `DemoCompanySeeder::at()`).
- `withSession([...])` in an HTTP test is not a flash: it stays for the following requests of the test (`flushSession()`).

- **Blade does not compile a directive glued to a word**: `500 m@if (…) …@endif` leaves the `@if` as text and then fails on the
  orphan `@endif` ("unexpected token endif"). Put a space before it, or use `{{ … ? … : '' }}`.
- **Screen tests: a filter drop-down prints every name and label it offers**, so `assertDontSee($person->name)` or
  `assertDontSee('Outside the geofence')` fails (or passes) for the wrong reason. Tell rows apart by their key:
  `assertSeeHtml('wire:key="rec-'.$id.'"')`.
- **A missing permission looks like a passing test**: `->call('delete')->assertHasNoErrors()` is also true when the call was
  refused with 403. Assert the effect (the row is gone) and, for the refusal, `assertForbidden()`. In Livewire tests a
  `findOrFail` miss is `assertNotFound()`, not a thrown exception.
- **A very long PowerShell command fails to start** (`ENAMETOOLONG`): write big files with the editor tools, not a here-string.
- **A lock only proves itself under a real race**: where the unique key alone would also stop the collision (the same month
  twice), race two requests whose keys differ (a month against the quarter that contains it) — see `tests/Concurrency`.

- **Pest fixtures before `actingAs`** — and that includes arguments of the chained call: `Livewire::actingAs($u)->withQueryParams([... makeRate(...) ...])`
  builds the rate *after* signing in, as that user, so tenancy refuses it. Build every fixture first.
- **Validation rules that call bcmath need `bail`** before them (`['bail', 'required', 'regex:…', fn …]`): without it the closure also runs on text the
  regex rejected and `bccomp('abc', …)` throws a `ValueError` instead of a validation error.
- **Larastan `*NEVER*` on a list-destructured loop variable** over a large literal array of tuples: move the literal into a method with a
  `@return list<array{0: string, …}>` and the real types come through (an undefined closure variable in the same method was a real bug it also found).
- **Eloquent**: `getOriginal()` returns *cast* values (an enum for a casted column); use `getRawOriginal()` to compare with the
  string a transition is about. `wasRecentlyCreated` is not set yet inside `saved`, and original attributes cannot tell an insert
  from an update when a column has a default — set a flag in `creating` (see `Item::$inserting`).
- **Livewire**: a route parameter must not share its name with a public property (edit routes use `{editing}`); an action that
  throws a refusal leaves that component instance unusable, so tests mount a fresh one per action.
- **Pest**: global helper functions in `tests/Pest.php` share one namespace across every test file — a duplicate name is a fatal
  error only on a full run. `assertSee` matches raw HTML, so `assertDontSee('Approve')` also hits "Approved".
- **PowerShell 5.1 `Set-Content -Encoding utf8` writes a BOM**, which breaks PHP files. Use the editor tools, or
  `[IO.File]::WriteAllText($path, $text, (New-Object Text.UTF8Encoding $false))`.
- **PowerShell double-quoted strings eat Markdown backticks**: `` `r `` becomes a carriage return (`` `rate.override` `` turned into CR + "ate.override"),
  `` `n `` a newline, and `` `x `` simply loses its backtick. Put doc text in single-quoted strings or here-strings (`@'…'@`), or use the Edit tool, and
  scan for stray CRs (`[regex]::Matches($t, "\r(?!\n)")`) after a scripted doc change.
- **Livewire 4: never name a class `Index`** — it is treated as its folder's default component and can't be resolved
  back from its name (`Users\Index` → "users"). Use `UserList`, `AuditLogList`, …
- Livewire property paths split on dots, so keys such as `approvals.prevent_self_approval` must be mangled
  (`approvals__prevent_self_approval`) when used with `wire:model`.
- **Tailwind 4**: shared classes must be `@utility`, not `@layer components`, to be usable with `@apply`.
- `spatie/laravel-activitylog` 4.x has **no `tapActivity` hook**; the company is stamped by `ActivityLog::creating`.
- InnoDB can deadlock when several requests create the first row of a locked series; `NumberSeriesService` retries
  (`DB::transaction($cb, 5)`). `tests/Concurrency` proves it with real processes — it fails if the lock is removed. The same suite proves the rate overlap check
  (`RateOverlapConcurrencyTest`: overlapping rates submitted at the same instant, exactly one wins; it fails without the item lock in `Rate::beforeSubmitForApproval()`).
- Tests: `RefreshDatabase` wraps each test in a transaction, so DDL inside a test would commit it. The test-only
  `test_documents` table is created by a migration under `tests/Support/migrations`; `tests/Concurrency` deliberately
  runs without the wrapper and cleans up after itself.
- `Model::preventSilentlyDiscardingAttributes()` is on outside production: mass-assigning a non-fillable attribute throws.
- **PowerShell patch helpers that take `@(old, new)` pairs are dangerous**: a single pair gets flattened into two strings and
  `String.Replace` then swaps *single characters* across the whole file (this corrupted five PHP files once; there is no git
  repo to restore from). Use the Edit tool for source edits, and `php -l` every file after any scripted change.
- Livewire views must not use a variable called `$errors` (it is the shared error bag). `assertSee` matches the raw HTML, so
  text split by inline tags (`will be <strong>skipped</strong>`) must be asserted in pieces.
- `Livewire\Component::all()` is a public method; do not name a helper `all()`. Computed properties are not visible to
  PHPStan: call the method (`$this->batch()`) from PHP and use the property only in Blade.
- Maatwebsite Excel 4: exports are marked by `Maatwebsite\Excel\Concerns\Export` (`FromArray` etc. extend it); a
  `WithMultipleSheets` class must also declare `implements Export`. To keep uploaded text inert in a generated report, extend
  `PhpOffice\PhpSpreadsheet\Cell\StringValueBinder` and implement `WithCustomValueBinder`.
- Imports read `.xlsx` through PhpSpreadsheet with a read filter per chunk (flat memory, slower per chunk); CSV is streamed.
  Excel sheets often declare thousands of empty formatted rows, so the sheet size is only a progress estimate.
- **Livewire: a route parameter must not share its name with a public property** (`{ledger}` vs `public array $ledger`): Livewire
  tries to assign the bound model to the property and throws a TypeError. The ledger edit route uses `{editing}`.
- Laravel 13 sessions are stored as **JSON** (`session.serialization = json`): when forging a session for a smoke test, write
  `base64_encode(json_encode($attributes))` and take the login key from `Auth::guard()->getName()`.
- `required_without` does not treat `false` as missing, so "at least one of two checkboxes" must be an explicit check.
- `SeedCompanyDefaults` bulk-inserts (about 90 rows in a few statements); going through the models made every test that seeds a
  company take seconds. Keep seeding set-based.
- Local `.env` uses `QUEUE_CONNECTION=sync` so imports and notifications run without a worker; `.env.example` stays `database`.
- The Phase 1 migrations were edited in place while nothing was deployed. Once any environment holds real data, schema
  changes must be new migrations with a rollback plan.

## Assumptions in force (brief §16) — change if the owner says otherwise

1. Approvals: single level by default, configurable per document type and company, sequential unless set to parallel;
   maker–checker on by default.
2. Item approval routes to **Accounts** (company setting `approvals.item_approver`); Operations stays view + comment only.
3. IndiaMART / Just Dial: credentials and plan come from the owner; build against mocks until then (pull and webhook).
4. Geofence 500 m; manager override off by default (needs permission + reason + audit when enabled).
5. Sales Invoice: no stock postings. Accounts: posted automatically (A3a) once the company sets a start day on *Automatic posting*; nothing before it.
6. Mobile: responsive PWA over the REST API first; native/Flutter later if chosen.
7. AI is optional and disabled until the owner configures a provider and data policy.
8. Communication providers are optional and need company credentials, approved templates and consent.
9. Block / PIN Code data comes from Tent Studio via the import template (columns State, District, Block, PIN Code, Locality — our
   layout until their file is supplied).
10. No live credentials or real customer data in code or seeders.
11. Roles and permissions are global; company membership controls data access; only Super Admin edits the matrix.
