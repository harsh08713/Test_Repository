# Healthcare equipment dealership — the vertical (HC1–HC6)

**The request (2026-12-01):** run ZenVanta for a **surgical and hospital equipment dealer** — buying from principals (OEMs), selling through branches all over
India to **private and government hospitals**; the **government tender process**; approaching **old clients for new machines** with **offers and buyback**;
**discount options**; **delivery on time**; **sales expenses**; **booking**; **approval at every level**; and the system filled with realistic data
(50–100 entries a module, 4–5 accounts, 35 surgical and other products).

Built one phase at a time, each ending with a report. What already exists and is reused: leads, deals, quotations (rates, GST by place of supply),
sales orders and invoices, deliveries / shipment tracking (DL1), purchase orders and goods receipts, value-based approval levels, documents on records,
calls, field sales, territories, reports.

## Phases

| # | Phase | State |
|---|---|---|
| **HC1** | **Tenders** (government and private hospital bids: register, priced lines with GST, papers checklist, EMD and fee, approval by value, submission rules, technical / price evaluation, competitors, won with supply order and PBG, lost / disqualified / no bid / cancelled, figures, Today tiles, two reports) + the **healthcare demo company** — [tenders.md](tenders.md) | **built** — awaiting owner review |
| **HC2** | **Installed base, upgrade offers and buyback**: every machine at a customer's site (ours or another make: serial, installation, price paid, warranty, AMC / CMC, state), cover ending and old machines to approach; an **upgrade offer** of new machines at the list rate (special rate = audited override) against a **buyback** valued from age and condition (a higher value needs a reason), approved by the buyback value, sent, accepted (an enquiry for the pipeline) / declined / expired / cancelled, old machines collected as bought back; offer PDF; Today tiles; two reports — [upgrade-offers.md](upgrade-offers.md) | **built** — awaiting owner review |
| HC3 | **Discount schemes and discount approval**: schemes by product group, brand, customer kind (government / private) and period; a discount over a person's limit routed to the next approval level by **discount %** (not only by value); quotations and orders show which scheme applied | planned |
| HC4 | **Sales expenses**: claims with lines (travel by km, lodging, food, demo transport, courier, tender fees), linked to a lead / deal / tender / route plan, policy limits per grade, receipts as documents, approval levels by amount, Accounts' payout mark, reports by person, branch and customer | planned |
| HC5 | **Booking and delivery schedule**: a booking (advance received) on a sales order, the **sales order from a won tender** (its supply order's terms), a delivery schedule per line with promised dates, installation and demonstration with the hospital's sign-off, late-delivery alerts on the Today board | planned |
| HC6 | **Dealer network and hospital segments**: the party's role (principal / OEM, importer, main dealer, sub-dealer, distributor) and the hospital segment (government / private / trust, bed size) on ledgers; sales by segment and region; sub-dealer orders | planned |

## The healthcare demo company (HC1)

`database/seeders/HealthcareDemoSeeder.php`, run by `php artisan migrate:fresh --seed` after the original demo company (development only). **Medisurge
Healthcare Solutions Pvt Ltd** (code `MSH`), switch to it with the company switcher. Everything is made through the real services and approvals at the
moments it "happened"; every firm, person, number, GSTIN, PAN, bank account and tender reference is **fictitious** (GSTINs carry valid check characters).

| What | How many |
|---|---|
| Branches | **10**: Ahmedabad (head office), Mumbai, New Delhi, Bengaluru, Chennai, Kolkata, Hyderabad, Lucknow, Jaipur, Patna |
| New logins (password `password`) | **5**: `tender@zenvanta.test` (Tender Executive, every branch), `bde.north@` (Delhi, Lucknow, Jaipur), `bde.south@` (Bengaluru, Chennai, Hyderabad), `bde.east@` (Kolkata, Patna), `bde.west@` (Ahmedabad, Mumbai) — `@zenvanta.test`; the standard demo users (admin, company admin, approver, accounts, manager, management, finance…) are members at every branch |
| Supplier principals (OEMs) | **5**, with GSTIN, PAN, address, contact, credit days, lead time and **bank details** |
| Company bank accounts | **2** (HDFC, SBI) |
| Hospitals (customers) | **60**: 30 government (medical colleges, district and municipal hospitals; no GSTIN, 90 days credit) and 30 private / trust (GSTIN, credit limit), six per branch |
| Products | **35** surgical and hospital products in 7 groups — OT (tables, lights, ESU, anaesthesia workstation, suction, pendants), critical care (monitors, ventilators, defibrillator, pumps, ICU beds, ECG, oximeter), imaging (C-arm, colour Doppler, portable X-ray), endoscopy (laparoscopy tower, instruments, gastroscope, insufflator), sterilisation (autoclave, plasma sterilizer, washer disinfector), instruments (sets, ortho drill, neurosurgery microscope), consumables (sutures, staplers, ESU pencils, gloves, trocars, gowns, bone cement) — 5 brands, HSN, GST, standard cost |
| Standard rates | **350** — every product at every branch, regional price differences, approved |
| Leads | **80** (8 a branch) — new, contacted with a visit planned, qualified, lost on price — with **90** follow-ups |
| Tenders | **60** (6 a branch) in every stage: identified (some closing this week), preparing (papers half done; some waiting for approval), submitted, technical, price bids opened, **won** (supply order, PBG), lost, disqualified, no bid, cancelled; **72** competitor bids; EMD paid / refunded / exempt / to pay |
| Approval levels | tender bids: Sales manager, then **Management from ₹25 lakh** (24 seeded bids went through both); upgrade offers: Sales manager, then **Accounts from a ₹1 lakh buyback** |
| Installed base (HC2) | **≈90 machines** at the hospitals — ours and other (fictitious) makes, installed 6 months to 11 years ago, warranty, AMC / CMC (some ending within 60 days), a few not working |
| Upgrade offers (HC2) | **40** (4 a branch) in every state — draft, waiting for approval, approved, sent, accepted (enquiries made from some, old machines collected from some), declined, expired, cancelled — with buybacks valued from age and condition |

**GST rates in the catalogue are examples** (most medical devices at 5 %, OT lights and some sterilisers at 18 %): check each HSN against the current
notification before using them.

## Open questions for the owner

1. Which principals and products are real — replace the demo catalogue (an item import is available).
2. Who approves bids at which value (the demo uses ₹25 lakh for Management).
3. Should Accounts or the tender cell record the EMD; who may record a win.
4. Buyback (HC2) — **built with defaults**: the salesperson values it (a suggestion from age and condition; more needs a reason; approval by the buyback value), and the buyback is **a separate credit against payment, not a discount on the invoice** (GST stays on the full price). Confirm, and say how the old machine should enter the books (A2 / A3).
5. Discount limits per role (HC3) and the sales expense policy per grade (HC4).
