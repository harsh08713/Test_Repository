<?php

use App\Modules\Shared\Http\Livewire\AppTabs;
use App\Modules\Shared\Services\NavigationMenu;
use App\Modules\Shared\Services\PermissionRegistry;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/*
 * The tabs at the bottom of a phone or tablet screen (docs/pwa.md): four screens of the person's own menu — the standard ones for their everyday work,
 * or the ones they chose on "Phone tabs" — and what the layout draws around them (the drawer with company and branch, the one-row header). What a
 * browser does with them (shown under 1024 px, out of the keyboard's way, the drawer as a dialog) is checked by tests/Browser/run.mjs.
 */

beforeEach(function () {
    $this->company = makeCompany('ACME', ['name' => 'Acme Industries']);
    $this->menu = app(NavigationMenu::class);
});

function tabKeys(array $tabs): array
{
    return array_column($tabs, 'key');
}

it('names only real menu entries in its configuration', function () {
    $menuKeys = [];
    foreach (config('zenvanta.navigation') as $section) {
        foreach ($section['items'] as $item) {
            if (! ($item['soon'] ?? false)) {
                $menuKeys[] = NavigationMenu::keyOf($item);
            }
        }
    }

    $config = config('zenvanta.mobile_tabs');
    $named = array_merge(['dashboard'], $config['fill'], array_keys($config['labels']), ...array_column($config['kits'], 'tabs'));

    foreach (array_unique($named) as $key) {
        expect(in_array($key, $menuKeys, true))->toBeTrue("mobile_tabs names {$key}, which is not on the menu");
    }

    foreach ($config['kits'] as $kit) {
        expect(count($kit['tabs']))->toBeLessThanOrEqual(NavigationMenu::TABS - 1);
    }
});

it('builds exactly the menu that asking the Gate item by item would build, for every role', function () {
    // NavigationMenu reads a person's permission names once instead of calling can() for each of ~130 entries (0.4 s a page); the answers must not differ
    foreach (array_keys(PermissionRegistry::defaultRoles()) as $role) {
        $user = makeUser([$role], [$this->company]);
        $expected = [];

        foreach (config('zenvanta.navigation') as $section) {
            foreach ($section['items'] as $item) {
                $routeOk = ($item['soon'] ?? false) || (! empty($item['route']) && Route::has($item['route']));
                $allowed = collect((array) ($item['can'] ?? []))->every(fn (string $p) => $user->can($p));

                if ($routeOk && $allowed) {
                    $expected[] = $item['label'];
                }
            }
        }

        $built = collect(app(NavigationMenu::class)->for($user))->flatMap(fn (array $s) => array_column($s['items'], 'label'))->all();

        expect($built)->toBe($expected, "the menu of {$role} differs from the Gate's answers");
    }
});

it('gives each kind of work the standard tabs for it, Home first, from what the person may open', function (string $role, array $expected) {
    $user = makeUser([$role], [$this->company]);

    expect(tabKeys($this->menu->tabs($user)))->toBe($expected);
})->with([
    'field sales' => ['BDE / Field Salesperson', ['dashboard', 'field.today', 'crm.leads.index', 'crm.followups.index']],
    'tele-caller' => ['Tele-caller', ['dashboard', 'calls.mine', 'crm.leads.index', 'crm.followups.index']],
    'technician' => ['Maintenance Technician', ['dashboard', 'maintenance.orders.index', 'inventory.scan', 'approvals.index']],
    'inspector' => ['Quality Inspector', ['dashboard', 'quality.inspections.index', 'quality.ncrs.index', 'inventory.scan']],
    'production' => ['Production Operator', ['dashboard', 'production.orders.index', 'maintenance.orders.index', 'inventory.scan']],
    'tickets' => ['Operations User', ['dashboard', 'support.tickets.index', 'approvals.index', 'workspace.tasks.index']],
    'stores' => ['Inventory User', ['dashboard', 'inventory.scan', 'inventory.stock', 'procurement.grns.index']],
    'purchase' => ['Purchase User', ['dashboard', 'procurement.orders.index', 'procurement.grns.index', 'approvals.index']],
    'HR' => ['HR Manager', ['dashboard', 'hr.employees.index', 'hr.team-leave', 'approvals.index']],
    'approver' => ['Approver', ['dashboard', 'approvals.index', 'sales.quotations.index', 'sales.orders.index']],
    'accounts' => ['Accounts User', ['dashboard', 'analytics.dashboard', 'approvals.index', 'reports.index']],
    'CAPA owner' => ['CAPA Owner', ['dashboard', 'loss.actions.index', 'loss.incidents.index', 'approvals.index']],
]);

it('tops a short kit up from the everyday screens and never shows a screen twice', function () {
    // the technician's kit names Tasks, which the role cannot open: the next everyday screen takes its place
    $tabs = tabKeys($this->menu->tabs(makeUser(['Maintenance Technician'], [$this->company])));

    expect($tabs)->not->toContain('workspace.tasks.index')
        ->and(count($tabs))->toBe(count(array_unique($tabs)));
});

it('uses the person’s own choice, in their order, and drops what they can no longer open', function () {
    $user = makeUser(['Tele-caller'], [$this->company]);
    $user->forceFill(['app_tabs' => ['crm.followups.index', 'admin.users.index', 'calls.mine', 'crm.followups.index', 42, 'no.such.route']])->save();

    // Users is not on a tele-caller's menu, the duplicate and the junk are ignored
    expect(tabKeys($this->menu->tabs($user->fresh())))->toBe(['crm.followups.index', 'calls.mine']);

    // a choice that names nothing they may open falls back to the standard tabs
    $user->forceFill(['app_tabs' => ['admin.users.index']])->save();
    expect(tabKeys($this->menu->tabs($user->fresh())))->toBe(['dashboard', 'calls.mine', 'crm.leads.index', 'crm.followups.index']);
});

it('shows at most four screens, with a short label where one is set', function () {
    $user = makeUser(['Company Admin'], [$this->company]);
    $user->forceFill(['app_tabs' => ['crm.leads.index', 'crm.deals.index', 'sales.orders.index', 'inventory.stock', 'reports.index']])->save();

    $tabs = $this->menu->tabs($user->fresh());

    expect(tabKeys($tabs))->toBe(['crm.leads.index', 'crm.deals.index', 'sales.orders.index', 'inventory.stock'])
        ->and(array_column($tabs, 'label'))->toBe(['Leads', 'Deals', 'Orders', 'Stock']);
});

it('keeps a screen with parameters apart from its siblings', function () {
    $user = makeUser(['Company Admin'], [$this->company]);
    $user->forceFill(['app_tabs' => ['analytics.page?page=top-products']])->save();

    $tab = $this->menu->tabs($user->fresh())[0];

    expect($tab['key'])->toBe('analytics.page?page=top-products')
        ->and($tab['label'])->toBe('Top products')
        ->and($tab['url'])->toBe(route('analytics.page', ['page' => 'top-products']));
});

it('lets a person choose their tabs from their own menu and go back to the standard ones', function () {
    $user = makeUser(['Tele-caller'], [$this->company]);

    Livewire::actingAs($user)->test(AppTabs::class)
        ->assertSet('picks', ['dashboard', 'calls.mine', 'crm.leads.index', 'crm.followups.index'])
        ->set('picks', ['crm.followups.index', '', 'calls.mine', ''])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('account.tabs'));

    expect($user->fresh()->app_tabs)->toBe(['crm.followups.index', 'calls.mine']);

    Livewire::actingAs($user->fresh())->test(AppTabs::class)->call('useStandard');

    expect($user->fresh()->app_tabs)->toBeNull();
});

it('refuses a screen that is not on the person’s menu, the same screen twice, and no screen at all', function () {
    $user = makeUser(['Tele-caller'], [$this->company]);
    $page = fn () => Livewire::actingAs($user)->test(AppTabs::class);

    $page()->set('picks', ['admin.users.index', '', '', ''])->call('save')->assertHasErrors('picks.0');
    $page()->set('picks', ['calls.mine', 'calls.mine', '', ''])->call('save')->assertHasErrors('picks');
    $page()->set('picks', ['', '', '', ''])->call('save')->assertHasErrors('picks');
    $page()->set('picks', ['calls.mine', '', '', '', 'crm.leads.index'])->call('save')->assertHasErrors('picks');

    expect($user->fresh()->app_tabs)->toBeNull();
});

it('changes only the person’s own tabs', function () {
    $mine = makeUser(['Tele-caller'], [$this->company]);
    $theirs = makeUser(['Tele-caller'], [$this->company]);

    Livewire::actingAs($mine)->test(AppTabs::class)->set('picks', ['crm.leads.index', '', '', ''])->call('save');

    expect($mine->fresh()->app_tabs)->toBe(['crm.leads.index'])
        ->and($theirs->fresh()->app_tabs)->toBeNull();
});

it('draws the tabs on every signed-in page, marks the current one, and ends with Menu', function () {
    $user = makeUser(['Tele-caller'], [$this->company]);

    $page = $this->actingAs($user)->get(route('crm.leads.index'))->assertOk();

    $page->assertSee('id="app-tabs"', false)
        ->assertSee('data-tab="calls.mine"', false)
        ->assertSee('data-tab="menu"', false)
        ->assertSeeInOrder(['data-tab="dashboard"', 'data-tab="calls.mine"', 'data-tab="crm.leads.index"', 'data-tab="crm.followups.index"', 'data-tab="menu"'], false);

    expect($page->getContent())->toMatch('/data-tab="crm\.leads\.index"[^>]*\s+aria-current="page"/')
        ->and($page->getContent())->not->toMatch('/data-tab="calls\.mine"[^>]*\s+aria-current="page"/');
});

it('keeps the header to one row on a phone: company and branch sit in the menu drawer, the header copy only from 1024 px', function () {
    $second = makeCompany('BETA', ['name' => 'Beta Works']);
    $user = makeUser(['Tele-caller'], [$this->company, $second]);

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

    expect($html)->toContain('id="nav-ctx-company"')->toContain('id="ctx-company"')   // two copies, ids kept apart
        ->and($html)->toContain('Working in')
        ->and($html)->toMatch('/<div class="hidden lg:block">\s*<form method="POST" action="'.preg_quote(route('context.switch'), '/').'"/');
});

it('offers the Phone tabs page from the account menu and the drawer, and shows it to anyone signed in', function () {
    $user = makeUser(['CAPA Owner'], [$this->company]);

    $this->actingAs($user)->get(route('dashboard'))->assertSee('Phone tabs')->assertSee('Choose the tabs at the bottom');
    $this->actingAs($user)->get(route('account.tabs'))->assertOk()->assertSee('How the bar will look')->assertSee('data-tab-preview', false);
});

it('gives an installed app a back button instead of nothing', function () {
    $user = makeUser(['Tele-caller'], [$this->company]);

    $this->actingAs($user)->get(route('dashboard'))->assertSee('data-app-back', false)->assertSee('x-show="installed && canGoBack"', false);
});
