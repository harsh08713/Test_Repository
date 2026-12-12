# Architecture check, first-client setup, data import and export

Audited on **2026-12-09** against the code, the live `zenvanta` database (read-only queries only) and the documents that describe the architecture and the
layer-by-layer plan: [erp-expansion-audit.md](erp-expansion-audit.md) (§1 architecture, §9 build order A0 → X2), the *Architecture in one paragraph* of
[index.md](index.md), [imports.md](imports.md), [reports.md](reports.md), [operations.md](operations.md) and the README's *Deployment* section.
Nothing in the application or the database was changed to write this.

---

## 1. Verdict on the architecture and plan documents

### What is correct (checked in the code)

| Claim in the documents | Checked against | Result |
|---|---|---|
| Laravel 13, PHP 8.3, Livewire 4, MariaDB, modular monolith under `app/Modules/*` | `composer.json`, `app/Modules` | correct |
| Multi-company / multi-branch tenancy by global scopes, jobs carry their company | `TenantModel`, `RunsInCompanyContext` | correct |
| One approval engine, one number series service, one "door" service per kind of data | `ApprovalService`, `NumberSeriesService`, services per module | correct |
| A new company gets its states, units, chart of accounts, payment methods, CRM lists, ticket categories and carriers automatically | `CompanyForm::save()` → `SeedCompanyDefaults::run()` | correct (idempotent) |
| Number series need no set-up: the first document of a branch / year makes its own series | `NumberSeriesService::lockSeries()` | correct |
| Import framework: template, check before saving, column mapping, error report, idempotent, queued | `app/Modules/Shared/Imports`, `ImportWizard` | correct |
| Reports export to Excel (≤ 50,000 rows) and PDF (first 1,000 rows), queued, at most 5 waiting per person | `ReportExporter::MAX_ROWS / PDF_ROWS / MAX_WAITING` | correct |
| 73 reports | `ReportCatalog::all()` counted at runtime | correct (CLAUDE.md) |
| Backups by `zenvanta:backup`, proved by `zenvanta:restore-check` | `BackupService` | correct |

### What is out of date

| Where | Says | Today |
|---|---|---|
| erp-expansion-audit.md §1 (written before A0) | 27 modules | **29** (Accounting and InstalledBase added) |
| same | ≈1,170 PHP files, ≈118,000 lines | **1,242** files, **≈128,000** lines |
| same | 68 migrations, 205 tables | **73** migration files; **222** tables in the live database |
| same | 64 reports | **73** |
| same | 169 test files | **176** |
| erp-expansion-audit.md *Progress* | "A3 onwards: not started" | A3 has **started**: `2026_12_09_100000_create_posting_tables.php` and edits to `BillBook`, `Outstanding`, `VoucherService` are dated today |
| index.md *Architecture in one paragraph* and CLAUDE.md's first architecture rule | modules are `app/Modules/{Shared,Masters,CRM,Sales}` | that was Phase 7; there are 29 modules now |
| README *Deployment* step 3 | run `RolePermissionSeeder` only | **`IndustryTemplateSeeder` must also run in production** ([DatabaseSeeder.php:14-15](../database/seeders/DatabaseSeeder.php#L14-L15) says so). Without it the 15 industry templates (loss categories, the default loss workflow's permissions) are missing |
| README *Deployment* step 4 | "create the first Super Admin and company (tinker or a one-off seeder)" | still true: **there is no command for it** (the only `zenvanta:*` commands are `backup`, `docs`, `restore-check`) |

### What the plan is missing

The layered plan (A0 → A6, W1, GT1, R3, W2, P2, X1, X2) has **no slice for moving a client's existing data in**. Data import appears only as
GSTR-2B import (A5) and bank-statement import (A6). For the first real client this is the biggest gap. See §3 and the proposed slice in §5.

### Things found while checking, outside the documents

1. **The live `zenvanta` database is two migrations behind**: `2026_12_08_100000_create_receivables_tables` (A2) and `2026_12_09_100000_create_posting_tables`
   (A3) are *Pending*. The A2 screens (Outstanding, bills, collection letters) will fail on that database until it is migrated. It holds the owner's data, so it
   was not migrated here. Back it up (`zenvanta:backup`) first, then run `php artisan migrate`. Do not run `migrate:fresh` on it.
2. **The newest work is not in git.** The migrations for A0, A1, A2, HC2 and A3 are untracked (`??`), and about 80 other files are modified but not
   committed. One bad edit or disk fault would lose all of December's work. Commit it once the A3 work in progress is at a safe point.
3. **Import / export permissions that do nothing.** The Roles screen offers `import` on 16 forms and `export` on 92. Only `geography.import`, `lead.import`,
   `report.export` and `task.export` are used by any code. An administrator ticking `ledger.import` or `item.export` gets nothing. Say so on the Roles
   screen, or remove those actions until they are built.

---

## 2. Setting up the first client: step by step

This is the order that works with what is built today. ✅ = done in the app's screens; ⚠️ = possible but slow or manual; ❌ = not possible yet.

### Step 0: Install (server)

| # | Do | Notes |
|---|---|---|
| 0.1 | `composer install --no-dev --optimize-autoloader`, `npm ci && npm run build` | PHP **8.3**, MariaDB 10.4+ |
| 0.2 | `.env`: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` (HTTPS), DB, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, real `MAIL_*`, `APP_TIMEZONE=Asia/Kolkata`, `BACKUP_ENABLED=true` | the PWA, the phone camera and "My deliveries" need HTTPS |
| 0.3 | `php artisan migrate --force` | |
| 0.4 | `php artisan db:seed --class=RolePermissionSeeder --force` **and** `php artisan db:seed --class=IndustryTemplateSeeder --force` | never the full `db:seed` in production: in other environments it makes demo users with the password `password` |
| 0.5 | ⚠️ **First Super Admin**: `php artisan tinker`, create the `User` with a strong password and `assignRole('Super Admin')` | no command exists; see recommendation R2 |
| 0.6 | `php artisan storage:link`, `php artisan optimize` | |
| 0.7 | A queue worker (`queue:work --tries=3`) and the scheduler (`schedule:run` every minute) kept running | imports, exports, invoices, postings, reminders and backups all depend on them; `/admin/health` shows whether the scheduler is alive |

### Step 1: Company, branches, people (Super Admin)

| # | Screen | Notes |
|---|---|---|
| 1.1 | ✅ **Masters → Companies → New**: code, name, legal name, GSTIN (fills PAN and state), address, logo, **financial-year start month** | the year start is fixed once a number has been issued. Saving seeds states, units, chart of accounts, payment methods, lead sources, outcomes, lost reasons, ticket categories and carriers |
| 1.2 | ✅ **Branches** (Locations): code, name, state, address; **GSTIN for a branch in another state** (A0) | a branch code locks once numbering starts. A branch in another state with no GSTIN is refused when it prices anything |
| 1.3 | ✅ **Departments, designations**, extra **units**, **item groups**, **brands**, **cost centres** | plain masters, typed in |
| 1.4 | ✅ Geography: **Import** the PIN-code file (State, District, Block, PIN Code, Locality) | the only master with an importer |
| 1.5 | ✅ **Users**: name, e-mail, companies, branches (or "all branches"), roles | the password policy applies (10+ characters, mixed case, a number) |
| 1.6 | ✅ **Roles**: adjust the matrix if the client's jobs differ from the default roles | roles are global (shared by every company on the server) |
| 1.7 | ✅ **Settings → Approval levels** per document type (with an amount from which a level applies) | with none, one approval by anyone holding `{form}.approve` |
| 1.8 | ✅ **Settings → Company settings**: 91 settings in 20 groups (sales/credit behaviour, approvals, inventory, vendor rating, lead scoring, channels, portal…) | the defaults work; review Sales, Approvals and Inventory at least |
| 1.9 | ✅ **Settings → Number series**: shorten the invoice prefix if e-invoicing | the default `SI/AHD/26-27/00001` is 18 characters; the portals accept 16 |

### Step 2: Masters (the client's own data)

| # | Data | How today | Effort for a typical client |
|---|---|---|---|
| 2.1 | Customers and suppliers (ledgers) with GSTIN, addresses, contacts, bank details, credit limit / days | ✅ **Masters → Ledgers → Import from Excel** (M0a): drafts, then *Send for approval* and *Approve all* per import | one file, one approval round |
| 2.2 | Items (code, group, units up to 10, HSN, GST rate, standard cost, branch min / reorder / max) | ✅ **Masters → Items → Import from Excel** (M0a): both stages in one file when the uploader holds both desks, otherwise Purchase's part only; branch min / reorder / max still typed | |
| 2.3 | Price lists and rates | ✅ **Masters → Rates → Import from Excel** (M0a): branch `ALL` makes one rate per branch the uploader works in | items must be approved first |
| 2.4 | Bills of materials, inspection plans | ⚠️ typed, approved | |
| 2.5 | Employees | ⚠️ typed (`EmployeeService`); no import | |
| 2.6 | Assets for maintenance, installed machines (healthcare) | ⚠️ typed | |

### Step 3: Opening position on the cut-over date

Choose **one cut-over date**: the first day of the books (normally 1 April, or the first day of a month). Everything before it is "opening".

| # | Data | How today | Notes |
|---|---|---|---|
| 3.1 | ✅ **Open the first financial year** (Accounts) | the first year opened = where the books begin | nothing can be dated before it |
| 3.2 | ⚠️ **Opening balances** (trial balance as on the cut-over): an **Opening balance voucher** (`OB`), debit = credit, approved by the Finance Controller | one voucher can hold many lines; typed | a correction is another opening-balance voucher |
| 3.3 | ⚠️ **Opening bills** (each unpaid invoice of each customer / supplier, for ageing): a line on the opening-balance voucher that says *a new bill* | typed bill by bill | without it, the opening balance sits "on account" and ageing is wrong |
| 3.4 | ⚠️ **Opening stock** per branch × item × batch at cost | either a **stock count** (add each item as "found", count it, approve: posted as *adjustment in* at the typed cost, with approval and a count sheet), or **Stock entry → Stock found (add)** one line at a time with **no approval** | use the stock count: it is approved and leaves a record. The books' *Stock-in-hand* opening must be made to agree **by hand** (stock does not post to the books until A3) |
| 3.5 | ❌ Open sales orders, open purchase orders, pending deliveries | must be re-entered as new documents in the system | they pass through the normal approval |
| 3.6 | ✅ Open enquiries / leads | **Import** (CRM → Leads → Import from Excel) | the only business-data import |
| 3.7 | ❌ History (past invoices, past years) | not importable | keep the old system read-only for history |

### Step 4: Go-live checks

1. Trial balance (Reports → Trial balance) on the cut-over date = the old system's closing trial balance.
2. Receivables / Payables ageing = the old system's outstanding, party by party.
3. Stock valuation report = the old system's closing stock value, per branch.
4. Make one of each document end to end (quotation → order → invoice → shipment; PO → receipt → return), signed in as each role, to prove permissions and approval levels.
5. `zenvanta:backup --verify` succeeds and a copy leaves the server.

---

## 3. Data import: what exists and what is missing

### Built (5 importers)

| Import | Where | Permission | Notes |
|---|---|---|---|
| Geography (State, District, Block, PIN Code, Locality) | Masters → Geography → Import | `geography.import` | creates districts / blocks / PINs, never states |
| Leads | CRM → Leads → Import from Excel | `lead.import` | asks branch, source and owner; respects the uploader's reach; duplicate-mobile warning |
| Ledgers (M0a) | Masters → Ledgers → Import from Excel | `ledger.import` | through `LedgerService`; types only as the uploader may create; bank details only with `ledger.view_sensitive`; drafts |
| Items (M0a) | Masters → Items → Import from Excel | `item.import` | through `ItemService` / `ItemWorkflow`; each stage only for its desk; drafts |
| Rates (M0a) | Masters → Rates → Import from Excel | `rate.import` | through `RateMaintenance`; approved items, the uploader's branches; drafts |

Both share one framework ([imports.md](imports.md)): a downloadable template with an *Instructions* sheet; `.xlsx` or `.csv` up to 10 MB / 200,000 rows;
a check that saves nothing, with a 25-row preview and row-level errors; column mapping for other headings; an `.xlsx` error report; a queued, idempotent
import (re-uploading the same file changes nothing); one audit entry per import. **Adding an importer is one `Importer` + one `ImportSession` class + a page.**
The framework is ready for the missing ones.

### Not built (needed for a client's first set-up)

| Data | Why it matters | Special rules the importer must keep |
|---|---|---|
| **Opening bills** | correct ageing from day one | through `VoucherService` (an `OB` voucher with *new bill* lines); not dated after the books begin ([accounts.md](accounts.md) lists "a bill-wise opening import" as not built) |
| **Opening stock** | stock valuation from day one | through `StockCountService` or `StockService` only, at cost, per batch, with expiry |
| **Employees** | HR, leave and attendance | through `EmployeeService`; reporting line checked for cycles (open owner decision in CLAUDE.md, H1) |
| Bank statements | reconciliation | planned in A6 |
| GSTR-2B | ITC reconciliation | planned in A5 |

There is **no Tally import** (the owner chose our own books on 2026-12-01; "a Tally export can come later").

---

## 4. Data export: what exists and what is missing

### Built

| Export | Format | Who | Limits |
|---|---|---|---|
| **73 reports** (sales, CRM, stock, purchase, production, quality, maintenance, job work, loss, finance, HR, books, outstanding…) | Excel, PDF | `report.view` + `report.export` + the right to see the records | Excel ≤ 50,000 rows, PDF first 1,000 rows, kept 7 days, downloadable only by the person who asked, 5 waiting per person, needs the queue worker |
| **Scheduled reports** e-mailed to the person who scheduled them | Excel / PDF attachment | as above | up to 10 per person |
| Masters that can be exported | *Item list with stock parameters*, *Rate list*, *Employee register*, *Trial balance*, *Ledger statement* (reports) | | |
| Documents | PDF: quotation, order, invoice, challan, debit note, RFQ, upgrade offer, collection letter, count sheet, labels | per document permission | |
| GST | e-invoice JSON, e-way bill JSON, ITC-04 working | `sales_invoice.gst_file` | no portal connection; JSON is uploaded by hand |
| Whole database | `zenvanta:backup` (gzip SQL dump) | server operator | **every company in one file** |

### Not built

| Gap | Effect for a client |
|---|---|
| **No customer / supplier (ledger) master report** | a client cannot get its own party list (GSTIN, addresses, credit terms) out of the system as Excel |
| **No per-company export** | the backup holds every company on the server; one client cannot be handed only its own data (contract exit, audit, moving to its own server) |
| **No Tally / accounting-package export** | the auditor or the client's CA cannot take the books into Tally |
| **No GSTR-1 / 3B files** | planned in A5 |
| `{form}.export` on 90 forms has no effect | see §1, finding 3 |

---

## 5. Findings and recommendations, most important first

| # | Finding | Recommendation |
|---|---|---|
| R1 | **No import for ledgers, items, rates, opening bills, opening stock or employees.** A real client's set-up would be typed by hand, through approvals. **M0a built (2026-12-09): ledgers, items, rates, with *Send for approval* and *Approve all* per import ([imports.md](imports.md)); M0b (opening bills, opening stock, employees) is next.** | Build an **onboarding import slice (M0)** before the first client, on the existing framework: ledgers → items → rates → opening bills → opening stock → employees. Each goes through its service (the one door) and lands as drafts or pending approval, with a **bulk approval** for the approver. Put M0 into the plan in [erp-expansion-audit.md](erp-expansion-audit.md) §9, ahead of A4. |
| R2 | **No command to create the first administrator**; the README says "tinker". | Add `zenvanta:install` (or `zenvanta:create-admin`): runs both production seeders, creates the Super Admin with a password typed at the prompt (password policy applied), refuses in a database that already has one. |
| R3 | README deployment step misses **`IndustryTemplateSeeder`**. | One line in the README and [operations.md](operations.md) (or let R2's command run it). |
| R4 | The live `zenvanta` database is **two migrations behind** (A2, A3). | `zenvanta:backup`, then `php artisan migrate`, once A3 is at a safe point. |
| R5 | **December's work is not committed** (A0–A3, HC2 migrations untracked). | Commit as soon as the A3 work in progress is stable. |
| R6 | **No ledger master export and no per-company export.** | A *Party list* report (ledgers with GSTIN, addresses, credit terms; bank details only with the bank permission) now; a per-company data export (every table filtered by `company_id`, as Excel sheets / JSON) with X1. |
| R7 | **Import / export permissions with no feature behind them** (14 `.import`, 90 `.export`). | Mark them "not built yet" on the Roles screen, or drop them from `PermissionRegistry` until each feature exists. |
| R8 | **Opening stock and the books' opening stock value are separate** until A3. | Add to the go-live checklist: stock valuation report = *Stock-in-hand* opening balance; A3 should post later stock movements, never the opening. |
| R9 | Architecture figures in erp-expansion-audit.md §1, index.md and CLAUDE.md's module list are stale. | Refresh the counts (29 modules, 73 migrations, 222 tables, 73 reports, 176 test files) and mark A3 as *in progress*. |

### Open questions for the owner

1. Should imported ledgers and items arrive **approved** (the uploader's approver approves the batch once) or **one by one** through the normal approval?
2. Is the cut-over always the start of a financial year, or can a client start mid-year (opening balances on any date)?
3. Will each client run on **its own server / database**, or will several clients share one installation? The answer decides whether a per-company export (R6) and
   global roles (assumption 11) are acceptable.
