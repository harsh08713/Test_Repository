// Checks, in a real browser, the things the Pest suite cannot see: that every page opens without a script error, and
// that the behaviour which depends on JavaScript actually works when a person uses it.
//
//   php artisan migrate:fresh --seed        (the checks sign in as the demo accounts and use the demo data)
//   php artisan serve --port=8731           (or any server; say where with BROWSER_CHECK_URL)
//   npm run test:browser                    (or: node tests/Browser/run.mjs calendar   to run the checks whose name matches)
//
// Needs Node 22+ and Chrome or Edge (BROWSER_BIN to choose one), and PHP 8.3+ for the list of pages: it uses PHP_BIN, then `php` on the PATH, then a portable PHP under ~/tools; it says so if none is new enough.
// The checks add a few records (a lost reason, some imported leads, today's attendance), so seed again afterwards.
//
// Each of these was added because a screen passed every server-side test and did not work:
//   - the import wizard's "Upload and check" did nothing (its action was called `upload`, which Livewire reserves);
//   - a success message was shown twice after a reload, and not at all after an in-place save;
//   - the calendar's month view headed its columns with made-up dates.

import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { Browser } from './driver.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const origin = (process.env.BROWSER_CHECK_URL ?? 'http://127.0.0.1:8731').replace(/\/$/, '');
const php = findPhp();
const only = process.argv[2]?.toLowerCase();
const js = String.raw;

// The project needs PHP 8.3 or newer; on a machine with XAMPP, the `php` on the PATH is often an older one and `artisan` stops with a platform error. Look for a suitable one: PHP_BIN, then `php`,
// then a portable PHP 8.x under the user's `tools` folder (the layout the README describes). Say plainly when none is found, instead of letting artisan fail with a cryptic message.
function findPhp() {
    const tools = process.env.USERPROFILE ? join(process.env.USERPROFILE, 'tools') : null;
    const portable = tools && existsSync(tools)
        ? readdirSync(tools).filter((d) => /^php-8\.\d+/.test(d)).sort().reverse().map((d) => join(tools, d, process.platform === 'win32' ? 'php.exe' : 'php')).filter((f) => existsSync(f))
        : [];
    const candidates = [process.env.PHP_BIN, 'php', ...portable].filter(Boolean);
    const tried = [];

    for (const candidate of candidates) {
        try {
            const id = Number(execFileSync(candidate, ['-r', 'echo PHP_VERSION_ID;'], { encoding: 'utf8' }).trim());

            if (id >= 80300) {
                return candidate;
            }

            tried.push(`${candidate} is PHP ${Math.floor(id / 10000)}.${Math.floor((id % 10000) / 100)}.${id % 100}`);
        } catch {
            tried.push(`${candidate} could not be run`);
        }
    }

    console.error([
        `The browser checks need PHP 8.3 or newer to list the application's pages, and none was found (${tried.join('; ') || 'nothing tried'}).`,
        'Put a PHP 8.3 first on the PATH, or set PHP_BIN to its full path, for example:',
        '  PowerShell:  $env:PHP_BIN = "C:\\Users\\you\\tools\\php-8.3.35\\php.exe"; npm run test:browser',
        '  Git Bash:    PHP_BIN=/c/Users/you/tools/php-8.3.35/php.exe npm run test:browser',
    ].join('\n'));
    process.exit(2);
}

// what an action has just said, as a person sees it (the calendar's own message line is not one of these)
const notices = js`[...document.querySelectorAll('[role=status]')].filter(e => e.offsetParent !== null && !e.hasAttribute('aria-live')).map(e => e.textContent.trim().replace(/\s+/g, ' '))`;
const mainText = js`document.querySelector('main').innerText.replace(/\s+/g, ' ')`;

class Skipped extends Error {}

const checks = {
    async 'every page opens without a script or HTTP error'({ page, expect }) {
        await page.signIn('admin@zenvanta.test');

        const routes = JSON.parse(execFileSync(php, ['artisan', 'route:list', '--json'], { cwd: root, encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }));
        const pages = [...new Set(routes
            .filter((r) => /^GET/.test(r.method) && !r.uri.includes('{') && r.uri !== '/' && !/^(livewire|up$|storage|_|imports\/|login$|logout$|api\/|manifest\.webmanifest$)/.test(r.uri) && !/lookup$/.test(r.uri))
            .map((r) => `/${r.uri}`))].sort();

        expect(pages.length > 40, `only ${pages.length} pages were found to open`);
        page.problems();

        for (const path of pages) {
            try {
                await page.goto(path, 200);
            } catch (error) {
                throw new Error(`${path} did not finish loading (${error.message})`);
            }

            const heading = await page.evaluate(js`document.querySelector('h1')?.textContent.trim() ?? ''`);
            const problems = page.problems();

            expect(heading !== '', `${path} shows no heading`);
            expect(problems.length === 0, `${path}: ${problems.join('; ')}`);
        }

        return `${pages.length} pages`;
    },

    async 'a success message is said once: after an in-place save, and after a reload'({ page, expect }) {
        await page.signIn('companyadmin@zenvanta.test');

        // in place: a master list saves without loading the page again
        await page.goto('/crm/masters/lost-reasons');
        await page.click('button[wire\\:click=create]');
        expect(await page.until(js`!!document.querySelector('#f-code')`), 'the add form did not open');

        const code = `BC${Date.now().toString(36).toUpperCase().slice(-6)}`;
        await page.fill('#f-code', code);
        await page.fill('#f-name', `Browser check ${code}`);
        await page.click('form[wire\\:submit=save] button[type=submit]');

        const inPlace = await page.until(`${notices}.length ? ${notices} : false`);
        expect(Array.isArray(inPlace) && inPlace.length === 1 && inPlace[0].startsWith('Added'), `after an in-place save the page said: ${JSON.stringify(inPlace)}`);

        // after a reload: moving a lead to another stage loads its page again
        await page.goto('/crm/leads');
        const lead = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=lead-] a')?.getAttribute('href')`);
        expect(Boolean(lead), 'there is no lead in the list to try (seed the demo data)');
        if (!lead) {
            return;
        }

        await page.goto(lead);
        expect(await page.click('button[wire\\:click^=moveTo]', 0), 'the lead has no stage button to press');

        const reloaded = await page.until(`${notices}.length ? ${notices} : false`);
        await page.until('false', 600);     // give a second copy the time to appear, if there is one
        const settled = await page.evaluate(notices);
        expect(Array.isArray(reloaded) && settled.length === 1 && settled[0].startsWith('The lead is now'), `after a reload the page said: ${JSON.stringify(settled)}`);
    },

    async 'the follow-up calendar draws, names its days properly, and moves a follow-up that is dragged'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        await page.goto('/crm/follow-ups/calendar', 300);

        const title = js`document.querySelector('.fc-toolbar-title')?.textContent.trim()`;
        const headings = js`[...document.querySelectorAll('.fc-col-header-cell')].map(c => c.textContent.trim())`;

        expect(await page.until(title), 'the calendar did not draw');

        // week: "Mon, 12 Oct" … day before month
        const week = await page.evaluate(headings);
        expect(week.length === 7 && week.every((h) => /^[A-Z][a-z]{2}, \d{1,2} [A-Z][a-z]{2}$/.test(h)), `the week's columns are headed ${JSON.stringify(week)}`);

        // month: "October 2026", and columns that are weekdays, not dates
        await page.click('.fc-dayGridMonth-button', 500);
        const month = await page.evaluate(title);
        const monthHeadings = await page.evaluate(headings);
        expect(/^[A-Z][a-z]+ \d{4}$/.test(month), `the month is titled "${month}"`);
        expect(JSON.stringify(monthHeadings) === JSON.stringify(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']), `the month's columns are headed ${JSON.stringify(monthHeadings)}`);

        // drag a planned follow-up to another day: the server moves it and says so
        const planned = '.fc-daygrid-event.fc-event-draggable';
        let found = await page.until(js`!!document.querySelector('.fc-daygrid-event.fc-event-draggable')`, 4000);
        if (!found) {
            await page.click('.fc-next-button', 600);
            found = await page.until(js`!!document.querySelector('.fc-daygrid-event.fc-event-draggable')`, 4000);
        }
        expect(Boolean(found), 'there is no planned follow-up on the calendar to drag (seed the demo data)');

        if (found) {
            const cell = await page.evaluate(js`(() => { const event = document.querySelector('.fc-daygrid-event.fc-event-draggable'); const cell = event.closest('td').getBoundingClientRect();
                const grid = document.querySelector('.fc-daygrid-body').getBoundingClientRect(); return { height: cell.height, roomBelow: cell.bottom + cell.height <= grid.bottom }; })()`);

            expect(await page.drag(planned, 0, cell.roomBelow ? cell.height : -cell.height), 'the follow-up could not be picked up');

            const said = await page.until(js`document.querySelector('[role=status][aria-live]')?.textContent.trim()`, 10000);
            expect(typeof said === 'string' && /^Moved to |must be in the future/.test(said), `after the drag the calendar said: ${JSON.stringify(said)}`);
        }

        // the list view is what a phone gets
        await page.click('.fc-listWeek-button', 500);
        expect(await page.until(js`!!document.querySelector('.fc-list-event, .fc-list-empty')`), 'the list view did not draw');
    },

    async 'the lead form warns about a duplicate, fills the address from the PIN code and finds items'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');
        await page.goto('/crm/leads/create');

        await page.fill('#l-mobile', '90000 00104', 0);
        const matches = await page.until(js`document.querySelectorAll('[wire\\:key=dups] li').length`);
        expect(matches >= 1, 'typing a mobile number that is already a lead showed no warning (seed the demo data)');
        expect(await page.evaluate(js`!!document.querySelector('input[wire\\:model="lead.acknowledge_duplicate"]')`), 'the warning does not ask whether this is a separate inquiry');

        await page.fill('#l-pin', '380001', 0);
        const place = await page.until(js`(() => { const chosen = ['#l-state', '#l-district', '#l-block'].map(s => document.querySelector(s).selectedOptions[0]?.textContent.trim() ?? '');
            return chosen.every(text => text !== '' && !/^(Select|Choose)/.test(text)) ? chosen.join(' / ') : false; })()`);
        expect(place === 'Gujarat / Ahmedabad / Daskroi', `PIN 380001 filled in: ${JSON.stringify(place)}`);

        await page.fill('#i0-search', 'steel', 0);
        expect(await page.until(js`document.querySelectorAll('#i0-search ~ ul button').length`) >= 1, 'searching the items of interest for "steel" offered nothing');
    },

    async 'a spreadsheet of leads with its own headings is uploaded, mapped, checked and imported'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        await page.goto('/crm/leads/import');
        await page.evaluate('window.confirm = () => true');

        // an upload left open by an earlier run is put aside first
        if (!(await page.evaluate(js`!!document.querySelector('#imp-file')`))) {
            (await page.click('button[wire\\:click=newImport]')) || (await page.click('button[wire\\:click=discard]'));
            expect(await page.until(js`!!document.querySelector('#imp-file')`), 'the upload form did not come back');
        }

        // two new leads, one whose number is already a lead in the demo data, one with no number
        const mobile = () => `9${String(Math.floor(Math.random() * 1e9)).padStart(9, '0')}`;
        const file = join(tmpdir(), `zenvanta-leads-${Date.now()}.csv`);
        writeFileSync(file, `Client,WhatsApp,Place,Temperature\r\nBrowser Check One,${mobile()},Ahmedabad,Hot\r\nBrowser Check Two,${mobile()},Surat,Warm\r\nKrishna Tools again,9000000104,Ahmedabad,Cold\r\nNo Number Traders,,Vadodara,Cold\r\n`);

        const branch = await page.evaluate(js`[...document.querySelector('#imp-branch').options].find(o => /Ahmedabad/.test(o.textContent))?.value`);
        await page.fill('#imp-branch', branch ?? '');

        // Wait for the upload itself to finish, not a fixed time: until it has, the button is disabled and a click on it does nothing.
        // (A fixed 2.5 s pause failed once the development server took ~0.9 s a request: the upload is three round-trips.)
        await page.evaluate(js`(() => { window.__uploaded = false; document.querySelector('#imp-file').addEventListener('livewire-upload-finish', () => { window.__uploaded = true; }); return true; })()`);
        expect(await page.choose('#imp-file', file, 300), 'the file input was not found');
        expect(await page.until(js`window.__uploaded && !document.querySelector('form[wire\\:submit=uploadAndCheck] button[type=submit]').disabled`, 20000), 'the upload did not finish');
        expect(await page.click('form[wire\\:submit=uploadAndCheck] button[type=submit]', 0), 'there is no "Upload and check" button');

        // none of these headings is one of ours: the file's own are offered for mapping
        const offered = await page.until(js`document.querySelectorAll('select[id^=map-]').length`, 20000);
        expect(offered === 4, `the upload was not taken, or its columns were not offered for mapping (${offered} offered) — ${await page.evaluate(mainText).then((t) => t.slice(0, 200))}`);

        await page.fill('#map-client', 'name');
        await page.fill('#map-whatsapp', 'mobile');
        await page.fill('#map-place', 'city');
        await page.click('form[wire\\:submit=applyMapping] button[type=submit]', 0);

        const counts = js`Object.fromEntries([...document.querySelectorAll('dl dt')].map(dt => [dt.textContent.trim(), Number(dt.nextElementSibling.textContent.trim())]))`;
        const checked = await page.until(`(() => { const c = ${counts}; return c['Rows read'] === 4 ? c : false; })()`, 20000);
        expect(checked && checked.New === 2 && checked['No change'] === 1 && checked.Rejected === 1, `the check found ${JSON.stringify(checked)}`);

        await page.evaluate('window.confirm = () => true');
        await page.click('button[wire\\:click=confirmImport]', 0);
        expect(await page.until(`${mainText}.includes('Import finished')`, 30000), 'the import did not finish');
    },

    async 'attendance is refused from too far away and accepted at the planned stop'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');
        await page.viewport(420, 900);
        await page.position(23.0306, 72.5714, 12);                      // 900 m north of the first stop of the demo plan
        await page.goto('/field/today');

        const text = await page.evaluate(mainText);
        if (/Marked at \d\d:\d\d/.test(text)) {
            throw new Skipped('attendance is already marked for today (seed the demo data again to check it)');
        }
        if (!(await page.evaluate(js`!!document.querySelector('button[x-on\\:click="mark()"]')`))) {
            throw new Skipped('the demo salesperson has no published plan for today (the demo data is seeded relative to the day it was seeded)');
        }

        const said = js`[...document.querySelectorAll('[role=alert],[role=status]')].filter(e => e.offsetParent !== null).map(e => e.textContent.trim().replace(/\s+/g, ' ')).join(' | ')`;

        await page.click('button[x-on\\:click="mark()"]', 0);
        const refused = await page.until(`${said}.includes('from the nearest stop') ? ${said} : false`, 15000);
        expect(typeof refused === 'string' && /9\d\d m from the nearest stop/.test(refused), `from 900 m away the page said: ${JSON.stringify(refused)}`);

        await page.position(23.0226, 72.5713, 10);
        await page.goto('/field/today');
        await page.click('button[x-on\\:click="mark()"]', 0);
        const accepted = await page.until(`${said}.includes('Attendance marked at') ? ${said} : false`, 15000);
        expect(typeof accepted === 'string', `at the stop the page said: ${JSON.stringify(await page.evaluate(said))}`);
    },

    async 'the integration screens show the webhook address, ask before replacing it, and open a delivery'({ page, expect }) {
        await page.signIn('companyadmin@zenvanta.test');
        await page.goto('/admin/integrations');

        // the demo's Just Dial connection is on and push-only: its address is on the page, read-only, and shaped as documented
        const address = await page.evaluate(js`document.querySelector('#url-justdial')?.value ?? ''`);
        expect(/\/api\/webhooks\/justdial\/[A-Za-z0-9]{40}$/.test(address), `the Just Dial webhook address was ${JSON.stringify(address)}`);
        expect((await page.evaluate(mainText)).includes('Unsigned (the address is the only secret)'), 'the screen did not say that pushes are unsigned');

        // replacing the address asks first, and "keep the old one" changes nothing
        await page.click('button[wire\\:click="askForNewAddress(\'justdial\')"]');
        expect(await page.until(js`!!document.querySelector('[role=alertdialog]')`), 'no confirmation was asked for before replacing the address');
        await page.click('button[wire\\:click=cancelNewAddress]');
        expect(await page.until(js`!document.querySelector('[role=alertdialog]')`), 'the confirmation did not close');
        expect(address === (await page.evaluate(js`document.querySelector('#url-justdial')?.value ?? ''`)), 'the address changed although the replacement was cancelled');

        // the log: a delivery's payload opens in a dialog, with the secret removed, and closes again
        await page.goto('/admin/integrations/leads');
        await page.click('button[wire\\:click^=inspect]', 0);
        expect(await page.until(js`!!document.querySelector('[role=dialog] pre')`), 'the delivery did not open');
        const payload = await page.evaluate(js`document.querySelector('[role=dialog] pre').innerText`);
        // whichever delivery is newest: a Just Dial or IndiaMART one from the demo data, or the website form's (made by the website check when it has run before)
        expect(payload.includes('"leadid"') || payload.includes('"UNIQUE_QUERY_ID"') || payload.includes('"submission_id"'), `the payload shown was ${payload.slice(0, 80)}`);
        await page.click('button[aria-label=Close]');
        expect(await page.until(js`!document.querySelector('[role=dialog]')`), 'the dialog did not close');
    },

    async 'a quotation is priced while it is typed, saved from a deal, and an approved one is sent from its page'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');

        // an approved deal (Patel Engineering Works) offers a quotation: the lines arrive priced from the rate master
        await page.goto('/crm/deals?q=Patel&stage=');
        const deal = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=deal-] a')?.getAttribute('href')`);
        if (!deal) {
            throw new Skipped('the demo deal is not there (seed the demo data again to check it)');
        }

        await page.goto(deal);
        const make = await page.evaluate(js`document.querySelector('a[href*="/sales/quotations/make/deal/"]')?.getAttribute('href')`);
        if (!make) {
            throw new Skipped('the demo deal cannot be quoted (it was changed since the demo data was made)');
        }

        await page.goto(make);
        expect(await page.until(js`${mainText}.includes('Rate from the master')`, 15000), 'the lines were not priced from the rate master when the form opened');

        // the place of supply and the address come next; the totals appear once they are there, and move as the quantity is typed
        const gujarat = await page.evaluate(js`[...document.querySelectorAll('#q-pos option')].find(o => o.textContent.includes('Gujarat'))?.value ?? ''`);
        expect(gujarat !== '', 'Gujarat is not among the places of supply');
        await page.fill('#q-pos', gujarat, 0);
        await page.fill('#q-line1', 'Plot 14, Naroda GIDC', 0);
        expect(await page.until(js`!!document.querySelector('[aria-labelledby=sec-totals]')`, 15000), 'no totals were shown once the place of supply and the address were filled in');
        const before = await page.evaluate(js`document.querySelector('[aria-labelledby=sec-totals] dl').innerText`);
        await page.fill('#r0-qty', '1234', 0);
        expect(await page.until(js`document.querySelector('[aria-labelledby=sec-totals] dl')?.innerText !== ${JSON.stringify(before)}`, 15000), 'the totals did not move when the quantity was typed');
        expect((await page.evaluate(mainText)).includes('CGST'), 'a supply within Gujarat did not show CGST');

        // changing the place of supply to another state switches the tax to IGST without a save
        const other = await page.evaluate(js`[...document.querySelectorAll('#q-pos option')].find(o => o.textContent.includes('Maharashtra'))?.value ?? ''`);
        await page.fill('#q-pos', other, 0);
        expect(await page.until(js`document.querySelector('[aria-labelledby=sec-totals] dl')?.innerText.includes('IGST') ?? false`, 15000), 'a supply to another state did not show IGST');
        await page.fill('#q-pos', gujarat, 0);
        expect(await page.until(js`!(document.querySelector('[aria-labelledby=sec-totals] dl')?.innerText.includes('IGST') ?? true)`, 15000), 'going back to Gujarat did not bring CGST and SGST back');

        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`/\/sales\/quotations\/\d+$/.test(location.pathname)`, 20000), 'saving did not lead to the quotation');
        const text = await page.evaluate(mainText);
        expect(text.includes('Draft') && text.includes('CGST') && text.includes('Rev 0'), 'the saved quotation did not show as a draft, Rev 0, with its tax');

        // an approved quotation (the demo's Rev 1 of the Patel quotation) is sent from its page: recorded as handed over
        await page.goto('/sales/quotations?approval=approved');
        const approved = await page.evaluate(js`[...document.querySelectorAll('tbody tr[wire\\:key^=quo-]')].find(r => r.textContent.includes('Rev 1') && r.textContent.includes('Draft'))?.querySelector('a')?.getAttribute('href')`);
        if (!approved) {
            throw new Skipped('no approved, unsent quotation in the demo data (seed it again to check sending)');
        }

        await page.goto(approved);
        await page.click('button[wire\\:click="openDialog(\'send\')"]', 0);
        expect(await page.until(js`!!document.querySelector('[role=dialog] #m-to')`), 'the send dialog did not open');
        await page.click('[role=dialog] input[value=manual]', 0);
        expect(await page.until(js`!document.querySelector('[role=dialog] #m-to')`), 'choosing "handed over" did not hide the e-mail fields');
        await page.click('form[wire\\:submit=sendQuotation] button[type=submit]', 0);
        const sent = await page.until(js`${notices}.length ? ${notices} : false`, 20000);
        expect(Array.isArray(sent) && sent.some((n) => n.includes('recorded as sent')), `after sending the page said: ${JSON.stringify(sent)}`);
        expect((await page.evaluate(mainText)).includes('Sent'), 'the quotation did not show as sent');
    },

    async 'a sales order is priced while it is typed and saved from a deal, and the approved order has its invoice'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');

        // an approved deal with no order yet (Kalupur Dies) offers a sales order
        await page.goto('/crm/deals?q=Kalupur&stage=');
        const deal = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=deal-] a')?.getAttribute('href')`);
        if (!deal) {
            throw new Skipped('the demo deal is not there (seed the demo data again to check it)');
        }

        await page.goto(deal);
        const make = await page.evaluate(js`document.querySelector('a[href*="/sales/orders/make/deal/"]')?.getAttribute('href')`);
        if (!make) {
            throw new Skipped('the demo deal has already been ordered (seed the demo data again to check it)');
        }

        // a deal whose customer is already linked opens the form; one for a prospect asks for the customer first, found by typing
        await page.goto(make);
        expect(await page.until(js`!!document.querySelector('#so-cust, #o-delivery')`, 15000), 'neither the customer search nor the order form was shown');
        if (await page.evaluate(js`!!document.querySelector('#so-cust')`)) {
            await page.fill('#so-cust', 'Ganesh', 0);
            expect(await page.until(js`document.querySelectorAll('#so-cust ~ ul button').length`, 15000) >= 1, 'searching the customers for "Ganesh" offered nothing');
            await page.click('#so-cust ~ ul button', 0);
        }
        expect(await page.until(js`!!document.querySelector('#o-delivery')`, 15000), 'the order form did not open once the customer was chosen');

        // the lines are priced from the rate master; the place of supply and the address complete it, and the totals move as the quantity is typed
        const gujarat = await page.evaluate(js`[...document.querySelectorAll('#o-pos option')].find(o => o.textContent.includes('Gujarat'))?.value ?? ''`);
        expect(gujarat !== '', 'Gujarat is not among the places of supply');
        await page.fill('#o-pos', gujarat, 0);
        await page.fill('#o-bill1', 'Plot 7, Naroda GIDC', 0);
        expect(await page.until(js`!!document.querySelector('[aria-labelledby=sec-totals]')`, 15000), 'no totals were shown once the place of supply and the address were filled in');
        const before = await page.evaluate(js`document.querySelector('[aria-labelledby=sec-totals] dl').innerText`);
        await page.fill('#r0-qty', '1234', 0);
        expect(await page.until(js`document.querySelector('[aria-labelledby=sec-totals] dl')?.innerText !== ${JSON.stringify(before)}`, 15000), 'the totals did not move when the quantity was typed');

        await page.fill('#o-po', 'GE/PO/BROWSER/1', 0);
        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`/\/sales\/orders\/\d+$/.test(location.pathname)`, 20000), 'saving did not lead to the order');
        const text = await page.evaluate(mainText);
        expect(text.includes('Credit check') && text.includes('GE/PO/BROWSER/1') && text.includes('CGST'), 'the saved order did not show its credit check, the customer’s order number and its tax');

        // the demo’s approved order has its invoice, and the invoice can be downloaded
        await page.goto('/sales/invoices');
        const invoice = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=inv-] a')?.getAttribute('href')`);
        if (!invoice) {
            throw new Skipped('the demo has no invoice (seed the demo data again to check it)');
        }

        await page.goto(invoice);
        expect(/\/sales\/invoices\/\d+\/pdf$/.test(await page.evaluate(js`document.querySelector('a[href$="/pdf"]')?.getAttribute('href') ?? ''`)), 'the invoice has no PDF link');
        expect((await page.evaluate(mainText)).includes('Issued'), 'the invoice did not show as issued');
    },

    async 'the executive dashboard draws its charts, filters without a reload, and the header search finds a screen'({ page, expect }) {
        await page.signIn('management@zenvanta.test');
        page.problems();

        await page.viewport(1600, 2900);
        await page.goto('/executive?range=last_12_months', 200);
        expect(await page.until(js`document.querySelectorAll('canvas').length >= 3`, 20000), 'the charts were not drawn (fewer than three canvases)');
        expect(await page.until(js`[...document.querySelectorAll('canvas')].every(c => c.width > 0 && c.height > 0)`, 10000), 'a chart has no size');
        const text = await page.evaluate(mainText);
        expect(text.includes('Total revenue') && text.includes('Industry performance overview') && text.includes('Profitability by brand'), 'the dashboard lacks a section');
        expect(text.includes('Demo data'), 'the demo-data badge is missing');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);

        await page.fill('#flt-range', 'this_month', 0);
        expect(await page.until(js`/This month|\d{2} \w{3} \d{4} – /.test(document.querySelector('main').innerText) && location.search.includes('range=this_month')`, 15000), 'changing the period did not update the dashboard and the address');

        await page.evaluate(js`window.scrollTo(0, 0)`);
        await page.fill('#global-search', 'brand prof', 0);
        expect(await page.until(js`!!document.querySelector('[role=listbox] a[href*="/analytics/brand-profitability"]')`, 15000), 'the header search did not offer the Brand profitability page');

        await page.until(js`new Promise(r => setTimeout(() => r(true), 1500))`, 5000);
        await page.screenshot(join(tmpdir(), 'executive-dashboard.png'));
    },

    async 'the HR screens open, the employee page switches tabs and its job panel, and the org chart shows the tree'({ page, expect }) {
        await page.signIn('hr@zenvanta.test');
        page.problems();

        await page.goto('/hr', 300);
        expect(await page.until(js`document.querySelectorAll('[data-testid=hr-cards] .card').length === 4`, 15000), 'the HR dashboard showed no cards');
        expect((await page.evaluate(mainText)).includes('Headcount'), 'no headcount on the HR dashboard');

        await page.goto('/hr/employees?q=bhavin', 300);
        expect(await page.until(js`!!document.querySelector('td a[href*="/hr/employees/"]')`, 15000), 'the employee list found nobody called Bhavin');
        await page.click('td a[href*="/hr/employees/"]', 800);
        expect(await page.until(js`/Direct reports/.test(document.querySelector('main').innerText)`, 15000), 'the employee page did not open');

        await page.click(String.raw`button[wire\:click="$set('tab', 'history')"]`, 800);
        expect(await page.until(js`/Joined/.test(document.querySelector('main').innerText) && /recorded by/.test(document.querySelector('main').innerText)`, 15000), 'the history tab showed nothing');

        await page.click(String.raw`button[wire\:click="openPanel('job')"]`, 800);
        expect(await page.until(js`!!document.querySelector('#j-dept')`, 15000), 'the change-job panel did not open');

        await page.goto('/hr/org-chart', 300);
        expect(await page.until(js`/Meera Management/.test(document.querySelector('main').innerText) && /Sandeep Sales Manager/.test(document.querySelector('main').innerText)`, 15000), 'the org chart lacks the tree');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'leave shows balances and counts the days as dates are typed, and attendance punches in and out'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');
        page.problems();

        await page.goto('/hr/leave', 300);
        expect(await page.until(js`document.querySelectorAll('[data-testid=leave-balances] .card').length >= 3`, 15000), 'the leave balances did not show');
        await page.click('button.btn-primary', 600);
        expect(await page.until(js`!!document.querySelector('#lv-type')`, 15000), 'the leave form did not open');
        const typeId = await page.evaluate(js`document.querySelector('#lv-type option:nth-child(2)').value`);
        await page.fill('#lv-type', typeId, 0);
        await page.fill('#lv-from', '2027-02-01', 0);
        await page.fill('#lv-to', '2027-02-06', 0);
        expect(await page.until(js`/working day/.test(document.querySelector('[data-testid=leave-preview]')?.innerText ?? '')`, 15000), 'the working days were not counted as the dates were typed');

        await page.goto('/hr/attendance', 300);
        expect(await page.until(js`!!document.querySelector('[data-testid=punch-card]')`, 15000), 'the punch card did not show');
        await page.click(String.raw`button[wire\:click="punchIn"]`, 900);
        expect(await page.until(js`/Working since/.test(document.querySelector('[data-testid=punch-card]').innerText)`, 15000), 'punching in did not show the person as working');
        await page.click(String.raw`button[wire\:click="punchOut"]`, 900);
        expect(await page.until(js`/Punched out/.test(document.querySelector('[data-testid=punch-card]').innerText)`, 15000), 'punching out did not show');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'a manager sees the waiting leave request with an Approve button, the team sheet and the corrections'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        page.problems();

        await page.goto('/hr/leave/requests', 300);
        expect(await page.until(js`/Bhavin BDE/.test(document.querySelector('main').innerText) && !!document.querySelector('button.btn-primary.btn-sm')`, 15000), 'the manager does not see the waiting request with an Approve button');
        await page.goto('/hr/attendance/team', 300);
        expect(await page.until(js`/Bhavin BDE/.test(document.querySelector('main').innerText) && document.querySelectorAll('tbody tr').length >= 3`, 15000), 'the team sheet showed nobody');
        await page.goto('/hr/attendance/corrections', 300);
        expect((await page.evaluate(mainText)).includes('Attendance corrections'), 'the corrections page did not open');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'recruitment shows the openings and an application with its interview and offer, and performance and training open for HR'({ page, expect }) {
        await page.signIn('hr@zenvanta.test');
        page.problems();

        await page.goto('/hr/recruitment/openings', 300);
        expect(await page.until(js`/Business Development Executive/.test(document.querySelector('main').innerText)`, 15000), 'the openings list did not show the sample opening');
        await page.click('td a[href*="/hr/recruitment/openings/"]', 800);
        expect(await page.until(js`/Applicants \(5\)/.test(document.querySelector('main').innerText)`, 15000), 'the opening did not list its five applicants');

        await page.click('td a[href*="/hr/recruitment/applications/"]', 800);
        expect(await page.until(js`/Interviews/.test(document.querySelector('main').innerText) && /History/.test(document.querySelector('main').innerText)`, 15000), 'the application page did not open');
        expect((await page.evaluate(mainText)).includes('Offer') && (await page.evaluate(mainText)).includes('Recommend') === false, 'the first application should be the one with the offer');
        await page.click(String.raw`button[wire\:click="openPanel('answer')"]`, 800);
        expect(await page.until(js`!!document.querySelector('#an-what') && !!document.querySelector('#an-on')`, 15000), 'the record-the-answer panel did not open');

        await page.goto('/hr/performance/cycles', 300);
        expect(await page.until(js`/Annual review/.test(document.querySelector('main').innerText)`, 15000), 'the review cycle did not show');
        await page.goto('/hr/training/programs', 300);
        expect(await page.until(js`/Product knowledge/.test(document.querySelector('main').innerText) && /Negotiation skills/.test(document.querySelector('main').innerText)`, 15000), 'the training programs did not show');
        await page.click('td a[href*="/hr/training/programs/"]', 800);
        expect(await page.until(js`/Enrolled \(/.test(document.querySelector('main').innerText)`, 15000), 'the program page did not show its enrolments');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'a person sees their goals and the weighted score, and their training; a manager sees the team reviews'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');
        page.problems();

        await page.goto('/hr/performance', 300);
        expect(await page.until(js`/Win 12 new industrial accounts/.test(document.querySelector('main').innerText)`, 15000), 'the goals did not show');
        expect(await page.until(js`document.querySelector('[data-testid=goal-score]')?.innerText.trim() === '78.0%'`, 15000), 'the weighted score is not 78.0% (60 x 70 + 40 x 90 over 100)');
        await page.goto('/hr/training', 300);
        expect(await page.until(js`/Product knowledge/.test(document.querySelector('main').innerText) && /Completed/.test(document.querySelector('main').innerText)`, 15000), 'my training did not show the completed program');
        await page.goto('/hr/recruitment/interviews', 300);
        expect((await page.evaluate(mainText)).includes('My interviews'), 'my interviews did not open');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'a manager sees the team performance and the interview to take, and can open a person'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        page.problems();

        await page.goto('/hr/performance/team', 300);
        expect(await page.until(js`/Bhavin BDE/.test(document.querySelector('main').innerText)`, 15000), 'the team performance did not list Bhavin');
        await page.click('tbody tr button', 800);
        expect(await page.until(js`/Goals of /.test(document.querySelector('main').innerText)`, 15000), 'opening a person did not show their goals');
        await page.goto('/hr/recruitment/interviews', 300);
        expect(await page.until(js`/Manav Trivedi/.test(document.querySelector('main').innerText)`, 15000), 'the interview to take was not listed');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'the dashboard keeps results apart from forecasts, every report opens, and a filtered report is exported and downloaded'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');

        await page.goto('/dashboard');
        expect(await page.until(js`!!document.querySelector('[data-kpi=sales]')`, 15000), 'the dashboard showed no approved-sales figure');
        const text = await page.evaluate(mainText);
        expect(text.includes('Actual') && text.includes('Forecast') && text.includes('Leads by stage') && text.includes('Branch performance'), 'the dashboard did not label actual and forecast figures, or lacks a section');
        expect(text.includes('Campaign attribution'), 'the dashboard has no campaign attribution section');

        const before = await page.evaluate(js`document.querySelector('#d-period + *, #d-period')?.value ?? ''`);
        await page.fill('#d-period', 'year', 0);
        expect(await page.until(js`/This year/.test(document.querySelector('main').innerText)`, 15000), `choosing "This year" (from "${before}") did not redraw the dashboard`);

        // every report the manager may run opens without a script or HTTP error, and shows its rows or says there are none
        await page.goto('/reports');
        const links = await page.evaluate(js`[...document.querySelectorAll('a[href*="/reports/"]')].map(a => a.getAttribute('href')).filter(h => !/exports$/.test(h))`);
        expect(Array.isArray(links) && links.length >= 12, `only ${links?.length} reports were offered to the manager`);
        page.problems();

        for (const link of links) {
            await page.goto(link, 200);
            const problems = page.problems();
            const heading = await page.evaluate(js`document.querySelector('h1')?.textContent.trim() ?? ''`);

            expect(heading !== '' && problems.length === 0, `${link}: ${heading || 'no heading'} ${problems.join('; ')}`);
        }

        // a filtered report: narrowing to a stage changes the rows, then it is exported and the file downloads
        await page.goto('/reports/lead-register?from=&to=');
        expect(await page.until(js`document.querySelectorAll('tbody tr[wire\\:key^=row-]').length > 0`, 15000), 'the lead register showed no rows');
        const all = await page.evaluate(js`document.querySelectorAll('tbody tr[wire\\:key^=row-]').length`);
        await page.fill('#f-choice', 'won', 0);
        expect(await page.until(js`document.querySelectorAll('tbody tr[wire\\:key^=row-]').length !== ${all}`, 15000), 'choosing the stage "Won" did not change the rows');

        await page.fill('#f-choice', '', 0);
        expect(await page.until(js`document.querySelectorAll('tbody tr[wire\\:key^=row-]').length === ${all}`, 15000), 'clearing the stage did not bring the rows back');
        await page.click('button[wire\\:click="requestExport(\'xlsx\')"]', 0);
        expect(await page.until(js`/\/reports\/exports$/.test(location.pathname)`, 20000), 'asking for an export did not lead to “My exports”');
        expect(await page.until(js`!!document.querySelector('a[href*="/download"]')`, 30000), 'the export did not become ready with a download link');

        const download = await page.evaluate(js`(async () => { const r = await fetch(document.querySelector('a[href*="/download"]').href, { credentials: 'same-origin' });
            return { status: r.status, type: r.headers.get('content-type') ?? '', size: (await r.arrayBuffer()).byteLength }; })()`);
        expect(download.status === 200 && /spreadsheetml/.test(download.type) && download.size > 1000, `the download answered ${JSON.stringify(download)}`);
    },

    async 'a task is made, appears on the board and the calendar, is finished, and the customer page opens from a deal'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');

        await page.goto('/tasks/create');
        const title = `Browser check task ${Date.now().toString(36)}`;
        await page.fill('#t-title', title, 0);
        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`/\/tasks\/\d+$/.test(location.pathname)`, 20000), 'saving the task did not lead to its page');
        expect((await page.evaluate(mainText)).includes(title), 'the task page did not show the title');

        await page.goto('/tasks?view=board');
        expect(await page.until(js`document.querySelector('main').innerText.includes(${JSON.stringify(title)})`, 15000), 'the new task is not on the board');
        expect((await page.evaluate(mainText)).includes('In progress'), 'the board has no “In progress” column');

        await page.goto('/tasks?view=calendar');
        expect(await page.until(js`document.querySelectorAll('main .grid-cols-7').length >= 2`, 15000), 'the calendar did not draw its month');

        // finish it from its page
        await page.goto('/tasks?show=mine');
        const open = await page.evaluate(js`[...document.querySelectorAll('tbody a')].find(a => a.textContent.trim() === ${JSON.stringify(title)})?.getAttribute('href') ?? ''`);
        expect(open !== '', 'the new task is not in the list');
        await page.goto(open);
        await page.click('button[wire\\:click="openDialog(\'finish\')"]', 0);
        expect(await page.until(js`!!document.querySelector('[role=dialog] #d-note')`, 15000), 'the “done” box did not open');
        await page.fill('#d-note', 'Checked in a browser', 0);
        await page.click('[role=dialog] button[type=submit]', 0);
        expect(await page.until(js`/Task done\./.test(document.querySelector('main').innerText) && /Checked in a browser/.test(document.querySelector('main').innerText)`, 20000), 'the task was not shown as done with its note');

        // Customer 360 is one click from a deal whose customer is linked
        await page.goto('/crm/deals?q=Naroda&stage=');
        const deal = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=deal-] a')?.getAttribute('href')`);
        if (!deal) {
            throw new Skipped('the demo deal is not there (seed the demo data again to check it)');
        }

        await page.goto(deal);
        const profile = await page.evaluate(js`[...document.querySelectorAll('a')].find(a => a.textContent.trim() === 'Customer 360')?.getAttribute('href') ?? ''`);
        expect(profile !== '', 'the deal page has no link to the customer’s page');
        await page.goto(profile);
        const text = await page.evaluate(mainText);
        expect(text.includes('Credit terms') && text.includes('Contacts') && text.includes('Not built yet') && text.includes('Sales orders'), 'the customer page lacks a section');
    },

    async 'the marketing screens open, show the demo campaign, template, workflow and opt-out'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');

        await page.goto('/marketing/campaigns');
        const campaign = await page.evaluate(js`[...document.querySelectorAll('tbody a')].find(a => a.textContent.includes('Autumn fasteners offer'))?.getAttribute('href') ?? ''`);
        if (campaign === '') {
            throw new Skipped('the demo campaign is not there (seed the demo data again to check it)');
        }

        await page.goto(campaign);
        const text = await page.evaluate(mainText);
        expect(text.includes('Autumn fasteners offer') && /Running/.test(text) && text.includes("People in it"), 'the campaign page lacks its name, state or members');

        await page.goto('/marketing/templates');
        expect((await page.evaluate(mainText)).includes('Autumn offer'), 'the templates list does not show the demo template');

        await page.goto('/marketing/workflows');
        const flow = await page.evaluate(js`[...document.querySelectorAll('tbody a')].find(a => a.textContent.includes('Call every new lead'))?.getAttribute('href') ?? ''`);
        expect(flow !== '', 'the workflows list does not show the demo workflow');
        await page.goto(flow);
        expect(await page.until(js`/Create a task|create a task/.test(document.querySelector('main').innerText)`, 15000), 'the workflow page does not describe its action');

        await page.goto('/marketing/consent');
        const consent = await page.evaluate(mainText);
        expect(consent.includes('kalupur-dies.example') || consent.includes('Opted out'), 'the consent list does not show the demo opt-out');
    },
    async 'production: an operator issues material and reports output on the demo order'({ page, expect }) {
        await page.signIn('operator@zenvanta.test');

        await page.goto('/production/orders');
        const order = await page.evaluate(js`[...document.querySelectorAll('tbody tr[wire\\:key^=mo-]')].find(r => /In progress/.test(r.textContent))?.querySelector('a')?.getAttribute('href') ?? ''`);
        if (order === '') {
            throw new Skipped('the demo production order is not there (seed the demo data again to check it)');
        }

        await page.goto(order);
        const text = await page.evaluate(mainText);
        expect(text.includes('Issue material') && text.includes('Report output') && text.includes('Material cost per good unit'), 'the order page lacks its forms or figures');

        // issuing: choosing a component is a live update, the quantity is sent with the form
        const component = await page.evaluate(js`[...document.querySelectorAll('#is-comp option')].find(o => o.value)?.value ?? ''`);
        await page.fill('#is-qty', '1', 0);          // typed first: choosing the component is a live update, and its answer would otherwise wipe a quantity typed meanwhile
        await page.fill('#is-comp', component, 0);
        expect(await page.until(js`!document.querySelector('form[wire\\:submit=issueMaterial] button[type=submit]').disabled`, 15000), 'the Issue button stayed disabled after choosing the component');
        await page.click('form[wire\\:submit=issueMaterial] button[type=submit]', 0);
        const issued = await page.until(`${notices}.length ? ${notices} : false`, 15000);
        const shown = await page.evaluate(js`[...document.querySelectorAll('.error,[role=alert],[role=status]')].map(e => e.textContent.trim().replace(/\s+/g, ' '))`);
        expect(Array.isArray(issued) && issued.some((n) => n.startsWith('Material issued')), `after issuing material the page said: ${JSON.stringify(issued)} / ${JSON.stringify(shown)} / component=${component}`);

        // asking for more than the order allows is refused in the form, without a notice of success
        await page.fill('#is-qty', '99999', 0);
        await page.click('form[wire\\:submit=issueMaterial] button[type=submit]', 0);
        expect(await page.until(js`!!document.querySelector('form[wire\\:submit=issueMaterial] .error')`, 15000), 'an issue far beyond the allowance was not refused in the form');

        // reporting output
        await page.fill('#out-good', '5', 0);
        await page.click('form[wire\\:submit=reportOutput] button[type=submit]', 0);
        const reported = await page.until(js`${notices}.some(n => n.startsWith('Output recorded'))`, 15000);
        expect(reported, 'after reporting output the page did not say it was recorded');

    },
    async 'production: the planner sees the demo bill with its raw materials, and the new-order form offers it'({ page, expect }) {
        await page.signIn('production@zenvanta.test');
        await page.goto('/production/boms');
        const bom = await page.evaluate(js`[...document.querySelectorAll('tbody a')].find(a => a.textContent.includes('BOM-BOLT-01'))?.getAttribute('href') ?? ''`);
        expect(bom !== '', 'the bills list does not show the demo bill');
        await page.goto(bom);
        expect((await page.evaluate(mainText)).includes('Down to raw materials'), 'the bill page does not show its raw materials');
        await page.goto('/production/orders/create');
        expect(await page.until(js`!!document.querySelector('#mo-bom option[value]:not([value=""])')`), 'the new-order form offers no approved bill');
    },
    async 'quality: an inspector fills in the open demo inspection and completes it'({ page, expect }) {
        await page.signIn('inspector@zenvanta.test');

        await page.goto('/quality/inspections');
        const open = await page.evaluate(js`[...document.querySelectorAll('tbody tr[wire\\:key^=qi-]')].find(r => /In progress/.test(r.textContent))?.querySelector('a')?.getAttribute('href') ?? ''`);
        if (open === '') {
            throw new Skipped('the demo inspection in progress is not there (seed the demo data again to check it)');
        }

        await page.goto(open);
        expect((await page.evaluate(mainText)).includes('Complete the inspection'), 'the inspection page has no way to complete it');

        const ids = await page.evaluate(js`[...document.querySelectorAll('input[id^=ir][id$=-v]')].map(e => e.id)`);
        const checkId = await page.evaluate(js`document.querySelector('select[id^=ir][id$=-c]')?.id ?? ''`);
        expect(ids.length === 2 && checkId !== '', `the inspection page offers ${JSON.stringify(ids)} and ${checkId} to fill in`);
        await page.fill('#' + ids[0], '50.0', 0);
        await page.fill('#' + ids[1], '16.8', 0);
        await page.fill('#' + checkId, 'pass', 0);
        await page.click('button[wire\\:click=completeInspection]', 0);

        const done = await page.until(js`${notices}.some(n => n.startsWith('Inspection completed'))`, 15000);
        expect(done, `after completing the inspection the page said: ${JSON.stringify(await page.evaluate(notices))}`);
        expect((await page.evaluate(mainText)).includes('Accepted'), 'the inspection does not show as accepted');
    },
    async 'quality: the manager decides the failed demo report, and the lists open'({ page, expect }) {
        await page.signIn('quality@zenvanta.test');

        await page.goto('/quality/non-conformances');
        const report = await page.evaluate(js`[...document.querySelectorAll('tbody tr[wire\\:key^=ncr-]')].find(r => /Open/.test(r.textContent))?.querySelector('a')?.getAttribute('href') ?? ''`);
        if (report === '') {
            throw new Skipped('the demo non-conformance report is not there (seed the demo data again to check it)');
        }

        await page.goto(report);
        await page.fill('#nd-disp', 'rework', 0);
        await page.fill('#nd-note', 'Replace the crushed cartons and re-pack', 0);
        await page.click('form[wire\\:submit=decide] button[type=submit]', 0);
        const decided = await page.until(js`${notices}.some(n => n.startsWith('The decision is recorded'))`, 15000);
        expect(decided, `after recording the decision the page said: ${JSON.stringify(await page.evaluate(notices))}`);

        await page.goto('/quality/plans');
        expect((await page.evaluate(mainText)).includes('QP-BOLT-FINAL'), 'the plans list does not show the demo plan');
    },
    async 'maintenance: a technician ticks the tasks, logs hours and completes the breakdown assigned to them'({ page, expect }) {
        await page.signIn('technician@zenvanta.test');

        await page.goto('/maintenance/orders');
        const order = await page.evaluate(js`[...document.querySelectorAll('tbody tr[wire\\:key^=wo-]')].find(r => /Press not building pressure/.test(r.textContent))?.querySelector('a')?.getAttribute('href') ?? ''`);
        if (order === '') {
            throw new Skipped('the demo breakdown is not there (seed the demo data again to check it)');
        }

        await page.goto(order);
        const tasks = await page.evaluate(js`document.querySelectorAll('button[wire\\:click^=tickTask]').length`);
        expect(tasks === 2, `the work order shows ${tasks} tasks to tick, not 2`);

        for (let left = tasks; left > 0; left--) {
            await page.click('button[wire\\:click^=tickTask]', 0);
            expect(await page.until(js`document.querySelectorAll('button[wire\\:click^=tickTask]').length === ${left - 1}`, 15000), 'a task was not ticked');
        }

        await page.fill('#lh-hours', '2', 0);
        expect(await page.until(js`!document.querySelector('form[wire\\:submit=logWork] button[type=submit]').disabled`, 15000), 'the Log button stayed disabled');
        await page.click('form[wire\\:submit=logWork] button[type=submit]', 0);
        expect(await page.until(js`${notices}.some(n => n.startsWith('Hours logged'))`, 15000), 'after logging hours the page did not say so');

        await page.click('button[wire\\:click="openDialog(\'complete\')"]', 0);
        expect(await page.until(js`!!document.querySelector('[role=dialog] #d-note')`), 'the completion dialog did not open');
        await page.fill('#d-note', 'Relief valve cleaned and reset; pressure back to normal', 0);
        await page.click('form[wire\\:submit=finishDialog] button[type=submit]', 0);
        const done = await page.until(js`${notices}.some(n => n.startsWith('The work order is completed'))`, 15000);
        expect(done, `after completing the work order the page said: ${JSON.stringify(await page.evaluate(notices))}`);
        expect((await page.evaluate(mainText)).includes('Completed'), 'the work order does not show as completed');
    },
    async 'maintenance: the manager sees the asset with its figures, the schedule, and the report form'({ page, expect }) {
        await page.signIn('maintenance@zenvanta.test');

        await page.goto('/maintenance/assets');
        const asset = await page.evaluate(js`[...document.querySelectorAll('tbody tr[wire\\:key^=as-]')].find(r => /PRESS-01/.test(r.textContent))?.querySelector('a')?.getAttribute('href') ?? ''`);
        if (asset === '') {
            throw new Skipped('the demo asset is not there (seed the demo data again to check it)');
        }

        await page.goto(asset);
        const text = await page.evaluate(mainText);
        expect(text.includes('Mean time to repair') && text.includes('PM-PRESS-01') && text.includes('Report a breakdown'), 'the asset page lacks its figures, schedule or report button');

        await page.goto('/maintenance/schedules');
        expect((await page.evaluate(mainText)).includes('Grease and inspect the hydraulics'), 'the schedules list does not show the demo schedule');

        await page.goto('/maintenance/orders/create');
        expect(await page.until(js`!!document.querySelector('#wf-asset option[value]:not([value=""])')`), 'the report form offers no asset');
    },
    async 'loss: the radar lists findings with their evidence, and the savings ledger opens for the manager and for Finance'({ page, expect }) {
        await page.signIn('quality@zenvanta.test');

        await page.goto('/losses/radar');
        const radar = await page.evaluate(mainText);
        expect(radar.includes('Leakage radar') && radar.includes('estimates and proposals'), 'the radar page did not open');

        await page.goto('/losses/savings');
        const savings = await page.evaluate(mainText);
        expect(savings.includes('Verified savings') && savings.includes('Waiting for Finance'), 'the savings page lacks its heading or tabs');

        await page.signIn('finance@zenvanta.test');
        await page.goto('/losses/savings?show=awaiting');
        expect((await page.evaluate(mainText)).includes('To measure'), 'Finance cannot open the savings ledger');
    },
    async 'an inquiry finds its customer and item, converts to a deal, and the deal moves and is lost from its page'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');

        // the inquiry form: the customer and the item are found by typing, and the lines are added up as they are typed
        await page.goto('/crm/leads/create-inquiry');
        await page.fill('#c-search', 'Ganesh', 0);
        expect(await page.until(js`document.querySelectorAll('#c-search ~ ul button').length`) >= 1, 'searching the customers for "Ganesh" offered nothing (seed the demo data)');
        await page.click('#c-search ~ ul button', 0);
        expect(await page.until(js`!!document.querySelector('button[wire\\:click=clearCustomer]')`), 'the customer was not chosen');

        await page.fill('#r0-search', 'bolt', 0);
        expect(await page.until(js`document.querySelectorAll('#r0-search ~ ul button').length`) >= 1, 'searching the items for "bolt" offered nothing');
        await page.click('#r0-search ~ ul button', 0);
        await page.fill('#r0-qty', '10', 0);
        await page.fill('#r0-rate', '125.50', 0);
        expect(await page.until(`${mainText}.includes('1,255.00')`), 'the lines were not added up while typing');

        // converting the demo's approved, qualified inquiry (Shree Ganesh Engineering): every one of its lines comes across, priced
        await page.goto('/crm/leads?q=Shree+Ganesh+Engineering&stage=qualified');
        const lead = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=lead-] a')?.getAttribute('href')`);
        if (!lead) {
            throw new Skipped('the demo inquiry is not there (seed the demo data again to check it)');
        }

        await page.goto(lead);
        const convert = await page.evaluate(js`document.querySelector('a[href*="/crm/deals/convert/"]')?.getAttribute('href')`);
        if (!convert) {
            throw new Skipped('the demo inquiry has already been converted (seed the demo data again to check it)');
        }

        await page.goto(convert);
        const rates = await page.evaluate(js`[...document.querySelectorAll('input[id$=-rate]')].map(i => i.value)`);
        expect(rates.length === 2 && rates.every((r) => r !== ''), `the conversion form carried across ${JSON.stringify(rates)} for the inquiry's two priced lines`);
        expect((await page.evaluate(mainText)).includes('From lead'), 'the lines of the lead are not marked as coming from it');
        await page.click('form[wire\\:submit=save] button[type=submit]', 0);

        expect(await page.until(js`/\/crm\/deals\/\d+$/.test(location.pathname)`, 15000), 'converting did not lead to the deal');
        expect((await page.evaluate(js`document.querySelector('h1').textContent`)).includes('Shree Ganesh Engineering'), 'the deal is not for the inquiry’s customer');

        // moving it between stages loads the page again with one notice (the page already says it was made: wait for the new one)
        expect(await page.click('button[wire\\:click^=moveToStage]', 0), 'the deal has no stage button to press');
        const moved = await page.until(js`${notices}.some(n => n.startsWith('The deal is now in'))`, 15000);
        await page.until('false', 600);
        const settled = await page.evaluate(notices);
        expect(moved && settled.length === 1, `after moving the deal the page said: ${JSON.stringify(settled)}`);

        // losing it asks for a reason in a dialog, and says so when it is done
        await page.click('button[wire\\:click="openDialog(\'lost\')"]', 0);
        expect(await page.until(js`!!document.querySelector('[role=dialog] #x-reason')`), 'the lost dialog did not open');
        await page.click('form[wire\\:submit=markLost] button[type=submit]', 0);
        expect(await page.until(js`!!document.querySelector('[role=dialog] .error')`), 'a lost deal was accepted without a reason');
        await page.fill('#x-reason', await page.evaluate(js`[...document.querySelectorAll('#x-reason option')].find(o => o.value)?.value ?? ''`), 0);
        await page.click('form[wire\\:submit=markLost] button[type=submit]', 0);

        const lost = await page.until(`${notices}.length ? ${notices} : false`, 15000);
        expect(Array.isArray(lost) && lost.some((n) => n.startsWith('The deal is marked as lost')), `after losing the deal the page said: ${JSON.stringify(lost)}`);
    },
    async 'installable app: a worker takes control and keeps only build files and icons, the offline page and bar appear when the network is cut, and install / update are offered'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        await page.goto('/crm/leads', 800);

        // the manifest the page links, and the icons it names, are real and as big as they say
        const manifest = JSON.parse(await page.evaluate(js`fetch(document.querySelector('link[rel=manifest]').href).then((r) => r.text())`));
        expect(manifest.display === 'standalone' && manifest.icons.length >= 3 && manifest.shortcuts.length > 0, `the manifest is not what an installable app needs: ${JSON.stringify(manifest).slice(0, 160)}`);
        for (const icon of manifest.icons) {
            const size = await page.evaluate(js`new Promise((done) => { const i = new Image(); i.onload = () => done(i.naturalWidth + 'x' + i.naturalHeight); i.onerror = () => done('missing'); i.src = ${JSON.stringify(icon.src)}; })`);
            expect(size === icon.sizes, `${icon.src} is ${size}, the manifest says ${icon.sizes}`);
        }

        // a worker registers, activates and takes control of the page
        expect(await page.until(js`navigator.serviceWorker.ready.then(() => !!navigator.serviceWorker.controller)`, 20000), 'no service worker took control of the page');

        // …and after real use the only things it has put away are build files, icons and the offline page — never a page of the application
        for (const path of ['/crm/follow-ups', '/dashboard', '/crm/leads']) {
            await page.goto(path, 500);
        }
        const stored = JSON.parse(await page.evaluate(js`(async () => { const found = []; for (const name of await caches.keys()) { for (const request of await (await caches.open(name)).keys()) { found.push(new URL(request.url).pathname); } } return JSON.stringify(found); })()`));
        const strays = stored.filter((p) => !/^\/(build\/assets|icons)\//.test(p) && p !== '/offline.html');
        expect(stored.includes('/offline.html'), `the offline page was not put away: ${JSON.stringify(stored)}`);
        expect(stored.some((p) => p.startsWith('/build/assets/')), `no build file was put away: ${JSON.stringify(stored)}`);
        expect(strays.length === 0, `the worker stored something it must never keep: ${strays.join(', ')}`);

        // the network goes: a bar says so, and opening a page shows the offline page instead of the browser's error
        try {
            await page.goto('/crm/leads', 400);
            await page.offline(true);
            expect(await page.until(js`[...document.querySelectorAll('[data-pwa=offline]')].some((e) => e.offsetParent !== null)`, 8000), 'the "You are offline" bar did not appear when the network was cut');

            await page.goto('/crm/follow-ups', 400);
            const title = await page.evaluate(js`document.title`);
            const body = await page.evaluate(js`document.body.innerText.replace(/\s+/g, ' ')`);
            expect(title.startsWith('You are offline') && body.includes('Try again'), `opening a page offline showed "${title}": ${body.slice(0, 120)}`);

            // …and when it comes back the person lands on the page they wanted, without pressing anything
            await page.offline(false);
            expect(await page.until(js`location.pathname === '/crm/follow-ups' && !document.title.startsWith('You are offline') && !!document.querySelector('main')`, 15000), 'after the network came back the offline page did not open the page that was wanted');
        } finally {
            await page.offline(false);
        }

        // what the browser reported while the network was off is the network being off, nothing else
        const heard = page.problems();
        expect(heard.every((p) => /ERR_INTERNET_DISCONNECTED|ERR_NETWORK|Failed to fetch|Failed to load resource|offline/i.test(p)), `unexpected errors while offline: ${heard.join('; ')}`);

        // a new version waiting, and an install the browser offered, are shown to the person (the events a real browser fires, made by hand)
        await page.goto('/dashboard', 500);
        // (said again on every look: the page may not have finished starting Alpine the first time, and a real update arrives long after that)
        expect(await page.until(js`(window.dispatchEvent(new CustomEvent('pwa-change', { detail: { updateReady: true } })), [...document.querySelectorAll('[data-pwa=update]')].some((e) => e.offsetParent !== null && e.textContent.includes('Update now')))`, 8000), 'the "new version" bar did not appear');

        await page.evaluate(js`(() => { const e = new Event('beforeinstallprompt', { cancelable: true }); e.prompt = () => { window.__prompted = true; }; e.userChoice = Promise.resolve({ outcome: 'accepted' }); window.dispatchEvent(e); return true; })()`);
        await page.click('header button[aria-haspopup=menu]', 300);
        expect(await page.until(js`[...document.querySelectorAll('header [role=menuitem]')].some((b) => b.offsetParent !== null && b.textContent.includes('Install app'))`, 5000), 'the account menu did not offer "Install app"');
        await page.evaluate(js`[...document.querySelectorAll('header [role=menuitem]')].find((b) => b.textContent.includes('Install app')).click(), true`);
        expect(await page.until(js`window.__prompted === true`, 5000), 'pressing "Install app" did not ask the browser to install');

        return `${stored.length} files stored, manifest with ${manifest.icons.length} icons`;
    },

    async 'phone: the lead filters sit behind a Filters button, stay open while one is used, and are all on the screen from tablet width'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        const shown = js`['l-owner', 'l-due', 'l-type', 'l-source', 'l-branch', 'l-from', 'l-to'].map((id) => { const e = document.getElementById(id); return !!e && e.offsetParent !== null; })`;
        const button = js`document.querySelector('button[aria-controls=lead-filters]')`;

        // a phone (a finger, a narrow window): the search is there, the other filters are not until asked for
        await page.viewport(375, 800, true);
        await page.goto('/crm/leads', 900);
        expect(await page.evaluate(js`!!document.getElementById('l-search') && document.getElementById('l-search').offsetParent !== null`), 'the search box is not on the phone screen');
        expect(!(await page.evaluate(js`${shown}.some(Boolean)`)), 'the filters were on the phone screen before anyone asked for them');
        expect(await page.evaluate(js`!!${button} && ${button}.offsetParent !== null`), 'there is no Filters button on a phone');

        await page.click('button[aria-controls=lead-filters]');
        expect(await page.until(js`${shown}.every(Boolean)`, 5000), 'pressing Filters did not show the filters');

        // using one asks the server and draws the list again: the panel stays open, and the button counts what is set
        const sources = await page.evaluate(js`[...document.querySelectorAll('#l-source option')].map((o) => o.value).filter(Boolean)`);
        expect(sources.length > 0, 'the source filter offers nothing to choose');
        await page.fill('#l-source', sources[0], 1500);
        expect(await page.until(js`${shown}.every(Boolean) && ${button}.textContent.trim().replace(/\s+/g, ' ') === 'Filters 1'`, 10000), `after choosing a filter the panel closed or the count was wrong: "${await page.evaluate(js`${button}.textContent.trim()`)}"`);
        expect(!(await page.evaluate(js`document.documentElement.scrollWidth > document.documentElement.clientWidth + 1`)), 'the open filters make the phone page scroll sideways');

        // a tablet and a desktop: everything is on the screen as before, and there is no button to press
        for (const [width, touch] of [[768, true], [1440, false]]) {
            await page.viewport(width, 900, touch);
            await page.goto('/crm/leads', 900);
            expect(await page.evaluate(js`${shown}.every(Boolean)`), `at ${width} px some filters are missing from the screen`);
            expect(await page.evaluate(js`!${button} || ${button}.offsetParent === null`), `at ${width} px the Filters button is still there`);
        }
    },

    async 'phone: tabs at the bottom, a one-row header, the menu drawer as a dialog holding company and branch, the tabs out of the keyboard’s way, a chosen tab saved, a back button when installed'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');
        await page.viewport(375, 760, true);
        await page.goto('/crm/leads', 900);

        // not offsetParent: Chrome / Edge give null for every position: fixed element, and the bar is fixed — "no layout box" is what hidden means here
        const bar = js`(() => { const b = document.getElementById('app-tabs'); if (!b || b.getClientRects().length === 0 || getComputedStyle(b).display === 'none') return null; const r = b.getBoundingClientRect(); return { top: Math.round(r.top), bottom: Math.round(r.bottom), height: Math.round(r.height), cells: b.querySelectorAll('li').length, current: b.querySelector('[aria-current=page]')?.dataset.tab ?? '' }; })()`;
        const drawer = js`(() => { const a = document.getElementById('main-nav'); const r = a.getBoundingClientRect(); return { open: r.left >= -1 && r.right > 100, role: a.getAttribute('role'), modal: a.getAttribute('aria-modal'), focus: document.activeElement?.hasAttribute('data-dialog-focus') ?? false, locked: document.documentElement.classList.contains('overflow-hidden') }; })()`;

        // the bar sits on the bottom edge, five cells (four screens and Menu), the screen open now marked
        const tabs = await page.evaluate(bar);
        const height = await page.evaluate(js`window.innerHeight`);
        expect(tabs !== null, 'there is no tab bar on a phone');
        if (!tabs) {
            return;
        }
        expect(Math.abs(tabs.bottom - height) <= 1, `the tab bar is not on the bottom edge (${tabs.bottom} of ${height})`);
        expect(tabs.cells === 5 && tabs.current === 'crm.leads.index', `the bar holds ${tabs.cells} cells and marks "${tabs.current}" as current on the Leads page`);

        // the header is one row, and nothing of the page is left under the bar when scrolled to the end
        const header = await page.evaluate(js`Math.round(document.querySelector('header').getBoundingClientRect().height)`);
        expect(header <= 72, `the header is ${header} px high on a phone (one row is about 64)`);
        const pad = await page.evaluate(js`parseFloat(getComputedStyle(document.querySelector('main')).paddingBottom)`);
        expect(pad >= tabs.height, `the page keeps ${pad} px clear at the bottom, the bar is ${tabs.height} px`);
        expect(!(await page.evaluate(js`[...document.querySelectorAll('header select')].some((s) => s.offsetParent !== null)`)), 'company or branch is still in the phone header');

        // Menu opens the drawer as a dialog: focus on its Close button, the page behind still, company and branch inside it
        // (focused first, as a tap or a key press leaves it: a script's click() moves no focus, and the focus is what Escape gives back)
        await page.evaluate(js`(() => { const m = document.querySelector('#app-tabs [data-tab=menu]'); m.focus(); m.click(); return true; })()`);
        const opened = await page.until(js`(() => { const d = ${drawer}; return d.open && d.role === 'dialog' && d.modal === 'true' ? d : false; })()`, 5000);
        expect(Boolean(opened), `Menu did not open the drawer as a dialog: ${JSON.stringify(await page.evaluate(drawer))}`);
        expect(opened && opened.focus && opened.locked, `the open drawer did not take the focus or still the page: ${JSON.stringify(opened)}`);
        expect(await page.evaluate(js`!!document.querySelector('#main-nav form[action$="/context"]') && [...document.querySelectorAll('#main-nav form[action$="/context"] select, #main-nav form[action$="/context"] span')].some((e) => e.offsetParent !== null)`), 'the drawer does not show the company or branch');
        expect(await page.evaluate(js`(() => { const nav = document.querySelector('[data-main-menu]'); const item = nav.querySelector('[aria-current=page]'); if (!item) return false; const a = nav.getBoundingClientRect(), b = item.getBoundingClientRect(); return b.top >= a.top && b.bottom <= a.bottom; })()`), 'the current screen is not in view in the menu');

        // Escape closes it and gives the focus back to Menu
        await page.evaluate(js`document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })), true`);
        expect(await page.until(js`(() => { const d = ${drawer}; return !d.open && d.role === null && !d.locked; })()`, 5000), `Escape did not close the drawer: ${JSON.stringify(await page.evaluate(drawer))}`);
        expect(await page.until(js`document.activeElement?.dataset.tab === 'menu'`, 3000), 'the focus did not go back to Menu');

        // a field that raises the keyboard puts the bar aside, and leaving it brings the bar back
        await page.evaluate(js`document.getElementById('l-search').focus(), true`);
        expect(await page.until(js`document.documentElement.classList.contains('typing') && getComputedStyle(document.getElementById('app-tabs')).display === 'none'`, 3000), 'the tab bar stayed up while typing');
        await page.evaluate(js`document.activeElement.blur(), true`);
        expect(await page.until(js`!document.documentElement.classList.contains('typing') && getComputedStyle(document.getElementById('app-tabs')).display !== 'none'`, 3000), 'the tab bar did not come back after typing');

        // a tab opens its screen, and becomes the current one
        await page.click('#app-tabs [data-tab="crm.followups.index"]', 0);
        expect(await page.until(js`location.pathname === '/crm/follow-ups' && document.querySelector('#app-tabs [aria-current=page]')?.dataset.tab === 'crm.followups.index'`, 10000), 'the Follow-ups tab did not open Follow-ups as the current tab');

        // an installed app has no browser Back: the header offers one, and it goes back
        expect(await page.until(js`(window.dispatchEvent(new CustomEvent('pwa-change', { detail: { installed: true } })), (() => { const b = document.querySelector('[data-app-back]'); return !!b && b.offsetParent !== null; })())`, 5000), 'an installed app shows no Back button');
        await page.click('[data-app-back]', 0);
        expect(await page.until(js`location.pathname === '/crm/leads'`, 10000), 'Back did not go back to Leads');

        // the person chooses a tab of their own; the bar shows it after saving; the standard tabs come back on request
        await page.goto('/account/tabs', 700);
        expect(await page.fill('#tab-3', 'workspace.tasks.index', 800), 'the Phone tabs page has no fourth tab to choose');
        expect(await page.until(js`[...document.querySelectorAll('[data-tab-preview] li')].some((li) => li.textContent.includes('Tasks'))`, 5000), 'the preview did not show the chosen screen');
        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`!!document.querySelector('#app-tabs [data-tab="workspace.tasks.index"]')`, 10000), `after saving, the bar does not hold the chosen tab: ${await page.evaluate(js`[...document.querySelectorAll('#app-tabs [data-tab]')].map((e) => e.dataset.tab).join(', ')`)}`);
        await page.click('button[wire\\:click=useStandard]', 0);
        expect(await page.until(js`!document.querySelector('#app-tabs [data-tab="workspace.tasks.index"]') && !!document.querySelector('#app-tabs [data-tab="calls.mine"]')`, 10000), 'going back to the standard tabs did not bring them back');

        // from 1024 px the menu is on the left, the bar is gone and company and branch are back in the header
        for (const [width, touch] of [[1024, true], [1440, false]]) {
            await page.viewport(width, 900, touch);
            await page.goto('/crm/leads', 700);
            expect((await page.evaluate(bar)) === null, `at ${width} px the tab bar is still shown`);
            expect(await page.evaluate(js`[...document.querySelectorAll('header form[action$="/context"] select, header form[action$="/context"] span')].some((e) => e.offsetParent !== null)`), `at ${width} px company and branch are not in the header`);
        }
    },

    async 'website form: a page on a listed site can post a lead across origins, and a page on any other site is blocked by the browser'({ page, expect }) {
        await page.signIn('companyadmin@zenvanta.test');
        const home = origin;                                     // the CRM itself, e.g. http://127.0.0.1:8731
        const site = origin.replace('127.0.0.1', 'localhost');   // "the company's website": the same server under another name is another origin to a browser

        if (site === home) {
            throw new Skipped('the check needs the server at 127.0.0.1 so that localhost can stand for the company’s website');
        }

        // as the owner would: list the website under Company settings, then switch the form on under Integrations
        await page.goto('/admin/settings');
        expect(await page.fill('#s-integrations__website_allowed_origins', site), 'the settings page has no field for the allowed websites');
        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`${notices}.some(n => n.length > 0)`, 15000), 'saving the settings said nothing');

        await page.goto('/admin/integrations');
        expect(await page.click('button[wire\\:click="edit(\'website\')"]', 0), 'the website form has no Set up button');
        expect(await page.until(js`!!document.querySelector('#f-branch option[value]:not([value=""])')`), 'the set-up form offered no branch');
        await page.fill('#f-branch', await page.evaluate(js`document.querySelector('#f-branch option[value]:not([value=""])').value`), 400);
        // choosing a branch asks the server (it re-lists who can own the leads); a Save pressed meanwhile is lost, so wait until the button says nothing is in flight
        expect(await page.until(js`document.querySelector('form[wire\\:submit=save] button[type=submit]').disabled === false`), 'the set-up form never became idle after choosing the branch');

        if (!(await page.evaluate(js`document.querySelector('input[wire\\:model="form.enabled"]').checked`))) {
            await page.click('input[wire\\:model="form.enabled"]', 100);
        }

        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`${notices}.some(n => n.includes('switched on'))`, 15000), `after saving the website form the page said: ${JSON.stringify(await page.evaluate(notices))}, with errors ${JSON.stringify(await page.evaluate(js`[...document.querySelectorAll('.error')].map(e => e.textContent.trim())`))}`);

        const address = await page.evaluate(js`document.querySelector('#url-website')?.value ?? ''`);
        expect(address.includes('/api/webhooks/website/'), `the form address is not shown (${address})`);

        // can the browser reach the server under the website's name at all? (a machine where localhost goes elsewhere cannot run this check)
        const reachable = await page.evaluate(js`fetch(${JSON.stringify(site + '/up')}, { mode: 'no-cors' }).then(() => true, () => false)`);
        if (!reachable) {
            throw new Skipped(`${site} does not reach the development server on this machine`);
        }

        const mobile = `9${String(Date.now()).slice(-9)}`;
        const post = (url, name) => js`fetch(${JSON.stringify(url)}, {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ name: ${JSON.stringify(name)}, mobile: ${JSON.stringify(mobile)}, message: 'Browser check enquiry', page_url: location.href + '?token=NOT-KEPT', submission_id: 'browser-' + Date.now() }),
        }).then(async (r) => ({ status: r.status, body: await r.json() }), (e) => ({ error: String(e) }))`;

        // from a page on the listed website (another origin than the CRM's): the preflight passes and the page can read the answer
        await page.goto(`${site}/login`);
        expect((await page.evaluate(js`location.origin`)) === site, `the page did not open on ${site}`);
        const accepted = await page.evaluate(post(address, 'Browser Check Visitor'));
        expect(accepted.status === 202 && accepted.body?.data?.status === 'accepted', `a post from the listed website was not accepted or could not be read: ${JSON.stringify(accepted)}`);

        // from a page on a site that is not listed (the CRM's own origin posting to the website's name): the browser refuses to hand the answer over
        await page.goto('/login');
        const before = page.problems();
        expect(before.length === 0, `before the refused post the browser had already heard: ${before.join('; ')}`);

        const refused = await page.evaluate(post(address.replace(home, site), 'Browser Check Stranger'));
        expect(refused.error !== undefined && refused.status === undefined, `a page on an unlisted site was able to read an answer: ${JSON.stringify(refused)}`);

        // …and the errors that refusal makes are the ones expected, no others: the browser's own CORS refusal, the 403 of the preflight, the failed request
        const heard = page.problems();
        expect(heard.some((p) => /blocked by CORS policy/.test(p)), `the browser did not report a CORS refusal: ${heard.join('; ')}`);
        expect(heard.every((p) => /CORS policy|HTTP 403 .*\/api\/webhooks\/website\/|net::ERR_FAILED/.test(p)), `the refused post made unexpected errors: ${heard.join('; ')}`);

        // the visitor from the listed site is a lead; the stranger never was one
        await page.goto(`/crm/leads?q=${mobile}&stage=all`);
        const text = await page.evaluate(mainText);
        expect(text.includes('Browser Check Visitor') && !text.includes('Browser Check Stranger'), 'the leads list does not show only the visitor from the listed site');
    },
    async 'territories: a manager adds one, gives it and takes off coverage, and is offered a shorter order for a day’s stops'({ page, expect }) {
        await page.signIn('manager@zenvanta.test');

        // the master: a new territory, then coverage picked from the list of states (the state kind lists them all)
        const code = `BC${Date.now().toString(36).toUpperCase().slice(-6)}`;
        await page.goto('/field/territories/create');
        expect(await page.until(js`!!document.querySelector('#tf-code')`), 'the territory form did not open (the manager needs the territory permissions: seed the demo data again)');
        await page.fill('#tf-code', code);
        await page.fill('#tf-name', `Browser check ${code}`);
        await page.click('form[wire\\:submit=save] button[type=submit]', 0);
        expect(await page.until(js`/\/field\/territories\/\d+$/.test(location.pathname)`, 15000), 'saving the territory did not lead to its page');
        expect(await page.until(js`document.querySelector('h1')?.textContent.includes(${JSON.stringify(code)})`), 'the territory page does not carry the new territory');

        expect(await page.until(js`document.querySelectorAll('button[wire\\:click^="cover("]').length >= 2`), 'the state list offered fewer than two states to add');
        await page.click('button[wire\\:click^="cover("]', 0);
        expect(await page.until(js`${notices}.some(n => n.startsWith('Added to the territory'))`, 15000), `after adding a state the page said: ${JSON.stringify(await page.evaluate(notices))}`);
        expect(await page.until(js`document.querySelectorAll('li[wire\\:key^=area-]').length === 1`), 'the territory does not show the state it was given');

        await page.click('button[wire\\:click^="uncover("]', 0);
        expect(await page.until(js`document.querySelectorAll('li[wire\\:key^=area-]').length === 0`, 15000), 'the coverage was not taken off');

        // the plan form: three stops on a line, asked for an order — advice appears, and nothing is saved by asking
        await page.goto('/field/plans/create');
        expect(await page.until(js`!!document.querySelector('#s0-lat')`), 'the plan form did not open');

        const stops = [['Far stop', '23.3000', '72.5000'], ['Near stop', '23.1000', '72.5000'], ['Middle stop', '23.2000', '72.5000']];
        for (const [i, [label, lat, lng]] of stops.entries()) {
            if (i > 0) {
                await page.click('button[wire\\:click=addStop]', 0);
                expect(await page.until(js`!!document.querySelector('#s${i}-lat')`), `stop ${i + 1} was not added`);
            }
            await page.fill(`#s${i}-label`, label, 50);
            await page.fill(`#s${i}-lat`, lat, 50);
            await page.fill(`#s${i}-lng`, lng, 50);
        }

        await page.click('button[wire\\:click=suggestOrder]', 0);
        expect(await page.until(js`!!document.querySelector('[aria-label="Suggested order"]')`, 15000), 'asking for an order showed no suggestion');
        const advice = await page.evaluate(js`document.querySelector('[aria-label="Suggested order"]').innerText.replace(/\s+/g, ' ')`);
        expect(/A shorter order is possible|already the shortest/.test(advice), `the suggestion said: ${advice.slice(0, 120)}`);

        if (advice.includes('A shorter order is possible')) {
            await page.click('button[wire\\:click=applySuggestion]', 0);
            expect(await page.until(js`!document.querySelector('[aria-label="Suggested order"]')`, 15000), 'using the suggested order did not close the suggestion');
            expect(await page.evaluate(js`document.querySelector('#s0-label').value`) !== '' && (await page.evaluate(js`document.querySelectorAll('[id^=s][id$=-label]').length`)) === 3, 'applying the order lost a stop');
        }
    },
    async 'scan and labels: a typed code finds the item and its stock, and a printed label really shows a barcode and a QR code'({ page, expect }) {
        await page.signIn('inventory@zenvanta.test');

        // scanning: a keyboard scanner types the code and submits; an unknown code is said plainly; with no camera API the camera button stays hidden
        await page.goto('/inventory/scan');
        expect(await page.evaluate(js`document.activeElement?.id === 'scan-code'`), 'the scan field does not have focus when the page opens');
        await page.fill('#scan-code', 'itm-00001', 0);
        await page.click('form[wire\\:submit=lookup] button[type=submit]', 0);
        expect(await page.until(js`document.querySelector('main').innerText.includes('MS Hex Bolt M10 x 50')`, 15000), 'a typed code did not find the demo item');
        const found = await page.evaluate(mainText);
        // the table heading is upper-cased by the page's CSS, which innerText reflects
        const tail = found.includes('ON HAND') ? found.slice(found.indexOf('ON HAND')) : '';
        expect(/\d[\d,.]*\s+[A-Za-z]+/.test(tail), `the item was found but its stock is not shown: ${found.slice(0, 400)}`);
        expect(await page.evaluate(js`[...document.querySelectorAll('button')].some(b => /Use camera/.test(b.textContent) && b.offsetParent !== null)`) === false, 'the camera button is shown in a browser that cannot read barcodes');
        await page.fill('#scan-code', 'NOPE-404', 0);
        await page.click('form[wire\\:submit=lookup] button[type=submit]', 0);
        expect(await page.until(js`document.querySelector('main').innerText.includes('Nothing answers to')`, 15000), 'an unknown code was not reported');

        // labels: tick an item, the print link appears, and the printed page draws the pictures
        await page.goto('/inventory/labels');
        expect(await page.until(js`!!document.querySelector('tbody input[type=checkbox]')`, 15000), 'the label picker lists no items');
        // the first item in the list may have no code yet (nothing to print): tick the demo bolt, which has one
        const row = await page.evaluate(js`[...document.querySelectorAll('tbody tr')].findIndex(r => r.textContent.includes('ITM-00001'))`);
        expect(row >= 0, 'the demo item with a code is not in the label picker');
        await page.click(`tbody tr:nth-child(${row + 1}) input[type=checkbox]`, 0);
        expect(await page.until(js`!!document.querySelector('a[href*="labels/print"]')`, 15000), 'ticking an item did not offer a print link');
        const href = await page.evaluate(js`document.querySelector('a[href*="labels/print"]').getAttribute('href')`);

        await page.goto(new URL(href, origin).pathname + new URL(href, origin).search, 1500);
        const pictures = await page.evaluate(js`[...document.images].map(i => ({ ok: i.complete && i.naturalWidth > 0, w: i.naturalWidth, cls: i.className }))`);
        expect(pictures.length >= 2, `the label page has ${pictures.length} pictures (a barcode and a QR code were expected)`);
        expect(pictures.every((p) => p.ok), `a label picture did not load: ${JSON.stringify(pictures)}`);
        expect(pictures.some((p) => p.cls === 'bars') && pictures.some((p) => p.cls === 'qr'), 'the label lacks its barcode or its QR code');
        expect((await page.evaluate(js`document.body.innerText`)).includes('ITM-'), 'the label does not show its code');
    },
    async 'gst: an invoice’s GST page lists what the portals would refuse, and the e-way bill check follows the transport while it is typed'({ page, expect }) {
        await page.signIn('accounts@zenvanta.test');

        await page.goto('/sales/invoices');
        const invoice = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=inv-] a')?.getAttribute('href')`);
        if (!invoice) {
            throw new Skipped('the demo has no invoice (seed the demo data again to check it)');
        }

        await page.goto(invoice);
        const gst = await page.evaluate(js`document.querySelector('a[href$="/gst"]')?.getAttribute('href') ?? ''`);
        expect(/\/sales\/invoices\/\d+\/gst$/.test(gst), 'the invoice has no link to its GST page');
        await page.goto(new URL(gst, origin).pathname);

        const text = await page.evaluate(mainText);
        expect(text.includes('E-invoice (IRN)') && text.includes('E-way bill'), 'the GST page does not show its two sections');
        // the demo's invoice numbers have five digits (18 characters): the portals take 16, and the page must say so rather than make a file
        expect(text.includes('at most 16'), 'the 18-character demo invoice number was not reported as too long for the portals');
        expect(await page.evaluate(js`document.querySelector('button[wire\\:click=prepareEinvoice]')?.disabled === true`), 'the e-invoice file can be made although the portal would refuse it');

        const asksForVehicle = js`document.querySelector('[aria-labelledby=gst-ewb]').innerText.includes('By road, give the vehicle number')`;
        expect(await page.evaluate(asksForVehicle), 'by road with no vehicle, the e-way bill check did not ask for one');
        await page.fill('#ewb-veh', 'GJ01AB1234', 0);
        expect(await page.until(js`!(${asksForVehicle})`, 15000), 'typing a vehicle number did not update the e-way bill check');
    },
    async 'documents: a manual is uploaded on an asset’s page, downloaded again, and listed on the documents page'({ page, expect }) {
        await page.signIn('maintenance@zenvanta.test');

        await page.goto('/maintenance/assets');
        const asset = await page.evaluate(js`document.querySelector('main tbody a[href*="/maintenance/assets/"]')?.getAttribute('href')`);
        if (!asset) {
            throw new Skipped('the demo has no asset (seed the demo data again to check it)');
        }
        await page.goto(new URL(asset, origin).pathname);
        expect(await page.until(js`!!document.querySelector('button[wire\\:click=startAdding]')`, 15000), 'the asset page has no "Add a document" button');
        await page.click('button[wire\\:click=startAdding]', 0);
        // the file input is found by its id prefix: a `wire:model` selector would need its colon escaped twice once it is inside an evaluated script
        const input = 'input[type=file][id^=doc-file-]';
        expect(await page.until(js`!!document.querySelector('${input}')`, 15000), 'the add-a-document form did not open');

        // a real (tiny) PDF: the server judges a file by its content, not its name
        const title = `Browser manual ${Date.now()}`;
        const file = join(tmpdir(), `zenvanta-manual-${Date.now()}.pdf`);
        writeFileSync(file, '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n');

        await page.evaluate(js`(() => { window.__uploaded = false; document.querySelector('${input}').addEventListener('livewire-upload-finish', () => { window.__uploaded = true; }); return true; })()`);
        expect(await page.choose(input, file, 300), 'the file input was not found');
        expect(await page.until(js`window.__uploaded && !document.querySelector('form[wire\\:submit=addDocument] button[type=submit]').disabled`, 20000), 'the upload did not finish');
        await page.fill('input[wire\\:model=title]', title, 0);
        await page.click('form[wire\\:submit=addDocument] button[type=submit]', 0);
        expect(await page.until(js`document.querySelector('main').innerText.includes(${JSON.stringify(title)})`, 15000), 'the added document did not appear on the asset’s page');

        const href = await page.evaluate(js`[...document.querySelectorAll('main a')].find(a => a.textContent.trim() === ${JSON.stringify(title)})?.getAttribute('href') ?? ''`);
        expect(/\/documents\/\d+\/versions\/1$/.test(href), `the document links to ${href}, not to its first version`);
        const fetched = await page.evaluate(js`fetch(${JSON.stringify(href)}).then(async r => r.status + ':' + (await r.text()).slice(0, 8))`);
        expect(fetched === '200:%PDF-1.4', `downloading the document gave ${fetched}`);

        await page.goto('/documents?q=' + encodeURIComponent(title));
        expect(await page.until(js`document.querySelector('main').innerText.includes(${JSON.stringify(title)})`, 15000), 'the documents page does not list the new document');
    },
    async 'tickets: the desk answers the demo complaint without a reload, and a new ticket takes its category’s priority'({ page, expect }) {
        await page.signIn('telecaller@zenvanta.test');

        await page.goto('/support/tickets');
        const ticket = await page.evaluate(js`[...document.querySelectorAll('main tbody tr')].find(r => r.innerText.includes('Gearbox noisy'))?.querySelector('a')?.getAttribute('href')`);
        if (!ticket) {
            throw new Skipped('the demo has no support ticket (seed the demo data again to check it)');
        }

        await page.goto(new URL(ticket, origin).pathname);
        const reply = `Browser reply ${Date.now()}`;
        expect(await page.until(js`!!document.querySelector('#tk-note')`, 15000), 'the ticket page has no reply box for the person who has the ticket');
        await page.click('input[wire\\:model\\.live=noteVisibility][value=customer]', 0);
        await page.fill('#tk-note', reply, 0);
        await page.click('form[wire\\:submit=addNote] button[type=submit]', 0);
        expect(await page.until(js`document.querySelector('[aria-labelledby=tk-talk]').innerText.includes(${JSON.stringify(reply)})`, 15000), 'the reply did not appear in the conversation');

        // a new ticket: choosing the category fills in its priority (complaints start high)
        await page.goto('/support/tickets/create');
        expect(await page.until(js`!!document.querySelector('#tf-customer option[value]:not([value=""])')`, 15000), 'the form offers no customer');
        const customer = await page.evaluate(js`document.querySelector('#tf-customer option[value]:not([value=""])').value`);
        await page.fill('#tf-customer', customer, 0);
        const complaint = await page.evaluate(js`[...document.querySelectorAll('#tf-cat option')].find(o => /complaint/i.test(o.textContent))?.value ?? ''`);
        await page.fill('#tf-cat', complaint, 0);
        expect(await page.until(js`document.querySelector('#tf-prio').value === 'high'`, 15000), 'choosing the complaint category did not set the priority to high');
    },
    async 'commission: accounts open the demo scheme, start a new version and add a rate row in place'({ page, expect }) {
        await page.signIn('accounts@zenvanta.test');

        await page.goto('/commission/schemes');
        const scheme = await page.evaluate(js`document.querySelector('main a[href*="/commission/schemes/"]')?.getAttribute('href')`);
        if (!scheme) {
            throw new Skipped('the demo has no commission scheme (seed the demo data again to check it)');
        }

        await page.goto(new URL(scheme, origin).pathname);
        expect((await page.evaluate(mainText)).includes('1 %'), 'the published demo rate is not shown');
        if (await page.evaluate(js`!!document.querySelector('button[wire\\:click=newDraft]')`)) {
            await page.click('button[wire\\:click=newDraft]', 0);
        }
        expect(await page.until(js`!!document.querySelector('button[wire\\:click=addRule]')`, 15000), 'starting a new version did not open the draft editor');
        const before = await page.evaluate(js`document.querySelectorAll('[id$=-r]').length`);
        await page.click('button[wire\\:click=addRule]', 0);
        expect(await page.until(js`document.querySelectorAll('[id$=-r]').length === ${before + 1}`, 15000), 'adding a rate did not add a row');
    },
    async 'commission: a salesperson opens their own commission page, and not the runs'({ page, expect }) {
        await page.signIn('bde@zenvanta.test');
        await page.goto('/commission');
        expect((await page.evaluate(mainText)).includes('My commission'), 'a salesperson cannot open their own commission page');
        expect(!(await page.evaluate(js`!!document.querySelector('main a[href$="/commission/runs"]')`)), 'a salesperson is offered everyone’s commission runs');
        page.problems();   // the 403 below is expected
        await page.goto('/commission/runs');
        // a forbidden page has no <main>: read the whole body
        expect(!(await page.evaluate(js`document.body.innerText`)).includes('Calculate'), 'a salesperson can open the commission runs');
        page.problems();
    },

    async 'customer portal: the buyer signs in, sees only their own documents, answers a quotation, writes on a ticket, and it fits a phone'({ page, expect }) {
        // the portal's own sign-in (a plain form, no Livewire), not the staff one
        await page.goto('/portal/login');
        await page.fill('#email', 'buyer@customer.zenvanta.test', 50);
        await page.fill('#password', 'password', 50);
        await page.click('form[action$="/portal/login"] button[type=submit]', 0);
        expect(await page.until(js`location.pathname === '/portal' && document.readyState === 'complete' && (document.querySelector('h1')?.textContent ?? '').includes('Hello')`, 15000), 'the buyer could not sign in to the portal');

        // a staff page stays closed to a customer
        await page.goto('/dashboard');
        expect(await page.until(js`location.pathname === '/login'`, 10000), 'a customer reached a staff page');

        // their own documents only: Om Fabricators (another customer, with tickets of its own) never shows
        for (const path of ['/portal/quotations', '/portal/orders', '/portal/invoices', '/portal/tickets']) {
            await page.goto(path);
            const text = await page.evaluate(js`document.body.innerText`);
            expect(!text.includes('Om Fabricators'), `${path} shows another customer`);
            expect(!(await page.evaluate(js`!!document.querySelector('a[href*="/sales/"], a[href*="/crm/"], a[href*="/support/"]')`)), `${path} links to a staff page`);
        }

        // a ticket raised from the portal: the buyer writes on it
        await page.goto('/portal/tickets');
        const ticket = await page.evaluate(js`[...document.querySelectorAll('main tr')].filter((tr) => !/Resolved|Closed|Cancelled/.test(tr.innerText)).map((tr) => tr.querySelector('a')?.getAttribute('href') ?? '').find((h) => /\/portal\/tickets\/\d+$/.test(h)) ?? ''`);
        expect(ticket !== '', 'the buyer has no ticket in the demo data');
        if (ticket !== '') {
            await page.goto(ticket);
            const said = `Browser check ${Date.now().toString(36)}`;
            if (await page.evaluate(js`!!document.querySelector('#t-body')`)) {
                await page.fill('#t-body', said, 50);
                await page.click('form[action$="/reply"] button[type=submit]', 0);
                expect(await page.until(`document.body.innerText.includes(${JSON.stringify(said)}) && document.body.innerText.includes('Your message is added')`, 15000), 'the buyer’s message did not appear on the ticket');
            }
        }

        // phone width (a finger, not a mouse): nothing scrolls sideways, and every control is at least 24 × 24 px (the staff pages' audit in responsive.mjs cannot sign in as a customer)
        await page.viewport(375, 800, true);
        for (const path of ['/portal', '/portal/quotations', '/portal/orders', '/portal/invoices', '/portal/tickets', '/portal/tickets/new', '/portal/account', ticket].filter(Boolean)) {
            await page.goto(path);
            const over = await page.evaluate(js`document.documentElement.scrollWidth - document.documentElement.clientWidth`);
            expect(over <= 1, `${path} scrolls sideways by ${over}px on a phone`);
            const small = await page.evaluate(js`[...document.querySelectorAll('main a[href], main button, main input:not([type=hidden]):not([type=checkbox]):not([type=radio]), main select, main textarea, header a, header button')]
                .filter((e) => e.offsetParent !== null && !e.closest('.sr-only, [aria-hidden=true]'))
                .filter((e) => { const r = e.getBoundingClientRect(); return getComputedStyle(e).display !== 'inline' && r.width > 0 && (r.width < 24 || r.height < 24); })
                .map((e) => e.textContent.trim().slice(0, 20) + ' ' + Math.round(e.getBoundingClientRect().width) + 'x' + Math.round(e.getBoundingClientRect().height)).join(', ')`);
            expect(small === '', `${path} has controls smaller than 24 px on a phone: ${small}`);
        }
        await page.viewport(1280, 900, false);

        // a quotation waiting for an answer is accepted, with a note (once per seeding)
        await page.goto('/portal/quotations');
        const waiting = await page.evaluate(js`[...document.querySelectorAll('main tr')].filter((tr) => tr.innerText.includes('Awaiting your answer')).map((tr) => tr.querySelector('a')?.getAttribute('href')).find(Boolean) ?? ''`);
        if (waiting === '') {
            throw new Skipped('no quotation waits for the buyer’s answer (seed again to check answering)');
        }
        await page.goto(waiting);
        expect(await page.evaluate(js`!!document.querySelector('a[href$="/pdf"]')`), 'the quotation offers no PDF');
        await page.fill('#q-note', 'Purchase order follows by e-mail', 50);
        await page.click('form[action$="/accept"] button[type=submit]', 0);
        expect(await page.until(js`document.body.innerText.includes('we have your acceptance')`, 15000), 'accepting the quotation did not say so');
        expect((await page.evaluate(js`document.body.innerText`)).includes('Accepted'), 'the quotation does not show as accepted');

        await page.click('form[action$="/portal/logout"] button[type=submit]', 0);
        expect(await page.until(js`location.pathname === '/portal/login' && document.body.innerText.includes('You have signed out')`, 15000), 'signing out did not end the portal session');
    },

    async 'itc-04: accounts see the demo forging job as Table 4 and Table 5A, change the period without a reload, and open the report'({ page, expect }) {
        await page.signIn('accounts@zenvanta.test');
        await page.goto('/job-work');
        expect(await page.evaluate(js`!!document.querySelector('main a[href$="/job-work/itc-04"]')`), 'the job work list does not offer the ITC-04 working');

        // the whole financial year: the demo's two challans and the receipt fall in it whatever day it was seeded
        await page.goto('/job-work/itc-04');
        const year = await page.evaluate(js`[...document.querySelectorAll('#itc-period option')].find((o) => o.textContent.startsWith('Whole year'))?.value ?? ''`);
        expect(year !== '', 'no whole-year period is offered');
        await page.fill('#itc-period', year, 0);
        expect(await page.until(js`document.querySelector('#itc-from')?.value.endsWith('-04-01') && document.querySelector('#itc-to')?.value.endsWith('-03-31')`, 10000), 'choosing a period did not set its dates');

        // (two challan lines and one line back when seeded more than three weeks after 1 April — the demo dates are relative to the day of seeding)
        const ready = await page.until(js`Number(document.querySelector('#itc-sent-lines')?.textContent) >= 1 && Number(document.querySelector('#itc-received-lines')?.textContent) >= 1`, 10000);
        if (!ready) {
            const text = await page.evaluate(mainText);
            if (!text.includes('Precision Forgings')) {
                throw new Skipped('the demo job work is not there (seed the demo data again to check it)');
            }
        }
        expect(ready, 'the year did not show the challan lines sent and the line received back');
        const text = await page.evaluate(mainText);
        expect(text.includes('Precision Forgings') && text.includes('PF/112') && text.includes('Cold forging of bolt blanks'), 'the job worker, their challan or the nature of the work is missing');
        expect(text.includes('CGST 9 + SGST 9'), 'a job worker in the same state does not show CGST and SGST');

        // the Table 5A report with the same dates
        const report = await page.evaluate(js`document.querySelector('a[href*="/reports/itc04-goods-received"]')?.getAttribute('href') ?? ''`);
        expect(report.includes('from='), 'the Table 5A report link does not carry the dates');
        await page.goto(report);
        expect(await page.until(js`document.querySelector('main')?.innerText.includes('PF/112')`, 15000), 'the Table 5A report does not list the demo receipt');
    },

    async 'stock count: a blind count hides the books, a scan puts the cursor on its line, Enter moves to the next, each figure is saved, and finishing shows the differences'({ page, expect }) {
        await page.signIn('inventory@zenvanta.test');
        await page.goto('/inventory/counts?standing=counting');
        const href = await page.evaluate(js`document.querySelector('tbody tr[wire\\:key^=sc-] a')?.getAttribute('href') ?? ''`);
        if (href === '') {
            throw new Skipped('no stock count is being counted (seed the demo data again to check counting)');
        }

        await page.goto(href);
        const headers = js`[...document.querySelectorAll('main thead th')].map((th) => th.textContent.trim())`;
        expect(!(await page.evaluate(headers)).includes('Books'), 'a blind count shows what the books say while it is being counted');

        const boxes = js`[...document.querySelectorAll('[data-count-input]')]`;
        const count = await page.evaluate(`${boxes}.length`);
        expect(count >= 2, `the count has ${count} line(s) to type in; two are needed to check Enter`);

        // a scan (here typed, as a keyboard scanner does) of the second line's code puts the cursor in its box
        const code = await page.evaluate(js`document.querySelectorAll('main tbody tr[wire\\:key^=cl-]')[1]?.querySelector('.font-mono')?.textContent.trim() ?? ''`);
        expect(code !== '', 'the second line shows no item code to scan');
        await page.fill('#sc-scan', code, 0);
        await page.click('form[wire\\:submit=scanned] button[type=submit]', 0);
        expect(await page.until(js`document.activeElement?.hasAttribute('data-count-input') && document.activeElement.closest('tr')?.innerText.includes(${JSON.stringify(code)})`, 10000),
            `scanning ${code} did not put the cursor in its line's box`);
        await page.fill('#sc-q', '', 0);   // show every line again
        expect(await page.until(`${boxes}.length === ${count}`, 10000), 'clearing the search did not bring every line back');

        // Enter in a box moves the cursor to the next line's box
        await page.evaluate(js`(() => { const b = ${boxes}; b[0].focus(); b[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })); })()`);
        expect(await page.evaluate(js`document.activeElement === ${boxes}[1]`), 'Enter did not move the cursor to the next line');

        // every figure typed is saved (the box turns green when the server has it), then counting is finished
        for (let i = 0; i < count; i++) {
            await page.fill(`#${await page.evaluate(`${boxes}[${i}].id`)}`, String(i + 1), 0);
        }
        expect(await page.until(`${boxes}.every((b) => b.classList.contains('border-emerald-300'))`, 20000), 'not every figure typed was saved');

        await page.click('button[wire\\:click=finishCounting]', 0);
        expect(await page.until(js`(${headers}).includes('Books') && (${headers}).includes('Difference')`, 15000), 'finishing did not show the books and the differences');
        const said = await page.evaluate(notices);
        expect(said.length === 1 && said[0].startsWith('Counting is finished'), `finishing said: ${JSON.stringify(said)}`);
        expect(await page.evaluate(js`!!document.querySelector('button[wire\\:click^=startRecount]')`), 'a reviewed line cannot be counted again');

        // on a phone (a finger): nothing scrolls sideways and every control is at least 24 × 24 px
        await page.viewport(375, 800, true);
        await page.goto(href);
        const over = await page.evaluate(js`document.documentElement.scrollWidth - document.documentElement.clientWidth`);
        expect(over <= 1, `the count page scrolls sideways by ${over}px on a phone`);
        const small = await page.evaluate(js`[...document.querySelectorAll('main a[href], main button, main input:not([type=hidden]):not([type=checkbox]):not([type=radio]), main select, main textarea')]
            .filter((e) => e.offsetParent !== null && !e.closest('.sr-only, [aria-hidden=true]'))
            .filter((e) => { const r = e.getBoundingClientRect(); return getComputedStyle(e).display !== 'inline' && r.width > 0 && (r.width < 24 || r.height < 24); })
            .map((e) => e.textContent.trim().slice(0, 20) + ' ' + Math.round(e.getBoundingClientRect().width) + 'x' + Math.round(e.getBoundingClientRect().height)).join(', ')`);
        expect(small === '', `the count page has controls smaller than 24 px on a phone: ${small}`);
        await page.viewport(1280, 900, false);
    },

    async 'module dashboards: the Today board opens the list behind its number, and the production, purchase and inventory dashboards draw their charts, change branch in place and fit a phone'({ page, expect }) {
        expect(await page.signIn('companyadmin@zenvanta.test'), 'the company admin could not sign in');
        page.problems();

        await page.goto('/dashboard', 300);
        const where = js`location.pathname + ' — ' + (document.querySelector('main')?.innerText ?? document.body.innerText).replace(/\s+/g, ' ').slice(0, 240)`;
        expect(await page.until(js`document.querySelectorAll('[data-testid=today-board] [data-tile]').length >= 8`, 15000), `the Today board showed fewer than eight tiles (${await page.evaluate(js`document.querySelectorAll('[data-tile]').length`)} on ${await page.evaluate(where)})`);
        const late = await page.evaluate(js`document.querySelector('[data-tile=production_late]')?.getAttribute('href') ?? ''`);
        const count = await page.evaluate(js`Number((document.querySelector('[data-tile=production_late] [data-count]')?.textContent ?? '').replace(/,/g, ''))`);
        expect(late.includes('/production/orders') && late.includes('state=late'), `the late-production tile links to "${late}"`);
        await page.click('[data-tile=production_late]', 800);
        expect(await page.until(js`location.pathname === '/production/orders' && location.search.includes('state=late')`, 15000), 'the tile did not open the order list filtered to late orders');
        const rows = await page.evaluate(js`[...document.querySelectorAll('main tbody tr')].filter((r) => r.querySelector('a[href*="/production/orders/"]')).length`);
        expect(rows === Math.min(count, 25), `the tile said ${count} late orders, the list shows ${rows}`);

        for (const [path, cards, charts] of [['/production/dashboard', 'production-cards', 1], ['/procurement/dashboard', 'purchase-cards', 1], ['/inventory/dashboard', 'inventory-cards', 3]]) {
            await page.goto(path, 300);
            expect(await page.until(js`document.querySelectorAll('[data-testid=${cards}] [data-stat]').length === 6`, 15000), `${path} did not show its six figures (the page: ${await page.evaluate(where)})`);
            expect(await page.until(js`document.querySelectorAll('main canvas').length >= ${charts} && [...document.querySelectorAll('main canvas')].every((c) => c.width > 0 && c.height > 0)`, 20000), `${path} did not draw its charts`);
        }

        const branch = await page.evaluate(js`document.querySelector('#inv-branch option:nth-child(2)')?.value ?? ''`);
        if (branch !== '') {
            const before = await page.evaluate(js`document.querySelector('[data-stat=value] [data-value]').textContent`);
            await page.fill('#inv-branch', branch, 0);
            expect(await page.until(js`location.search.includes('branch=${branch}') && document.querySelectorAll('main canvas').length >= 3`, 15000), 'choosing a branch did not redraw the inventory dashboard in place');
            const after = await page.evaluate(js`document.querySelector('[data-stat=value] [data-value]').textContent`);
            expect(typeof after === 'string' && after.length > 0, `the stock value disappeared after choosing a branch (was ${before})`);
        }

        await page.viewport(375, 800, true);
        for (const path of ['/dashboard', '/production/dashboard', '/procurement/dashboard', '/inventory/dashboard']) {
            await page.goto(path, 300);
            const over = await page.evaluate(js`document.documentElement.scrollWidth - document.documentElement.clientWidth`);
            expect(over <= 1, `${path} scrolls sideways by ${over}px on a phone`);
        }
        await page.viewport(1280, 900, false);
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'calls: a tele-caller’s desk lists the missed calls to ring back with a number to dial, logs a call in place and counts it, and fits a phone'({ page, expect }) {
        expect(await page.signIn('telecaller@zenvanta.test'), 'the tele-caller could not sign in');
        await page.goto('/calls/mine', 300);
        expect(await page.until(js`document.querySelectorAll('[data-testid=call-back-list] tbody tr[wire\\:key^=tr-]').length >= 1`, 15000), 'the call-back list shows no missed call (seed the demo data again)');
        const dial = await page.evaluate(js`document.querySelector('[data-testid=call-back-list] a[href^="tel:"]')?.getAttribute('href') ?? ''`);
        expect(/^tel:\+91\d{10}$/.test(dial), `the Call button dials "${dial}"`);

        const calls = js`Number((document.querySelector('[data-stat=calls] [data-value]')?.textContent ?? '').replace(/,/g, ''))`;
        const before = await page.evaluate(calls);
        await page.click('[data-testid=log-a-call]', 0);
        expect(await page.until(js`!!document.querySelector('#mc-phone')`, 10000), 'the log form did not open');
        await page.fill('#mc-phone', '98765 00099', 0);
        await page.fill('#mc-duration', '1:30', 0);
        await page.click('[data-testid=log-call-form] button[type=submit]', 0);
        expect(await page.until(js`(document.querySelector('[data-testid=call-notice]')?.textContent ?? '').includes('98765 00099')`, 15000), 'saving the call said nothing');
        expect(await page.until(`${calls} === ${before} + 1`, 10000), `today’s calls did not go up by one (was ${before})`);
        expect(!(await page.evaluate(js`!!document.querySelector('[data-testid=log-call-form]')`)), 'the log form stayed open after saving');

        await page.viewport(375, 800, true);
        await page.goto('/calls/mine', 300);
        const over = await page.evaluate(js`document.documentElement.scrollWidth - document.documentElement.clientWidth`);
        expect(over <= 1, `My calls scrolls sideways by ${over}px on a phone`);
        await page.viewport(1280, 900, false);
    },

    async 'calls: the manager’s call dashboard draws its figures, a recorded call plays from its page, and the lead assignment rule is listed'({ page, expect }) {
        expect(await page.signIn('manager@zenvanta.test'), 'the manager could not sign in');
        await page.goto('/calls/dashboard?period=last_30', 300);
        expect(await page.until(js`document.querySelectorAll('[data-testid=call-cards] [data-stat]').length === 6`, 15000), 'the call dashboard did not show its six figures');
        expect(await page.until(js`document.querySelectorAll('[data-testid=call-people] tr[data-person]').length >= 2`, 10000), 'the dashboard lists fewer than two people');
        expect(await page.until(js`[...document.querySelectorAll('main canvas')].some((c) => c.width > 0 && c.height > 0)`, 20000), 'the calls-by-hour chart was not drawn');

        await page.goto('/calls', 300);
        const recorded = await page.evaluate(js`[...document.querySelectorAll('main tbody tr')].find((r) => r.innerText.includes('Recording'))?.querySelector('a[href*="/calls/"]')?.getAttribute('href') ?? ''`);
        expect(recorded !== '', 'no call in the list has a recording (seed the demo data again)');
        if (recorded !== '') {
            await page.goto(recorded, 300);
            const src = await page.evaluate(js`document.querySelector('[data-testid=recording-player]')?.getAttribute('src') ?? ''`);
            expect(src !== '', 'the recorded call has no player');
            const heard = await page.evaluate(js`fetch(document.querySelector('[data-testid=recording-player]').src).then((r) => r.status + ' ' + r.headers.get('content-type'), (e) => String(e))`);
            expect(/^200 audio\//.test(heard), `the recording answered ${heard}`);
            expect(await page.evaluate(js`!!document.querySelector('[data-testid=review-score]') || !!document.querySelector('[data-testid=review-form]') || document.querySelector('[data-testid=review]')?.innerText.includes('Not reviewed')`), 'the call page has no review section');
        }

        await page.goto('/crm/lead-assignment', 300);
        expect(await page.until(js`[...document.querySelectorAll('tr[data-rule]')].some((r) => r.innerText.includes('Ahmedabad marketplace'))`, 10000), 'the demo assignment rule is not listed');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'purchase returns: the store sends goods back from a receipt, sees the debit worked out while typing, saves a draft with its PDF, and the demo return is out of stock'({ page, expect }) {
        expect(await page.signIn('inventory@zenvanta.test'), 'the store could not sign in');
        await page.goto('/procurement/returns', 300);
        const demo = await page.evaluate(js`document.querySelector('main tbody tr[wire\\:key^=prn-] a')?.getAttribute('href') ?? ''`);
        expect(demo !== '', 'the demo purchase return is not listed (seed the demo data again)');
        if (demo === '') {
            return;
        }

        // the demo return was approved: its box from stock has left
        await page.goto(demo, 300);
        expect(await page.until(js`(document.querySelector('[data-testid=return-posted]')?.textContent ?? '').includes('Out of stock')`, 10000), 'the approved demo return does not say its goods are out of stock');
        const receipt = await page.evaluate(js`document.querySelector('main a[href*="/procurement/receipts/"]')?.getAttribute('href') ?? ''`);
        expect(receipt !== '', 'the return does not link to its receipt');

        // from the receipt: Return to supplier, one more box from stock
        await page.goto(receipt, 300);
        expect(await page.evaluate(js`!!document.querySelector('[data-testid=grn-returns]')`), 'the receipt does not list what was returned against it');
        await page.click('[data-testid=return-to-supplier]', 0);
        expect(await page.until(js`location.pathname.includes('/procurement/returns/from/') && !!document.querySelector('input[id^=qa-]')`, 15000), 'Return to supplier did not open the form');
        const box = await page.evaluate(js`document.querySelector('input[id^=qa-]:not([disabled])')?.id ?? ''`);
        expect(box !== '', 'no receipt line can go back from stock');
        await page.fill(`#${box}`, '1', 0);
        expect(await page.until(js`(document.querySelector('[data-testid=return-totals] [data-total]')?.textContent ?? '').includes('₹')`, 15000), 'the debit was not worked out while typing');
        await page.fill('#pr-reason', 'Box crushed on the forklift', 0);
        await page.click('main form button[type=submit]', 0);
        expect(await page.until(js`/\/procurement\/returns\/\d+$/.test(location.pathname)`, 15000), 'saving did not open the new return');
        expect(await page.until(js`(document.querySelector('[data-testid=return-status]')?.textContent ?? '').includes('Draft')`, 10000), 'the new return is not a draft');

        const pdf = await page.evaluate(js`fetch(document.querySelector('[data-testid=return-pdf]').href).then((r) => r.status + ' ' + r.headers.get('content-type'), (e) => String(e))`);
        expect(pdf === '200 application/pdf', `the return note answered ${pdf}`);
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'supplier quotations: the buyer compares the demo request, is asked why when choosing a dearer price, and makes the purchase order from the choice'({ page, expect }) {
        expect(await page.signIn('purchase@zenvanta.test'), 'the buyer could not sign in');
        await page.goto('/procurement/rfqs?state=to_decide', 300);
        const demo = await page.evaluate(js`document.querySelector('main tbody tr[wire\\:key^=rfq-] a')?.getAttribute('href') ?? ''`);
        expect(demo !== '', 'the demo request for quotation is not ready to decide (seed the demo data again)');
        if (demo === '') {
            return;
        }

        await page.goto(demo, 300);
        const text = js`document.querySelector('main')?.innerText ?? ''`;
        expect(await page.until(js`(${text}).includes('Lowest')`, 10000), 'the comparison does not mark the lowest price');
        const pdf = await page.evaluate(js`fetch(document.querySelector('main a[href*="request.pdf"]').href).then((r) => r.status + ' ' + r.headers.get('content-type'), (e) => String(e))`);
        expect(pdf === '200 application/pdf', `the request PDF answered ${pdf}`);

        // the bolts: the forger is cheaper; choosing Ahmedabad Steel Traders instead must be explained
        const bolt = await page.evaluate(js`[...document.querySelectorAll('select[id^=ch-]')].find((s) => [...s.options].some((o) => o.text.includes('Precision Forgings')))?.id ?? ''`);
        expect(bolt !== '', 'the bolt line does not offer the forger');
        if (bolt === '') {
            return;
        }
        const dearer = await page.evaluate(js`[...document.getElementById(${JSON.stringify(bolt)}).options].find((o) => o.text.includes('Ahmedabad Steel Traders'))?.value ?? ''`);
        await page.fill(`#${bolt}`, dearer, 0);
        const reason = `re-${bolt.slice(3)}`;
        expect(await page.until(js`!!document.getElementById(${JSON.stringify(reason)})`, 10000), 'choosing a dearer price did not ask why');

        const award = js`[...document.querySelectorAll('main button')].find((b) => b.textContent.includes('Make purchase orders'))?.click() ?? null`;
        await page.evaluate(award);
        expect(await page.until(js`(${text}).includes('say why it is chosen')`, 10000), 'a dearer choice with no reason was not refused');

        await page.fill(`#${reason}`, 'Steel Traders deliver in 7 days, the forger needs 12', 0);
        await page.evaluate(award);
        expect(await page.until(js`(${text}).includes('Purchase orders made')`, 15000), 'making the purchase orders did not list them');

        const order = await page.evaluate(js`document.querySelector('main section a[href*="/procurement/orders/"]')?.getAttribute('href') ?? ''`);
        expect(order !== '', 'the request does not link to the order it made');
        await page.goto(order, 300);
        expect(await page.until(js`(${text}).includes('Made from request for quotation') && (${text}).includes('the forger needs 12')`, 10000), 'the order does not show the request and the reason for the dearer choice');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'deliveries: the delivery person delivers the demo van load from My deliveries, and the phone’s position is kept with it'({ page, expect }) {
        expect(await page.signIn('driver@zenvanta.test'), 'the delivery person could not sign in');
        await page.position(23.0752, 72.6464, 15);   // Naroda, Ahmedabad
        await page.goto('/deliveries/mine', 300);
        const text = js`document.querySelector('main')?.innerText ?? ''`;
        const delivered = await page.evaluate(js`[...document.querySelectorAll('[data-testid^=md-actions-] button')].find((b) => b.textContent.trim() === 'Delivered') ? 'yes' : 'no'`);
        expect(delivered === 'yes', 'the demo van delivery is not on My deliveries (seed the demo data again)');
        if (delivered !== 'yes') {
            return;
        }

        await page.evaluate(js`[...document.querySelectorAll('[data-testid^=md-actions-] button')].find((b) => b.textContent.trim() === 'Delivered').click()`);
        expect(await page.until(js`!!document.getElementById('md-rcv')`, 10000), 'Delivered did not ask who received it');
        await page.fill('#md-rcv', 'Imran at the stores', 0);
        await page.click('[data-testid=md-save]', 0);
        expect(await page.until(js`(${text}).includes('Finished in the last two days')`, 15000), 'the delivery was not recorded');

        await page.goto(await page.evaluate(js`document.querySelector('[data-testid=md-done-link]')?.getAttribute('href') ?? '/deliveries/mine'`), 300);
        expect(await page.until(js`(document.querySelector('[data-testid=delivered-summary]')?.innerText ?? '').includes('Imran at the stores')`, 10000), 'the shipment does not say who received it');
        const map = await page.evaluate(js`[...document.querySelectorAll('[data-testid=delivered-summary] a')].map((a) => a.href).find((h) => h.includes('maps')) ?? ''`);
        expect(map.includes('23.0752') && map.includes('72.6464'), `the phone’s position was not kept with the delivery (${map || 'no map link'})`);
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    async 'tenders: the tender cell enters a hospital tender, sees the bid total with GST as it types, saves it and starts preparing the bid'({ page, expect }) {
        expect(await page.signIn('tender@zenvanta.test'), 'the tender executive could not sign in (seed the demo data again)');
        await page.goto('/tenders', 300);
        const text = js`document.querySelector('main')?.innerText ?? ''`;
        expect(await page.until(js`(${text}).includes('Closing within 7 days') && document.querySelectorAll('main tbody tr[wire\\:key^=tn-]').length > 0`, 10000), 'the tender list or its demo tenders are missing');

        await page.goto('/tenders/create', 300);
        const branch = await page.evaluate(js`[...document.querySelectorAll('#tn-loc option')].find((o) => o.text.includes('Ahmedabad'))?.value ?? ''`);
        expect(branch !== '', 'the Ahmedabad branch is not offered');
        await page.fill('#tn-title', 'Ten multipara monitors for the new cardiac ICU', 0);
        await page.fill('#tn-bname', 'Medical Superintendent, Government District Hospital, Mehsana', 0);
        await page.fill('#tn-loc', branch, 600);
        await page.fill('#tn-pos', '24', 600);
        const due = new Date(Date.now() + 10 * 86400000).toISOString().slice(0, 10);
        await page.fill('#tn-due', `${due}T15:00`, 0);

        await page.fill('#tr0-s', 'Multipara', 0);
        expect(await page.until(js`[...document.querySelectorAll('main ul button')].some((b) => b.textContent.includes('Multipara Patient Monitor'))`, 10000), 'searching for the monitor found nothing');
        await page.evaluate(js`[...document.querySelectorAll('main ul button')].find((b) => b.textContent.includes('Multipara Patient Monitor')).click()`);
        expect(await page.until(js`(${text}).includes('Multipara Patient Monitor') && !document.getElementById('tr0-s')`, 10000), 'picking the monitor did not fill the line');
        await page.fill('#tr0-q', '2', 0);
        await page.fill('#tr0-r', '100000', 0);
        // 2 × ₹1,00,000 at 5 % GST within Gujarat = ₹2,10,000 — worked out on the server as it is typed
        expect(await page.until(js`(${text}).includes('2,10,000.00') && (${text}).includes('CGST + SGST')`, 10000), 'the bid total with GST did not follow the typing');

        await page.click('main form button[type=submit]', 0);
        expect(await page.until(js`/\/tenders\/\d+$/.test(location.pathname)`, 15000), 'saving did not open the new tender');
        expect(await page.until(js`(${text}).includes('Ten multipara monitors') && (${text}).includes('Identified')`, 10000), 'the new tender page does not show the tender');

        await page.evaluate(js`[...document.querySelectorAll('main button')].find((b) => b.textContent.includes('Start preparing the bid'))?.click()`);
        expect(await page.until(js`!!document.getElementById('m-note')`, 10000), 'starting to prepare did not open the dialog');
        await page.fill('#m-note', 'Go: we have the authorisation', 0);
        await page.click('[role=dialog] button[type=submit]', 0);
        expect(await page.until(js`(${text}).includes('The tender is now') && (${text}).includes('Preparing the bid')`, 15000), 'the tender did not move to preparing');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    // Installed base and buyback (HC2): a BDE records an old ventilator at a hospital, makes an upgrade offer from its page, and sees the suggested buyback and the net payable while typing.
    async 'upgrade offer: a machine at a hospital is recorded, an offer is made from it with the buyback suggested and the net payable worked out as it is typed'({ page, expect }) {
        expect(await page.signIn('bde.west@zenvanta.test'), 'the West BDE could not sign in (seed the demo data again)');
        const text = js`document.querySelector('main')?.innerText ?? ''`;
        await page.goto('/installed-base/create', 300);

        await page.fill('#mf-cust', 'Aarogyam', 0);
        expect(await page.until(js`[...document.querySelectorAll('main ul button')].some((b) => b.textContent.includes('Aarogyam'))`, 10000), 'searching for the hospital found nothing');
        await page.evaluate(js`[...document.querySelectorAll('main ul button')].find((b) => b.textContent.includes('Aarogyam')).click()`);
        expect(await page.until(js`!document.getElementById('mf-cust')`, 10000), 'picking the hospital did not fill it in');
        const branch = await page.evaluate(js`[...document.querySelectorAll('#mf-loc option')].find((o) => o.text.includes('Ahmedabad'))?.value ?? ''`);
        await page.fill('#mf-loc', branch, 0);
        await page.fill('#mf-item', 'ICU Ventilator', 0);
        expect(await page.until(js`[...document.querySelectorAll('main ul button')].some((b) => b.textContent.includes('ICU Ventilator'))`, 10000), 'searching for the ventilator found nothing');
        await page.evaluate(js`[...document.querySelectorAll('main ul button')].find((b) => b.textContent.includes('ICU Ventilator')).click()`);
        expect(await page.until(js`!document.getElementById('mf-item')`, 10000), 'picking the ventilator did not fill it in');
        await page.fill('#mf-serial', `BR-${Date.now()}`, 0);
        await page.fill('#mf-inst', '2019-06-01', 0);
        await page.fill('#mf-value', '900000', 0);
        await page.click('main form button[type=submit]', 0);
        expect(await page.until(js`/\/installed-base\/\d+$/.test(location.pathname) && (${text}).includes('Buyback today')`, 15000), 'saving did not open the machine with its buyback value');

        await page.evaluate(js`[...document.querySelectorAll('main a')].find((a) => a.textContent.includes('Make an upgrade offer'))?.click()`);
        expect(await page.until(js`location.pathname === '/installed-base/offers/create' && !!document.getElementById('bb0-m')`, 15000), 'the offer form did not open with the machine to take back');
        await page.fill('#on0-s', 'ICU Ventilator', 0);
        expect(await page.until(js`[...document.querySelectorAll('main ul button')].some((b) => b.textContent.includes('ICU Ventilator'))`, 10000), 'searching for the new ventilator found nothing');
        await page.evaluate(js`[...document.querySelectorAll('main ul button')].find((b) => b.textContent.includes('ICU Ventilator')).click()`);
        // the suggestion (from the price paid, its age and condition B) and the net payable are worked out on the server as the form changes
        expect(await page.until(js`(document.querySelector('[data-testid=bb-suggest-0]')?.innerText ?? '').includes('Suggested ₹')`, 10000), 'the buyback suggestion did not appear');
        expect(await page.until(js`/Net payable\s*₹\s*[1-9]/.test(document.querySelector('[data-testid=offer-totals]')?.innerText ?? '')`, 10000), 'the net payable was not worked out');

        await page.click('main form button[type=submit]', 0);
        expect(await page.until(js`/\/installed-base\/offers\/\d+$/.test(location.pathname) && (document.querySelector('[data-testid=offer-stage]')?.innerText ?? '').includes('Being made')`, 15000), 'saving did not open the new offer');
        const pdf = await page.evaluate(js`fetch(document.querySelector('[data-testid=offer-pdf]').href).then((r) => r.status + ' ' + r.headers.get('content-type'), (e) => String(e))`);
        expect(pdf === '200 application/pdf', `the offer PDF answered ${pdf}`);
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    // Books of account (A1): Accounts enters a payment by searching for the account; the Finance Controller approves it, which puts it in the books.
    async 'a payment voucher is entered, approved by another person and posted to the books'({ page, expect }) {
        const text = js`document.body.innerText.replace(/\s+/g, ' ')`;
        await page.signIn('accounts@zenvanta.test');
        await page.goto('/accounts/vouchers/new/payment', 500);
        const branch = await page.evaluate(js`[...document.querySelectorAll('#v-loc option')].find((o) => o.text.includes('Ahmedabad'))?.value ?? ''`);
        const bank = await page.evaluate(js`[...document.querySelectorAll('#v-headacc option')].find((o) => o.text.includes('HDFC'))?.value ?? ''`);
        expect(branch !== '' && bank !== '', 'the branch or the bank account is not offered');
        await page.fill('#v-loc', branch, 300);
        await page.fill('#v-headacc', bank, 900);
        await page.fill('#vl0-s', 'Office Rent', 0);
        expect(await page.until(js`[...document.querySelectorAll('main ul button')].some((b) => b.textContent.includes('Office Rent'))`, 10000), 'searching for the account found nothing');
        await page.evaluate(js`[...document.querySelectorAll('main ul button')].find((b) => b.textContent.includes('Office Rent')).click()`);
        expect(await page.until(js`!document.getElementById('vl0-s')`, 10000), 'picking the account did not fill the line');
        await page.fill('#vl0-a', '12500', 0);
        expect(await page.until(js`(${text}).includes('12,500.00')`, 10000), 'the total did not follow the typing');

        await page.click('main form button[type=submit]', 0);
        expect(await page.until(js`/\/accounts\/vouchers\/\d+$/.test(location.pathname)`, 15000), 'saving did not open the voucher');
        expect(await page.until(js`(${text}).includes('PV/AHD/') && (${text}).includes('saved as a draft')`, 10000), 'the saved voucher is not shown');
        const url = await page.evaluate(js`location.pathname`);

        await page.evaluate('window.confirm = () => true');
        await page.click('button[wire\\:click=submit]', 0);
        expect(await page.until(js`(${text}).includes('Pending')`, 15000), 'sending for approval did not make it pending');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);

        await page.signIn('finance@zenvanta.test');
        await page.goto(url, 700);
        // wait until Livewire has taken over the approval panel: on a slow server a click before that is lost (found with HC2's run)
        expect(await page.until(js`(() => { const b = [...document.querySelectorAll('button')].find((x) => x.getAttribute('wire:click') === 'approve'); return !!b && !!window.Livewire && window.Livewire.all().some((c) => c.el && c.el.contains(b)); })()`, 15000), 'the approval panel did not start');
        await page.click('button[wire\\:click=approve]', 0);
        expect(await page.until(js`(${text}).includes('Posted')`, 15000), 'approving did not post the voucher');

        await page.goto('/reports/trial-balance', 900);
        expect(await page.until(js`(${text}).includes('Office Rent') && (${text}).includes('Balanced')`, 10000), 'the trial balance does not show the account');
    },

    // Receivables (A2): the outstanding list, a customer's bills and statement PDF, and a receipt line that names bills and fills them oldest first.
    async 'outstanding: a customer’s open bills, the statement PDF, and a receipt set against the bills it names'({ page, expect }) {
        const text = js`document.body.innerText.replace(/\s+/g, ' ')`;
        await page.signIn('accounts@zenvanta.test');
        await page.goto('/accounts/outstanding', 700);
        // the column headings are set in capitals by CSS, and innerText reports them that way: match the heading without its case
        expect(await page.until(js`(${text}).includes('Shree Ganesh Engineering') && /over 90 days/i.test(${text})`, 10000), 'the outstanding list does not show the demo customer');
        // both opening bills are long overdue: ₹10,000 left on the older after the demo receipt of ₹60,000, and ₹50,000 on the newer
        expect(await page.until(js`[...document.querySelectorAll('main tr')].some((r) => r.innerText.includes('Shree Ganesh Engineering') && r.innerText.includes('60,000.00'))`, 5000), 'the customer’s overdue opening bills are not over 90 days');

        const party = await page.evaluate(js`[...document.querySelectorAll('main a')].find((a) => a.textContent.includes('Shree Ganesh Engineering'))?.getAttribute('href') ?? ''`);
        expect(party !== '', 'the customer is not a link');
        await page.goto(party, 700);
        expect(await page.until(js`(${text}).includes('OB/ZEN/0433') && (${text}).includes('Open bills')`, 10000), 'the customer’s open bills are not shown');
        const pdf = await page.evaluate(js`fetch([...document.querySelectorAll('main a')].find((a) => a.textContent.includes('Statement (PDF)')).href).then((r) => r.status + ' ' + r.headers.get('content-type'), (e) => String(e))`);
        expect(pdf === '200 application/pdf', `the statement PDF answered ${pdf}`);

        await page.goto('/accounts/vouchers/new/receipt', 500);
        const bank = await page.evaluate(js`[...document.querySelectorAll('#v-headacc option')].find((o) => o.text.includes('HDFC'))?.value ?? ''`);
        await page.fill('#v-headacc', bank, 900);
        await page.fill('#vl0-s', 'Shree Ganesh', 0);
        expect(await page.until(js`[...document.querySelectorAll('main ul button')].some((b) => b.textContent.includes('Shree Ganesh'))`, 10000), 'searching for the customer found nothing');
        await page.evaluate(js`[...document.querySelectorAll('main ul button')].find((b) => b.textContent.includes('Shree Ganesh')).click()`);
        expect(await page.until(js`!!document.getElementById('vb0-m')`, 10000), 'the line on a customer offers no bill choice');
        await page.fill('#vl0-a', '15000', 900);
        await page.fill('#vb0-m', 'named', 0);
        expect(await page.until(js`[...document.querySelectorAll('input[id^=vb0-b]')].length > 0`, 10000), 'choosing named bills did not list the customer’s bills');
        await page.evaluate(js`[...document.querySelectorAll('main button')].find((b) => b.textContent.includes('Fill oldest first')).click()`);
        expect(await page.until(js`[...document.querySelectorAll('input[id^=vb0-b]')].reduce((s, i) => s + Number(i.value || 0), 0) === 15000`, 10000), 'filling oldest first did not spread the amount over the bills');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },

    // Automatic posting (A3a): the demo company posts its sales from the day the books begin; a sales voucher links back to its invoice and the invoice to it.
    async 'automatic posting: the accounts and start are set, and an invoice and its sales voucher point at each other'({ page, expect }) {
        const text = js`document.body.innerText.replace(/\s+/g, ' ')`;
        await page.signIn('accounts@zenvanta.test');
        await page.goto('/accounts/posting', 700);
        expect(await page.until(js`(${text}).includes('Not in the books yet') && (${text}).includes('Output CGST')`, 10000), 'the Automatic posting page did not open');
        expect(await page.evaluate(js`document.getElementById('p-from')?.value ?? ''`) !== '', 'the demo company has no start day');

        await page.goto('/accounts/vouchers', 700);
        const voucher = await page.evaluate(js`[...document.querySelectorAll('main tr')].find((r) => /automatic/.test(r.innerText) && r.innerText.includes('Sales'))?.querySelector('a')?.pathname ?? ''`);
        expect(voucher !== '', 'no automatic sales voucher is listed');
        await page.goto(voucher, 700);
        expect(await page.until(js`(${text}).includes('made automatically') && (${text}).includes('Made automatically from')`, 10000), 'the voucher does not say where it came from');
        const invoice = await page.evaluate(js`[...document.querySelectorAll('main a')].find((a) => /\/sales\/invoices\/\d+$/.test(a.pathname))?.pathname ?? ''`);
        expect(invoice !== '', 'the voucher does not link to its invoice');

        await page.goto(invoice, 700);
        expect(await page.until(js`(document.querySelector('[data-in-books]')?.innerText ?? '').includes('In the books')`, 10000), 'the invoice does not show its voucher');
        expect(page.problems().length === 0, `script errors: ${page.problems().join('; ')}`);
    },
};

// ---- runner -----------------------------------------------------------------------------------------------------

const browser = await Browser.launch();
let failed = 0;

try {
    for (const [name, check] of Object.entries(checks)) {
        if (only && !name.toLowerCase().includes(only)) {
            continue;
        }

        const failures = [];
        const expect = (condition, what) => { if (!condition) { failures.push(what); } };
        const page = await browser.page(origin);
        const started = Date.now();
        let note = '';

        try {
            note = (await check({ page, expect })) ?? '';
            failures.push(...page.problems().map((problem) => `in the browser: ${problem}`));
        } catch (error) {
            if (error instanceof Skipped) {
                console.log(`  SKIP  ${name}\n        ${error.message}`);
                continue;
            }
            failures.push(`the check itself failed: ${error.message}`);
        } finally {
            // never leave a check's tab running behind the next one (a skipped check too: `continue` passes through here)
            await page.close();
        }

        const seconds = ((Date.now() - started) / 1000).toFixed(1);
        if (failures.length === 0) {
            console.log(`  PASS  ${name}${note ? ` (${note})` : ''}  ${seconds}s`);
        } else {
            failed++;
            console.log(`  FAIL  ${name}  ${seconds}s\n        - ${failures.join('\n        - ')}`);
        }
    }
} finally {
    await browser.close();
}

console.log(failed === 0 ? '\nBrowser checks passed.' : `\n${failed} browser check(s) failed.`);
process.exit(failed === 0 ? 0 : 1);
