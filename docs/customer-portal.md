# Customer portal (CP1, brief §6.8)

A customer's own people sign in at **`/portal`** to see their quotations, order acknowledgments, invoices and support tickets: theirs only, never another
customer's, never an internal note. Built in `app/Modules/Portal`. It is optional: **off** until a company switches it on.

## Who signs in, and how

* A **portal account** (`portal_users`) is one person at one **approved, active customer ledger** of one company. It is **not a staff user**: no roles, no permissions,
  no branches, no company membership. It has a guard of its own (`portal`, provider `portal_users`); the staff guard (`web`) never sees it and it never sees a staff
  session. A staff password does not open the portal, and a portal session opens no staff page.
* **Invitation.** Staff invite one of the customer's people (*CRM → Customer portal*, or *Invite someone* on the customer's Customer 360 page): the customer, the
  person's name, **their own e-mail address** (also the sign-in name), an optional mobile number, and the **branch that serves them** (one the inviter works in; tickets
  they raise go there). An e-mail carries a link to choose a password.
* **Links** (invitation, password reset) carry a random 48-character token that is stored **only as its SHA-256**, works **once**, and runs out: an invitation after
  `portal.invite_days` (7), a reset after an hour. A new link replaces the old one. **A link is never shown to staff**: whoever sets the password can answer quotations in
  the customer's name. If the e-mail could not be sent, staff are told and can send it again; the link is not logged.
* **One account per e-mail address, ever** (across companies). A revoked account is opened again, not made twice. The address cannot be changed (it is what the person
  proved by accepting the invitation); a new address means a new invitation.
* **Sign-in**: e-mail + password (the same password policy as staff: at least 10 characters, upper and lower case, a number). Five wrong attempts for one address from one
  place wait a minute; each refused attempt for a known address is on the account's record; an unknown address leaves no trace and gets the same answer.
  *Forgotten your password?* answers the same whether or not the address has an account.
* **Every request** re-reads the account and asks `PortalAccess::problem()`: revoked, not set up, the company inactive, the portal switched off, or the customer ledger
  no longer approved and active — any of these signs the person out **at their next click**.

## What a customer sees (`PortalAccess`, the one answer)

Every query is narrowed to the account's company **and** customer ledger, inside the account's own company context (the tenant scopes see that company only). Another
customer's id is a **404**.

| Page | What is shown |
|---|---|
| Home | quotations waiting for their answer, orders confirmed and not invoiced, the latest orders and invoices, tickets being dealt with |
| Quotations | every revision **that was sent to them** (`sent_at` set): never a draft, never an approved one not yet sent. A replaced revision says so. Lines, totals, terms, the PDF |
| Orders | **approved** orders only (waiting for approval, rejected or draft orders are internal), with the order acknowledgment PDF and the invoices made from it |
| Invoices | every invoice made for them (a cancelled one says so), the PDF, and the IRN / acknowledgement once an e-invoice is registered |
| Support | their tickets and only the notes **marked for the customer** — an internal note never leaves the staff screens; staff names are shown as "Support team" |
| My account | contact preferences and their password |

The PDFs are the same documents staff download, made from the stored records only. Every download is on the account's record.

## What a customer can do

* **Answer a quotation** — only when the company allows it (`portal.quotation_answers`, off by default; the brief: "only if company workflow allows"). Accept (an
  optional note) or decline (a reason is required) the **latest sent revision while it is valid**. The answer goes through `QuotationService::answerForCustomer()` — the same
  checks and the same state move as a salesperson recording it — and the quotation history names the customer's person (`quotation_history.portal_user_id`; the staff
  `actor_id` is null). The deal follows as usual. The owner of the lead is told (in-app and e-mail). Ordering is still done by staff.
* **Raise a ticket** (when `portal.tickets` is on, the default): a category, a title, what happened, and optionally one of **their own** orders or invoices. It is for
  their own customer at the account's branch — whatever the browser sends — unassigned, at the category's priority, numbered `TK/<branch>/…` like any ticket. Its SLA
  clocks start as for any ticket (`SlaSweep`).
* **Write on a ticket** that is open, being worked on or waiting for them (`TicketService::customerReply()`). The message is marked for the customer and shown to staff as
  *From the customer, through the portal*. It is **not a first response** (only staff replies are). A ticket that was *waiting for the customer* goes back to *being
  worked on* (or to the queue when nobody has it). The ticket's owner is told. A resolved, closed or cancelled ticket takes no more messages: they raise a new one.
* **Contact preferences**, kept in the company's consent history (`ConsentService`, source `portal`). The verification the brief asks for is what the portal can prove:
  the account's **e-mail address** was proved by accepting the invitation, so the person may opt in to or out of marketing e-mail; the **mobile number** was typed by staff
  and has never been proved (no SMS code is sent), so WhatsApp and SMS can only be **switched off** here. An opt-out stops every message on that channel.
* **Change their password** (the current one is asked for).

## Staff

* `portal_account.view` — the list (*CRM → Customer portal*), an account's page with **everything it did** (`portal_events`: invited, accepted, signed in, refused,
  downloaded, answered, raised, wrote, changed a preference, revoked, opened again — with the time and address), the *Customer portal access* section on Customer 360.
* `portal_account.create` — invite.
* `portal_account.edit` — for an account served by a branch the person works in: send the invitation again, change the name / mobile / branch, **revoke access** (a reason;
  it ends the session at the next click and kills any link) and **open it again** (a new invitation; the old password is forgotten).
* Default grants: Sales Manager (all three), Accounts, Operations and BDE (view); Company Admin and Super Admin as always. **A database that already has roles gets none of
  these until they are given on the Roles screen.**
* Invite, change, revoke and reopen are also in the audit log (`activity_log`, log `portal`), with the staff member as the causer.

## Settings (*Settings → Customer portal*)

| Key | Default | Meaning |
|---|---|---|
| `portal.enabled` | off | the portal is open to invited customers; off ends every portal session at its next click and refuses invitations |
| `portal.quotation_answers` | off | customers may accept or decline a sent quotation in the portal |
| `portal.tickets` | on | customers may raise tickets and write on them |
| `portal.invite_days` | 7 | days an invitation link works |

## How it is built

* **Guard and middleware.** `PortalAuthenticate` reads the `portal` guard only, re-reads the account, asks `PortalAccess::problem()`, makes the portal person the request's
  user (`Auth::shouldUse('portal')`) **for that request only** (the staff default is put back afterwards) and runs the request inside the account's company
  (`TenantContext::withCompany`). With no staff user, the tenant scopes see that company and all its branches; every page then narrows to the customer through `PortalAccess`.
  `PortalGuest` sends a signed-in customer away from the sign-in pages. Portal pages are `Cache-Control: private, no-store`.
* **Plain pages.** The portal is controllers and Blade forms — no Livewire, no staff JavaScript, no staff navigation, no install manifest (`components/portal-layout`).
* **Staff columns.** `created_by` / `updated_by` point at `users`: `HasAuditColumns` now stamps them only for a **staff** user, so a customer's id is never written
  there (even with a staff session open in the same browser). What a customer did is in `portal_user_id` (quotation history, ticket notes, ticket history) and `portal_events`.
* **Doors.** Accounts only through `PortalAccountService`; events only through `PortalLog`; what a customer sees only through `PortalAccess`; quotation answers only
  `QuotationService::answerForCustomer()`; tickets only `TicketService::raiseForCustomer()` / `customerReply()`; preferences only `PortalPreferences`; staff notices only
  `PortalNotifier` (a failed notice is logged, never undoes what the customer did).
* **Throttles** are named limiters per signed-in customer (`portal-write` 20/min, `portal-download` 30/min, `portal-password` 5/min) and per-route prefixes on the
  sign-in pages: a bare `throttle:N,M` keys every route on the address alone, so one route's clicks would count against another's limit.
* Tests: `tests/Feature/Portal/PortalTest.php` (12). Mutation-checked: dropping the customer filter, the internal-note filter, the middleware's fresh read or the
  staff-only stamping each turns a test red. Browser: `npm run test:browser` signs the demo buyer in, checks that another customer never shows, writes on a ticket,
  accepts a quotation and checks the pages at phone width.

## Demo

`migrate:fresh --seed` switches the portal on for the demo company (with quotation answers on). **`buyer@customer.zenvanta.test` / `password`** — Ravi Shah of Shree Ganesh
Engineering — has an active account with a quotation waiting for an answer, an approved order and its invoice, and a ticket raised from the portal; the accounts clerk
(`accounts@customer.zenvanta.test`) has an invitation out. Sign in at `/portal/login`.

## Not built (open for the owner)

* **Sending replies to the customer by e-mail** (the portal shows them; nothing tells the customer that a reply is waiting).
* Documents on records shared with the customer (D1 keeps them staff-only), credit notes / returns, statements and payments (no payments are recorded), delivery tracking.
* Ordering from the portal (an accepted quotation still becomes an order through staff), e-signature (needs a provider).
* Two-factor sign-in, "sign out everywhere" after a password change, a session time-out shorter than the staff one.
* Proving a mobile number (an SMS / WhatsApp code needs a connected provider), changing the sign-in e-mail address.
* One person at several customers or companies (one account per address today), a company's own portal address or branding.
* Not verified with a real mail server: invitations and resets are sent through the configured mailer (`log` locally).
