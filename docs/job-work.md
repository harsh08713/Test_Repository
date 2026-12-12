# Job work / sub-contracting (J1)

`app/Modules/JobWork`. Sending material to an outside processor — a **job worker** (plating, machining, heat treatment, painting, rework…) — following it while it is away, and receiving the processed goods back at their
full cost. From the same brochure comparison as [planning.md](planning.md): sub-contracting, job work process analysis and "stock at third party and aging" were on the other product's list and missing here.

## The order (`/job-work`)

A job work order says: at this **branch**, send these **items** (each with a quantity) to this **job worker** (an approved, active **supplier** ledger) for this **process**, and expect this many units of the **processed item** back,
at this **job charge** per unit. For rework, the processed item is the item that is sent. Numbered `JW/<branch>/<FY>/00001`. **Draft** → **with the job worker** (on the first dispatch) → **completed**, or **cancelled** (only before anything was sent).

For each item sent, `per_output` = planned quantity ÷ units expected back (6 decimals) is fixed when the order is saved: it is how much of that item one processed unit uses. 1,000 black bolts and 10 kg of zinc for 1,000 plated bolts → 1 bolt and 0.01 kg a unit.

## Sending (`job_work.move_stock`)

The material leaves stock at the order's branch through `StockService::issue` — at its moving average, refused when there is not enough or the batch is expired or on hold — and travels on a **delivery challan** numbered
`<order>-1`, `-2`… (*Challan PDF* on the order page). Up to the planned quantity plus the company's tolerance (`job_work.tolerance_percent`, 5 %). An item tracked by batch needs its batch. Everything in one dispatch succeeds or nothing does.

The challan states that the goods remain the company's and are sent for job work under **section 143 of the CGST Act** without payment of tax, on a challan under **rule 45 of the CGST Rules**, to be brought back — inputs within one year, capital goods within three.
It shows the job worker's GSTIN when the ledger has one, each item's HSN code, batch, quantity, unit and value at cost. *It is not an e-way bill:* for goods worth more than the e-way bill limit that has to be made separately.

## Receiving

What came back, in one entry:

| | Does |
|---|---|
| **Good units** | go into stock (the processed item, at the branch) at **the material they used plus the job charge**; a batch-tracked item needs a batch number (and an expiry, if it expires) |
| **Rejected units** | use material like good ones and go nowhere (their material cost lands on the good units); need a reason |
| **Returned unused** | goes back into stock at its **sending cost**, into a batch it was sent from |
| **Lost** | material the job worker could not return: written off at its sending cost (no stock movement — it already left) |

**Material used** = units made (good + rejected) × `per_output`, never more than what was sent and not returned or lost. The cost of a good unit = (material used by this receipt at each item's average sending cost + rate × good units) ÷ good units.
Hand-calculated in `tests/Feature/JobWork/JobWorkTest.php`: 600 good and 20 rejected from bolts at ₹4 and zinc at ₹80 use ₹2,480 + ₹496 of material; with ₹300 of job charges that is ₹3,276 ÷ 600 = **₹5.46** a bolt.

A receipt may not make more processed units than the material that is out can make, by its scarcest item, plus the tolerance; returns and losses may not exceed what is still with the job worker after the receipt.

## With the job worker, and due back

`JobWorkFigures` (the only place it is worked out; nothing is stored) gives, per item: sent, used, returned, lost and **with the job worker** = sent − used − returned − lost, valued at the item's average sending cost. The order shows the first day material
left and the day it is **due back by** = first dispatch + `job_work.return_days` (365: the GST rule for inputs). Past that date with material still out, the order says so — GST then treats the inputs as supplied to the job worker on the day they were sent.

## Completing

Everything sent must be accounted for (used, returned or lost). If some is still with the job worker, completing needs the **write off** box and a reason: the rest is recorded as lost at its sending cost. Fewer good units than expected also needs a note.
A completed or cancelled order never changes; entries are **append-only evidence** (a mistake is a stock correction and a note).

## Safety

* The **order row is locked first** for every change, so people sending or receiving at the same moment take turns — proved with six real processes in `tests/Concurrency/JobWorkConcurrencyTest.php`: six sends of 30 against 100 + 5 % give three
  entries (90) and three refusals; six receipts of 30 against 100 sent give three receipts and three refusals; the same entry from six processes is one entry and one stock movement.
* Every dispatch and receipt carries an **entry key** made when the form opened; `unique(order, entry_key)` and the stock ledger's own unique key per source line are the backstops.
* Stock moves only through `StockService` (`issue`, `receive`); a refusal rolls the whole entry back.

## Who may do what (default grants)

| Role | Can |
|---|---|
| Production Manager | make and change orders, send and receive, complete, cancel; audit trail |
| Purchase User | make and change orders (not move stock) |
| Inventory User | see orders; send and receive (`job_work.move_stock`) |
| Accounts User, Finance Controller | see and export |
| Operations, Management | see |

A branch the person does not work in is "not found". Reports: **Job work orders** and **Material at job workers** (with age bands and the due date), both under Production, `report.view` + `job_work.view`.

## ITC-04 working (`/job-work/itc-04`)

What GST form **ITC-04** (rule 45(3)) asks of a principal, worked out from the job work entries by `Itc04Statement` — **read-only, and the working for the form, not
its upload file** (the GST offline tool makes that; it has not been checked against the tool). Since October 2021 a principal with a turnover above ₹5 crore files
half-yearly (April–September by 25 October, October–March by 25 April), others yearly (by 25 April): the page offers those periods for this financial year and the
one before, or any two dates, for the branches the person works in (`job_work.view`).

* **Table 4 — inputs sent**: every challan line that left in the period — the job worker's **GSTIN**, or for an unregistered one the **state** (from their default
  billing address), the challan number and date, *Inputs*, the item, HSN, **UQC** (`GstUnitCodes`), quantity in the item's base unit, the **taxable value** (what the
  material cost when it was sent) and the rates that would apply — **IGST** when the job worker is in another state than the branch, **CGST + SGST** (half each) within it.
  No tax is paid on the goods (section 143).
* **Table 5A — inputs received back**, **against the original challan**: for each receipt, each input's quantity **used** in the processed units received (`JobWorkFigures`'
  own rule: processed units × the input per unit, never more than was out) and **returned unused**, plus the **losses** written off, with the job worker's own document
  number, the date and the nature of the work (the order's process). The records know how much of an input an order used, not which challan it came out of, so the
  **oldest material is taken to have come back first** (first in, first out, challan by challan) — an assumption for the owner to confirm. The quantities are of the
  inputs as sent; the processed product is named alongside ("used in 600 MS Hex Bolt received").
* **Still out past the time allowed** (`job_work.return_days`, a year for inputs): the challan lots not back by the end of the period, valued at their sending cost —
  GST treats them as supplied to the job worker on the day the time ran out (section 143(3)), so tax is due on them.
* **Tables 5B and 5C** (sent on from one job worker to another; sold from the job worker's premises) stay empty: the system cannot record either.
* **To put right before filing**: a job worker with neither GSTIN nor a state, a branch with no state (the rates cannot be split), a unit with no GST code (shown as
  *OTH*), or more of an input shown as back than was sent.
* Two reports read the same statement (55 in all), under Production with `report.view` + `job_work.view`, exportable like any other: **ITC-04: goods sent for job work
  (Table 4)** and **ITC-04: goods received back from job work (Table 5A)**; the page links to both with its dates. Without dates they cover this financial year so far.

## Not built (decisions for the owner)

* **Job worker's invoice and payment** — the job charge is part of the goods' cost here; no purchase invoice, TDS (194C) or payment is recorded (there is no accounting module: Tally integration is planned).
* The **ITC-04 upload file** itself (the GST offline tool's JSON) — the working is built (above); the first-in-first-out reading of what came back is for the owner to confirm.
* **E-way bill** for the challan, **capital goods** sent for job work (three-year rule), material sent **direct from a supplier** to the job worker, and **by-products / scrap returned** by the job worker as a separate item.
* Job work as a **step of a production order** (routing): an order is planned on its own today.
* Receiving goods **for** others (the company as the job worker).
