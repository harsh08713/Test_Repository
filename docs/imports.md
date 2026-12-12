# Spreadsheet imports

One framework, used for the Tent Studio **geography** file (Masters → Geography → Import), for **leads**
(CRM → Leads → Import from Excel; its columns and rules are in [leads.md](leads.md)) and, since M0, for the masters a new
client brings with them: **ledgers, items and rates** (below). It lives in `app/Modules/Shared/Imports`; an importer only
describes its columns and what a row means.

## Onboarding imports (M0): ledgers, items, rates

Setting up a client means loading its customers, suppliers, items and prices. Each has an import page with its own template
(the button **Import from Excel** on *Ledgers*, *Items* and *Rates*, shown to whoever holds the import permission):

| Import | Page | Permission (default roles) | One row is | Goes through |
|---|---|---|---|---|
| Ledgers | `/masters/ledgers/import` | `ledger.import` (Company Admin, Accounts User, Purchase User) | one ledger of any type, with one address (billing and shipping), one contact and, for someone allowed to see them, bank details | `LedgerService::validate` / `save` |
| Items | `/masters/items/import` | `item.import` (Company Admin, Purchase User) | one item: the Purchase part, and the Inventory part when given | `ItemService::savePurchaseStage`, `ItemWorkflow::sendToInventory`, `ItemService::saveInventoryStage` |
| Rates | `/masters/rates/import` | `rate.import` (Company Admin, Accounts User) | one rate of an approved item at one branch — or **ALL** the uploader's branches (one rate each) | `RateMaintenance::validate` / `save` |

Load them in that order: ledgers and items first, approve the items, then rates (a rate needs an approved, active item).

**What every onboarding import does the same way**

- **It only adds.** A record that already exists is shown as *already a ledger / item / rate* and is **not changed** (change it on its own page).
  Ledgers match by type + name or type + GSTIN; items by name, or by a code that is already an item's code or alias; rates by item, branch, unit,
  price list, start date and amount. So uploading the same file twice adds nothing the second time. The same record twice **in one file** is an
  error on the later row.
- **Exactly the form's rules.** A row becomes the input the screen's form sends, and the same service validates it (GSTIN and PAN, PIN code,
  units and conversions, HSN and GST slabs, the rate's period…). The check runs the service's validation and saves nothing.
- **The uploader's rights, row by row.** The import runs later, in the background, where nobody is signed in, so the session asks the policies
  *for the uploader*: Purchase may create suppliers only (`createOfType`), bank details only from someone holding `ledger.view_sensitive`, an
  item's Inventory part (code, aliases, batch / expiry) only from the Inventory desk, a rate only in a branch the uploader works in.
- **Drafts, never approved.** Every record is a draft, exactly as if it had been typed in. The import remembers what it made
  (`import_batch_records`, append-only, `ImportedRecords::remember`). On the finished import's page the uploader presses **Send for approval**:
  each draft is submitted through `ApprovalService` on its own (an item still with Purchase, or with no code, is skipped and the reason listed),
  (a customer or supplier also needs a billing address and a contact before it can be sent: without them it stays a draft and the page names what is missing),
  and each approver is told **once** for the whole batch ("48 ledgers from the import “customers.xlsx”"), not once per record
  (`ApprovalNoticeDigest`). At most 200 records per click; the page says how many are left. Coming back to the page within a week shows the latest
  finished import again, with its counts (draft / waiting / approved), so the step can be done later.
- **Approved as a batch, each on its own.** In *Pending approvals* an approver sees each import that has records waiting for them, with
  **Approve all N**. Every record is still approved through `ApprovalService::approve()` with the comment "Approved together with the import
  “…”": maker–checker (never the person who sent them), levels, amounts and "changed since it was sent" all still apply. A record can still be
  opened, approved or rejected on its own from the list below.

**Not imported:** stock levels per branch (minimum / reorder / maximum — set on the item's page), price lists themselves, account groups, item
groups, units and brands (they must exist first: a row names them by name or code), more than one address or contact per ledger, payment
preferences. Opening balances, opening bills, opening stock and employees are the next slice (M0b).

## For the person importing

1. **Download the template** (`Data` sheet = headings only; `Instructions` sheet = every column, the rules and examples
   that are *not* imported). A `.csv` with the same headings also works and is much faster for very large files.
2. **Upload** the filled file (≤ 10 MB, ≤ 200,000 rows). It is opened and checked immediately; **nothing is saved yet**.
3. **Review the check**: rows read / new / updated / no change / rejected, importer-specific totals, a preview of the first
   25 rows ("what will happen"), and the rejected rows with the exact spreadsheet row number and reasons.
   *Download error report* gives an `.xlsx` with the same columns as the template plus **Row** and **Problem**, ready to fix
   and upload again.
4. **Confirm.** Valid rows are imported in the background; rejected rows are skipped and stay in the report.

Re-uploading a corrected file, or the whole file again, is always safe: the import is idempotent.

### When the file's headings are not the template's

Headings are matched ignoring case, spacing and punctuation, in any order, and an importer can name **alternatives** for a
column (the lead import reads "Company Name" as *Name*, "Mobile No" as *Mobile*, "Pincode" as *PIN Code*…). After the check,
**Columns in your file** lists every heading of the file with the field it was read as. Change one, or set it to *Ignore
this column*, and press **Check again with these columns**. This also rescues a file the check could not start on
("Missing: Name, Mobile"): its headings are listed so they can be mapped. Two columns cannot feed the same field. Extra
columns are simply ignored (and listed).

Some imports ask a few questions on the upload screen — the lead import asks for the branch, source and owner to use for
rows that do not name their own. The answers are checked when the file is uploaded and kept with it.

### Geography columns (Tent Studio)

| Column | Required | Notes |
|---|---|---|
| State | yes | Name as in *Masters → Geography → States*; the 2-letter code (`GJ`) or GST code (`24`) also works. States are **never created** by an import. |
| District | yes | Created if missing (matched within the state). |
| Block | one of Block / PIN | Created if missing (matched within the district). |
| PIN Code | one of Block / PIN | 6 digits, first digit 1–9. |
| Locality | no | Post office / locality; needs a PIN. One PIN can have many localities (one row each). |

Tent Studio's own file layout has not been supplied, so these headings are ours. Headings are matched ignoring case,
spacing and punctuation, in any order; extra columns are ignored (and listed in the check).

### Rules the geography import follows

- A PIN row is identified by **PIN + district + locality**. Names match ignoring capitals, accents and extra spaces
  (the same way the database's unique indexes do), so `SURAT`, ` surat ` and `Sürat` are the existing district.
- **Idempotent**: the same file twice changes nothing the second time; the wizard says "nothing to import".
- **A blank Block cell never erases** a recorded block. A different, non-blank block replaces it (shown as an update).
- **Deactivated** districts, blocks and PIN rows are never reactivated: rows touching them are rejected with a message.
  **Deleted** (soft-deleted) ones are restored, because their unique key would otherwise block the row.
- The same PIN + district + locality twice in one file must agree on the block; the later contradicting row is rejected,
  and an exact repeat is counted as "repeated" and skipped.
- A later row sees what earlier rows of the same file would create, so a file may introduce a district and its blocks
  and PIN codes together.

## For developers

```
app/Modules/Shared/
  Imports/    Importer · ImportSession · CommitsInBatches · FinishesImport · ImportColumn · RowOutcome · RowStatus · ImporterRegistry
              SpreadsheetReader (xlsx chunks / streamed csv) · ImportRunner (state machine + the pass over the file)
  Jobs/       ProcessImportBatch (RunsInCompanyContext)
  Models/     ImportBatch · ImportBatchError        Policies/ImportBatchPolicy
  Exports/    ImportTemplateExport (+ Data / Instructions sheets) · ImportErrorReportExport
  Http/       Livewire/ImportWizard (abstract) · Controllers/ImportDownloadController
app/Modules/Masters/
  Imports/    GeographyImporter · GeographyImportSession      Http/Livewire/Geography/GeographyImport
app/Modules/CRM/
  Imports/    LeadImporter · LeadImportSession                Http/Livewire/Leads/LeadImport
```

**Adding an importer**: implement `Importer` (key, label, permission, columns, rules, examples, counter labels, `begin()`)
and `ImportSession` (`prepareChunk`, `process`, `counters`); register it in a module provider
(`app(ImporterRegistry::class)->register(new …)`); add a one-class Livewire page extending `ImportWizard` and a route.
`process($rowNumber, $cells, $apply, $userId)` must behave identically for `$apply = false` (the check) and `true`
(the import) apart from writing — that is what makes the preview trustworthy. Plan the whole row first, write, and only
then update in-memory maps, so a row that fails halfway leaves nothing behind.

- **Alternative headings**: `new ImportColumn('mobile', 'Mobile', true, '…', aliases: ['Mobile No', 'Phone', 'Contact No'])`.
  The template still shows the one official heading.
- **Column mapping** needs nothing from the importer: the runner records the file's headings (`summary.headings`) and how
  each was read (`summary.mapping`), the wizard lets the person change it (`summary.column_map`, through
  `ImportRunner::mapColumns()`), and the next check reads the file that way. What the person chose wins over aliases.
- **Choices on the upload screen**: override `optionsView()` (a Blade partial inside the upload form), `optionsData()` and
  `options()` on the page. `options()` returns the validated choices (throw a `ValidationException` to refuse the upload);
  they are stored with the batch and arrive in `Importer::begin(int $companyId, ?int $userId, array $options)` together with
  `_batch_id`. **Treat them as a request, not a fact**: the import runs later, in a job where nobody is signed in, so the
  session must apply the uploader's own reach to every row (see `LeadImportSession`).
- **Rows that take a lock other work waits on**: a chunk's transaction holds every lock its rows take until it commits.
  Implement `CommitsInBatches::commitEvery()` to commit a few rows at a time instead. The lead import does (50): each
  lead takes its branch's number series, a lead takes about 25 ms to import, and a 2,000-row chunk in one transaction
  would keep anyone typing a lead into that branch waiting close to a minute — longer than the database's lock wait.
  Reading the file is unaffected.
- **Something to do once the import is over** (telling people what they were given): implement `FinishesImport::finished()`
  on the session. It runs once, after the last chunk of a real import; it must not write business data and cannot undo
  the import.
- **In the browser a Livewire action cannot be called `upload`** (nor `set`, `get`, `call`, `dispatch`, `watch`…): Livewire's
  own `$wire.upload` is run instead and the button does nothing. The wizard's action is `uploadAndCheck()`;
  `tests/Feature/LivewireConventionsTest.php` keeps every component clear of the reserved names.

**State machine** (every transition is one atomic conditional `UPDATE`, so double clicks and duplicate queue
deliveries cannot start a phase twice):

```
uploaded → checking → checked → queued → processing → completed
              ↘ failed ↙                      ↘ failed   (retry is safe: apply is idempotent)
any idle state → cancelled
```

- **Apply** runs in chunks (`zenvanta.imports.chunk_rows`, default 2,000), each chunk in one transaction — or, for an
  importer that implements `CommitsInBatches`, a few rows per transaction — and each row in a savepoint; a unique-key
  clash on one row rejects that row only. A bulk import writes **one** audit entry
  (`import_completed`, with counts) instead of one per created row; the batch, its counts and every rejected row are kept.
- **One import per company and kind** may be queued/running at a time.
- **Tenancy**: the job runs through `RunsInCompanyContext`; the batch, the downloads and the wizard actions go through the
  tenant-scoped query and `ImportBatchPolicy` (which asks the importer for its permission).
- **Files** are stored on the private disk under `imports/{company}/{ulid}.{ext}`; they are checked on upload (a real
  xlsx with a workbook, no NUL bytes in a csv, unpacked size ≤ `max_unpacked_mb`) and only cell *values* are read
  (no formulas evaluated). The error report writes everything as text so a `=HYPERLINK(…)` in an uploaded file stays inert.
- **Config**: `config/zenvanta.php` → `imports` (disk, `max_file_kb`, `max_unpacked_mb`, `max_rows`, `chunk_rows`, `preview_rows`).
- **Queue**: production needs a worker (`php artisan queue:work`); local development can use `QUEUE_CONNECTION=sync`.
  A batch whose worker died can be freed with *Mark as failed* after 30 minutes without progress.

### Known limits

- Uploaded files are kept (they back the audit trail); a retention/prune job is not built yet.
- `.xlsx` is re-read per chunk to keep memory flat, which is slow beyond ~50,000 rows; use CSV for very large loads.
- A very large import has not been benchmarked against a full national PIN directory (~150,000 rows).
