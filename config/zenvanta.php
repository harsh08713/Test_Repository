<?php

return [

    /*
     * Who the product is. APP_NAME is the name shown in titles, e-mails and the installed app.
     * Documents a company sends to its customers (quotations, invoices, challans) carry the company's identity, not these.
     */
    'brand' => [
        'product' => 'ZenVanta',
        'vendor' => 'ZenixWeb Infotech',
        'tagline' => 'Clarity. Control. Continuous improvement.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Display formats (Indian context)
    |--------------------------------------------------------------------------
    */
    'display' => [
        'date' => 'd-m-Y',
        'datetime' => 'd-m-Y H:i',
        'currency' => 'INR',
    ],

    /*
    |--------------------------------------------------------------------------
    | GST rates an item may carry (percent)
    |--------------------------------------------------------------------------
    | Edit to match the slabs currently in force; items are validated against this list, so a typo such as 81 is
    | refused rather than stored. Rates already saved on approved items are never rewritten.
    */
    'gst_rates' => [0, 0.1, 0.25, 1, 1.5, 3, 5, 6, 7.5, 12, 18, 28, 40],

    /*
    |--------------------------------------------------------------------------
    | Spreadsheet imports
    |--------------------------------------------------------------------------
    | Limits for the controlled import framework (Tent Studio geography now; leads and route plans later).
    | Files are kept on the private disk. CSV is much faster than xlsx for very large files.
    */
    'imports' => [
        'disk' => 'local',
        'max_file_kb' => 10240,        // 10 MB upload
        'max_unpacked_mb' => 150,      // zip-bomb guard for xlsx
        'max_rows' => 200000,
        'chunk_rows' => 2000,
        'preview_rows' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Mobile / integrations API (/api/v1)
    |--------------------------------------------------------------------------
    | Device tokens are Sanctum tokens: revocable, expiring, listed per user. Limits are per minute.
    */
    'api' => [
        'token_ttl_minutes' => (int) env('API_TOKEN_TTL_MINUTES', 20160),   // 14 days; a device renews with /auth/refresh
        'max_devices' => (int) env('API_MAX_DEVICES', 5),                   // signing in beyond this signs the least recently used device out
        'per_page' => 20,
        'max_per_page' => 100,
        'idempotency_ttl_hours' => 48,
        'idempotency_stale_seconds' => 60,                                  // a started request older than this is presumed dead and may be retried
        'limits' => [
            'login_per_minute' => 5,        // per e-mail address and IP address
            'login_ip_per_minute' => 20,    // per IP address, whatever the e-mail
            'per_minute' => 120,            // per token
            'writes_per_minute' => 60,      // per token, for anything that changes data
            'ip_per_minute' => 600,         // per IP address: a whole depot can share one
            'health_per_minute' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-company settings
    |--------------------------------------------------------------------------
    | Edited on the Company Settings screen and read through SettingsService.
    | type: bool | int | string | select | secret (stored encrypted, never shown again)
    */
    // Backups of the database (php artisan zenvanta:backup / zenvanta:restore-check). Off by default; the programs are found by name on the PATH or by full path.
    'backup' => [
        'enabled' => (bool) env('BACKUP_ENABLED', false),
        'keep' => (int) env('BACKUP_KEEP', 14),
        'dump_binary' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
        'mysql_binary' => env('BACKUP_MYSQL', 'mysql'),
    ],

    'settings' => [
        'approvals.prevent_self_approval' => [
            'group' => 'Approvals',
            'label' => 'Block approving documents you created or submitted',
            'help' => 'Maker–checker control: the person who submitted a document cannot approve it.',
            'type' => 'bool',
            'default' => true,
        ],
        'approvals.item_approver' => [
            'group' => 'Approvals',
            'label' => 'Item Master final approver',
            'help' => 'Department the item is forwarded to after Purchase and Inventory. Operations users remain comment-only.',
            'type' => 'select',
            'options' => ['accounts' => 'Accounts', 'operations' => 'Operations'],
            'default' => 'accounts',
        ],
        'geofence.radius_m' => [
            'group' => 'Field sales',
            'label' => 'Default geofence radius (metres)',
            'help' => 'Leads saved outside this distance from the planned route stop are rejected.',
            'type' => 'int',
            'default' => 500,
            'min' => 50,
            'max' => 5000,
        ],
        'geofence.max_accuracy_m' => [
            'group' => 'Field sales',
            'label' => 'Worst GPS accuracy accepted (metres)',
            'help' => 'A position that could be off by more than this is refused: it says nothing about a geofence. Attendance and mobile lead entry are both checked against it.',
            'type' => 'int',
            'default' => 150,
            'min' => 10,
            'max' => 2000,
        ],
        'geofence.manager_override' => [
            'group' => 'Field sales',
            'label' => 'Allow a manager to override a geofence violation',
            'help' => 'Off by default. When on, a manager who holds the geofence-override permission can accept a refused attendance for a person on their team, with a reason; the original attempt stays in the violation log.',
            'type' => 'bool',
            'default' => false,
        ],
        'followups.remind_minutes_before' => [
            'group' => 'CRM',
            'label' => 'Remind about a follow-up this many minutes before it is due',
            'help' => 'The person it is assigned to gets an in-app notice and an e-mail, once. 0 reminds at the time itself. Needs the scheduler to be running.',
            'type' => 'int',
            'default' => 30,
            'min' => 0,
            'max' => 1440,
        ],
        'followups.escalate_after_hours' => [
            'group' => 'CRM',
            'label' => 'Tell the manager when a follow-up is this many hours overdue',
            'help' => 'The manager of the person’s sales team gets an in-app notice and an e-mail, once per follow-up. 0 turns it off. Needs the scheduler to be running.',
            'type' => 'int',
            'default' => 24,
            'min' => 0,
            'max' => 720,
        ],
        'marketing.email_requires_optin' => [
            'group' => 'Marketing',
            'label' => 'Marketing e-mail needs the person’s opt-in',
            'help' => 'On (recommended): a marketing e-mail goes only to an address that has opted in. Off: it also goes to addresses with no answer on record — but never to one that has opted out. WhatsApp and SMS marketing always need an opt-in. Messages about something the person asked for (order confirmations, reminders) need no opt-in.',
            'type' => 'bool',
            'default' => true,
        ],
        'marketing.max_per_contact_per_week' => [
            'group' => 'Marketing',
            'label' => 'Most marketing messages one address gets in 7 days',
            'help' => 'Across all campaigns and workflows, per channel. A message over the limit is not sent and is recorded as held back. 0 turns the limit off.',
            'type' => 'int',
            'default' => 3,
            'min' => 0,
            'max' => 50,
        ],
        'marketing.sender_name' => [
            'group' => 'Marketing',
            'label' => 'Name marketing e-mail comes from',
            'help' => 'Shown as the sender’s name. The address is the installation’s mail address (MAIL_FROM_ADDRESS). Leave empty to use the company name.',
            'type' => 'string',
            'default' => '',
        ],
        'sla.business_days' => [
            'group' => 'SLA and tasks',
            'label' => 'Working days (for SLA policies counted in business hours)',
            'help' => 'Only policies with “count business hours only” use these. Holidays are listed under SLA policies.',
            'type' => 'select',
            'options' => ['mon_fri' => 'Monday to Friday', 'mon_sat' => 'Monday to Saturday', 'all' => 'Every day'],
            'default' => 'mon_sat',
        ],
        'sla.business_start' => [
            'group' => 'SLA and tasks',
            'label' => 'Working day starts at',
            'help' => 'Company time. Minutes outside the working day are not counted.',
            'type' => 'select',
            'options' => ['08:00' => '8:00 am', '08:30' => '8:30 am', '09:00' => '9:00 am', '09:30' => '9:30 am', '10:00' => '10:00 am', '10:30' => '10:30 am'],
            'default' => '09:30',
        ],
        'sla.business_end' => [
            'group' => 'SLA and tasks',
            'label' => 'Working day ends at',
            'help' => 'Company time. A policy that runs past this carries over to the next working day.',
            'type' => 'select',
            'options' => ['17:00' => '5:00 pm', '17:30' => '5:30 pm', '18:00' => '6:00 pm', '18:30' => '6:30 pm', '19:00' => '7:00 pm', '20:00' => '8:00 pm'],
            'default' => '18:30',
        ],
        'quotation.validity_days' => [
            'group' => 'Sales',
            'label' => 'A quotation is valid for this many days',
            'help' => 'The valid-until date a new quotation starts with. The person making it can change it.',
            'type' => 'int',
            'default' => 30,
            'min' => 1,
            'max' => 365,
        ],
        'quotation.followup_days' => [
            'group' => 'Sales',
            'label' => 'Plan a follow-up this many days after a quotation is sent',
            'help' => 'A call is planned on the lead for the person who owns it. 0 plans nothing.',
            'type' => 'int',
            'default' => 3,
            'min' => 0,
            'max' => 60,
        ],
        'quotation.expiry_warning_days' => [
            'group' => 'Sales',
            'label' => 'Warn the owner this many days before a sent quotation expires',
            'help' => 'One in-app notice and e-mail per quotation. 0 turns the warning off. Needs the scheduler to be running.',
            'type' => 'int',
            'default' => 2,
            'min' => 0,
            'max' => 30,
        ],
        'quotation.default_terms' => [
            'group' => 'Sales',
            'label' => 'Standard terms printed on a quotation',
            'help' => 'What a new quotation starts with under “Terms and conditions”. The person making it can change it.',
            'type' => 'string',
            'default' => 'Prices are ex-works and exclude freight. Payment: 50% advance, balance before dispatch. Delivery: 2–3 weeks from the order.',
        ],
        'sales_order.quotation_pricing' => [
            'group' => 'Sales',
            'label' => 'When a sales order is made from a quotation, price it',
            'help' => 'Copy: each line keeps the price it was quoted at (the customer was promised it). Rate master: every line is looked up again at today’s rate.',
            'type' => 'select',
            'options' => ['copy' => 'As quoted', 'rates' => 'From the rate master again'],
            'default' => 'copy',
        ],
        'sales_order.delivery_days' => [
            'group' => 'Sales',
            'label' => 'A new sales order is for delivery in this many days',
            'help' => 'The delivery date a new order starts with. The person making it can change it.',
            'type' => 'int',
            'default' => 14,
            'min' => 0,
            'max' => 365,
        ],
        'sales_order.direct_min_orders' => [
            'group' => 'Sales',
            'label' => 'A customer can be sold to directly (no deal or quotation) after this many approved orders',
            'help' => 'A “regular customer” is one with at least this many approved orders, not cancelled. 0 lets any customer be ordered from directly; a higher number keeps direct orders for customers with a history.',
            'type' => 'int',
            'default' => 1,
            'min' => 0,
            'max' => 50,
        ],
        'costing.method' => [
            'group' => 'Sales',
            'label' => 'Cost of what is sold (the cost taken on an invoice line)',
            'help' => 'Moving average uses the average cost of the stock the branch holds (and the item’s standard cost where there is no stock to average). Standard cost always uses the cost set on the item. An item with no cost at all leaves the line’s cost blank, never zero.',
            'type' => 'select',
            'options' => ['moving_average' => 'Moving average', 'standard' => 'Standard cost'],
            'default' => 'moving_average',
        ],
        'hr.weekly_off' => [
            'group' => 'HR',
            'label' => 'Weekly off',
            'help' => 'The days the company is closed every week. Leave does not count them, and attendance marks them as weekly off.',
            'type' => 'select',
            'options' => ['sunday' => 'Sunday', 'saturday_sunday' => 'Saturday and Sunday', 'alternate_saturday' => 'Sunday and the 2nd and 4th Saturday', 'none' => 'No weekly off'],
            'default' => 'sunday',
        ],
        'system.demo_data' => [
            'group' => 'Sales',
            'label' => 'This company holds demo data',
            'help' => 'Shows a “Demo data” badge on the executive dashboard so nobody mistakes sample figures for real ones. Turn it off before real data goes in.',
            'type' => 'bool',
            'default' => false,
        ],
        'radar.enabled' => [
            'group' => 'Loss Intelligence',
            'label' => 'Profit Leakage Radar looks for losses in stock, receipts and scrap',
            'help' => 'The daily sweep proposes findings for people to review; it never creates a loss incident or changes a figure. Needs the scheduler to be running.',
            'type' => 'bool',
            'default' => true,
        ],
        'radar.min_amount' => [
            'group' => 'Loss Intelligence',
            'label' => 'Radar ignores anything estimated below this amount (₹)',
            'help' => 'Findings are graded low, medium or high at 5 and 20 times this amount.',
            'type' => 'int',
            'default' => 1000,
            'min' => 1,
            'max' => 100000000,
        ],
        'radar.price_variance_percent' => [
            'group' => 'Loss Intelligence',
            'label' => 'Radar flags goods bought more than this percent above the standard cost',
            'help' => 'Compared with the item’s current standard cost, per base unit. Items with no standard cost are left out.',
            'type' => 'int',
            'default' => 5,
            'min' => 0,
            'max' => 100,
        ],
        'radar.lookback_days' => [
            'group' => 'Loss Intelligence',
            'label' => 'Radar looks at scrap and rejected receipts from the last this many days',
            'help' => 'Expired stock that is still on hand is always included.',
            'type' => 'int',
            'default' => 30,
            'min' => 1,
            'max' => 365,
        ],
        'inventory.expiry_warning_days' => [
            'group' => 'Inventory',
            'label' => 'Warn the stock team this many days before a batch expires',
            'help' => 'One in-app notice and e-mail per batch, to everyone who may see stock. 0 turns the warning off. Needs the scheduler to be running.',
            'type' => 'int',
            'default' => 30,
            'min' => 0,
            'max' => 365,
        ],
        'stock_count.cycle_days' => [
            'group' => 'Inventory',
            'label' => 'A cycle count proposes items not counted for this many days',
            'help' => 'The default on a new cycle count (it can be changed on the count). Only counts whose difference was posted count as counted.',
            'type' => 'int',
            'default' => 90,
            'min' => 1,
            'max' => 3650,
        ],
        'stock_count.recount_percent' => [
            'group' => 'Inventory',
            'label' => 'Suggest counting a line again when it differs from the books by more than this %',
            'help' => 'Only a suggestion when a count is reviewed: such lines are marked "check again". Stock found where the books had none is always marked. 0 marks every difference.',
            'type' => 'int',
            'default' => 5,
            'min' => 0,
            'max' => 100,
        ],
        'inventory.abc_a_percent' => [
            'group' => 'Inventory', 'label' => 'ABC classes: class A is the most valuable items making up this % of stock value', 'type' => 'int', 'default' => 80, 'min' => 1, 'max' => 99,
            'help' => 'Items are ranked by the value of their stock on hand. The item that crosses the line is still A. Shown on the inventory dashboard.',
        ],
        'inventory.abc_b_percent' => [
            'group' => 'Inventory', 'label' => 'ABC classes: classes A and B together make up this % of stock value (the rest is C)', 'type' => 'int', 'default' => 95, 'min' => 2, 'max' => 100,
            'help' => 'Must be above the class A figure; if it is not, there is no class B.',
        ],
        'inventory.fsn_days' => [
            'group' => 'Inventory', 'label' => 'Fast, slow and non-moving: look at what went out in the last this many days', 'type' => 'int', 'default' => 90, 'min' => 7, 'max' => 730,
            'help' => 'Issues and transfers out of the branch count as movement; scrap, write-offs and count adjustments do not.',
        ],
        'inventory.fsn_fast_percent' => [
            'group' => 'Inventory', 'label' => 'An item is fast-moving when what went out in that time is at least this % of its stock on hand', 'type' => 'int', 'default' => 100, 'min' => 1, 'max' => 10000,
            'help' => '100 means the stock turned over at least once. Below it the item is slow-moving; nothing out at all is non-moving.',
        ],
        'credit_limit.behaviour' => [
            'group' => 'Sales',
            'label' => 'When a Sales Order exceeds the customer credit limit',
            'type' => 'select',
            'options' => ['warn' => 'Warn and allow', 'block' => 'Block', 'ignore' => 'Ignore'],
            'default' => 'warn',
        ],
        'channels.whatsapp_mode' => [
            'group' => 'Channels', 'label' => 'WhatsApp', 'type' => 'select', 'options' => ['off' => 'Off', 'sandbox' => 'Sandbox (nothing is sent)', 'live' => 'Live'], 'default' => 'off',
            'help' => 'Sandbox rehearses a campaign end to end without sending anything. Live needs the credentials below (Meta WhatsApp Business Cloud API) and a verified account.',
        ],
        'channels.whatsapp_phone_number_id' => ['group' => 'Channels', 'label' => 'WhatsApp phone number ID', 'type' => 'string', 'default' => ''],
        'channels.whatsapp_access_token' => ['group' => 'Channels', 'label' => 'WhatsApp access token', 'type' => 'secret', 'default' => null],
        'channels.whatsapp_app_secret' => ['group' => 'Channels', 'label' => 'WhatsApp app secret (checks the delivery reports)', 'type' => 'secret', 'default' => null],
        'channels.whatsapp_verify_token' => ['group' => 'Channels', 'label' => 'WhatsApp webhook verify token (you choose it; type the same in Meta)', 'type' => 'secret', 'default' => null],
        'channels.sms_mode' => [
            'group' => 'Channels', 'label' => 'SMS', 'type' => 'select', 'options' => ['off' => 'Off', 'sandbox' => 'Sandbox (nothing is sent)', 'live' => 'Live'], 'default' => 'off',
            'help' => 'Live uses Twilio. In India commercial SMS also needs DLT registration with the operator: arrange that first.',
        ],
        'channels.sms_account_sid' => ['group' => 'Channels', 'label' => 'SMS account SID', 'type' => 'string', 'default' => ''],
        'channels.sms_auth_token' => ['group' => 'Channels', 'label' => 'SMS auth token', 'type' => 'secret', 'default' => null],
        'channels.sms_from' => ['group' => 'Channels', 'label' => 'SMS sender (number or sender ID)', 'type' => 'string', 'default' => ''],
        'channels.country_code' => ['group' => 'Channels', 'label' => 'Country code put before ten-digit mobile numbers', 'type' => 'string', 'default' => '91'],
        'channels.webhook_token' => ['group' => 'Channels', 'label' => 'Webhook token (made for you on Administration → Channels)', 'type' => 'secret', 'default' => null],
        'production.over_issue_percent' => [
            'group' => 'Production', 'label' => 'Material that may be issued beyond what an order requires (percent)', 'type' => 'int', 'default' => 10, 'min' => 0, 'max' => 100,
            'help' => 'A component can be issued up to its required quantity plus this much, for spillage and trial runs. Beyond it the issue is refused.',
        ],
        'production.over_production_percent' => [
            'group' => 'Production', 'label' => 'Output that may be reported beyond the planned quantity (percent)', 'type' => 'int', 'default' => 10, 'min' => 0, 'max' => 100,
        ],
        'job_work.tolerance_percent' => [
            'group' => 'Job work', 'label' => 'Material that may be sent, and processed units received, beyond the plan (percent)', 'type' => 'int', 'default' => 5, 'min' => 0, 'max' => 100,
            'help' => 'Sending is limited to the planned quantity plus this much; receiving to what the material that is out can make, plus this much.',
        ],
        'job_work.return_days' => [
            'group' => 'Job work', 'label' => 'Days within which material sent for job work must come back', 'type' => 'int', 'default' => 365, 'min' => 1, 'max' => 1095,
            'help' => 'GST: inputs within one year of being sent, capital goods within three. Past this an order with material still out is shown as overdue.',
        ],
        'buyback.start_percent' => ['group' => 'Upgrade offers and buyback', 'label' => 'Buyback value of a machine in its first year (% of its price)', 'type' => 'int', 'default' => 60, 'min' => 0, 'max' => 100, 'help' => 'The suggested buyback starts from what the customer paid for the machine (else today’s list rate of the same product), at this percentage, then drops every full year.'],
        'buyback.yearly_drop' => ['group' => 'Upgrade offers and buyback', 'label' => 'Drop in the buyback value for each full year of age (percentage points)', 'type' => 'int', 'default' => 8, 'min' => 0, 'max' => 50, 'help' => 'With 60 and 8: a 3-year-old machine is suggested at 36 % of its price, before its condition is taken into account.'],
        'buyback.floor_percent' => ['group' => 'Upgrade offers and buyback', 'label' => 'Lowest buyback value, however old (% of its price)', 'type' => 'int', 'default' => 5, 'min' => 0, 'max' => 100, 'help' => 'The suggestion never goes below this. A person may offer more with a reason; approval levels by amount weigh the total.'],
        'installed_base.cover_notice_days' => ['group' => 'Upgrade offers and buyback', 'label' => 'Warn this many days before a machine’s warranty or CMC ends', 'type' => 'int', 'default' => 60, 'min' => 7, 'max' => 365, 'help' => 'Machines whose cover ends within this window are on the Today board: the moment to renew the contract or offer a new machine.'],
        'documents.expiry_notice_days' => [
            'group' => 'Documents', 'label' => 'Days before a document runs out that the person who added it is told', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365,
            'help' => 'For certificates, licences and agreements with a “valid until” date. Each date is told about once; changing the date tells again.',
        ],
        'portal.enabled' => [
            'group' => 'Customer portal', 'label' => 'Open the customer portal to invited customers', 'type' => 'bool', 'default' => false,
            'help' => 'Customers’ people you invite (CRM → Customer portal) sign in at /portal to see their quotations, orders, invoices and tickets. Switching it off stops every portal session at its next click.',
        ],
        'portal.quotation_answers' => [
            'group' => 'Customer portal', 'label' => 'Let customers accept or decline a sent quotation in the portal', 'type' => 'bool', 'default' => false,
            'help' => 'Off: they can read and download quotations, and answer through their usual contact. On: the answer is recorded as theirs, with the time and their comment, and the salesperson is told.',
        ],
        'portal.tickets' => [
            'group' => 'Customer portal', 'label' => 'Let customers raise support tickets and write on them in the portal', 'type' => 'bool', 'default' => true,
            'help' => 'They see replies marked for the customer — never internal notes.',
        ],
        'portal.invite_days' => [
            'group' => 'Customer portal', 'label' => 'Days an invitation link works', 'type' => 'int', 'default' => 7, 'min' => 1, 'max' => 30,
        ],
        'calls.missed_window_days' => [
            'group' => 'Calls', 'label' => 'Days a missed call stays on the call-back list', 'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 30,
            'help' => 'A received call that was missed or rejected is on the list until a later call with the number gets through (made or received, by anyone in the company), or until this many days have passed.',
        ],
        'calls.missed_alert' => ['group' => 'Calls', 'label' => 'Tell a person (in the app) about a call they missed', 'type' => 'bool', 'default' => true],
        'calls.missed_escalate_minutes' => [
            'group' => 'Calls', 'label' => 'Tell the team’s manager when a missed call is not got through to within (minutes)', 'type' => 'int', 'default' => 60, 'min' => 0, 'max' => 1440,
            'help' => '0 = never. The manager of the active team the person is on is told once, in the app and by e-mail.',
        ],
        'vendors.weight_delivery' => [
            'group' => 'Vendor rating', 'label' => 'Weight of delivery on time', 'type' => 'int', 'default' => 40, 'min' => 0, 'max' => 100,
            'help' => 'A supplier’s score is a weighted average of three marks out of 100: delivery, quality and price. The weights are shares of one whole; a mark that cannot be worked out (no deliveries, no standard cost) is left out and the others share its weight. See Procurement → Vendor performance.',
        ],
        'vendors.weight_quality' => ['group' => 'Vendor rating', 'label' => 'Weight of quality (goods accepted)', 'type' => 'int', 'default' => 40, 'min' => 0, 'max' => 100],
        'vendors.weight_price' => ['group' => 'Vendor rating', 'label' => 'Weight of price against the item’s standard cost', 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 100],
        'vendors.price_penalty' => ['group' => 'Vendor rating', 'label' => 'Price mark lost for each 1 % above standard cost', 'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 100, 'help' => 'At standard cost or below the price mark is 100; with 2, a supplier 10 % above standard scores 80.'],
        'vendors.grade_a' => ['group' => 'Vendor rating', 'label' => 'Grade A from this score', 'type' => 'int', 'default' => 85, 'min' => 1, 'max' => 100],
        'vendors.grade_b' => ['group' => 'Vendor rating', 'label' => 'Grade B from this score', 'type' => 'int', 'default' => 70, 'min' => 1, 'max' => 100],
        'vendors.grade_c' => ['group' => 'Vendor rating', 'label' => 'Grade C from this score (below it, grade D)', 'type' => 'int', 'default' => 50, 'min' => 1, 'max' => 100],
        'forecast.enabled' => [
            'group' => 'Deal forecast',
            'label' => 'Show a history-based chance of winning on a deal',
            'help' => 'Worked out from how this company’s own closed deals ended, stage by stage — no AI. It is advice beside the salesperson’s own figure and never replaces it: the deal’s probability, the pipeline totals and the dashboards still use the figure a person set.',
            'type' => 'bool',
            'default' => true,
        ],
        'forecast.prior_weight' => ['group' => 'Deal forecast', 'label' => 'How many closed deals the stage’s usual chance is worth', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 200, 'help' => 'The history-based figure starts from the stage’s usual chance (10 % in Discovery, 50 % in Negotiation, 70 % in Quotation) and moves towards what really happened as closed deals accumulate. A higher number moves it more slowly.'],
        'forecast.fair_from' => ['group' => 'Deal forecast', 'label' => 'Closed deals needed to call the history “fair”', 'type' => 'int', 'default' => 20, 'min' => 1, 'max' => 10000],
        'forecast.good_from' => ['group' => 'Deal forecast', 'label' => 'Closed deals needed to call the history “good”', 'type' => 'int', 'default' => 50, 'min' => 1, 'max' => 10000],
        'scoring.enabled' => [
            'group' => 'Lead scoring',
            'label' => 'Show a score, advice and a summary on a lead',
            'help' => 'Worked out from the lead’s own record with the rules below — no AI is involved. It is advice for whoever works the lead: it never moves a lead, changes an owner or sends anything.',
            'type' => 'bool',
            'default' => true,
        ],
        'scoring.hot_from' => ['group' => 'Lead scoring', 'label' => 'A lead is “hot” from this score', 'type' => 'int', 'default' => 70, 'min' => 1, 'max' => 100],
        'scoring.warm_from' => ['group' => 'Lead scoring', 'label' => 'A lead is “warm” from this score (below it, “cold”)', 'type' => 'int', 'default' => 40, 'min' => 1, 'max' => 100],
        'scoring.max_source' => ['group' => 'Lead scoring', 'label' => 'Weight of where the lead came from', 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 100, 'help' => 'The six weights are shares of one whole: the score is the points earned out of the points available, shown out of 100.'],
        'scoring.max_completeness' => ['group' => 'Lead scoring', 'label' => 'Weight of how complete the lead’s details are', 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 100],
        'scoring.max_engagement' => ['group' => 'Lead scoring', 'label' => 'Weight of conversations held (follow-ups that reached the person)', 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 100],
        'scoring.max_recency' => ['group' => 'Lead scoring', 'label' => 'Weight of how recently the lead was contacted', 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 100],
        'scoring.max_stage' => ['group' => 'Lead scoring', 'label' => 'Weight of how far the lead has progressed', 'type' => 'int', 'default' => 15, 'min' => 0, 'max' => 100],
        'scoring.max_value' => ['group' => 'Lead scoring', 'label' => 'Weight of the expected value', 'type' => 'int', 'default' => 5, 'min' => 0, 'max' => 100],
        'scoring.value_threshold' => ['group' => 'Lead scoring', 'label' => 'Expected value (₹) that earns the full value weight; half of it earns half', 'type' => 'int', 'default' => 100000, 'min' => 0, 'max' => 1000000000],
        'scoring.source_points' => [
            'group' => 'Lead scoring',
            'label' => 'How much each lead source is worth (percent of the source weight)',
            'help' => 'Source code = percent, separated by commas, for example REFERENCE=100,WEBSITE=60. A source not listed earns nothing; a figure outside 0–100 is brought to the nearest end.',
            'type' => 'string',
            'default' => 'REFERENCE=100,FIELD=70,WEBSITE=60,INDIAMART=50,JUSTDIAL=50,TELECALLER=40,SOCIAL=30,EXCEL=20,OTHER=20',
        ],
        'integrations.indiamart_api_key' => [
            'group' => 'Integrations',
            'label' => 'IndiaMART CRM API key',
            'type' => 'secret',
            'default' => null,
        ],
        'integrations.justdial_api_key' => [
            'group' => 'Integrations',
            'label' => 'Just Dial API key',
            'help' => 'Only if Just Dial gave your account a pull API; its leads normally arrive by push (Administration → Integrations).',
            'type' => 'secret',
            'default' => null,
        ],
        'integrations.indiamart_webhook_secret' => [
            'group' => 'Integrations',
            'label' => 'IndiaMART webhook signing secret',
            'help' => 'Optional. When set, a push must carry a valid X-ZenVanta-Signature (see docs/integrations.md); IndiaMART itself cannot sign, so use it with a relay that does.',
            'type' => 'secret',
            'default' => null,
        ],
        'integrations.justdial_webhook_secret' => [
            'group' => 'Integrations',
            'label' => 'Just Dial webhook signing secret',
            'help' => 'Optional. When set, a push must carry a valid X-ZenVanta-Signature (see docs/integrations.md); Just Dial itself cannot sign, so use it with a relay that does.',
            'type' => 'secret',
            'default' => null,
        ],
        'integrations.website_allowed_origins' => [
            'group' => 'Integrations',
            'label' => 'Websites allowed to send leads from a visitor’s browser',
            'help' => 'The addresses of your own website, for example https://www.example.com — several may be separated by commas or spaces. A browser on any other site is refused. Leave empty and no browser is allowed (a server posting the form is unaffected).',
            'type' => 'string',
            'default' => '',
        ],
        'integrations.website_webhook_secret' => [
            'group' => 'Integrations',
            'label' => 'Website form signing secret',
            'help' => 'Only for a form that is posted by your own server or a relay (see docs/integrations.md). A visitor’s browser cannot sign, so while this is set browser forms are refused: leave it empty for a form on a page.',
            'type' => 'secret',
            'default' => null,
        ],
        'integrations.log_retention_days' => [
            'group' => 'Integrations',
            'label' => 'Keep the inbound-lead log for this many days',
            'help' => 'The log holds each marketplace lead as it arrived, including the buyer’s phone number and e-mail. Rows that failed are kept twice as long. The leads themselves are not touched.',
            'type' => 'int',
            'default' => 90,
            'min' => 7,
            'max' => 3650,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tabs at the bottom of a phone or tablet screen (docs/pwa.md)
    |--------------------------------------------------------------------------
    | Four screens of the person's own menu, then "Menu". A person may choose their own (users.app_tabs, the "Phone tabs" page);
    | until they do, the standard ones are: Home, then the screens of the first `kits` entry whose `when` permission they hold (the
    | everyday work that permission stands for — never a role name), topped up from `fill`. A screen they may not open is skipped.
    | Keys are menu keys: the item's route, plus `?param=value` for an item with parameters (NavigationMenu::keyOf).
    | `labels` are the short names a tab shows; any other screen shows its menu name.
    */
    'mobile_tabs' => [
        'kits' => [
            ['when' => 'attendance.create', 'tabs' => ['field.today', 'crm.leads.index', 'crm.followups.index']],
            ['when' => 'phone_call.create', 'tabs' => ['calls.mine', 'crm.leads.index', 'crm.followups.index']],
            ['when' => 'maintenance_order.execute', 'tabs' => ['maintenance.orders.index', 'inventory.scan', 'workspace.tasks.index']],
            ['when' => 'inspection.create', 'tabs' => ['quality.inspections.index', 'quality.ncrs.index', 'inventory.scan']],
            ['when' => 'production_order.execute', 'tabs' => ['production.orders.index', 'maintenance.orders.index', 'inventory.scan']],
            ['when' => 'stock.create', 'tabs' => ['inventory.scan', 'inventory.stock', 'procurement.grns.index']],
            ['when' => 'purchase_order.create', 'tabs' => ['procurement.orders.index', 'procurement.grns.index', 'approvals.index']],
            ['when' => 'leave.approve_all', 'tabs' => ['hr.employees.index', 'hr.team-leave', 'approvals.index']],
            ['when' => 'ticket.edit', 'tabs' => ['support.tickets.index', 'approvals.index', 'workspace.tasks.index']],
            ['when' => 'sales_order.approve', 'tabs' => ['approvals.index', 'sales.quotations.index', 'sales.orders.index']],
            ['when' => 'analytics.view', 'tabs' => ['analytics.dashboard', 'approvals.index', 'reports.index']],
            ['when' => 'loss_incident.create', 'tabs' => ['loss.incidents.index', 'loss.actions.index', 'approvals.index']],
            ['when' => 'corrective_action.view', 'tabs' => ['loss.actions.index', 'loss.incidents.index', 'approvals.index']],
            ['when' => 'shipment.deliver', 'tabs' => ['delivery.mine', 'documents.index']],
        ],
        'fill' => ['approvals.index', 'workspace.tasks.index', 'reports.index', 'hr.my-leave', 'hr.my-attendance'],
        'labels' => [
            'dashboard' => 'Home',
            'approvals.index' => 'Approvals',
            'field.today' => 'My day',
            'calls.mine' => 'Calls',
            'crm.leads.index' => 'Leads',
            'crm.deals.index' => 'Deals',
            'crm.followups.index' => 'Follow-ups',
            'crm.followups.calendar' => 'Calendar',
            'workspace.tasks.index' => 'Tasks',
            'support.tickets.index' => 'Tickets',
            'maintenance.orders.index' => 'Work orders',
            'quality.inspections.index' => 'Inspections',
            'quality.ncrs.index' => 'NCRs',
            'production.orders.index' => 'Production',
            'inventory.scan' => 'Scan',
            'inventory.stock' => 'Stock',
            'inventory.entry' => 'Stock entry',
            'inventory.counts.index' => 'Counts',
            'procurement.orders.index' => 'Purchases',
            'procurement.grns.index' => 'Receipts',
            'delivery.mine' => 'Deliveries',
            'delivery.shipments.index' => 'Shipments',
            'sales.quotations.index' => 'Quotations',
            'sales.orders.index' => 'Orders',
            'sales.invoices.index' => 'Invoices',
            'hr.employees.index' => 'Employees',
            'hr.team-leave' => 'Leave',
            'hr.my-leave' => 'My leave',
            'hr.my-attendance' => 'Attendance',
            'analytics.dashboard' => 'Executive',
            'reports.index' => 'Reports',
            'loss.incidents.index' => 'Losses',
            'loss.actions.index' => 'Actions',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sidebar navigation
    |--------------------------------------------------------------------------
    | Items whose route does not exist yet are skipped, so later phases only need to add routes.
    | `can` is a Gate ability / permission name (null = any signed-in user).
    */
    'navigation' => [
        ['section' => 'Overview', 'items' => [
            ['label' => 'Dashboard', 'route' => 'dashboard', 'icon' => 'home', 'can' => null],
            ['label' => 'Approvals', 'route' => 'approvals.index', 'icon' => 'check', 'can' => null],
        ]],
        ['section' => 'Analytics', 'items' => [
            ['label' => 'Executive dashboard', 'route' => 'analytics.dashboard', 'icon' => 'chart-bar', 'can' => 'analytics.view'],
            ['label' => 'Revenue vs loss', 'route' => 'analytics.page', 'params' => ['page' => 'revenue-loss'], 'icon' => 'arrow-trending-up', 'can' => 'analytics.view'],
            ['label' => 'Revenue by industry', 'route' => 'analytics.page', 'params' => ['page' => 'industry-revenue'], 'icon' => 'building', 'can' => ['analytics.view', 'profitability.view']],
            ['label' => 'Losses by industry', 'route' => 'analytics.page', 'params' => ['page' => 'industry-losses'], 'icon' => 'exclamation-triangle', 'can' => ['analytics.view', 'loss_incident.view']],
            ['label' => 'Top products', 'route' => 'analytics.page', 'params' => ['page' => 'top-products'], 'icon' => 'cube', 'can' => ['analytics.view', 'profitability.view']],
            ['label' => 'Loss categories', 'route' => 'analytics.page', 'params' => ['page' => 'loss-categories'], 'icon' => 'layers', 'can' => ['analytics.view', 'loss_incident.view']],
            ['label' => 'Brand profitability', 'route' => 'analytics.page', 'params' => ['page' => 'brand-profitability'], 'icon' => 'tag', 'can' => ['analytics.view', 'profitability.view']],
        ]],
        ['section' => 'Masters', 'items' => [
            ['label' => 'Companies', 'route' => 'masters.companies.index', 'icon' => 'building', 'can' => 'company.view'],
            ['label' => 'Branches', 'route' => 'masters.locations.index', 'icon' => 'map', 'can' => 'location.view'],
            ['label' => 'Chart of accounts', 'route' => 'masters.account-groups', 'icon' => 'folder', 'can' => 'account_group.view'],
            ['label' => 'Ledgers', 'route' => 'masters.ledgers.index', 'icon' => 'book', 'can' => 'ledger.view', 'also' => 'masters.ledgers.*'],
            ['label' => 'Items', 'route' => 'masters.items.index', 'icon' => 'cube', 'can' => 'item.view', 'also' => 'masters.items.*'],
            ['label' => 'Rates', 'route' => 'masters.rates.index', 'icon' => 'tag', 'can' => 'rate.view', 'also' => 'masters.rates.*'],
            ['label' => 'Price lists', 'route' => 'masters.price-lists', 'icon' => 'tag', 'can' => 'price_list.view'],
            ['label' => 'Brands', 'route' => 'masters.brands', 'icon' => 'tag', 'can' => 'brand.view'],
            ['label' => 'Item groups', 'route' => 'masters.item-groups', 'icon' => 'layers', 'can' => 'item_group.view'],
            ['label' => 'Departments', 'route' => 'masters.departments', 'icon' => 'briefcase', 'can' => 'department.view'],
            ['label' => 'Designations', 'route' => 'masters.designations', 'icon' => 'users', 'can' => 'designation.view'],
            ['label' => 'Units of measure', 'route' => 'masters.units', 'icon' => 'scale', 'can' => 'unit.view'],
            ['label' => 'Payment methods', 'route' => 'masters.payment-methods', 'icon' => 'card', 'can' => 'payment_method.view'],
            ['label' => 'Geography', 'route' => 'masters.geography.states', 'icon' => 'map', 'can' => 'geography.view', 'also' => 'masters.geography.*'],
        ]],
        ['section' => 'Inventory', 'items' => [
            ['label' => 'Inventory dashboard', 'route' => 'inventory.dashboard', 'icon' => 'chart-bar', 'can' => 'stock.view'],
            ['label' => 'Stock on hand', 'route' => 'inventory.stock', 'icon' => 'cube', 'can' => 'stock.view'],
            ['label' => 'Stock ledger', 'route' => 'inventory.movements', 'icon' => 'book', 'can' => 'stock.view'],
            ['label' => 'Batches & expiry', 'route' => 'inventory.batches', 'icon' => 'clock', 'can' => 'stock.view'],
            ['label' => 'Stock entry', 'route' => 'inventory.entry', 'icon' => 'scale', 'can' => 'stock.create'],
            ['label' => 'Stock counts', 'route' => 'inventory.counts.index', 'icon' => 'check', 'can' => 'stock_count.view'],
            ['label' => 'Scan', 'route' => 'inventory.scan', 'icon' => 'hash', 'can' => 'stock.view'],
            ['label' => 'Labels', 'route' => 'inventory.labels', 'icon' => 'tag', 'can' => 'stock.view', 'also' => 'inventory.labels.*'],
        ]],
        ['section' => 'Procurement', 'items' => [
            ['label' => 'Purchase dashboard', 'route' => 'procurement.dashboard', 'icon' => 'chart-bar', 'can' => 'purchase_order.view'],
            ['label' => 'Requisitions', 'route' => 'procurement.requisitions.index', 'icon' => 'layers', 'can' => 'purchase_requisition.view', 'also' => 'procurement.requisitions.*'],
            ['label' => 'Supplier quotations', 'route' => 'procurement.rfqs.index', 'icon' => 'scale', 'can' => 'rfq.view', 'also' => 'procurement.rfqs.*'],
            ['label' => 'Purchase orders', 'route' => 'procurement.orders.index', 'icon' => 'folder', 'can' => 'purchase_order.view', 'also' => 'procurement.orders.*'],
            ['label' => 'Goods receipts', 'route' => 'procurement.grns.index', 'icon' => 'check', 'can' => 'grn.view', 'also' => 'procurement.grns.*'],
            ['label' => 'Purchase returns', 'route' => 'procurement.returns.index', 'icon' => 'arrow-trending-down', 'can' => 'purchase_return.view', 'also' => 'procurement.returns.*'],
            ['label' => 'Reorder suggestions', 'route' => 'procurement.reorder', 'icon' => 'funnel', 'can' => 'purchase_order.view'],
            ['label' => 'Vendor performance', 'route' => 'procurement.vendors', 'icon' => 'chart-bar', 'can' => 'purchase_order.view'],
        ]],
        ['section' => 'Accounts', 'items' => [
            ['label' => 'Vouchers', 'route' => 'accounts.vouchers.index', 'icon' => 'book', 'can' => 'vouchers.list', 'also' => 'accounts.vouchers.*'],
            ['label' => 'Outstanding', 'route' => 'accounts.outstanding.index', 'icon' => 'card', 'can' => 'outstanding.view', 'also' => 'accounts.outstanding.*'],
            ['label' => 'Trial balance', 'route' => 'reports.run', 'params' => ['key' => 'trial-balance'], 'icon' => 'scale', 'can' => ['books.view', 'report.view']],
            ['label' => 'Ledger statement', 'route' => 'reports.run', 'params' => ['key' => 'ledger-statement'], 'icon' => 'folder', 'can' => ['books.view', 'report.view']],
            ['label' => 'Day book', 'route' => 'reports.run', 'params' => ['key' => 'day-book'], 'icon' => 'calendar', 'can' => ['books.view', 'report.view']],
            ['label' => 'Books and controls', 'route' => 'accounts.controls', 'icon' => 'cog', 'can' => 'financial_year.view'],
            ['label' => 'Automatic posting', 'route' => 'accounts.posting', 'icon' => 'bolt', 'can' => 'posting_rule.view'],
        ]],
        ['section' => 'Finance', 'items' => [
            ['label' => 'Cost centres', 'route' => 'finance.cost-centers', 'icon' => 'folder', 'can' => 'cost_center.view'],
            ['label' => 'Budgets', 'route' => 'finance.budgets.index', 'icon' => 'book', 'can' => 'budget.view', 'also' => 'finance.budgets.*'],
            ['label' => 'Budget against actual', 'route' => 'finance.variance', 'icon' => 'scale', 'can' => 'budget.view'],
            ['label' => 'Profitability', 'route' => 'finance.profitability', 'icon' => 'card', 'can' => 'profitability.view'],
        ]],
        ['section' => 'Loss Intelligence', 'items' => [
            ['label' => 'Loss incidents', 'route' => 'loss.incidents.index', 'icon' => 'shield', 'can' => 'loss_incident.view', 'also' => 'loss.incidents.*'],
            ['label' => 'Leakage radar', 'route' => 'loss.radar', 'icon' => 'shield', 'can' => 'radar_finding.view'],
            ['label' => 'Verified savings', 'route' => 'loss.savings', 'icon' => 'card', 'can' => 'savings_measurement.view', 'also' => 'loss.savings.*'],
            ['label' => 'Corrective actions', 'route' => 'loss.actions.index', 'icon' => 'check', 'can' => 'corrective_action.view'],
            ['label' => 'Industries', 'route' => 'industries.index', 'icon' => 'building', 'can' => 'industry_template.view', 'also' => 'industries.*'],
        ]],
        ['section' => 'CRM', 'items' => [
            ['label' => 'Leads', 'route' => 'crm.leads.index', 'icon' => 'funnel', 'can' => 'lead.view', 'also' => 'crm.leads.*'],
            ['label' => 'Deals', 'route' => 'crm.deals.index', 'icon' => 'briefcase', 'can' => 'deal.view', 'also' => 'crm.deals.*'],
            ['label' => 'Follow-ups', 'route' => 'crm.followups.index', 'icon' => 'clock', 'can' => 'followup.view'],
            ['label' => 'Calendar', 'route' => 'crm.followups.calendar', 'icon' => 'calendar', 'can' => 'followup.view'],
            ['label' => 'My calls', 'route' => 'calls.mine', 'icon' => 'phone', 'can' => 'phone_call.create'],
            ['label' => 'Calls', 'route' => 'calls.index', 'icon' => 'phone', 'can' => 'phone_call.view', 'also' => 'calls.show'],
            ['label' => 'Call dashboard', 'route' => 'calls.dashboard', 'icon' => 'chart-bar', 'can' => 'phone_call.view'],
            ['label' => 'Call checklist', 'route' => 'calls.checklist', 'icon' => 'check', 'can' => 'call_check.view'],
            ['label' => 'Lead assignment', 'route' => 'crm.assignment', 'icon' => 'users', 'can' => 'lead.assign'],
            ['label' => 'Lead masters', 'route' => 'crm.masters.sources', 'icon' => 'layers', 'can' => 'crm_master.view', 'also' => 'crm.masters.*'],
            ['label' => 'Support tickets', 'route' => 'support.tickets.index', 'icon' => 'bell', 'can' => 'ticket.view', 'also' => 'support.tickets.*'],
            ['label' => 'Ticket categories', 'route' => 'support.categories', 'icon' => 'layers', 'can' => 'ticket_category.view'],
            ['label' => 'Customer portal', 'route' => 'portal-accounts.index', 'icon' => 'users', 'can' => 'portal_account.view', 'also' => 'portal-accounts.*'],
        ]],
        ['section' => 'Sales', 'items' => [
            ['label' => 'Quotations', 'route' => 'sales.quotations.index', 'icon' => 'book', 'can' => 'quotation.view', 'also' => 'sales.quotations.*'],
            ['label' => 'Sales orders', 'route' => 'sales.orders.index', 'icon' => 'folder', 'can' => 'sales_order.view', 'also' => 'sales.orders.*'],
            ['label' => 'Sales invoices', 'route' => 'sales.invoices.index', 'icon' => 'card', 'can' => 'sales_invoice.view', 'also' => 'sales.invoices.*'],
            ['label' => 'Tenders', 'route' => 'tenders.index', 'icon' => 'scale', 'can' => 'tender.view', 'also' => 'tenders.*'],
            ['label' => 'Installed base', 'route' => 'installed-base.machines.index', 'icon' => 'cube', 'can' => 'installed_machine.view', 'also' => 'installed-base.machines.*'],
            ['label' => 'Upgrade offers', 'route' => 'installed-base.offers.index', 'icon' => 'arrow-trending-up', 'can' => 'upgrade_offer.view', 'also' => 'installed-base.offers.*'],
            ['label' => 'Returns & credit notes', 'route' => 'sales.returns.index', 'icon' => 'scale', 'can' => 'sales_return.view', 'also' => 'sales.returns.*'],
            ['label' => 'My commission', 'route' => 'commission.mine', 'icon' => 'arrow-trending-up', 'can' => 'commission.view', 'also' => 'commission.plans*'],
            ['label' => 'Commission runs', 'route' => 'commission.runs.index', 'icon' => 'card', 'can' => ['commission.view', 'commission.view_all'], 'also' => 'commission.runs.*'],
        ]],
        ['section' => 'Deliveries', 'items' => [
            ['label' => 'Deliveries', 'route' => 'delivery.shipments.index', 'icon' => 'map', 'can' => 'shipment.view', 'also' => 'delivery.shipments.*'],
            ['label' => 'My deliveries', 'route' => 'delivery.mine', 'icon' => 'check', 'can' => 'shipment.deliver'],
            ['label' => 'Carriers', 'route' => 'delivery.carriers', 'icon' => 'building', 'can' => 'carrier.view'],
        ]],
        ['section' => 'My work', 'items' => [
            ['label' => 'Tasks', 'route' => 'workspace.tasks.index', 'icon' => 'check', 'can' => 'task.view', 'also' => 'workspace.tasks.*'],
            ['label' => 'SLA breaches', 'route' => 'workspace.sla.breaches', 'icon' => 'clock', 'can' => 'task.view'],
            ['label' => 'Documents', 'route' => 'documents.index', 'icon' => 'folder', 'can' => 'document.view'],
        ]],
        ['section' => 'Marketing', 'items' => [
            ['label' => 'Campaigns', 'route' => 'marketing.campaigns.index', 'icon' => 'funnel', 'can' => 'campaign.view', 'also' => 'marketing.campaigns.*'],
            ['label' => 'Message templates', 'route' => 'marketing.templates.index', 'icon' => 'book', 'can' => 'message_template.view', 'also' => 'marketing.templates.*'],
            ['label' => 'Workflows', 'route' => 'marketing.workflows.index', 'icon' => 'cog', 'can' => 'workflow.view', 'also' => 'marketing.workflows.*'],
            ['label' => 'Consent', 'route' => 'marketing.consent', 'icon' => 'shield', 'can' => 'consent.view'],
            ['label' => 'Channels', 'route' => 'marketing.channels', 'icon' => 'cog', 'can' => 'setting.view'],
            ['label' => 'Message log', 'route' => 'marketing.messages', 'icon' => 'clock', 'can' => 'communication.view'],
        ]],
        ['section' => 'Reports', 'items' => [
            ['label' => 'Reports', 'route' => 'reports.index', 'icon' => 'scale', 'can' => 'report.view', 'also' => 'reports.*'],
        ]],
        ['section' => 'Field sales', 'items' => [
            ['label' => 'My day', 'route' => 'field.today', 'icon' => 'map', 'can' => 'attendance.create'],
            ['label' => 'Route plans', 'route' => 'field.plans.index', 'icon' => 'map', 'can' => 'route_plan.view', 'also' => 'field.plans.*'],
            ['label' => 'Attendance', 'route' => 'field.attendance.index', 'icon' => 'check', 'can' => 'attendance.view'],
            ['label' => 'Geofence log', 'route' => 'field.violations.index', 'icon' => 'shield', 'can' => 'attendance.view'],
            ['label' => 'Sales teams', 'route' => 'field.teams.index', 'icon' => 'users', 'can' => 'sales_team.view', 'also' => 'field.teams.*'],
            ['label' => 'Territories', 'route' => 'field.territories.index', 'icon' => 'map', 'can' => 'territory.view', 'also' => 'field.territories.*'],
            ['label' => 'Targets', 'route' => 'field.targets.index', 'icon' => 'scale', 'can' => 'target.view', 'also' => 'field.targets.*'],
        ]],
        ['section' => 'HR & workforce', 'items' => [
            ['label' => 'HR dashboard', 'route' => 'hr.dashboard', 'icon' => 'chart-bar', 'can' => 'hr_dashboard.view'],
            ['label' => 'Employees', 'route' => 'hr.employees.index', 'icon' => 'users', 'can' => 'employee.view', 'also' => 'hr.employees.*'],
            ['label' => 'Org chart', 'route' => 'hr.org-chart', 'icon' => 'layers', 'can' => 'employee.view'],
            ['label' => 'My profile', 'route' => 'hr.me', 'icon' => 'home', 'can' => null],
            ['label' => 'My leave', 'route' => 'hr.my-leave', 'icon' => 'calendar', 'can' => null],
            ['label' => 'Leave requests', 'route' => 'hr.team-leave', 'icon' => 'check', 'can' => 'leave.view'],
            ['label' => 'Leave balances', 'route' => 'hr.leave-balances', 'icon' => 'scale', 'can' => 'leave.view'],
            ['label' => 'My attendance', 'route' => 'hr.my-attendance', 'icon' => 'clock', 'can' => null],
            ['label' => 'Team attendance', 'route' => 'hr.team-attendance', 'icon' => 'users', 'can' => 'staff_attendance.view'],
            ['label' => 'Attendance corrections', 'route' => 'hr.corrections', 'icon' => 'check', 'can' => 'staff_attendance.view'],
            ['label' => 'Leave types', 'route' => 'hr.leave-types', 'icon' => 'layers', 'can' => 'leave_type.view'],
            ['label' => 'Shifts', 'route' => 'hr.shifts', 'icon' => 'clock', 'can' => 'shift.view'],
            ['label' => 'Holidays', 'route' => 'hr.holidays', 'icon' => 'calendar', 'can' => 'holiday.view'],
            ['label' => 'Onboarding and exit', 'route' => 'hr.checklists', 'icon' => 'check', 'can' => null],
            ['label' => 'Onboarding and exit lists', 'route' => 'hr.checklist-items', 'icon' => 'layers', 'can' => 'checklist.view'],
            ['label' => 'Job openings', 'route' => 'hr.openings', 'icon' => 'briefcase', 'can' => 'recruitment.view', 'also' => 'hr.openings.*'],
            ['label' => 'Candidates', 'route' => 'hr.candidates', 'icon' => 'users', 'can' => 'recruitment.view', 'also' => 'hr.applications.*'],
            ['label' => 'My interviews', 'route' => 'hr.my-interviews', 'icon' => 'calendar', 'can' => null],
            ['label' => 'Review cycles', 'route' => 'hr.cycles', 'icon' => 'layers', 'can' => 'review_cycle.view'],
            ['label' => 'My performance', 'route' => 'hr.my-performance', 'icon' => 'chart-bar', 'can' => null],
            ['label' => 'Team performance', 'route' => 'hr.team-performance', 'icon' => 'scale', 'can' => 'performance.view'],
            ['label' => 'Training programs', 'route' => 'hr.programs', 'icon' => 'cube', 'can' => 'training.view', 'also' => 'hr.programs.*'],
            ['label' => 'My training', 'route' => 'hr.my-training', 'icon' => 'check', 'can' => null],
        ]],
        ['section' => 'Production', 'items' => [
            ['label' => 'Production dashboard', 'route' => 'production.dashboard', 'icon' => 'chart-bar', 'can' => 'production_order.view'],
            ['label' => 'Production orders', 'route' => 'production.orders.index', 'icon' => 'cog', 'can' => 'production_order.view', 'also' => 'production.orders.*'],
            ['label' => 'Bills of materials', 'route' => 'production.boms.index', 'icon' => 'layers', 'can' => 'bom.view', 'also' => 'production.boms.*'],
            ['label' => 'Job work', 'route' => 'job-work.index', 'icon' => 'briefcase', 'can' => 'job_work.view', 'also' => 'job-work.*'],
            ['label' => 'Material plan', 'route' => 'production.planning', 'icon' => 'funnel', 'can' => ['production_order.view', 'stock.view']],
        ]],
        ['section' => 'Quality', 'items' => [
            ['label' => 'Inspections', 'route' => 'quality.inspections.index', 'icon' => 'shield', 'can' => 'inspection.view', 'also' => 'quality.inspections.*'],
            ['label' => 'Non-conformances', 'route' => 'quality.ncrs.index', 'icon' => 'scale', 'can' => 'non_conformance.view', 'also' => 'quality.ncrs.*'],
            ['label' => 'Inspection plans', 'route' => 'quality.plans.index', 'icon' => 'layers', 'can' => 'inspection_plan.view', 'also' => 'quality.plans.*'],
        ]],
        ['section' => 'Maintenance', 'items' => [
            ['label' => 'Work orders', 'route' => 'maintenance.orders.index', 'icon' => 'clock', 'can' => 'maintenance_order.view', 'also' => 'maintenance.orders.*'],
            ['label' => 'Assets', 'route' => 'maintenance.assets.index', 'icon' => 'cog', 'can' => 'asset.view', 'also' => 'maintenance.assets.*'],
            ['label' => 'Preventive schedules', 'route' => 'maintenance.schedules.index', 'icon' => 'calendar', 'can' => 'maintenance_plan.view', 'also' => 'maintenance.schedules.*'],
        ]],
        ['section' => 'Coming soon', 'items' => [
            ['label' => 'Projects', 'route' => null, 'icon' => 'briefcase', 'can' => 'analytics.view', 'soon' => true],
        ]],
        ['section' => 'Administration', 'items' => [
            ['label' => 'Users', 'route' => 'admin.users.index', 'icon' => 'users', 'can' => 'user.view'],
            ['label' => 'Roles & permissions', 'route' => 'admin.roles', 'icon' => 'shield', 'can' => 'role.view'],
            ['label' => 'Company settings', 'route' => 'admin.settings', 'icon' => 'cog', 'can' => 'setting.view'],
            ['label' => 'Approval levels', 'route' => 'admin.approval-levels', 'icon' => 'layers', 'can' => 'setting.view'],
            ['label' => 'Number series', 'route' => 'admin.number-series', 'icon' => 'hash', 'can' => 'setting.view'],
            ['label' => 'SLA policies', 'route' => 'workspace.sla.policies', 'icon' => 'clock', 'can' => 'sla_policy.view'],
            ['label' => 'Integrations', 'route' => 'admin.integrations', 'icon' => 'funnel', 'can' => 'integration.view', 'also' => 'admin.integrations.*'],
            ['label' => 'System health', 'route' => 'admin.health', 'icon' => 'shield', 'can' => 'setting.view'],
            ['label' => 'Audit log', 'route' => 'admin.audit-log', 'icon' => 'clock', 'can' => 'audit_log.view'],
            ['label' => 'User activity', 'route' => 'admin.user-activity', 'icon' => 'users', 'can' => 'audit_log.view'],
        ]],
    ],
];
