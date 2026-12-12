# User activity (S2)

*Administration → User activity* (`/admin/user-activity`), needs `audit_log.view` — the right that already lets a person read the audit log. It answers "who is using the system?": it is read from the audit log and each person's last sign-in, and writes nothing.
Code: `app/Modules/Shared/Services/UserActivity.php`, `Http/Livewire/Audit/UserActivityDashboard.php`.

## What it shows (last 7, 30 or 90 days; 30 by default, anything else becomes 30)

* **Tiles** — people (active accounts in the company), how many **made changes**, how many **signed in** in the period, how many are **dormant**, how many have **never signed in**.
* **Changes per day** — a bar for every day of the period, zero days included.
* **People, most active first** — status, last sign-in (and how many days ago once it is 30 or more), changes in the period (created / updated; the rest are approvals, deletions and so on), the area they mostly work on (the audit log's own name for it, e.g. *leads*, *items*,
  *approvals*) and the time of their last change.
* **Where the changes were** — the ten busiest areas.

## Definitions

* A **change** is any entry the audit log recorded **by a person**. Entries the system wrote with nobody signed in (a scheduled job, a seeder) are not counted, in the people table and in the area and day figures alike.
* **Status**, first match wins: *switched off* (the account is inactive — left out of every tile) → *never signed in* → *active* (at least one change in the period) → *signed in, no changes* (signed in during the period, changed nothing: someone who only looks at screens) → *dormant*
  (last sign-in before the period and no change in it).
* The people are the **members of the active company**; the audit entries are that company's (the audit model's own scope), so another company's people and activity never appear. Sign-in time is `users.last_login_at`, set on a web sign-in and on an API device sign-in.

## Things to know

* **Viewing is invisible.** The audit log records changes, not page views, so "signed in, no changes" is the closest the system can say to "looked but did not touch".
* This is staff monitoring. It is behind the audit right on purpose, and shows names and counts only — never what was changed (that is the Audit log, with its own filters).
* Not built: page views, session length, failed sign-ins per person, an alert for a dormant account, exporting the table (the *Audit activity* report already exports the log itself).
