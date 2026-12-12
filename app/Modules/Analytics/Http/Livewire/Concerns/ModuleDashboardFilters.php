<?php

namespace App\Modules\Analytics\Http\Livewire\Concerns;

use App\Modules\Analytics\Services\AnalyticsFilter;
use App\Modules\Shared\Models\Location;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Url;

/**
 * The period and branch of a module dashboard (production, purchase, inventory), kept in the address. Both are re-read and re-checked on every render: an unknown period falls back
 * to this month, a branch the person does not work in to all their branches (`Location::query()` is branch-scoped). The periods are the analytics presets, without a custom range.
 */
trait ModuleDashboardFilters
{
    #[Url(as: 'range')]
    public string $range = 'this_month';

    #[Url(as: 'branch')]
    public string $branch = '';

    /** @return array<string, string> */
    protected function periods(): array
    {
        return array_diff_key(AnalyticsFilter::PRESETS, ['custom' => true]);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} from, to and the period's label */
    protected function window(): array
    {
        $periods = $this->periods();
        $range = array_key_exists($this->range, $periods) ? $this->range : 'this_month';
        [$from, $to] = AnalyticsFilter::preset($range, CarbonImmutable::today());

        return [$from, $to, $periods[$range]];
    }

    /** @return array<int, string> the branches the person works in, by name */
    protected function branchOptions(): array
    {
        return Location::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /** @param  array<int, string>  $branches */
    protected function chosenBranch(array $branches): ?int
    {
        return ctype_digit($this->branch) && array_key_exists((int) $this->branch, $branches) ? (int) $this->branch : null;
    }
}
