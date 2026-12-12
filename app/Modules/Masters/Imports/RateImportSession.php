<?php

namespace App\Modules\Masters\Imports;

use App\Models\User;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\PriceList;
use App\Modules\Masters\Models\Rate;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\RateMaintenance;
use App\Modules\Shared\Enums\ApprovalStatus;
use App\Modules\Shared\Imports\ImportedRecords;
use App\Modules\Shared\Imports\ImportSession;
use App\Modules\Shared\Imports\ReadsCells;
use App\Modules\Shared\Imports\RowOutcome;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * One pass over a rate file for one company, on behalf of the person who uploaded it.
 *
 * Each rate is exactly what the rate form sends to `RateMaintenance` (validate for the check, save for the import). The session
 * applies the uploader's own reach by hand — only branches they work in, because the import runs later where nobody is signed in —
 * and finds the item among **approved, active** items only (the rate form's own rule, repeated here so the message is clear).
 *
 * Only new rates are made, as drafts: a rate already there with the same item, branch, unit, price list, start date and amount is
 * "already a rate" (unchanged).
 */
final class RateImportSession implements ImportSession
{
    use ReadsCells;

    private ?User $uploader;

    private ?int $batchId;

    private bool $mayCreate = false;

    private RateMaintenance $rates;

    /** @var array<string, array{id: int, name: string}> branch code (upper case) => the uploader's active branch */
    private array $branches = [];

    /** @var array<string, int> code / name / alias (normalised) => id of an approved, active item */
    private array $items = [];

    /** @var array<int, array{name: string, base_unit_id: int}> */
    private array $itemFacts = [];

    /** @var array<string, int> */
    private array $units = [];

    /** @var array<int, string> */
    private array $unitNames = [];

    /** @var array<string, int> */
    private array $priceLists = [];

    /** @var array<string, int> "item|branch|unit|list" => the row of this file that used it */
    private array $seen = [];

    /** @var array<string, int> */
    private array $counters = ['already_rates' => 0, 'rates' => 0];

    /** @param  array<string, mixed>  $options */
    public function __construct(private readonly int $companyId, ?int $userId, array $options)
    {
        $this->rates = app(RateMaintenance::class);
        $this->uploader = $userId === null ? null : User::query()->where('is_active', true)->find($userId);
        $this->batchId = is_numeric($options['_batch_id'] ?? null) ? (int) $options['_batch_id'] : null;

        if ($this->uploader === null) {
            return;
        }

        $this->mayCreate = Gate::forUser($this->uploader)->allows('create', Rate::class);

        $reach = app(TenantContext::class)->accessibleLocationIdsFor($this->uploader, $companyId);
        foreach (Location::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name']) as $branch) {
            if ($reach === null || in_array((int) $branch->id, $reach, true)) {
                $this->branches[strtoupper((string) $branch->code)] = ['id' => (int) $branch->id, 'name' => (string) $branch->name];
            }
        }

        $usable = Item::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('status', 'active')
            ->where('approval_status', ApprovalStatus::Approved->value)->get(['id', 'code', 'name', 'base_unit_id']);
        foreach ($usable as $item) {
            $this->itemFacts[(int) $item->id] = ['name' => (string) $item->name, 'base_unit_id' => (int) $item->base_unit_id];
            $this->items[$this->identity((string) $item->name)] ??= (int) $item->id;

            if ($item->code !== null && $item->code !== '') {
                $this->items[$this->identity((string) $item->code)] = (int) $item->id;
            }
        }

        foreach (DB::table('item_aliases')->where('company_id', $companyId)->whereNull('deleted_at')->whereIn('item_id', array_keys($this->itemFacts))->get(['alias', 'item_id']) as $alias) {
            $this->items[$this->identity((string) $alias->alias)] ??= (int) $alias->item_id;
        }

        foreach (Unit::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->get(['id', 'code', 'name']) as $unit) {
            $this->unitNames[(int) $unit->id] = (string) $unit->name;
            $this->units[$this->identity((string) $unit->name)] ??= (int) $unit->id;

            if (trim((string) $unit->code) !== '') {
                $this->units[$this->identity((string) $unit->code)] = (int) $unit->id;
            }
        }

        foreach (PriceList::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->where('status', 'active')->get(['id', 'code', 'name']) as $list) {
            $this->priceLists[$this->identity((string) $list->name)] ??= (int) $list->id;

            if (trim((string) $list->code) !== '') {
                $this->priceLists[$this->identity((string) $list->code)] = (int) $list->id;
            }
        }
    }

    public function prepareChunk(array $rows): void {}

    public function process(int $rowNumber, array $cells, bool $apply, ?int $userId): RowOutcome
    {
        if ($this->uploader === null) {
            return RowOutcome::error('The person who uploaded this file is no longer an active user, so it cannot be imported.');
        }

        if (! $this->mayCreate) {
            return RowOutcome::error('You may not add rates.');
        }

        $cell = fn (string $key): string => (string) ($cells[$key] ?? '');
        $errors = [];

        foreach (['item' => 'an Item', 'branch' => 'a Branch', 'rate' => 'a Rate'] as $key => $what) {
            if ($cell($key) === '') {
                $errors[] = "The row has no {$what}.";
            }
        }

        $itemId = $this->items[$this->identity($cell('item'))] ?? null;
        if ($cell('item') !== '' && $itemId === null) {
            $errors[] = "Item “{$cell('item')}” is not the code, name or alias of an approved, active item. Import and approve the items first.";
        }

        // ---- branches: one of the uploader's, or ALL of them ----
        $branches = [];
        if (strtoupper($cell('branch')) === 'ALL') {
            $branches = array_values($this->branches);

            if ($branches === []) {
                $errors[] = 'You do not work in any active branch.';
            }
        } elseif ($cell('branch') !== '') {
            $branch = $this->branches[strtoupper($cell('branch'))] ?? null;

            if ($branch === null) {
                $errors[] = "Branch “{$cell('branch')}” is not the code of one of your active branches (or ALL).";
            } else {
                $branches[] = $branch;
            }
        }

        $unitId = $itemId !== null ? $this->itemFacts[$itemId]['base_unit_id'] : null;
        if ($cell('unit') !== '') {
            $unitId = $this->units[$this->identity($cell('unit'))] ?? null;

            if ($unitId === null) {
                $errors[] = "Unit “{$cell('unit')}” is not one of the company’s units.";
            }
        }

        $listId = null;
        if ($cell('price_list') !== '') {
            $listId = $this->priceLists[$this->identity($cell('price_list'))] ?? null;

            if ($listId === null) {
                $errors[] = "Price List “{$cell('price_list')}” is not an active price list.";
            }
        }

        $from = $cell('effective_from') === '' ? now()->toDateString() : $this->day($cell('effective_from'));
        if ($from === null) {
            $errors[] = "Effective From “{$cell('effective_from')}” is not a date. Use DD-MM-YYYY or YYYY-MM-DD.";
        }

        $to = null;
        if ($cell('effective_to') !== '') {
            $to = $this->day($cell('effective_to'));

            if ($to === null) {
                $errors[] = "Effective To “{$cell('effective_to')}” is not a date. Use DD-MM-YYYY or YYYY-MM-DD.";
            }
        }

        if ($errors !== []) {
            return RowOutcome::error($errors);
        }

        $amount = $this->number($cell('rate'));
        $made = 0;
        $already = 0;
        $keys = [];

        foreach ($branches as $branch) {
            $key = implode('|', [$itemId, $branch['id'], $unitId, $listId ?? 0]);

            if (isset($this->seen[$key])) {
                return RowOutcome::error("A rate for this item, branch ({$branch['name']}), unit and price list is already on row {$this->seen[$key]} of this file. Keep one of them.");
            }
            $keys[] = $key;

            $input = ['rate' => [
                'item_id' => (string) $itemId, 'location_id' => (string) $branch['id'], 'unit_id' => (string) $unitId, 'price_list_id' => (string) ($listId ?? ''),
                'rate' => $amount, 'effective_from' => (string) $from, 'effective_to' => (string) ($to ?? ''), 'remarks' => $cell('remarks'),
            ]];

            if ($this->alreadyThere($input['rate'])) {
                $already++;

                continue;
            }

            // ---- exactly the rules of the rate form ----
            try {
                $this->rates->validate($input, null);

                if ($apply) {
                    $rate = $this->rates->save(null, $input, $this->uploader);

                    if ($this->batchId !== null) {
                        app(ImportedRecords::class)->remember($this->batchId, $rate, $rowNumber);
                    }
                }
            } catch (ValidationException $e) {
                $prefix = count($branches) > 1 ? "{$branch['name']}: " : '';

                return RowOutcome::error(array_map(fn (string $m) => $prefix.$m, $this->messages($e->errors())));
            }

            $made++;
        }

        // Only now — the row has succeeded — does it affect the rows after it.
        foreach ($keys as $key) {
            $this->seen[$key] = $rowNumber;
        }

        $what = $this->itemFacts[(int) $itemId]['name'].' per '.($this->unitNames[(int) $unitId] ?? 'unit').' at ₹'.$amount;

        if ($made === 0) {
            $this->counters['already_rates']++;

            return RowOutcome::unchanged("Already a rate: {$what}");
        }

        $this->counters['rates'] += $made;
        $where = count($branches) === 1 ? $branches[0]['name'] : "{$made} branches".($already > 0 ? " ({$already} already had it)" : '');

        return RowOutcome::created("New rate: {$what} from {$from}, {$where} — a draft");
    }

    public function counters(): array
    {
        return $this->counters;
    }

    /** @param  array<string, string>  $rate */
    private function alreadyThere(array $rate): bool
    {
        return Rate::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->companyId)
            ->where('item_id', (int) $rate['item_id'])->where('location_id', (int) $rate['location_id'])->where('unit_id', (int) $rate['unit_id'])
            ->when($rate['price_list_id'] === '', fn ($q) => $q->whereNull('price_list_id'), fn ($q) => $q->where('price_list_id', (int) $rate['price_list_id']))
            ->where('effective_from', $rate['effective_from'])
            ->get(['rate'])
            ->contains(fn (Rate $r) => is_numeric($rate['rate']) && bccomp((string) $r->rate, $rate['rate'], 4) === 0);
    }
}
