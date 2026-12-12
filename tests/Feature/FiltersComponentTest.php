<?php

use Illuminate\Support\Facades\Blade;

/*
 * <x-filters> (resources/views/components/filters.blade.php): the filters of a list, behind one button on a phone. What the browser does with
 * it (hidden until pressed, kept open while one is used, no button from tablet width) is checked by tests/Browser/run.mjs.
 */

function filtersHtml(int $active): string
{
    return Blade::render('<x-filters :active="$n" id="t-filters"><x-slot:primary><input id="the-search"></x-slot:primary><select id="the-owner"></select></x-filters>', ['n' => $active]);
}

it('keeps the primary field outside the panel and puts every other field inside it', function () {
    $html = filtersHtml(0);

    $panelAt = strpos($html, 'id="t-filters"');
    expect($panelAt)->not->toBeFalse()
        ->and(strpos($html, 'id="the-search"'))->toBeLessThan($panelAt)    // always on the screen
        ->and(strpos($html, 'id="the-owner"'))->toBeGreaterThan($panelAt); // behind the button on a phone
});

it('names the panel on its button and says nothing about a count when no filter is set', function () {
    $html = filtersHtml(0);

    expect($html)->toContain('aria-controls="t-filters"')->toContain('sm:hidden')   // the button exists only below tablet width
        ->and($html)->not->toContain('badge');
});

it('shows how many filters are set', function () {
    expect(filtersHtml(3))->toMatch('/<span class="badge[^"]*">\s*3\s*<\/span>/');
});

it('is hidden on a phone until opened, so a page never flashes the whole panel before the script starts', function () {
    $html = filtersHtml(0);

    // hidden by its own class (not by script), shown by "open" on a phone, laid out in line from tablet width
    expect($html)->toMatch('/id="t-filters"[^>]*class="hidden [^"]*sm:contents"/')->toContain("'max-sm:grid': open");
});

it('counts the filter values that are set when it is given them, ignoring empty ones', function () {
    $html = Blade::render('<x-filters :values="$v" id="t-filters"><select id="the-owner"></select></x-filters>', ['v' => ['5', '', null, false, [], 'open', '0']]);

    // '5', 'open' and '0' are set; '', null, false and [] are "any"
    expect($html)->toMatch('/<span class="badge[^"]*">\s*3\s*<\/span>/');
});

it('keeps the search beside the Filters button on a phone and in line with the others from tablet width', function () {
    $html = filtersHtml(0);

    // a wrapper that shares the phone row with the button (flex-1) and disappears from tablet width (sm:contents)
    expect($html)->toMatch('/<div class="flex min-w-0 flex-1 gap-3 sm:contents items-center">\s*<input id="the-search">/')
        ->and($html)->toContain('filters-panel');
});

it('is used by every list whose bar holds a search and two or more other filters', function () {
    // the lists moved over in Phase 17's phone slice (docs/pwa.md); a new list with that many filters should use it too
    foreach (['crm/leads/list', 'crm/deals/list', 'crm/followups/list', 'support/list', 'loss/list', 'calls/list', 'hr/employees', 'masters/rates/list',
        'marketing/messages', 'workspace/tasks/list', 'sales/quotations/list', 'sales/orders/list', 'sales/returns/list', 'documents/list',
        'maintenance/order-list', 'shared/audit/index', 'masters/ledgers/list', 'masters/items/list', 'inventory/movements', 'inventory/counts/list',
        'quality/ncr-list', 'job-work/list', 'procurement/order-list'] as $view) {
        expect(file_get_contents(resource_path("views/{$view}.blade.php")))->toContain('<x-filters');
    }
});
