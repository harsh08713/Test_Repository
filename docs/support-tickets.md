# Support tickets (T1)

Phase 19 of the brief (§6.10, "Support/ticket module"). Code: `app/Modules/Support` — `TicketService` (the one door), `TicketPolicy`, the models `Ticket`, `TicketCategory`, `TicketNote`, `TicketHistory`; the screens *Support tickets*
(`/support/tickets`), a ticket's page and form, *Ticket categories*; the SLA kinds `ticket_response` and `ticket_resolution` in `SlaSweep`; the report *Support tickets*; a section on Customer 360.

## A ticket

Raised for an **approved customer** (`LedgerLookup`, customers only) at a branch the person works in, **numbered `TK/<branch>/<FY>/…`** (the number taken first). It has a **category** (a plain master per company, seeded with seven:
product complaint, installation, service request, warranty claim, delivery or shortage, billing query, general query — each with the priority a new ticket starts at), a **priority** (low / normal / high / urgent), a subject, what the customer
reported, the contact (blank: the customer's phone and e-mail), and optionally the **order, invoice and enquiry it is about** — each must be that customer's and one the person may open. A ticket can be raised from Customer 360 or an
invoice's page (`?customer=`, `?invoice=`, `?order=` only fill the form in; the service checks everything again).

## Where it stands

`open` ⇄ `in_progress` (being worked on) ⇄ `waiting_customer`; **resolve** (a resolution of at least 10 characters) → `resolved`; then **close** → `closed`, or **open again** (a reason) → `open`. **Cancel** (a reason) from any state still being dealt
with. A closed or cancelled ticket never changes (the model refuses). Every move of state and every change of owner is a row in `ticket_history` (append-only) and an audit entry. Nothing is deleted.

## Who

| To | Needs |
|---|---|
| see tickets | `ticket.view`, at the branches the person works in (a support desk is shared by its branch) |
| raise one | `ticket.create` |
| **work** one — reply to the customer, move it, resolve, close, cancel, change its details | `ticket.edit` **and** the ticket is unassigned, the person's own, or the person may assign |
| take an unassigned one | the right to work it |
| give it to somebody (or back to the queue) | `ticket.assign`; the new owner must be active, hold `ticket.edit` and work in the ticket's branch |
| open a resolved one again | `ticket.edit` |
| add an internal note | `ticket.comment` (or the right to work it) |

Default grants: the **Sales Manager** assigns and works everything; **Operations** and **Tele-callers** are the desk (raise and work); **BDEs** raise tickets and leave internal notes; Accounts, the Quality / Loss Manager and Management read (and
the first two add notes). Ticket categories: `ticket_category.*` (Company Admin; the Sales Manager edits, Operations reads). **A database that already has roles gets none of these until they are given on the Roles screen**; an existing company
gets the seven categories when its defaults are seeded again (or adds its own on *Ticket categories*).

## The conversation

A **reply to the customer** and an **internal note** are kept apart (`ticket_notes.visibility`), shown differently, and never changed. The first reply to the customer — or the resolution, if nobody replied — is the ticket's **first
response** (`first_responded_at`). **Nothing is e-mailed to the customer**: a reply is marked for the customer and shown in the **customer portal** ([customer-portal.md](customer-portal.md)), where the customer can also raise a ticket and write on one — shown here as *From the customer, through the portal*, never counted as a first response (an e-mail of replies is open for the owner).

## Service levels

Two kinds of SLA policy (*SLA policies* screen), narrowed like the others by the owner's team and — as for tasks — by **priority**:

* **First reply to a support ticket** (`ticket_response`): from when the ticket was raised, met at its first response.
* **A support ticket resolved** (`ticket_resolution`): from when the ticket was raised, **or opened again**, met when it was resolved — read from the ticket's own history, so a ticket resolved and opened again between two sweeps is still met at
  the moment it was resolved, and the reopening starts a new clock.

A cancelled ticket stops its clocks; a closed one stops what still runs; a change of owner moves the clock to the new owner. A clock that runs out is logged once, the owner and (when the policy escalates) the owner's team manager are told
once, as for every other kind (`SlaSweep`); **nothing is reassigned automatically**. A clock can be paused on the SLA screen (`sla.pause`). Clocks start only for tickets raised (or reopened) in the last 30 days, and a policy applies only to
tickets raised after it.

## Elsewhere

* **Documents**: a ticket holds documents (photos of the fault, a service report) — the documents panel on its page.
* **Customer 360**: the customer's tickets at the person's branches and how many are still being dealt with, with *New ticket*.
* **Report** *Support tickets* (52 reports in all): tickets raised in the period, with the hours to the first reply and to the resolution (clock hours) and whether a service level was missed.

## Not built (open for the owner)

E-mailing replies to the customer (the customer portal shows them — CP1), tickets raised by e-mail or WhatsApp, auto-assignment (round robin, by category), pausing the resolution clock automatically while
waiting for the customer, satisfaction surveys, a knowledge base, merging duplicate tickets, the API.
