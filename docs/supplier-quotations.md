# Supplier quotations — requests for quotation (PQ2)

Purchase asks several suppliers to price the same items, records what each one quotes, compares them side by side and chooses a supplier per line; the choice
makes the purchase orders. Menu: **Procurement → Supplier quotations** (`/procurement/rfqs`). A request can also be started from an approved requisition
(*Ask suppliers for prices* on the requisition).

## How it works

1. **Make a request** for one branch: the items and quantities (each item once), the date the suppliers should answer by, optionally when the goods are needed,
   what the suppliers are told (delivery, payment, quality), and up to ten approved suppliers to ask. Started from a requisition, its open lines come across, each
   linked to its requisition line.
2. **Send it.** The lines and terms are then fixed (the suppliers have them). *Request PDF* gives each supplier its own copy: the lines to price, where the goods go,
   the reply-by date and the terms — never another supplier's name or price. Nothing is e-mailed by the system.
3. **Record the quotations** as they come in: the supplier's reference, date, valid-until date, payment terms and, per line, the price per unit (before GST), the
   lead time and a note. A line left blank was not quoted. Recording again replaces the prices (the audit trail keeps both). A supplier that will not quote is
   recorded as *did not quote*, and any prices it gave are taken off. More suppliers can still be asked.
4. **Compare.** One row per line, one column per supplier that quoted: the price, the amount, the lead time and whether the goods would arrive after they are
   needed; the **lowest valid price** is marked and every other price shows how far above it it is. Beside them, never instead of them: the supplier's vendor
   grade (last 365 days), the item's cost on the books and the last rate it was ordered at.
5. **Choose and order.** Pick a supplier per line (*Choose the lowest for every line* fills them in) or leave a line on *Not now*, then *Make purchase orders*:
   one **draft** purchase order per supplier chosen, at the quoted rates, expected by today plus the longest quoted lead time, its terms saying which quotation it
   follows. The orders are then sent for approval as usual; the order page says which request it came from and shows any choice that was not the lowest, with
   its reason.

## Rules

- A quotation is **valid** while the supplier has quoted and its valid-until date has not passed. An expired quotation is shown struck through; it cannot be chosen
  and is never the lowest. A quotation with no valid-until date stays valid.
- Choosing a price that is **not the lowest valid one needs a reason** (10 to 500 characters). The decision is kept on the line once made — the supplier, its rate,
  the lowest valid rate at that moment and the reason — so the history does not move when a quotation expires later.
- The orders are made **through the purchase order service**, so every rule of an order holds: an approved, active supplier and item, a branch the person works
  in, and a requisition line is never ordered beyond what is still open. If any order is refused, nothing is made and the request stays with the suppliers.
- Awarding happens once, under the request's row lock: two people pressing *Make purchase orders* together make one set of orders
  (`tests/Concurrency/RfqConcurrencyTest.php`, which fails without the lock).
- States: draft → sent → ordered, or cancelled (with a reason, before ordering). Lines not chosen are simply not ordered; their requisition stays open. Nothing is
  deleted. Number series `RFQ`.
- *Ready to decide* (the list's filter and the Today tile) = sent, at least one supplier has quoted, and either the reply-by date has passed or nobody is still to
  answer (`Rfq::scopeToDecide`).

## Where it lives

`app/Modules/Procurement`: `RfqService` is the one door (create / update / send / addSupplier / recordQuote / decline / award / cancel / fromRequisition);
`RfqComparison` is the only place the comparison is worked out (the page, the award and the report's amounts read it); models `Rfq`, `RfqItem`, `RfqSupplier`,
`RfqQuoteLine` guard what may change once the request is sent; `RfqPolicy`. Report **Supplier quotations and choices** (`supplier-quotations`).

## Rights

`rfq.view / create / edit / export / view_audit`, and **`rfq.award`** to choose and make the orders (it also needs `purchase_order.create`). By default the
Purchase User holds them all; Accounts, the Finance Controller, Operations and Management can see requests. **A database that already has roles gets no grant**
until it is given on the Roles screen.

## Not built

No e-mail of the request to suppliers or supplier portal for them to quote themselves; no GST, discounts or freight in the comparison (prices are before GST, as
on purchase orders); no approval of the choice itself (the purchase orders it makes are approved as usual); no blocking of a poorly graded supplier; no
re-opening of a request after it is ordered, even if its order is later cancelled.

## Open for the owner

Should choosing a supplier that is not the lowest need someone else's approval (today: a reason, shown to the order's approver)? Should a minimum number of
quotations be required before ordering (and above what value)? Should the request be e-mailed to suppliers from the system?
