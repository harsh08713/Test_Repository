# Stock counts — physical inventory and cycle counting (I1)

Code: `app/Modules/Inventory` (`StockCount`, `StockCountLine`, `StockCountService`, `StockCountFigures`, `StockCountPoster`, the screens under `/inventory/counts`).
Migration `2026_11_23_100000_create_stock_count_tables`. Before this, a count difference was a stock entry typed in by hand, with a reason ([inventory-and-procurement.md](inventory-and-procurement.md)).

## What a count is

A stock count is a document of **one branch**: when it is started it copies what the books say is on hand — every **stock pool** (item × batch at the branch, as in
`stock_balances`) in its scope, with the pool's average cost — and people then record what they actually find. The difference is reviewed, approved by somebody
else, and **posted to the stock ledger once**. Numbered `SC/<branch>/<FY>/00001`.

| Scope | What goes on the count |
|---|---|
| **All stock on hand** | every pool at the branch with stock |
| **One item group** | the pools of items in the group **and its sub-groups** |
| **Cycle count** | the items not on a **posted** count at this branch for *N* days (default `stock_count.cycle_days`, 90), never-counted first, then the longest ago, at most *M* items |
| **Chosen items** | nothing at first: lines are added while counting (scan or search) |

* A count holds at most **3,000 lines** — a bigger store is counted one item group (or one cycle) at a time.
* **One open count per stock pool.** Two open counts of the same pool would both post a difference and count it twice, so a pool already on another open count is
  left out of a new one (and the page says how many), and cannot be added to another. Held by the service (the branch's row lock + locking reads) and by the database
  (`unique(company, branch, item, batch_key, open_flag)` where `open_flag` is 1 while the count is open and NULL once it is posted or cancelled). Proved by
  `tests/Concurrency/StockCountConcurrencyTest` (five people starting a count of the whole branch at once: one gets every line, four are told why).
* **Blind count** (on by default): the count page, the count sheet and the report do not show what the books say while it is being counted, so people count what is
  there rather than confirm a figure. It is a screen rule — a person who may see stock can still open *Stock on hand*; say so to the store if that matters.

## Counting

1. **Start** (`stock_count.create`): branch (one the person works in), date (today or earlier), scope, blind or not. The book figures are taken **at that moment**.
   Start it when the store is quiet: anything that moves afterwards is not part of the count.
2. **Count** (`stock_count.edit`): type what is found per line, in the item's **base unit** (Enter moves to the next line). A scanner works in the *Scan or find* box —
   an item's code, an alias, or `CODE|BATCH` from a batch label ([labels-and-scanning.md](labels-and-scanning.md)): the line is shown and its box is ready to type in.
   Record **0** for anything that is not there. A figure can be changed until counting is finished.
3. **Found something not on the list?** Scan or search it and *Add to the count*: its book figure is what the books say **now** (usually 0) and its cost is the pool's
   average, else the item's standard cost, else a cost typed in (asked for when there is none). A batch the system does not know cannot be added here — new batches arrive
   through a goods receipt or a stock entry. A line that was added and not yet counted can be taken off; a line from the snapshot cannot (count it, even as 0).
4. **Count sheet (PDF)**: every line with a box to write in, and empty lines at the end for what is found — for counting on paper. A blind count prints no book figures.
5. **Finish counting** — only when every line is counted. The count moves to **review**: the books, the differences and their values are shown. A line can be
   **counted again** (with a note; the first figure is kept beside it), or the whole count sent **back to counting**. Lines that differ from the books by more than
   `stock_count.recount_percent` (5 %), or where stock was found that the books did not have, are marked *Check again* — a suggestion only.
6. **Send for approval** (from the approval panel): the count must be in review, every line counted, and every line with a difference must have a cost. Maker–checker
   is on: the person who sends it cannot approve it. The approval is graded by the **value of every difference** (shortages and excesses alike), so a value-based level
   ([approvals.md](approvals.md)) can send a big count to the Finance Controller. A waiting or approved count never changes; a rejected one is back in review.
7. **Approval posts the difference** (`StockCountPoster`, from the `DocumentApproved` listener): for every line that differs, a **stock found** adjustment (in, at the
   line's cost) or a **stock lost** adjustment (out, at the pool's average when posted), each naming the count — once, however often it is asked
   (the count's row lock and `posted_at`; `StockService::countDifference` keyed on the count and the line; the ledger's unique key). A posting that fails — say a
   shortage bigger than what is on hand now, because stock was issued after the count began — posts nothing at all, is written on the count, and is retried every
   15 minutes (`stock:post-counts`) or with *Post the difference now*. Once posted, the count's pools may be counted again.
8. **Cancel** (with a reason) while it is not waiting for approval or approved. Nothing is posted; the lines stay on record; the pools are free again.

## The figures (FORMULAS.md `stock_count.*`, all in `StockCountFigures`)

| Figure | Rule |
|---|---|
| difference | counted − book, in the base unit; none until the line is counted |
| value | difference × the line's unit cost, rounded to the paisa half away from zero; none when the line has no cost. **An estimate** at the cost when the book figure was taken |
| shortage / found over | Σ of the negative / positive values |
| gross (what approval is graded by) | shortage + found over |
| lines that matched | counted lines with no difference ÷ counted lines × 100, one decimal |
| moved since | lines whose pool had any stock movement after the line's book figure was taken (the count's own posting excluded) — shown on the review and to the approver |
| posted | what the stock ledger holds for the count: value written off as lost, value brought in as found, at the ledger's own costs |

The posted value of a shortage can differ from the estimate when the pool's average changed between the count and the approval — the stock ledger is the truth.

## Loss Intelligence

A posted shortage is a *stock lost* adjustment, so the **Leakage radar**'s scrap detector proposes it as a finding the next morning ([radar.md](radar.md)), with the
count named in the movement's reason; a person reports it as a loss incident (shrinkage) or dismisses it. Nothing is reported automatically.

## Who may do what (default grants)

| Role | Stock counts |
|---|---|
| Inventory User | view, start, count, export, comment |
| Accounts User | view, approve, export, comment, audit trail |
| Finance Controller | view, approve, export, comment |
| Approver | view, approve, comment |
| Operations User | view, comment |
| Quality/Loss Manager, Management | view |
| Company Admin, Super Admin | everything |

Everything is limited to the company and the branches the person works in (a count of another branch is "not found"). **A database that already has roles gets none
of these grants** (`RolePermissionSeeder` gives a default role its permissions only when the role is first created): grant them on the Roles screen, or re-seed a demo database.

## Report

**Stock count differences** (Inventory, `stock_count.view` + `report.view`): every counted line with the books, the count, the difference, the cost, the value and where the
count stands; filters by date, branch, and "only differences / only shortages / only posted counts". Blind counts still being counted and cancelled counts are left out.
It reads `StockCountFigures`' own SQL for the difference and the value.

## Settings (Company settings → Inventory)

| Key | Default | Meaning |
|---|---|---|
| `stock_count.cycle_days` | 90 | the default "not counted for" on a new cycle count |
| `stock_count.recount_percent` | 5 | a reviewed line that differs by more than this % is marked *Check again* (0 marks every difference) |

## Not built / for the owner

* **No freeze.** Stock can still move while a count is open; the count compares with the books at the moment each line was taken, and the review says how many lines moved.
  Freezing the branch (or the counted pools) while counting is possible — say if you want it.
* **A counter can approve** a count somebody else sent: maker–checker covers only the person who submitted it. Say if counters must be kept off the approval.
* No **ABC classification** to decide how often an item is counted (the cycle is "not counted for N days"), no count of a single bin / rack (there are no bin locations),
  no serial numbers, no count by a unit other than the base unit.
* A batch the system does not know cannot be added on a count.
* Counting on a phone works in the browser (the page fits a phone and a keyboard scanner types into the scan box); **nothing is saved offline** and it is not verified with a
  real scanner or on a real phone.
