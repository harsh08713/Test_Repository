# Incentives and commission (C1)

Phase 19 of the brief (§6.11, "Incentives and commission"). Code: `app/Modules/Commission` — `CommissionPlanService` (schemes and their versions), `CommissionCalculator` (the one place commission is worked out),
`CommissionRunService` (runs), the screens *My commission* (`/commission`), *Commission schemes*, *Commission runs*, a run's page, and the report *Commission payable*.

## A scheme and its versions

A **scheme** (e.g. "Sales commission 2026-27") is a plain master. What it pays is in its **versions**: a version has the days it covers (from, and optionally to), how **returns** count, and its **rates**. A version is a draft until it is
**published**; after that it never changes — neither its dates nor its rates (the models refuse) — and a change is a new version (started as a copy of the latest). Two published versions of a scheme may not cover the same day.
So every run can be traced to the exact rates it used (§6.11 "preserve historical rule versions").

A **rate** is for a salesperson, a team and/or a product group — each may be left blank (= any) — at 0–100 %, up to four decimals. **The most specific rate that matches a line pays it**: one naming the salesperson beats one naming their
team (their team on the document's date), which beats one for everyone; among those, one for the line's product group beats one for its parent group, which beats one for every group. A line no rate matches pays nothing (it is
still listed, at 0 %).

## What is counted (`CommissionCalculator`)

| | Treatment |
|---|---|
| **Sales** | the lines of **issued** invoices dated in the period, credited to the invoice's salesperson (`assigned_to`). An invoice with no salesperson is not counted. |
| **Taxes** | the base is the line's **taxable value** — net of discount, **without GST**; the invoice's round-off is not counted |
| **Cancellations** | a cancelled invoice counts for nothing. One cancelled after its period was approved comes out of the next calculation of that period, which pays the difference (negative) |
| **Returns and credit notes** | with "taken back" (the default), the lines of returns **approved** and dated in the period count **negative**, credited to the salesperson of the invoice returned, at the rate that rate gives — the same convention as net revenue (`NetRevenueCalculator`). With "do not change", they are ignored |
| **Rounding** | commission = base × rate ÷ 100, half away from zero to the paisa, per line |

Every read is filtered by the company explicitly: a calculation covers all the company's branches whoever runs it.

## Runs (versioned, approved, adjusted)

A **run** is a scheme calculated for a period that has ended (`SALES/2026-10/v1`). It keeps the version it used, its lines (one per invoice line and returned line, with the rate that paid it) and its totals; **none of that ever changes**.

* Calculating a period again while its run is a **draft or rejected** marks that run **superseded** (kept) and makes the next version.
* While a run is **waiting for approval**, calculating the period is refused — decide it first.
* A run is an **approval document**: sent for approval and decided on its page or in the approvals inbox, by **somebody other than who calculated it** (maker–checker); value-based approval levels apply (its value is what it pays).
* Once a run is **approved**, calculating the period again is an **adjustment**: the new run holds the whole period again, and pays only the **difference** from the last approved run — in total and per person (negative when an invoice
  was cancelled or a return approved afterwards). An approved run is never superseded.

## Who sees what (§6.11 "do not expose sensitive payout data")

| | Needs |
|---|---|
| *My commission*: one's own share of each approved run, and its lines | `commission.view` |
| the schemes and their rates | `commission.view` |
| making and changing schemes, publishing versions | `commission.edit` |
| calculating runs | `commission.create` **and** `commission.view_all` |
| a run, everyone's figures, the runs list | `commission.view_all` |
| approving a run | `commission.approve` (and `commission.view_all` to open it) |
| the report *Commission payable* | `commission.view` (+ `report.view`): everyone's lines with `commission.view_all`, otherwise one's own |

Default grants: **Accounts** make schemes and calculate runs (and see everyone's); the **Finance Controller** approves (and sees everyone's); **Management** sees everyone's; **salespeople, tele-callers and the Sales Manager see only
their own** — a manager does not see the team's payouts unless given `commission.view_all`. The generic *Approver* role is not given commission approval (it would approve figures it may not see). **A database that already has roles
gets none of these until they are given on the Roles screen.**

## The report

*Commission payable* (53 reports in all): per approved run and person — the sales counted, the commission for the period, what was approved before and what this run pays — by the day the run was approved; exportable for payroll or the
accounts package.

## Not built (open for the owner)

Paying out (posting to payroll or the accounts package — the report is the hand-over), commission on collections (no payments are recorded), slabs / targets / accelerators (a rate that rises with volume), splitting a sale between two
salespeople, a manager's override on the team's sales, caps, a person's statement as a PDF, and the API.
