<?php

namespace App\Modules\Tenders\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\LedgerAddress;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Tenders\Models\Tender;
use App\Modules\Tenders\Services\TenderService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Enter a tender (or change a draft bid): where it was published, the buyer, the dates, the money it asks for and the items with our rates. The figures are
 * worked out live by TenderService::preview() — the same arithmetic the save uses — and TenderService checks every value again whatever was sent.
 */
#[Title('Tender')]
class TenderForm extends Component
{
    #[Locked]
    public ?int $tenderId = null;

    public string $locationId = '';

    public string $portal = 'gem';

    public string $referenceNo = '';

    public string $buyerType = 'government_hospital';

    public string $buyerLedgerId = '';

    public string $buyerLabel = '';

    public string $buyerSearch = '';

    public string $buyerName = '';

    public string $department = '';

    public string $buyerCity = '';

    public string $placeOfSupply = '';

    public string $title = '';

    public string $scope = '';

    public string $ownerId = '';

    public string $publishedOn = '';

    public string $prebidAt = '';

    public string $dueAt = '';

    public string $opensAt = '';

    public string $estimatedValue = '';

    public string $emdAmount = '';

    public string $emdMode = '';

    public string $tenderFee = '';

    public string $remarks = '';

    /** @var list<array<string, string>> */
    public array $rows = [];

    public function mount(?int $editing = null): void
    {
        if ($editing !== null) {
            $tender = Tender::query()->with('items')->findOrFail($editing);
            Gate::authorize('update', $tender);

            $this->tenderId = $tender->id;
            $this->locationId = (string) $tender->location_id;
            $this->portal = $tender->portal;
            $this->referenceNo = (string) $tender->reference_no;
            $this->buyerType = $tender->buyer_type;
            $this->buyerLedgerId = (string) $tender->buyer_ledger_id;
            $this->buyerLabel = $tender->buyer_ledger_id === null ? '' : (string) $tender->buyer()->value('name');
            $this->buyerName = $tender->buyer_name;
            $this->department = (string) $tender->department;
            $this->buyerCity = (string) $tender->buyer_city;
            $this->placeOfSupply = $tender->place_of_supply;
            $this->title = $tender->title;
            $this->scope = (string) $tender->scope;
            $this->ownerId = (string) $tender->owner_id;
            $this->publishedOn = (string) $tender->published_on?->toDateString();
            $this->prebidAt = (string) $tender->prebid_at?->format('Y-m-d\TH:i');
            $this->dueAt = $tender->due_at->format('Y-m-d\TH:i');
            $this->opensAt = (string) $tender->opens_at?->format('Y-m-d\TH:i');
            $this->estimatedValue = $tender->estimated_value === null ? '' : (string) $tender->estimated_value;
            $this->emdAmount = bccomp((string) $tender->emd_amount, '0', 2) === 0 ? '' : (string) $tender->emd_amount;
            $this->emdMode = (string) $tender->emd_mode;
            $this->tenderFee = bccomp((string) $tender->tender_fee, '0', 2) === 0 ? '' : (string) $tender->tender_fee;
            $this->remarks = (string) $tender->remarks;
            $this->rows = $tender->items->map(fn ($l) => [
                'key' => Str::random(6), 'item_id' => (string) $l->item_id, 'item_label' => $l->item_name, 'search' => '', 'unit_id' => (string) $l->unit_id,
                'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'), 'rate' => rtrim(rtrim((string) $l->rate, '0'), '.'),
                'make_model' => (string) $l->make_model, 'specification' => (string) $l->specification,
            ])->all() ?: [$this->blank()];

            return;
        }

        Gate::authorize('create', Tender::class);
        $this->rows = [$this->blank()];
        $this->ownerId = (string) Auth::id();
        $this->locationId = (string) (app(TenantContext::class)->activeLocationId() ?? '');
    }

    /** @return array<string, string> */
    private function blank(): array
    {
        return ['key' => Str::random(6), 'item_id' => '', 'item_label' => '', 'search' => '', 'unit_id' => '', 'quantity' => '', 'rate' => '', 'make_model' => '', 'specification' => ''];
    }

    public function addRow(): void
    {
        if (count($this->rows) < TenderService::MAX_LINES) {
            $this->rows[] = $this->blank();
        }
    }

    public function removeRow(int $index): void
    {
        unset($this->rows[$index]);
        $this->rows = array_values($this->rows) ?: [$this->blank()];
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

    public function pickBuyer(int $id): void
    {
        $ledger = app(LedgerLookup::class)->usable($id, LedgerType::Customer);

        if ($ledger === null) {
            return;
        }

        $this->buyerLedgerId = (string) $ledger->id;
        $this->buyerLabel = $ledger->name;
        $this->buyerSearch = '';
        $this->buyerName = $this->buyerName === '' ? $ledger->name : $this->buyerName;

        $address = LedgerAddress::query()->where('ledger_id', $ledger->id)->orderByDesc('is_default_billing')->orderBy('id')->first(['state_id', 'city']);

        if ($address !== null) {
            $this->placeOfSupply = $this->placeOfSupply === '' ? (string) State::query()->whereKey($address->state_id)->value('gst_code') : $this->placeOfSupply;
            $this->buyerCity = $this->buyerCity === '' ? (string) $address->city : $this->buyerCity;
        }
    }

    public function clearBuyer(): void
    {
        $this->buyerLedgerId = '';
        $this->buyerLabel = '';
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return [
            'location_id' => $this->locationId, 'portal' => $this->portal, 'reference_no' => $this->referenceNo, 'buyer_type' => $this->buyerType, 'buyer_ledger_id' => $this->buyerLedgerId,
            'buyer_name' => $this->buyerName, 'department' => $this->department, 'buyer_city' => $this->buyerCity, 'place_of_supply' => $this->placeOfSupply, 'title' => $this->title,
            'scope' => $this->scope, 'owner_id' => $this->ownerId, 'published_on' => $this->publishedOn, 'prebid_at' => $this->prebidAt, 'due_at' => $this->dueAt, 'opens_at' => $this->opensAt,
            'estimated_value' => $this->estimatedValue, 'emd_amount' => $this->emdAmount, 'emd_mode' => $this->emdMode, 'tender_fee' => $this->tenderFee, 'remarks' => $this->remarks,
            'items' => $this->rows,
        ];
    }

    public function save(TenderService $service): void
    {
        $this->resetErrorBag();

        try {
            if ($this->tenderId !== null) {
                $tender = Tender::query()->findOrFail($this->tenderId);
                Gate::authorize('update', $tender);
                $tender = $service->update($tender, $this->input(), Auth::user());
            } else {
                Gate::authorize('create', Tender::class);
                $tender = $service->create($this->input(), Auth::user());
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', "Tender {$tender->tender_number} saved. Collect the papers and send the bid for approval when it is priced.");
        $this->redirectRoute('tenders.show', $tender, navigate: false);
    }

    public function render(TenderService $service): View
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

        return view('tenders.tender-form', [
            'branches' => Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'states' => State::query()->where('status', 'active')->orderBy('name')->pluck('name', 'gst_code')->all(),
            'owners' => User::permission('tender.edit')->where('is_active', true)->orderBy('name')->get(['users.id', 'users.name'])
                ->filter(fn (User $u) => $tenant->userCanAccessCompany($u, $companyId))->pluck('name', 'id')->all(),
            'buyers' => trim($this->buyerSearch) === '' ? [] : app(LedgerLookup::class)->search(LedgerType::Customer, $this->buyerSearch, 8)->map(fn ($l) => ['id' => $l->id, 'name' => $l->name])->all(),
            'preview' => $service->preview($this->input()),
            'itemUnits' => $itemUnits,
            'results' => $results,
            'editing' => $this->tenderId !== null,
            'max' => TenderService::MAX_LINES,
        ]);
    }
}
