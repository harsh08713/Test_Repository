# Installed base, upgrade offers and buyback (HC2)

The machines at customers' sites, and offers of new machines to old clients against a **buyback (exchange)** of the old ones. Module
`app/Modules/InstalledBase`; screens under **Sales → Installed base** (`/installed-base`) and **Sales → Upgrade offers** (`/installed-base/offers`). Part of the
healthcare vertical ([healthcare.md](healthcare.md)), but nothing in it is specific to hospitals.

## The installed base

A **machine** is equipment standing at a customer's site — one of our products or **another make** typed in — with:

| Field | Rule |
|---|---|
| Customer | an approved, active customer ledger |
| Branch | the branch that looks after it (a branch the person works in); the list shows only the person's branches |
| What | our product (any approved item, even one switched off since), or a description; make, model |
| Serial number | optional; **one machine per serial number of the same product (or the same make)** — a database fact (unique key on a virtual column) and a friendly check |
| Department | where it stands (OT 2, Cardiac ICU…) |
| Installed on | required, not in the future; the age is worked out from it |
| Price paid | optional; the base of a buyback suggestion |
| Warranty until | optional, not before installation |
| Contract | none, AMC (maintenance) or CMC (comprehensive), with its end date |
| State | in use → not working ⇄ in use; leaves service as **replaced** or **scrapped** (a note and a date) or **bought back** (only through an accepted upgrade offer). A machine that left service never comes back. Nothing is deleted. |

**Cover ending** (`InstalledMachine::scopeCoverEnding`): machines in service whose warranty or contract ends within `installed_base.cover_notice_days`
(default 60) — the moment to renew the contract or offer a new machine. It is a filter of the list and a tile on the **Today board**.
**Old machines** (`scopeOlderThan`): in service and five years old or more.

## Upgrade offers

An offer is made for **one customer** at **one branch**:

* **New machines** are priced **only from the rate master** (`RateService`, the branch's standard rate on the offer date). A different rate is an override:
  it needs `rate.override` and a reason and is recorded through `RateService::recordOverride` (audited on the rate); the list rate stays on the line.
* **GST** comes from `TaxService`: the branch's GST registration (`GstRegistrations`, A0) against the customer's state (or a chosen place of supply).
* **Buybacks** are the customer's own machines in service, each on **no other live offer** (row locks + a locking read + the unique key
  `(installed_machine_id, live_flag)`). Each is valued by **`BuybackValuer`** — a *suggestion*:

  ```
  base       = the price paid, else today's list rate of the same product at the branch; neither → no suggestion
  residual % = max(floor, start − yearly drop × full years since installation)      settings buyback.start_percent 60, buyback.yearly_drop 8, buyback.floor_percent 5
  condition  = A 100 %, B 80 %, C 60 %, D 35 %, not working 15 %
  value      = base × residual % × condition %, to the nearest rupee
  ```

  Leave the value blank to offer the suggestion. **A higher value, or a value with no suggestion, needs a reason** (10–500 characters).
* The **buyback total may not exceed the new machines' total**; **net payable = new machines with GST − buyback**.
* **GST is not reduced by the buyback.** The new machines are invoiced at their full price; the buyback is a separate credit adjusted against the customer's
  payment (the default terms say so). How the old machine enters our books (a purchase from the hospital) waits for the accounts slices (A2 / A3).

### Approval — graded by the buyback

An offer is an approval document (`DocumentType::UpgradeOffer`, prefix `UO`) whose **value is the buyback total** — the money the company gives for old
machines. It is approved before it is sent, by someone other than the maker; levels can apply from an amount ([approvals.md](approvals.md)). The healthcare demo
company has *Sales manager* for every offer and *Accounts* for a buyback of ₹1 lakh or more. Waiting for approval or approved, the offer's lines, buybacks and
money never change (the models refuse it).

### Stages

```
open (draft → waiting for approval → approved) ──► sent ──► accepted ──► old machines collected one by one
        │                                            ├──► declined (reason)
        └──────────── cancelled (reason) ◄───────────┤
                                                     └──► expired (no answer by the valid-until date: installed-base:expire-offers, daily 00:40)
```

* **Sent** only when approved and still valid. The **offer PDF** (A4, the company's own name and the branch's GSTIN — no product branding) can be downloaded
  at any time; a draft is marked *DRAFT*.
* **Accepted** only while valid. From an accepted offer an **enquiry** is made for the sales team (`makeEnquiry`, once): an existing-customer lead
  (`LeadService`) with the new machines at the offered rates — the normal pipeline then takes it (deal → quotation → order).
* **Declined, cancelled, expired** offers free their machines for another offer.
* **Collected**: on an accepted offer each old machine is recorded as collected (a date not before the acceptance, not in the future); it then leaves the
  installed base as **bought back** (with the offer's number). *Accepted offers with an old machine still to collect* is a list filter and a Today tile.

## Who may do what

| Right | Default roles |
|---|---|
| `installed_machine.view` | Sales Manager, BDE, Operations, Accounts, Finance Controller, Management, Tender Executive, Company Admin |
| `installed_machine.create` / `.edit` | Sales Manager, BDE, Operations (installation and service), Company Admin |
| `upgrade_offer.view` | Sales Manager, BDE, Accounts, Finance Controller, Management, Approver, Company Admin |
| `upgrade_offer.create` / `.edit` (draft, send, answer, cancel, collect) | Sales Manager, BDE, Company Admin |
| `upgrade_offer.approve` | Sales Manager, Accounts, Finance Controller, Management, Approver, Company Admin (never one's own) |
| `rate.override` (a special rate on an offer) | as before: Sales Manager, Company Admin |

> **New permissions do not reach existing roles.** On a database that already has roles, grant `installed_machine.*` and `upgrade_offer.*` on the *Roles* screen.

## Reports, Today board, documents

* Reports (69 in all): **Installed base** (`installed-base`: customer, machine, serial, ours or not, where, installed and age, price paid, warranty, contract,
  state) and **Buyback register** (`buybacks`: offer, customer, machine, age, condition, suggested and offered value, why more, the offer's stage, collected).
* Today board: *Machines whose warranty or CMC ends within N days*, *Bought-back machines to collect*.
* Documents (photos of the old machine, the hospital's acceptance letter) can be kept on a machine or an offer.

## Rules for the code

* Machines have one door, **`InstalledBaseService`** (`save` / `setState`; `markBoughtBack` only from the offer service); offers have one door,
  **`UpgradeOfferService`** (`create` / `update` / `preview` / `send` / `accept` / `decline` / `cancel` / `expireDue` / `collect` / `makeEnquiry`;
  `problemBeforeApproval` is what the model asks). Take the **offer's row lock first**; never insert an `UpgradeOfferItem` or `UpgradeOfferBuyback` elsewhere.
* A buyback value is suggested **only by `BuybackValuer`**; prices only by `RateService`; GST only by `TaxService` with `GstRegistrations`.
* "Cover ending" and "to collect" only through the model scopes (list, Today tile and reports share them).

## Not built (yet)

* Accounting for the exchange: the old machine as a purchase (from a registered hospital: its invoice; from an unregistered one: our own records), the credit
  against the receivable — after A2 (receivables) and A3 (automatic posting).
* Stock of the bought-back machines (refurbish / resell / scrap) — the old machine leaves the customer's installed base, it does not enter our stock.
* Machines recorded automatically from our invoices or installation reports; service visits and breakdown history on a machine; CMC contracts as documents
  with billing; reminders by e-mail / WhatsApp to the customer before the cover ends.
* Discount schemes on offers (HC3).
