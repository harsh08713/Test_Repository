<?php

namespace App\Modules\Inventory\Http\Livewire;

use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Start a stock count: the branch, the date, what it covers and whether it is blind. The snapshot of the books is taken when it is saved (StockCountService). */
#[Title('Start a stock count')]
class StockCountForm extends Component
{
    public string $locationId = '';

    public string $countDate = '';

    public string $scope = 'all';

    public string $itemGroupId = '';

    public string $cycleDays = '';

    public string $maxItems = '50';

    public bool $blind = true;

    public string $remarks = '';

    public function mount(SettingsService $settings): void
    {
        Gate::authorize('create', StockCount::class);

        $this->countDate = today()->toDateString();
        $this->cycleDays = (string) $settings->get('stock_count.cycle_days');

        $branches = Location::query()->where('status', 'active')->pluck('id');

        if ($branches->count() === 1) {
            $this->locationId = (string) $branches->first();
        }
    }

    public function save(StockCountService $service): void
    {
        Gate::authorize('create', StockCount::class);
        $this->resetErrorBag();

        try {
            $made = $service->create([
                'location_id' => $this->locationId, 'count_date' => $this->countDate, 'scope' => $this->scope, 'item_group_id' => $this->itemGroupId,
                'cycle_days' => $this->cycleDays, 'max_items' => $this->maxItems, 'blind' => $this->blind, 'remarks' => $this->remarks,
            ], Auth::user());
        } catch (ValidationException $e) {
            $map = ['location_id' => 'locationId', 'count_date' => 'countDate', 'item_group_id' => 'itemGroupId', 'cycle_days' => 'cycleDays', 'max_items' => 'maxItems'];

            foreach ($e->errors() as $field => $messages) {
                $this->addError($map[$field] ?? $field, $messages[0]);
            }

            return;
        } catch (StockException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        $lines = $made['count']->lines()->count();
        session()->flash('status', "Count {$made['count']->count_number} started with ".number_format($lines).' '.($lines === 1 ? 'line' : 'lines').'.'
            .($made['skipped'] > 0 ? ' '.number_format($made['skipped']).' left out: already on another open count.' : ''));
        $this->redirectRoute('inventory.counts.show', ['stockCount' => $made['count']->id], navigate: true);
    }

    public function render(): View
    {
        return view('inventory.counts.form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'groups' => ItemGroup::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'scopes' => StockCount::SCOPES,
        ]);
    }
}
