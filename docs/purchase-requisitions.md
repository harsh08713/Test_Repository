# Purchase requisitions (PQ1)

A department asks for what it needs ("indent"), someone else approves it, and Purchase orders it. Menu: **Procurement → Requisitions** (`/procurement/requisitions`).

## How it works

1. **Raise** a requisition for one branch: items (each once), quantities and units, the date they are needed by, what for, the department, normal or urgent.
   The lines can be started from the **reorder list** or from the **material plan** of the branch; what is already on a waiting or approved requisition is taken off.
2. **Approve** it like any other document (maker–checker; approval levels may apply from an amount). The estimate uses `CostResolver`; an item with no cost is
   shown as *no cost* and adds nothing.
3. **Order** it: *Order these items* on the requisition, or *Add to the order* on the purchase order form (open lines of the chosen branch). A requisition can be
   ordered in parts and from several suppliers. To compare prices first, *Ask suppliers for prices* makes a request for quotation from its open lines
   ([supplier-quotations.md](supplier-quotations.md)); the orders it makes stay within what is open.
4. **Close** it when the rest is no longer wanted, or **cancel** it if nothing was ordered.

## Rules

- An order line may take only what is **still open**: requested less what other purchase orders hold. Every order that is not cancelled holds its quantity,
  including a draft; cancelling the order gives it back. Nothing is stored on the requisition (`RequisitionFigures`).
- The order must be for the same branch and item. The person ordering needs `purchase_requisition.view`.
- Pending and approved requisitions are locked; nothing is deleted. Number series `RQ`.
- Two buyers ordering the same line at once: one wins, the other is told what is open (`tests/Concurrency/RequisitionConcurrencyTest.php`).
- A draft order for a requisition that has since been closed cannot be sent for approval until the line is unlinked.

## Rights

`purchase_requisition.view / create / edit / approve / export / comment / view_audit`. By default Purchase, Inventory, Production and Maintenance raise them; the
Operations User, Finance Controller and Approver approve them. **A database that already has roles gets no grant** until it is given on the Roles screen.

## Not built

No register report, no `export` screen, no document attachments, no notice to the requester when goods are ordered or arrive, no API, no budget check, and an
order does not have to come from a requisition. The **Today** board shows *Requisitions to order* to buyers (`purchase_order.create`), counted by the same
`scopeToOrder` as the list's *Approved, to order* filter. Comparing suppliers' prices is the request for quotation (PQ2).
