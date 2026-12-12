# Purchase returns and debit notes (PR1)

Goods sent back to a supplier — damaged in transit, the wrong grade, excess, failed inspection — and the debit note that goes with them. Left open in L3 ("purchase returns"); the stock ledger already had the `purchase_return` movement and the stock movement report a "Returned to supplier" column, with nothing behind them until now.

`app/Modules/Procurement` (`PurchaseReturn`, `PurchaseReturnItem`, `PurchaseReturnService`, `PurchaseReturnPoster`), screens under *Procurement → Purchase returns*.

## What a return is

* Made **from one goods receipt** that is approved and in stock (its page has **Return to supplier**), in the receipt's branch, to its supplier. Numbered `PR/<branch>/<year>/00001`.
* Each receipt line can send back two kinds of goods:
  * **from stock** — goods that were accepted; they leave stock when the return is approved, from the batch the receipt brought in; at most what was accepted;
  * **rejected at the receipt** — they never entered stock, so only the debit note counts them; at most what was rejected.
* **What is still returnable** = accepted (or rejected) − what other returns have taken that are **waiting or approved**; a draft or a sent-back return reserves nothing. Goods from stock must also be **on hand** at the branch in that batch. Both are checked when the return is saved and again, under the receipt's row lock, when it is sent for approval (two returns that each fit alone cannot both go through).
* **Value** = base quantity × the receipt line's own cost per base unit (the order's rate), to the paisa — never today's price. **Before GST**: purchase orders carry no GST yet, and the debit note says so.
* A date between the receipt date and today, a reason, and an optional vehicle number.

## Approval and stock

* An approval document (`purchase_return.*`; maker–checker; value-based levels from `total_value`). Pending and approved returns never change; none is deleted.
* **Approval takes the goods out of stock once** (`PurchaseReturnPoster`, the same shape as `GrnPoster`): the return's row lock + `posted_at`, and the stock ledger's unique key on (`purchase_return`, return, line, `purchase_return`) as the backstop. **All or nothing**: if a line cannot leave (the goods were used in the meantime), nothing leaves, the reason is written on the return (`post_error`, shown on its page) and `procurement:post-returns` tries again every fifteen minutes; *Take out of stock now* does it at once.
* Goods leave at the **pool's moving average**, like every outflow (`StockService::returnToSupplier`); the supplier is debited at the **receipt's cost**. The two differ when other receipts at other prices have moved the average.
* **A batch on quality hold (or expired) can go back to its supplier** — that is what a rejected inspection or a non-conformance decided as *return* is for. It still cannot be issued or transferred.

## Debit note

`Debit note (PDF)` on the return's page: the company, the branch it leaves from, the supplier and GSTIN, the receipt, the order and the supplier's invoice number, the lines (item, HSN, batch, from stock or rejected, quantity, unit, value) and the total before GST. Titled *Draft — not approved yet* until it is approved.

## Report

**Purchase returns and debit notes** (`purchase-returns`, Procurement): line by line in the period, at the branches the person works in, with the status; only approved returns count as debited. 59 reports in all.

## Who

| Role | Can |
|---|---|
| Purchase User | make, change, send for approval, export |
| Inventory User | make, change, send for approval (the store sends the goods) |
| Accounts User, Finance Controller | see, approve (the debit note), export |
| Operations User | see |
| Company Admin | everything |

## Not built

* GST on the debit note (purchase orders carry no GST), an e-way bill for the goods going back, a debit-note e-invoice.
* **Replacement**: a return never puts the quantity back on the purchase order; order the replacement again.
* Vendor performance does not count returns after acceptance (its quality mark is what the receipt accepted).
* Returning goods that came through job work or production (only goods received on a purchase order).

## Open for the owner

* Should a return re-open the order line for a replacement?
* Should returns after acceptance lower the supplier's quality mark?
* Should the debit note be valued at the receipt's cost (built) or at the stock's average?
