# GST e-invoice and e-way bill files (G1)

From the brochure comparison ("E-way bill & e-invoice portal integration", "GST compliance"). Code: `app/Modules/Sales/Services/Gst` (`InvoiceFacts`, `EInvoicePayload`, `EWayBillPayload`, `GstUnitCodes`, `GstFilingService`), the model
`GstDocument`, the page *GST e-invoice and e-way bill* on each invoice (`/sales/invoices/{id}/gst`) and the report *GST e-invoice and e-way bill status*.

**There is no connection to the government portals.** The system makes the files the portals take, checks them first against the portals' own rules, keeps them, and records what the portal answered.
Someone uploads the file on the portal (e-invoice: the Invoice Registration Portal's bulk upload; e-way bill: the e-way bill portal's bulk generation) and types the IRN or e-way bill number back. A live
connection needs a GST Suvidha Provider (GSP) and credentials: an owner decision.

## What is made

| File | Schema | Contents |
|---|---|---|
| **E-invoice** | the e-invoice JSON schema, version 1.1, as a list of one invoice (the bulk upload's shape) | `TranDtls` (B2B, forward charge), `DocDtls` (INV, number, dd/mm/yyyy), `SellerDtls`, `BuyerDtls` with the place of supply, `ShipDtls` when the goods go elsewhere, `ItemList`, `ValDtls` |
| **E-way bill** | the e-way bill bulk-generation JSON, version 1.0.0621 | outward supply, the invoice, from / to (the shipping address when it differs: "bill to – ship to"), values, the transport (mode, distance, vehicle or transporter, transport document), the items with their tax rates |

Everything comes from the **invoice's own copies** — its GSTINs, addresses, place of supply, lines, HSN codes and amounts were copied when it was made — never from the masters as they are today. The seller's address is the branch's when the branch has one,
else the company's. Units are sent as GST unit codes (`GstUnitCodes`: KG → KGS, NOS → NOS, L → LTR…); a unit with none is sent as **OTH** and the page says so. Amounts are the invoice's decimal figures written as JSON numbers.

## The checks (made before a file is, and shown on the page)

Both files: the invoice is not cancelled; the company's GSTIN is valid (check digit); **the invoice number is at most 16 characters** (letters, digits, `/` and `-`, not starting with 0); the invoice date is not in the future; both addresses have a first line,
a city of 3–50 characters and a PIN code; the place of supply has a state code; every line has an HSN / SAC code of 4, 6 or 8 digits; the lines add up to the invoice's taxable, CGST, SGST and IGST totals.

E-invoice: the buyer has a valid GSTIN — an e-invoice is only for a **registered buyer** (B2B). A note when the invoice is over 30 days old (a business with ₹10 crore turnover or more cannot register it then).
E-way bill: a distance of 0–4000 km (blank or 0 lets the portal work it out from the PIN codes); by road, a vehicle number or the transporter's ID; by rail, air or ship, the transport document number and date. A buyer with no GSTIN is sent as **URP**.
A note below ₹50,000 (usually not needed between states; states set their own limits within the state).

### The invoice number is too long by default

Invoice numbers are `SI/<branch>/<FY>/00001` — **18 characters** with a three-letter branch code; the portals take **16**. The check says so and how to fix it: give the sales invoice series a shorter prefix, branch code or fewer digits on
*Settings → Number series* (three digits make `SI/AHD/26-27/001`, 16). **An invoice already numbered cannot be filed under that number**: decide the format before the first e-invoiced sale. (Open for the owner: the number format.)

## Making, registering, cancelling (`sales_invoice.gst_file`: Accounts, Finance Controller, Company Admin)

* **Make the file** — refused, with every reason, when the portal would refuse it. Kept exactly as made (`payload`, with its SHA-256). Made again while it is only *prepared*, the file is replaced (audited). **Download** hands over the same bytes.
* **Record the IRN** (64 characters 0–9 a–f), the acknowledgement number and date; or the **e-way bill number** (12 digits), its date and its validity. One IRN is never recorded on two invoices. A date or time in the
  future is refused (and said so).
* **The signed QR code** the portal returns with the IRN (a long token of three parts) can be pasted when the IRN is recorded, or added once later. It is read (`SignedQr`) and must name **this IRN, this invoice number and the
  company's GSTIN**, else it is refused; **its digital signature is not verified** (that needs the portal's public key). Once recorded it is printed on the **invoice PDF** as a QR code (drawn by `LabelCodes`), with the IRN and the
  acknowledgement number and date; an invoice whose IRN was recorded without the code shows the IRN and acknowledgement only. The invoice's own page shows the IRN and the e-way bill number.
* A **registered** document never changes (the portal has it) except to be **cancelled**: that records a cancellation made on the portal (an IRN within 24 hours) or discards an unused file; a new one can then be made. A cancelled one never changes. Nothing is deleted.
* One live document of each kind per invoice (a unique key on a virtual column that is NULL once cancelled). The invoice row is locked while a file is made.

Who sees what: the page needs the right to see the invoice (`SalesOrderAccess`: the salesperson sees where their invoices stand); making, downloading, recording and cancelling need `sales_invoice.gst_file`.

## Report

*GST e-invoice and e-way bill status* (Sales, `sales_invoice.view`): issued invoices with whether each needs an IRN and has one, and the e-way bill — by default only the ones that still need an IRN.

## Not verified, and not built

* **Built against the published schemas as documented, not checked against the portals.** Before relying on it, upload the first file to the portal's **sandbox** (or run it through the portal's own offline validation) and compare — field names, number formats
  (`transDistance` is written as text, as in the bulk file samples) and the bulk upload's list shape are the places most likely to differ.
* **The printed QR code was decoded from a rendered PDF in testing, not scanned with the government's verification app.**
* Not built: a live connection (GSP, credentials — the signed QR would then arrive by itself), verifying the QR's signature, B2C dynamic QR, credit / debit note e-invoices (returns), exports and SEZ supply types, reverse charge, cess, Part-B updates and extensions of an
  e-way bill, e-way bills for job work challans or branch transfers.
