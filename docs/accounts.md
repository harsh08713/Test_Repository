# Books of account (A1), receivables and payables (A2), automatic posting of sales (A3a), GST registration per branch (A0)

The first slices of the ERP expansion brief ([../ZenVanta_ERP_Expansion_Brief.md](../ZenVanta_ERP_Expansion_Brief.md); audit and plan:
[erp-expansion-audit.md](erp-expansion-audit.md)). The owner chose on 2026-12-01 to **keep the books in ZenVanta** (double entry, our own ledger) rather than
only integrating with Tally — this replaces decision 33's "no general ledger of our own". A Tally export can still be added later.

## A0 — which GST registration a branch supplies under

GST is registered **per state**. Before A0 every document carried the company's one GSTIN while its tax was split by the *branch's* state, so a Mumbai branch
of a Gujarat company charged Maharashtra CGST + SGST under the Gujarat GSTIN — refused by the e-invoice portal and impossible to file.

`Shared\Services\GstRegistrations::forBranch()` is now the one answer, used by quotations, sales orders, tenders, the e-invoice / e-way bill checks and the
printed challan, debit note and request for quotation:

| The branch | Supplies under | Tax split by |
|---|---|---|
| has its own GSTIN (`locations.gstin`, new) | that GSTIN | its state (the GSTIN's first two digits) |
| no GSTIN, in the state of the company's GSTIN (or no state set) | the company's GSTIN | the company GSTIN's state |
| no GSTIN, in **another** state | **nothing** — pricing is refused with the reason ("enter that GSTIN on the branch") | — |
| the company has no GSTIN at all | no GSTIN (as before) | the branch's (else the company's) state |

A branch's GSTIN is checked on the branch form: a real GSTIN (check character), of the branch's own state, carrying the company's PAN.
The e-invoice / e-way bill check (`InvoiceFacts::commonProblems`) now also refuses an invoice whose tax does not fit its seller: CGST + SGST when the seller's
GSTIN state differs from the place of supply, or IGST when they are the same — so an invoice made before A0 under the wrong registration is caught.
Existing documents are not changed. Demo data: every branch outside the company GSTIN's state now has a GSTIN of its own.

## A1 — the books

`app/Modules/Accounting`. The accounts are the **existing ledgers** (customers, suppliers, banks, cash, expenses, general) under the existing chart of accounts
(`account_groups`, each with a nature) — there is no second account master.

### Financial years

The books begin with the **first financial year** a company opens (this year or one of the two before it, on *Accounts → Books and controls*); then each
next year is opened in turn, at most a year ahead. Years follow the company's start month (April). Nothing can be dated before the books begin or in a
year that is not open. Years are never changed or removed. **Closing a year** (carrying profit to capital) is A4.

### Vouchers

| Kind | Number | What it is | The lines |
|---|---|---|---|
| Payment | `PV/<branch>/<yy-yy>/…` | money out of a cash or bank account | the head (cash / bank) is credited; each line is an account debited — never cash or bank |
| Receipt | `RV/…` | money into a cash or bank account | the head is debited; each line is credited — never cash or bank |
| Contra | `CV/…` | money between cash and bank accounts | the head is credited; each line is a cash or bank account debited, never the head |
| Journal | `JV/…` | anything else | typed debit by credit, debits = credits; never cash or bank |
| Opening balances | `OB/…` | the balances the books start with | typed debit by credit, any account, dated the day the books begin |

`VoucherService` is the one door (`preview` / `create` / `update` / `cancel` / `reverse`; `problemBeforeSubmit` is what the model asks at submission). The saved
lines are **always the whole double entry** (the head is line 1) and always balance — checked in the service, again at submission and posting, and the
database refuses a line that is both a debit and a credit, or neither (`CHECK` constraint on `voucher_lines` and `ledger_entries`). The number is taken first,
so a voucher's kind, branch and financial year never change. Amounts are to the paisa, positive, at most ₹9,999,999,999,999.99.

Each kind is **its own document type** — its own number series, approval levels (value-based levels work: a payment's value is its total) and rights
(`payment_voucher.*`, `receipt_voucher.*`, `contra_voucher.*`, `journal_voucher.*`, `opening_balance.*`). Maker–checker is on: the person who sent a voucher
for approval does not approve it.

### Posting

A voucher reaches the books only when it is **approved**: `VoucherPoster` writes one `ledger_entries` row per line, **once** (the voucher's row lock +
`posted_at`; `unique(voucher_line_id)` is the backstop — `tests/Concurrency/VoucherConcurrencyTest`, five processes, one posting). Before writing it asks the
books again: the financial year, the **book lock**, every account still approved, active and **not frozen**, and the lines balancing. A refusal does not undo
the approval: the reason is kept on the voucher (`post_error`, shown on its page), it is retried every 15 minutes by `accounts:post-vouchers`, and a person who
may approve it can press *Post now* once the cause is put right.

`ledger_entries` **are the books**: append-only, never changed or removed. A posted voucher is put right by a **reversal** — a new voucher of the same kind,
at the same branch, with every line on the other side, approved like any other; when it is posted the original is marked *reversed*. One live reversal of a
voucher at a time (row lock, locking read, unique key on the virtual `live_reversal`; the race test makes five attempts and gets one). Opening balances are
corrected by another opening-balance voucher, not reversed. A draft (or a voucher sent back) is changed, or **cancelled** with a reason — it keeps its number
and never reaches the books. Nothing is deleted.

### Book locks and frozen accounts

- **Book lock** (*date freeze*): "nothing dated on or before this day" for the company or for one branch (the later of the two applies). Set or lifted with a
  reason by `books.lock`; every change is a row (`book_locks`, history kept). A lock set after a voucher was approved still stops its posting.
- **Frozen account** (*account freeze*): a ledger that takes no new entries until thawed (`ledger.freeze`, with a reason; `ledger_freezes`). Kept apart from the
  ledger itself so freezing does not re-open the ledger's approval.

### The figures

Only `BookFigures` works them out, only from `ledger_entries` (posted vouchers), through the company and branch scopes (a person restricted to branches sees
those branches' books). Three reports (67 in all), with the report page's filters, Excel / PDF export and schedules:

- **Trial balance** (`trial-balance`): each account with opening (everything before the first day, and the opening balances), the period's debits and credits,
  and closing, each balance on its side (Dr / Cr), by group; the summary says whether it balances.
- **Ledger statement** (`ledger-statement`): one account with a running balance and what each entry was against — choose a cash or bank account for the
  **cash book** or **bank book**.
- **Day book** (`day-book`): every posted entry of the period, voucher by voucher, by kind.

Income and expense accounts run on from year to year until a year is closed (A4).

### Who may do what (default roles)

| Role | Rights |
|---|---|
| Accounts User | makes and changes every kind of voucher and opening balances, sends them for approval, opens financial years, reads the books |
| Finance Controller | approves vouchers and opening balances, posts a waiting voucher, reads the books, locks the books, freezes accounts |
| Approver | approves vouchers and opening balances |
| Management | sees vouchers and the books |
| Company Admin, Super Admin | everything |

**A database that already has roles gets none of these grants** (the seeder grants a default role only when it is first made): grant them on the Roles screen,
or re-seed a demo database.

### Demo

`DemoCompanySeeder::sampleAccounts` (company ZEN): the books begin with this financial year; opening balances (bank, cash, a customer, a supplier, share capital);
a rent payment, a customer receipt, a cash deposit (contra) and an audit-fee provision (journal), all approved by Farhan Finance and posted; a freight payment
entered to the wrong account and reversed; a salary advance waiting for approval (sign in as `finance@zenvanta.test` to approve it) and a draft.

## A2 — receivables and payables, bill by bill

What a customer owes us and what we owe a supplier, **bill by bill**: every bill, what was set against it, what is still due, how late it is, and money of the
party's not yet set against anything (on account). Customers' bills are *receivable*, suppliers' bills *payable* (the side follows the ledger's type).

### Bills

A **bill** (`bills`) is one amount a party owes or is owed, with a number, a date and a due date. It comes from:

- **A sales invoice** made once the books have begun: one bill per invoice, for its grand total, numbered and dated as the invoice, due on the invoice's due
  date, with the invoice's salesperson. `BillBook::syncInvoice` makes it when the invoice is saved (after the commit) and cancels it when the invoice is
  cancelled — undoing anything set against it, so the money is back on account. The sweep `accounts:sync-bills` (every 15 minutes) makes any that were missed.
  An invoice dated before the books begin has no bill: what was owed then is an opening bill.
- **A voucher line that charges a party** and says *a new bill*: a purchase bill on a journal, an opening bill on the opening balances, any other charge. Its
  number is the one typed (else the voucher's reference, else its number), its date the one typed (else the voucher's), its due date the one typed (else the
  bill date plus the party's credit days). It is made when the voucher is **posted**. A line that charges a party and does not say *a new bill* makes no bill —
  that is how the invoice journals of the demo (and of A1) stay out of it: the invoice already has its bill.

A bill's facts never change and a bill is never deleted (the model refuses). It can only be **cancelled**, and only by its invoice being cancelled. A party
holds a bill number once among its live bills (a virtual `live_ref` + unique key); a clash when posting gets a suffix rather than failing the posting.

### Setting money against bills

A line that **pays** a party (a receipt from a customer, a payment to a supplier, a credit to a customer on a journal…) says what it does to bills:

| Choice | What happens when the voucher is posted |
|---|---|
| **Oldest bills first** (the default for receipts and payments) | set against the party's open bills, oldest due date first, at the voucher's branch; what is left stays on account |
| **The bills I choose** | set against the bills named on the line with an amount each, never more than is due on each (less what other waiting vouchers named) or than the line; what is left stays on account |
| **On account** (the default for journals and the only choice on opening balances) | set against nothing yet |

A voucher that names bills **reserves** them while it waits for approval: another voucher may name only what is left. A draft reserves nothing, and naming is
checked again at submission under the party's row lock with locking reads. A **reversal** undoes everything the voucher it reverses set against bills (negative
rows that point at the originals), so those bills are due again.

An **approved sales return** is a **credit note** against its invoice's bill, up to what is due on it, once (`ApplyApprovedReturn` on approval; the sweep
retries); what is left stays on account.

**Money on account** (posted lines, and approved returns since the books began, with something not yet set against a bill) is set against bills later from the
party's page — named, or all of it oldest first — by someone with `outstanding.edit`. A settlement can be **undone** with a reason (5–500 characters): the bill
is due again and the money back on account. **The books never change**: settling is about which bill was paid, not about the ledger balance.

Allocations (`bill_allocations`) are **append-only**: one row per amount set against a bill (named, oldest, set against later, credit note), and an undoing is a
negative row pointing at what it undoes (`undoes_id`, unique). Every write takes the **party's ledger row lock first** (several parties in id order), then
locking reads of what is due and what is still on account; a unique `entry_key` per write is the backstop. `BillConcurrencyTest` sets five receipts against one
bill at once (one is set) and one receipt against five bills at once (one is set); with the lock and the locking reads removed, all five are set.

### The figures

Only `Outstanding` works them out, as on any day up to today, at the branches the person works in:

- a bill's **outstanding** = its amount less what was set against it on or before the day; **days overdue** from the due date;
- **ageing** in five buckets: not due, 1–30, 31–60, 61–90, over 90 days;
- a party's **on account** = its posted money (and credit notes) not yet set against bills; **net** = outstanding − on account.

A voucher that was later reversed counts as nothing on any day (a simplification: on a day between the two it did count).

### Screens, letters and reminders

- **Outstanding** (`/accounts/outstanding`, *Accounts → Outstanding*): one row per party with its bills aged, on account and net; customers / suppliers (suppliers
  need `books.view` too), branch, salesperson, city, a day *as on*, overdue only. Totals above.
- **A party's page** (`/accounts/outstanding/{ledger}`): its position, every open bill (an invoice's bill links to the invoice for who may open it), money on
  account with *Set against bills*, *Set money on account against the oldest bills*, the history of what was set against what (with *Undo*), statements sent.
- **The voucher form** shows each line's bill choice; with *The bills I choose*, the party's open bills with what each can still take and *Fill oldest first*.
  The voucher page shows what each line will do and, once posted, the bills it made and what it set against which bill.
- **The collection letter** (a customer's statement of open bills and money on account, in the company's own name): *Statement (PDF)* or *E-mail the
  statement* to the address on the customer's ledger, with a note of one's own; replies come to the sender. Every letter is recorded (`collection_letters`).
  Needs `outstanding.remind`.
- **Overdue reminders**: every morning at 08:30 (`accounts:collection-notices`), each salesperson is told in the app about their customers' invoices that fell
  due unpaid, **once per bill** (claimed by a conditional update of `overdue_notified_at`).
- **The credit check** of a sales order (and Customer 360) now reads what the customer **really owes** once the books have begun: the net outstanding at every
  branch plus their other orders waiting or approved and **not yet invoiced**, never below zero. Before the books begin the old rule stands (orders within the
  credit days).

### Reports (73 in all)

*Receivables ageing* (branch, salesperson), *Payables ageing* (branch; needs `books.view`), *Bills outstanding* (customers or suppliers; open bills with due
date and days overdue), *Payment history* (what was set against which bill in a period, how, by whom; undone ones with their reason). Each reads `Outstanding`
or `bill_allocations` at the person's branches.

### Who may do what (default roles)

| Role | Rights |
|---|---|
| Accounts User, Finance Controller | `outstanding.view` / `edit` / `export` + `outstanding.remind`: both sides, set money against bills, undo, letters |
| Sales Manager | `outstanding.view` / `export` + `outstanding.remind`: customers only (no `books.view`), letters, never settles |
| Management | `outstanding.view` (both sides: they hold `books.view`) |
| Company Admin, Super Admin | everything |

**New permissions do not reach a database that already has roles**: grant `outstanding.*`, `sales_voucher.*`, `credit_note_voucher.*` and `posting_rule.*` on the Roles screen, or re-seed a demo database.

### Demo

- **ZEN**: what Shree Ganesh owed when the books began is two opening bills, Ahmedabad Steel's balance one; the sample invoices are bills; the
  receipt of ₹60,000 is set against Shree's oldest.
- **NEL** (electronics): every invoice is a bill (the books open after they were made and `BillBook::sync` runs first); customers' receipts are set oldest first
  (Sabarmati has paid half); every supplier bill and the job worker's bill are payable bills, paid part by part.
- **VKI** (construction): the RA bills are bills, the opening balances of the two running projects and the three suppliers are opening bills, the client's
  deductions (TDS, retention) are set against the oldest RA bills, and the labour contractors' bills are payable bills.

## A3a — sales posted to the books automatically

Assumption 5 ("an invoice posts nothing") ends here **for the accounts**, once a company switches it on; stock still moves only through its own documents.
**Automatic posting** (`/accounts/posting`, menu *Accounts → Automatic posting*) holds the start day and the accounts; `SalesPosting` is the one door for the
vouchers it makes.

### What is posted

| Document | Voucher (kind) | Number and date | Lines |
|---|---|---|---|
| Issued invoice dated on or after the start | **Sales** | the invoice's own, at its branch | customer Dr grand total; each line's taxable value Cr its sales account; CGST / SGST / IGST Cr the output accounts; the round-off either way |
| Approved return / credit note dated on or after the start | **Credit note** | the return's own | sales returns (else sales) Dr; output GST Dr; customer Cr — that line is marked `source` |
| Cancelled invoice whose sales voucher is in the books | **Sales** (reversal) | `{invoice}-REV`, the day it was cancelled (never before the voucher) | every line on the other side; the voucher is marked reversed when posted |
| Cancelled invoice whose sales voucher was made but not posted | — | — | the voucher is **withdrawn** (cancelled with the reason) |

- An automatic voucher is **approved already** (the invoice's order, or the return, was approved: its approver is named) and posted by `VoucherPoster` like any
  other; nobody enters, edits, approves or reverses one by hand (`sales_voucher` / `credit_note_voucher` have view, export, comment and audit rights only, and
  are kept off *Approval levels* and the pending-approvals report). A poster failure stays on the voucher and `accounts:post-vouchers` retries it.
- **Bills are not touched twice.** The sales voucher's customer line makes no bill (the invoice already has its own, A2); the credit note's customer line is
  `source`, because the return sets itself against its invoice's bill (A2) — it is never money on account and never offered for settling.
- **Once.** The document's row lock first, then a locking read of a voucher with the same source; `unique(source_type, source_id, source_event)` and the
  voucher number are the backstop (`tests/Concurrency/SalesPostingConcurrencyTest`: five processes, one voucher).
- **Waiting.** Nothing is made while something stands in the way — no account for a line, no financial year for the date, a book lock, an account not usable
  or frozen, figures that do not add up. The document waits; *Not in the books yet* on the screen lists it with the reason (and automatic vouchers made but not
  posted), *Post now* / *Post all* try again, and `accounts:auto-post` (every 15 minutes) does it by itself. The invoice hook (after the invoice's transaction
  commits) and the approved-return listener post at once; a failure never undoes the invoice or the approval.

### Accounts (posting rules)

Sales, sales returns, output CGST / SGST / IGST and round-off are set **for the company**; sales and sales returns may also be set **for an item group or one
item**. The most specific wins: the item's own rule, its group's, the nearest parent group's (up the tree), the company's. A return with no sales-returns
account at any level reduces the sales account. A rule may name only an approved, active account of the company that is not a party, cash or bank account, under
a group of the right nature (sales: income; sales returns and round-off: income or expense; output GST: liability). A change applies to what is posted from then on.

**The start** is a day on or after the books begin; documents dated before it are never posted (a hand-made journal covered them), those from it onwards are
(the sweep picks up those already made). Clearing it switches posting off.

### Who may do what (default roles)

| | Accounts User | Finance Controller | Management | Company Admin |
|---|---|---|---|---|
| See automatic vouchers (`sales_voucher.view`, `credit_note_voucher.view`) | ✓ | ✓ | ✓ | ✓ |
| See Automatic posting (`posting_rule.view`) | ✓ | ✓ | ✓ | ✓ |
| Set the accounts and the start, post what waits (`posting_rule.edit`) | | ✓ | | ✓ |

An invoice and a return show **In the books: voucher …** to someone who may open the voucher; the voucher links back to its invoice or return.

### Demo

- **ZEN**: Sales, Output CGST / SGST / IGST accounts made, Round Off reused; posting from the day the books begin; the sweep posts the invoices and returns
  dated since.
- **NEL**: the hand journals of every invoice are gone — sales (manufactured) for the company and **sales of traded goods for the six traded items** as item
  rules; posting from the start of the books, the sweep makes the vouchers. Sales lines no longer carry a branch cost centre (see below).
- **VKI** keeps its hand journals; posting is off there.

## What is not built (A3b onwards)

- **Automatic posting, the rest (A3b)**: goods receipts and supplier bills (input GST, payables), purchase returns / debit notes, stock and cost of goods sold,
  TDS / TCS, the buyback of an upgrade offer. Sales posting has **no cost centre** on its lines, no posting per branch account, and does not re-post when a
  rule changes (a voucher keeps its lines).
- **Bills**: interest on late payment, a bill-wise opening import, a supplier's bill from a goods receipt, post-dated cheques, a customer's statement in the
  portal, reminders e-mailed to customers on a schedule (a letter is sent by a person), the API.
- **Final accounts**: P&L, balance sheet, year closing, depreciation, interest (A4). **GST returns** (A5). **Bank reconciliation** (A6).
- Post-dated cheques (a voucher cannot be dated in the future), voucher printing, inter-branch accounts (a voucher belongs to one branch), multiple currencies,
  a voucher import, and the API.
