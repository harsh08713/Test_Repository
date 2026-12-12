# Tenders (HC1)

Bids to **government and private hospitals** — GeM, the Central Public Procurement Portal (eprocure.gov.in), a state e-procurement site, a hospital's own
tender or an enquiry by e-mail / letter. Module `app/Modules/Tenders`, screens under **Sales → Tenders** (`/tenders`). Part of the healthcare vertical
planned in [healthcare.md](healthcare.md).

## What a tender holds

| Part | What it is |
|---|---|
| **The tender** | our number (`TN/<branch>/<FY>/00001`), the portal and its tender / bid number, the branch that bids, who handles it, what it is for, scope and conditions |
| **The buyer** | the kind of buyer (government hospital, government medical college / AIIMS, central PSU / ESIC / railways, defence, municipal — or private, trust / charitable, other), the tendering authority as named on the notice, the department, the city, and — when the buyer is already a customer — the approved customer ledger |
| **Dates** | published, pre-bid meeting, **bids close** (the deadline), technical bids open |
| **Money asked for** | the buyer's estimate, the **EMD** (earnest money deposit) and how it is given (demand draft, bank guarantee, online, exempt as MSE / start-up), the tender fee |
| **Our bid (lines)** | approved, active items, each once, in a unit the item has, the offered make / model, compliance with the asked specification, our rate before GST; GST is worked out by `TaxService` from the branch's state and the **place of supply** (CGST + SGST within the state, IGST otherwise), the total rounded to the rupee — exactly as a quotation |
| **Papers** | a checklist copied from a standard list for medical equipment bids (technical compliance, manufacturer's authorisation / MAF, brochures, ISO 13485 / CE / US FDA / BIS certificates, CDSCO licence, past supply orders, turnover certificate, GST / PAN / Udyam, EMD instrument, signed forms); more can be added, any can be marked not needed |
| **Other bidders** | firms that bid, what they quoted, their rank and whether they qualified (from the comparative statement, once bids are opened) |
| **Result** | our rank (L1, L2…), the L1 bidder and value, the L1 rate per line; when won: the supply order number and date, its value, the delivery date, the performance bank guarantee and its validity |
| **History** | every move from stage to stage, who made it and why (append-only); the audit trail of every change |

## Stages

```
identified ──► preparing ──► submitted ──► technical ──► financial ──► won
     │              │            │             │              └──────► lost
     └──► no bid ◄──┘            └──► disqualified ◄┘
any open stage ──► cancelled (by the buyer)
```

* **Identified → preparing**: the decision to bid (a note).
* **Preparing → submitted** needs: the bid **approved**, every required paper ticked, the EMD paid or exempt, the tender fee paid, and the submission time
  **not after the closing time**.
* **Submitted → technical / financial**: single-envelope tenders may go straight to the price bids.
* **Financial** records our rank; when we are not L1, the L1 bidder and total are required. Optional L1 rate per line (the page then says how far above L1
  we were).
* **Won** records the supply order (number, date ≤ today and not before the submission, value), the delivery date (not before the order) and, if asked, the
  performance guarantee with its validity.
* **No bid, lost, disqualified, cancelled** need a reason. The last five stages are final: nothing moves again (the model refuses it too).
* While the bid **waits for approval nothing moves**.

## Approval — "to all levels"

A tender bid is an approval document (`DocumentType::Tender`, prefix `TN`, value = the bid total with GST). It is approved **before** it is submitted,
by someone other than the person who priced it (maker–checker). Levels are configured per company on *Settings → Approval levels*; a level may apply
**from an amount** (value-based approval, [approvals.md](approvals.md)). The healthcare demo company has two: *Sales manager* for every bid, and
*Management* for bids of **₹25 lakh and above**.

Waiting for approval or approved, the bid itself (lines, prices, buyer, closing time, EMD amount) **never changes**; only where it stands, the EMD and the
result move. A change before submission is a **re-opening** (reason, back to draft, approved again).

## EMD and tender fee

`emd_state`: *not asked* → *to be paid* → *paid, with the buyer* → *refunded* or *forfeited*; *exempt* when the mode is MSE / start-up exemption.

* **Paid**: the date (not in the future), the DD / BG / UTR reference, and a bank guarantee's validity.
* **Refunded**: only **after the result** (any final stage), not before it was paid.
* **Forfeited**: with a reason.
* An EMD that was asked for but **never paid** is no longer owed once the tender is over (*not asked*).
* The tender fee is recorded paid once.

## Who may do what

| Right | Who (default roles) |
|---|---|
| `tender.view` | Sales Manager, BDE, Tender Executive, Accounts, Finance Controller, Management, Approver, Company Admin |
| `tender.create` | Sales Manager, BDE, Tender Executive, Company Admin |
| `tender.edit` (price a draft, papers, EMD, moves, results) | Sales Manager, BDE, Tender Executive, **Accounts** (pays the EMD and gets it back), Company Admin |
| `tender.approve` | Sales Manager, Finance Controller, Management, Approver, Company Admin |
| `tender.export`, `tender.comment`, `tender.view_audit` | as the matrix shows |

**New role: Tender Executive** (the tender cell) — finds, prices, collects papers, records submissions and results; never approves.
A tender is seen at the **branches the person works in** (a tender desk is shared by its branch). Nothing is ever deleted.

> **New permissions do not reach existing roles.** On a database that already has roles (anything but a fresh `migrate:fresh --seed`), grant `tender.*`
> to the roles on the *Roles* screen.

## Figures, Today board, reports

* **List summary** (`TenderFigures`, the only place they are worked out): open tenders, closing within 7 days, under evaluation (count and bid value),
  EMD with buyers, won in the financial year (count, order value) and the **win rate** = won ÷ (won + lost + disqualified) decided in the year — dropped
  and cancelled tenders are not a contest.
* **Today board**: *Tender bids closing within 7 days* (`Tender::scopeDueSoon`, the list's "Closing within 7 days") and, for people with `tender.edit`,
  *EMD to claim back* (`Tender::scopeEmdToClaim`: paid and the tender is over).
* **Reports** (64 in all): *Tender register* (`tenders`: closing in the period, buyer sector, portal, our bid, stage, rank, L1, order won; summary with the
  win rate) and *Tender EMD register* (`tender-emd`: every EMD, how given, when, the tender's result, still out / refunded / forfeited).
* **Documents**: files (the bid as uploaded, the comparative statement, the supply order, the BG) are kept on the tender through the documents panel.

## Rules for the code

* Tender data has one door, **`TenderService`** (`create` / `update` / `preview` / `move` / `recordEmd` / `tick` / `addPaper` / `setRequired` /
  `addBidder` / `removeBidder` / `reopen`; `problemBeforeApproval` is what the model's `beforeSubmitForApproval` asks). It takes the **tender's row lock
  first**. Never insert a `TenderItem`, `TenderChecklistLine`, `TenderBidder` or `TenderStageEntry` elsewhere, and never set `tenders.stage` outside `move`.
* GST only through `TaxService`; the form's live figures and the save share `TenderService::preview()` / the same pricing code.
* Figures only `TenderFigures`; "due soon" and "EMD to claim" only the model scopes (the list, the tile and the reports share them).

## Not built (yet)

* Making the **sales order** from a won tender (with the supply order's terms) — HC5 *booking and delivery schedule* will.
* Reading tenders from GeM / CPPP automatically (no public API is used; tenders are typed in).
* Reminders by e-mail before the closing time, pre-bid queries and corrigenda as records, a reverse-auction log.
* Bank guarantee register across tenders (BG expiry alerts beyond the EMD's own validity), PBG release tracking.
* **Not verified with a real GeM or state-portal tender.**
