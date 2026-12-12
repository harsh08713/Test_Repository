<?php

namespace App\Modules\InstalledBase\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Models\UpgradeOffer;
use App\Modules\InstalledBase\Models\UpgradeOfferBuyback;
use App\Modules\InstalledBase\Services\BuybackValuer;
use App\Modules\InstalledBase\Services\UpgradeOfferService;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Exceptions\RateNotFoundException;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Masters\Services\RateService;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Make (or change a draft of) an upgrade offer: the customer, the new machines (priced from the rate master; a different rate needs the override right and a
 * reason) and the customer's machines to take back (valued from age and condition; more needs a reason). The figures are worked out live by
 * UpgradeOfferService::preview(); the save checks everything again.
 */
#[Title('Upgrade offer')]
class OfferForm extends Component
{
    public const DEFAULT_TERMS = "Prices are before GST, which is charged as shown.\nThe buyback value is paid by adjusting it against your payment for the new machines; the new machines are invoiced at their full price.\nOld machines are collected by us when the new ones are installed.\nDelivery and installation within 4–6 weeks of the order. Warranty as per the manufacturer.";

    #[Locked]
    public ?int $offerId = null;

    public string $locationId = '';

    public string $customerId = '';

    public string $customerLabel = '';

    public string $customerSearch = '';

    public string $ownerId = '';

    public string $offerDate = '';

    public string $validUntil = '';

    public string $placeOfSupply = '';

    public string $terms = self::DEFAULT_TERMS;

    public string $remarks = '';

    /** @var list<array<string, string>> */
    public array $rows = [];

    /** @var list<array<string, string>> */
    public array $buybacks = [];

    public function mount(?int $editing = null): void
    {
        $this->offerDate = now()->toDateString();
        $this->validUntil = now()->addDays(30)->toDateString();

        if ($editing !== null) {
            $offer = UpgradeOffer::query()->with(['items', 'buybacks'])->findOrFail($editing);
            Gate::authorize('update', $offer);

            $this->offerId = $offer->id;
            $this->locationId = (string) $offer->location_id;
            $this->customerId = (string) $offer->customer_ledger_id;
            $this->customerLabel = $offer->customer_name;
            $this->ownerId = (string) $offer->owner_id;
            $this->offerDate = $offer->offer_date->toDateString();
            $this->validUntil = $offer->valid_until->toDateString();
            $this->placeOfSupply = $offer->place_of_supply;
            $this->terms = (string) $offer->terms;
            $this->remarks = (string) $offer->remarks;
            $this->rows = $offer->items->map(fn ($l) => [
                'key' => Str::random(6), 'item_id' => (string) $l->item_id, 'item_label' => $l->item_name, 'search' => '', 'unit_id' => (string) $l->unit_id,
                'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'), 'rate' => $l->isOverridden() ? rtrim(rtrim((string) $l->rate, '0'), '.') : '', 'rate_reason' => (string) $l->rate_reason,
            ])->all() ?: [$this->blankRow()];
            $this->buybacks = $offer->buybacks->map(fn ($b) => [
                'key' => Str::random(6), 'installed_machine_id' => (string) $b->installed_machine_id, 'condition' => $b->condition,
                'buyback_value' => (string) $b->buyback_value, 'value_reason' => (string) $b->value_reason,
            ])->all();

            return;
        }

        Gate::authorize('create', UpgradeOffer::class);
        $this->rows = [$this->blankRow()];
        $this->ownerId = (string) Auth::id();
        $this->locationId = (string) (app(TenantContext::class)->activeLocationId() ?? '');

        // "Make an upgrade offer" on a machine's page: its customer, its branch and the machine to take back
        $customer = (string) request()->query('customer', '');
        $machine = (string) request()->query('machine', '');

        if (ctype_digit($customer)) {
            $this->pickCustomer((int) $customer);
        }

        if (ctype_digit($machine) && ($m = InstalledMachine::query()->find((int) $machine)) !== null && (string) $m->customer_ledger_id === $this->customerId && $m->inService()) {
            $this->locationId = $this->locationId === '' ? (string) $m->location_id : $this->locationId;
            $this->buybacks = [$this->blankBuyback((string) $m->id)];
        }
    }

    /** @return array<string, string> */
    private function blankRow(): array
    {
        return ['key' => Str::random(6), 'item_id' => '', 'item_label' => '', 'search' => '', 'unit_id' => '', 'quantity' => '1', 'rate' => '', 'rate_reason' => ''];
    }

    /** @return array<string, string> */
    private function blankBuyback(string $machineId = ''): array
    {
        return ['key' => Str::random(6), 'installed_machine_id' => $machineId, 'condition' => 'b', 'buyback_value' => '', 'value_reason' => ''];
    }

    public function pickCustomer(int $id): void
    {
        $ledger = app(LedgerLookup::class)->usable($id, LedgerType::Customer);

        if ($ledger !== null) {
            $this->customerId = (string) $ledger->id;
            $this->customerLabel = $ledger->name;
            $this->customerSearch = '';
            $this->buybacks = [];
        }
    }

    public function clearCustomer(): void
    {
        $this->customerId = '';
        $this->customerLabel = '';
        $this->buybacks = [];
    }

    public function addRow(): void
    {
        if (count($this->rows) < UpgradeOfferService::MAX_LINES) {
            $this->rows[] = $this->blankRow();
        }
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows) ?: [$this->blankRow()];
    }

    public function pickItem(int $index, int $id): void
    {
        $item = app(ItemLookup::class)->usable($id);

        if ($item !== null && isset($this->rows[$index])) {
            $this->rows[$index] = [...$this->rows[$index], 'item_id' => (string) $item->id, 'item_label' => trim($item->code.' · '.$item->name), 'unit_id' => (string) $item->base_unit_id, 'search' => ''];
        }
    }

    public function clearItem(int $index): void
    {
        if (isset($this->rows[$index])) {
            $this->rows[$index] = [...$this->rows[$index], 'item_id' => '', 'item_label' => '', 'unit_id' => '', 'search' => ''];
        }
    }

    public function addBuyback(): void
    {
        $this->buybacks[] = $this->blankBuyback();
    }

    public function removeBuyback(int $index): void
    {
        unset($this->buybacks[$index]);
        $this->buybacks = array_values($this->buybacks);
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return [
            'location_id' => $this->locationId, 'customer_ledger_id' => $this->customerId, 'owner_id' => $this->ownerId, 'offer_date' => $this->offerDate,
            'valid_until' => $this->validUntil, 'place_of_supply' => $this->placeOfSupply, 'terms' => $this->terms, 'remarks' => $this->remarks,
            'items' => $this->rows, 'buybacks' => $this->buybacks,
        ];
    }

    public function save(UpgradeOfferService $service): void
    {
        $this->resetErrorBag();

        try {
            if ($this->offerId !== null) {
                $offer = UpgradeOffer::query()->findOrFail($this->offerId);
                Gate::authorize('update', $offer);
                $offer = $service->update($offer, $this->input(), Auth::user());
            } else {
                Gate::authorize('create', UpgradeOffer::class);
                $offer = $service->create($this->input(), Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', "Upgrade offer {$offer->offer_number} saved. Send it for approval when it is ready.");
        $this->redirectRoute('installed-base.offers.show', $offer, navigate: false);
    }

    public function render(UpgradeOfferService $service): View
    {
        $lookup = app(ItemLookup::class);
        $itemUnits = [];
        $results = [];

        foreach ($this->rows as $i => $row) {
            if (ctype_digit($row['item_id'] ?? '') && ($item = $lookup->usable((int) $row['item_id'])) !== null) {
                $itemUnits[$i] = collect([$item->baseUnit, ...$item->uoms->map->unit])->filter()->unique('id')->mapWithKeys(fn ($u) => [$u->id => "{$u->name} ({$u->code})"])->all();
            }

            if (trim($row['search'] ?? '') !== '') {
                $results[$i] = $lookup->search($row['search'], 6)->map(fn ($h) => ['id' => $h->id, 'label' => trim($h->code.' · '.$h->name)])->all();
            }
        }

        $companyId = (int) app(TenantContext::class)->activeCompanyId();
        $tenant = app(TenantContext::class);
        $preview = $service->preview($this->input(), Auth::user());
        $on = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->offerDate) === 1 ? CarbonImmutable::parse($this->offerDate) : CarbonImmutable::today();

        // shown beside each line while typing, whatever else is still missing: the list rate, and what each old machine would fetch
        $listRates = [];

        foreach ($this->rows as $i => $row) {
            if (ctype_digit($row['item_id'] ?? '') && ctype_digit($row['unit_id'] ?? '') && ctype_digit($this->locationId)) {
                try {
                    $listRates[$i] = app(RateService::class)->getRate((int) $row['item_id'], (int) $this->locationId, (int) $row['unit_id'], $on)->rate;
                } catch (RateNotFoundException $e) {
                    $listRates[$i] = $e->getMessage();
                } catch (\InvalidArgumentException) {
                    $listRates[$i] = null;
                }
            }
        }

        $suggested = [];

        foreach ($this->buybacks as $i => $b) {
            $machine = ctype_digit($b['installed_machine_id'] ?? '') ? InstalledMachine::query()->find((int) $b['installed_machine_id']) : null;

            if ($machine !== null && array_key_exists($b['condition'] ?? '', UpgradeOfferBuyback::CONDITIONS)) {
                $suggested[$i] = app(BuybackValuer::class)->suggest($machine, $b['condition'], $on, ctype_digit($this->locationId) ? (int) $this->locationId : (int) $machine->location_id);
            }
        }

        return view('installed-base.offer-form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'states' => State::query()->where('status', 'active')->orderBy('name')->pluck('name', 'gst_code')->all(),
            'owners' => User::permission('upgrade_offer.edit')->where('is_active', true)->orderBy('name')->get(['users.id', 'users.name'])
                ->filter(fn (User $u) => $tenant->userCanAccessCompany($u, $companyId))->pluck('name', 'id')->all(),
            'customers' => trim($this->customerSearch) === '' ? [] : app(LedgerLookup::class)->search(LedgerType::Customer, $this->customerSearch, 8)->map(fn ($l) => ['id' => $l->id, 'name' => $l->name])->all(),
            'machines' => ctype_digit($this->customerId) ? InstalledMachine::query()->where('customer_ledger_id', (int) $this->customerId)->whereIn('state', InstalledMachine::IN_SERVICE)
                ->orderBy('installed_on')->get()->mapWithKeys(fn (InstalledMachine $m) => [$m->id => $m->label()])->all() : [],
            'conditions' => UpgradeOfferBuyback::CONDITIONS,
            'preview' => $preview,
            'suggested' => $suggested,
            'listRates' => $listRates,
            'itemUnits' => $itemUnits,
            'results' => $results,
            'editing' => $this->offerId !== null,
            'max' => UpgradeOfferService::MAX_LINES,
        ]);
    }
}
