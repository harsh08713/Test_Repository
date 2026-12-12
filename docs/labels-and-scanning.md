# Barcode and QR labels, and scanning (S2)

From the same brochure comparison as [planning.md](planning.md): barcode / QR functionality was on the other product's list and missing here. Code: `app/Modules/Inventory` (`LabelCodes`, `CodeResolver`, `LabelController`,
the `StockLabels` and `StockScan` screens). Libraries: `picqer/php-barcode-generator` (Code 128) and `bacon/bacon-qr-code` (QR), both pure PHP, both writing SVG.

## What a label carries

One **payload**, the same text in the barcode and the QR code:

| Label for | Payload | Example |
|---|---|---|
| An item | its code | `ITM-00007` |
| A batch | `CODE\|BATCH` | `ITM-00007\|B-17` |

An item has a code only once its *Inventory stage* is filled in; an item without one has nothing to print and is **left out, and the page says which** (it is never printed with a blank code).

* **Code 128** is printed when the payload is plain printable ASCII of 1–60 characters — what a keyboard-style scanner types. Otherwise the barcode is left off and the label says to use the QR code.
* The **QR code** is always printed (it holds any text), so a label still works for a phone camera.
* Both are drawn as SVG and shown through an `<img src="data:image/svg+xml;base64,…">`, so a picture can never run a script, and the same markup serves the browser page and the PDF.

## Printing (`/inventory/labels`)

Choose **items** (any item, searchable by name or code) or **batches that have stock**; tick what to print, the **copies** of each (1–50) and a **layout**:

| Layout | Paper | Use |
|---|---|---|
| Sheet | A4, 3 × 8 labels of 64 × 33.9 mm (the usual 24-up sheet), 12 mm top and bottom, 8 mm at the sides | a laser or inkjet printer and label sheets |
| Roll | one 50 × 25 mm label per page | a thermal roll printer |

*Print or preview* opens a page the browser prints (set the printer to 100 % and no scaling); *Download PDF* makes the same labels with DomPDF. At most **200 labels** in one print (items × copies): copies are cut to fit.
`/inventory/labels/print` takes `kind`, `ids` (comma-separated), `layout`, `copies` and `format` (`html` or `pdf`); its shape is validated (anything else is a 422), every id is looked up through the company-scoped models (another company's id is a 404),
and it is throttled (30 a minute). **Printing changes and stores nothing.**

Who may print: **items** need `item.view`, **batches** `stock.view` — the same right as seeing the record. (So a salesperson, who sees items, may print an item label; stock and batches stay with `stock.view`.) The menu shows *Labels* and *Scan*
to people with `stock.view`.

## Scanning (`/inventory/scan`)

Scan or type a code and press Enter (a barcode scanner does both). The page shows the item — or the batch, with its lot, expiry and status (usable / on hold / expired) — and **what is on hand at the person's own branches**, by batch.

* An item is found by its **code**, **case-insensitively**, or by any **alias** registered on the item (a supplier's own barcode can be added as an alias on the Inventory stage and then scanned). `CODE|BATCH` finds a batch; an unknown batch of a known item says so.
* The scanned text is cleaned first: a carriage return, tab or any control character is dropped, and it is cut at 100 characters.
* Everything goes through the company-scoped models: **another company's item is "nothing answers", never "found elsewhere"**. Stock is limited to the branches the person works in (the stock balance's own scope).
* On a phone, **Use camera** appears where the browser has the `BarcodeDetector` API and a camera (Chrome on Android; it needs HTTPS or `localhost`). It reads Code 128, QR, Code 39 and EAN/UPC and stops the camera as soon as it has a code or the page is left.
  Where there is no such API the button is simply not shown and typing / a scanner still work.

## Not verified, and not built

* **Checked, by software:** the labels were rendered to an image from the PDF the system makes and **read back with an independent decoder (ZXing)**: every Code 128 barcode and every QR code gave the right item code, on the A4 sheet and the roll layout. The browser page was
  opened in a real (headless) browser and its pictures load. Rendering the PDF is also what showed two faults no test had — QR codes clipped at the sheet's right edge and a roll label that ran onto three pages — both fixed.
* **Not verified with a real scanner or a real label printer**: nothing has been printed on paper or read by a hardware scanner. Print one sheet and scan it before relying on it (sheet labels are sized for the usual 24-up A4 stock, 64 × 33.9 mm — check yours; a different stock
  needs different sizes in `labels-print.blade.php`). The **camera** reading has never run (a headless browser has no camera and no `BarcodeDetector`).
* Not built: GS1 / EAN-13 barcodes for goods sold, serial-number labels (the stock ledger tracks batches, not serials), labels from a goods receipt or production output with one click, a scan that *does* something (receive, issue, count) — today a scan only looks —
  and a barcode on a printed document (purchase order, invoice).
