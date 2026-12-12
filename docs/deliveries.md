# Deliveries and shipment tracking (DL1)

Follow an invoice's goods from the dispatch bay to the customer's place: who carries them (a courier, a transporter, a delivery platform, our own vehicle, or the
customer collecting), the tracking number, every step on the way, who received them and when, where our delivery person's phone was at the moment of delivery,
how long it took and whether it was on time. Menu: **Deliveries** (`/deliveries`), **My deliveries** for our own delivery staff (`/deliveries/mine`), **Carriers**.

## How it works

1. **Carriers** (`/deliveries/carriers`): a plain master. Each has a kind and, optionally, a **tracking link**: the carrier's own tracking address with `{number}` where
   the tracking number goes (for example `https://…/track/{number}`). Every company starts with *Our own vehicle* and *Customer collects*; couriers and platforms are
   added by the company (the system knows no carrier's address and never guesses one).
2. **Book a shipment** of an issued invoice: from the invoice (*Send the goods*) or *New shipment* (find the invoice). The ship-to address and contact start as the
   invoice's and may be corrected; the carrier and its **tracking number** (AWB, docket or LR), the vehicle and driver (our own vehicle may name one of our delivery
   people), packages, weight, the value of the goods, the freight, and the date delivery was **promised by**. An invoice can go in several shipments.
3. **Follow it**: each step is recorded with when it happened, where (hub, city) and a note — *Dispatched*, *In transit*, *Out for delivery*, *Delivery attempt
   failed* (why), *Delivered* (to whom), *Returned to us* or *Lost or damaged*. The office records them on the shipment's page (from the carrier's tracking page,
   which *Track on …* opens); our own delivery person records them on **My deliveries** on the phone, or from an app through `POST /api/v1/shipments/{id}/events`.
4. **Delivered**: the time, the receiver, how long it took from dispatch ("2 days 4 hours") and whether it was on time. When our delivery person's phone gives its
   position (HTTPS and the person's permission), it is kept with the step, and *Where the phone was* opens it on a map. A photo or a signed copy of the delivery
   note is added under *Documents* on the shipment (proof of delivery).
5. **The customer** sees, on the invoice in the customer portal, each shipment, its tracking number and link, where it stands and its journey (steps, times and
   places — never our notes, the driver or the phone's position).

## Rules

- A shipment is made only of an **issued** invoice (not cancelled), by someone who may send it: `shipment.create`, and either `shipment.view_all` or the right to see
  the invoice. The number series is `SH` (per branch).
- A **tracking number is never on two live shipments of the same carrier** (a unique key over the carrier and the number; a cancelled shipment frees it). A courier,
  transporter or platform needs its tracking number before the goods leave.
- **Steps never go back** (out for delivery and a failed attempt are the same step and can follow each other), are never **earlier than the last step** or in the
  future, and nothing is recorded after *delivered*, *returned*, *lost* or *cancelled*. A failed attempt, a return and a loss need a note; delivery by our own vehicle or
  collection needs the receiver's name. The first step after booking sets the dispatch time. Steps are append-only; a booked shipment can be corrected, one that has
  left keeps its details. Cancel only before it leaves.
- **Our delivery person** (`shipment.deliver`) sees only the deliveries assigned to them and records only *picked up*, *out for delivery*, *could not deliver* and
  *delivered*; returns and losses are the office's to record.
- **Time to deliver** = delivered − dispatched; **on time** = delivered on or before the promised date; **late** = still on its way after the promised date
  (`Shipment::scopeLate`, the list's *Late* filter and the Today tile). All worked out only in `ShipmentFigures`.
- Nothing here moves stock (sales post no stock: assumption 5).

## Who sees what

`ShipmentAccess`: `shipment.view_all` (dispatch, stores, accounts, operations, management) sees every shipment of their branches; `shipment.view` (sales) the shipments of
invoices they may see; `shipment.deliver` the shipments assigned to them. Rights: `shipment.view / create / edit / export / view_audit`, `shipment.view_all`,
`shipment.deliver`, `carrier.view / create / edit / delete`. A new role, **Delivery Staff** (`shipment.deliver` + `api.access`). **A database that already has roles gets
no grant** until it is given on the Roles screen (a fresh seed has them).

## Reports and the Today board

**Shipments and delivery times** (`shipments`) and **Carrier performance** (`carrier-performance`: dispatched, delivered, on time and its share, average hours,
failed attempts, returned, lost, still on the way, freight) — 62 reports in all. The Today board shows *Deliveries past their promised date* and, to delivery staff,
*Your deliveries to make*.

## Labels

*Labels PDF* prints one A6 label per package ("2 of 3"): deliver to, from, the shipment and invoice numbers, the carrier and tracking number, and a Code 128 barcode of
the shipment number.

## Not built

- **No automatic tracking from courier platforms.** Updates come from people (the office, our delivery staff) and the carrier's own tracking page; nothing is fetched
  from Shiprocket, Delhivery, Blue Dart, DTDC or any other platform, and nothing is booked with them. Each needs the owner's choice of platform, an API account and a
  sample of what it sends; then it is an adapter (pull or webhook) that writes steps through `ShipmentService::track`, like the lead marketplaces.
- No e-mail or WhatsApp to the customer when the goods leave or arrive (the portal shows it); no route planning for our own vehicles; no freight invoice matching;
  no e-way bill filled from the shipment; no stock movement on dispatch; not verified on a real phone (the position needs HTTPS).
