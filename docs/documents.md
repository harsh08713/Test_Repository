# Documents on records (D1)

From the brochure comparison ("document management"). Code: `app/Modules/Documents` — `DocumentService` (the one door), `DocumentAccess` (who may do what), `DocumentSubjects` (which records hold documents), `DocumentExpiry`
(the reminder), the panel `documents.panel` on each record's page, the page *Documents* (`/documents`) and the report *Documents running out*. Files are checked by `Shared\Support\AcceptedFiles`, which task files use too.

## What it is

A **document** is kept on one record: a title, a kind (drawing / specification, certificate / licence, agreement, quotation / offer, invoice / bill, delivery note / proof of delivery, test report, photo,
manual / warranty, other), an optional **valid until** and its **versions**. A new file for the same document is a **new version**; every earlier version stays and can be downloaded. Files are PDFs, pictures, text / CSV and
Word / Excel / PowerPoint documents up to **20 MB**, judged by their real content as well as their name; a record holds at most **50** documents, a document **50** versions.

Records that hold documents (one line each in `DocumentSubjects`, plus the panel on the page): ledgers, items, leads, deals, sales orders, sales invoices, purchase orders, goods receipts, inspections, non-conformances, bills of materials,
job work orders, assets, maintenance work orders, loss incidents and support tickets (T1); Customer 360 shows the ledger's panel. Not yet: quotations (a quotation is a number with revisions — put an enquiry's drawings on its lead or deal), production orders, employees (they keep their own
papers, H1), tasks (their own files, Phase 14).

## Who may do what (`DocumentAccess` — always through the record)

| To | Needs |
|---|---|
| see and download a record's documents | `document.view` **and** the right to open the record (its own policy: a salesperson sees the documents of their own leads, a technician those of their branch's assets) |
| add one | `document.create` and the right to open the record — also on an approved or locked record: a document is not part of what was approved |
| change its details, add a version | `document.edit`, or the person who added it holding `document.create` |
| remove it | `document.delete`, with a reason (3–300 characters) |

Default grants: everyone who works with records sees their documents; adding is given to the roles that create records (sales, purchase, stores, accounts, maintenance, quality, production); removing to Company Admin,
Accounts, the Sales Manager and the Quality / Loss Manager. **A database that already has roles gets none of these until they are given on the Roles screen** (the seeder sets a role's rights only when it creates the role).

## Nothing is deleted

A version is written once and never changed (the model refuses). A removed document is hidden from the record, the list and the report, its download answers "not found", and it cannot be changed or brought back; **its files stay on
the private disk** and the removal, with its reason, is in the record's history. Every add, version, change and removal is an audit entry on the record (with the file's SHA-256). Files are stored under a random name and handed over
only by `DocumentDownloadController`, always as a download (`application/octet-stream`, `nosniff`), never shown in the page.

## Virus scanning (where a scanner plugs in)

Every uploaded file is handed to a `FileScanner` before it is kept (brief §6.9's "malware scanning integration point"): `infected` refuses it (and the file is not left behind), `clean` or `not_scanned` keep it, and the answer is stored on
the version (`scan_status`). **No scanner is connected by default** (`NoFileScanner`): every file is recorded as *not scanned* and the upload form says so. An installation binds a real one (ClamAV, a cloud scanner) in a service provider; a
scanner that cannot answer must say `not_scanned`, never `clean`. (Testing note: the standard EICAR test file cannot be used on this machine — its own antivirus blocks the file the moment it is written.)

## Running out

A document with a *valid until* shows green, amber within `documents.expiry_notice_days` (30 by default) and red once it has run out. Each day (`documents:expiry-reminders`, 07:15) the person who added it is told — in the app and by
e-mail — once for each date, when it is that close; changing the date tells again. Someone who has left or can no longer open the record is not told (the document is still claimed). The *Documents* page filters by "running
out soon", "run out" and "with a valid until"; the report **Documents running out** (51 reports in all) lists them by date, or every one already run out.

## The documents page

Every document the person may see: `DocumentAccess::restrict()` asks each kind of record for the ids the person may see (through its own access class — leads, deals, orders, invoices — or its company- and branch-scoped model plus
the form's view right), and each row's record is asked again before it is shown. The list may be narrower than a record's page (a lead seen only through a planned follow-up is not listed), never wider.

## Not built (open for the owner)

A real virus scanner (the point is there), a retention and deletion policy per document type (brief §6.9), full-text search inside files, a preview in the page, check-in / check-out and approval of documents, documents shared with customers or suppliers (portal, Phase 19), e-signature, a storage quota per company, purging removed files
after a time, CAD files (DWG / DXF: their content cannot be told apart from any other binary file, so they are refused today), quotations / production orders / employees as holders, a concurrent-upload race test (version numbers
are taken under the document's row lock with `unique(document_id, version)` behind it).
