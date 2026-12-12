<?php

namespace App\Modules\Shared\View\Components;

use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\View\Component;
use Illuminate\View\View;

/**
 * Control to switch the active company and the default branch for new documents. It sits in the header from 1024 px and in the menu drawer on a
 * phone or tablet (`stacked`: one field under the other, light text on the dark drawer); `prefix` keeps the two copies' field ids apart.
 */
class ContextSwitcher extends Component
{
    public function __construct(public string $prefix = 'ctx', public bool $stacked = false) {}

    public function render(): View
    {
        $tenant = app(TenantContext::class);

        return view('shared.context-switcher', [
            'companies' => Company::query()->orderBy('name')->get(['id', 'name']),
            'locations' => Location::query()->orderBy('name')->get(['id', 'name', 'code']),
            'activeCompanyId' => $tenant->activeCompanyId(),
            'activeLocationId' => $tenant->activeLocationId(),
        ]);
    }
}
