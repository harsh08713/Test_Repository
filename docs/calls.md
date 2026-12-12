# Calls and lead assignment (CL1)

Built after the owner sent two pages of a call-tracking product's brochure ("Call analytics" and "Lead management") and asked for the features **set up by role**: tele-callers, salespeople and their manager. This follows the brochure's ideas with what this system can honestly do; what it cannot (reading a phone's call log by itself, AI scoring, WhatsApp calls) is listed under *Not built*.

`app/Modules/Calls` (calls) and `app/Modules/CRM` (assignment rules).

## By role

| Role | Gets |
|---|---|
| **Tele-caller** (`phone_call.view`, `phone_call.create`) | **My calls** (`/calls/mine`): missed calls to call back, the call follow-ups due today or late, the new leads given to them that nobody has contacted — each with **Call** (a `tel:` link: on a phone it dials) and **Log**; today's calls, talk time and what got through. The calls list (own calls) and the **Calls** panel on a lead's page. |
| **BDE / Field salesperson** (`phone_call.view`, `phone_call.create`) | The same: log calls from a lead's page or My calls, see their own calls. |
| **Sales Manager** (`phone_call.*`, `phone_call.listen`, `phone_call.review`, `call_check.*`, `lead.assign`) | The **call dashboard** (`/calls/dashboard`) and the calls list for their teams, **recordings** of their people's calls, **call reviews** against the company's **call checklist**, and **lead assignment rules** (`/crm/lead-assignment`). |
| Company Admin | Everything (as for every module). |

Whose calls a person sees is `CallAccess` — their own, the people on the active teams they manage (`SalesScope`), everyone with `sales.scope_all`. A call has **no branch**: it is the person's, like their attendance. The lead a call was with is shown only to someone who may open that lead (`LeadAccess`); seeing a call never opens a lead.

## Calls

* **Recording a call** has one door, `CallService::log()`: the screens' *Log a call* form (`LogsCalls`), the lead page's panel, and the API (`POST /api/v1/calls`, a phone app's call log). A call is always the actor's own. Direction and outcome must fit (received: connected / missed / rejected; made: connected / not answered / busy / rejected); talk time only counts on a connected call (anything else is kept as 0); not in the future, not more than 90 days back; the number is kept in one form (`PhoneNumber`: a mobile as its ten digits).
* **The lead**: the one named (which the person must be able to see), or the newest open lead with that mobile among the leads the person may see.
* **A connected call with a lead is contact**: the lead's `last_contacted_at` moves forward to it (never back) and a lead still *New* becomes *Contacted* — as a follow-up whose outcome counts as contact does. So the SLA sweep, the lead score and the advice see calls.
* **The same call twice**: a phone sends its own id (`device_call_id`); a call sent again is answered *duplicate* and kept once (`unique(company, user, device_call_id)` is the backstop).
* **A call is evidence**: what happened never changes and it is never deleted (the model refuses). Only what is added later may be written: the recording, the "called back" stamp, the alert stamps.

## Missed calls

* **To call back** = a received call missed or rejected in the last `calls.missed_window_days` (3) with **no later connected call with the same number** by anyone in the company — `PhoneCall::scopeToReturn`, worked out when asked, so the list is right the moment the call-back gets through. My calls, the calls list (*Missed, to call back*), the call dashboard, the reports and the **Today board** tile (*Missed calls to call back*) all use it.
* **Make a lead**: a missed call from a mobile that is nobody's lead offers *Make a lead* with the number filled in.
* **Alerts** (`calls:missed`, every five minutes, `CallSweep`): the person whose phone it rang on is told in the app (`calls.missed_alert`); when nobody has got through after `calls.missed_escalate_minutes` (60; 0 = never), the manager of the active team they are on is told in the app and by e-mail. Each once: claimed by a conditional update of `alerted_at` / `escalated_at`; a notice that fails is logged and never undoes the claim. The sweep also stamps `returned_at` for history.

## Recordings

One recording per **connected** call, added by the person whose call it was or by someone with `phone_call.listen`: MP3, M4A, AAC, WAV, OGG, OPUS, AMR or 3GP (`AcceptedFiles::checkAudio`, judged by content), at most 20 MB, kept on the private disk under a random name. **Listening** is one's own calls, or anyone else's in reach with `phone_call.listen` — a recording is somebody's voice, a right beyond seeing that the call happened. It leaves the disk only through `CallRecordingController` (inline or download, `Cache-Control: private, no-store`). The page says that telling the other person about recording is the company's responsibility.

## Call reviews (the brochure's "call audit")

* The **call checklist** (`/calls/checklist`, `call_check.*`) is the company's own list of what a good call has, each point weighted 1–10 (seeded: greeting, need found, product explained, doubts handled, next step agreed).
* A **review** is made on a connected call's page by someone with `phone_call.review` who manages the caller — **never on one's own call** — once per call (row lock + unique key). Each point is rated *done / partly / not done / does not apply*; the **score** is worked out, never typed: Σ(weight × 1 / ½ / 0) ÷ Σ(weight of the points that applied) × 100 (`CallFigures::score`). The checklist is copied onto the review, so changing the checklist later never changes a review.
* The dashboard shows **where calls need to improve**: each point's share done across the reviewed calls (the weakest first) and each person's average score.
* **No AI checks the calls.** The checklist is what an AI would score against once the owner names a provider and a data policy (assumption 7).

## Call dashboard and reports

`CallFigures` is the only place call figures are worked out: calls, made / received, got through, missed, not answered, talk time, average call, numbers, leads; per person (with the brochure's "idle time", here **time between calls**: from the start of each day's first call to the end of its last, less the talk time — it says how a calling day went, not whether somebody was working); calls by hour; review quality. The dashboard (today / yesterday / this week / this month / last 30 days, a team, a person), the reports **Calls** (`call-register`: whether a call was with a lead, never which) and **Call performance** (`call-performance`) read it. 58 reports in all.

## Lead assignment rules (the brochure's "automatically assign leads")

* A rule (`/crm/lead-assignment`, `lead.assign`) covers **one branch** and optionally some lead sources, and lists people: **in turn** (round robin, the order they were ticked) or **whoever has the fewest open leads**; it may **skip people on approved leave today** (their employee file's leave).
* `crm:assign-leads` (every minute, `LeadAssigner`) gives every lead that arrives in the branch's **pool** after the rule was switched on to the next person who can take it; rules are tried in their order. *Give out waiting leads now* runs the rules on the page at once.
* **Nothing new decides who may own a lead**: the hand-over is `LeadTransferService::transfer()` **as the person who saved the rule** (who must hold `lead.assign` and manage everyone on the list), with `onlyFromPool` — under the lead's row lock a lead somebody took meanwhile stays theirs. The rule's row lock keeps the turn order right when two runs overlap. The new owner is told (the hand-over's own notice) and the transfer history says which rule.
* A rule never takes a lead from anybody, never gives out the pool that was waiting before it was switched on, and records why it could not place a lead (*Nobody on the list could take…*).

## Not built (said, not faked)

* **Reading a phone's call log**: nothing does it by itself. `POST /api/v1/calls` is ready for an Android app (or a dialer) that sends it; **no such app exists yet**. Until then calls are logged by hand. The PWA cannot read a call log.
* **WhatsApp calls**: kept only if such an app reports them (`channel = whatsapp`); WhatsApp gives no call log to a server.
* **Recording automatically**, telephony / IVR / click-to-call through a provider (voice still waits for the owner's provider choice, Phase 16).
* **AI call audit** (transcription, automatic scoring): no AI provider is configured.
* **Facebook lead ads** import (the brochure's third source; IndiaMART, Just Dial and the website form exist): needs the owner's Facebook page and app review.
* Calls on Customer 360, calls in the API's read side (`GET`), a retention period for recordings.

## Open for the owner

* The missed-call window (3 days) and the escalation time (60 minutes).
* Whether a tele-caller's connected call should move a *New* lead to *Contacted* (it does, like a follow-up that reached the person).
* Who should listen to recordings and for how long they are kept; telling customers that calls are recorded.
* Assignment by capacity (a cap of open leads per person), by territory, or for existing-customer inquiries.
