<?php

namespace App\Modules\Masters\Imports;

use App\Models\User;
use App\Modules\Masters\Enums\ItemStage;
use App\Modules\Masters\Models\Brand;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\ItemService;
use App\Modules\Masters\Services\ItemWorkflow;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Imports\ImportedRecords;
use App\Modules\Shared\Imports\ImportSession;
use App\Modules\Shared\Imports\ReadsCells;
use App\Modules\Shared\Imports\RowOutcome;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * One pass over an item file for one company, on behalf of the person who uploaded it.
 *
 * The Purchase part of a row is exactly what the item form's Purchase stage sends to `ItemService::savePurchaseStage`;
 * a complete one is moved on by `ItemWorkflow::sendToInventory` (as Purchase's button does); the Inventory part goes through
 * `ItemService::saveInventoryStage`. Who may do which is the item policy's answer **for the uploader** (Purchase starts items;
 * only the Inventory desk fills Inventory's part). The check validates both parts with the same rules and saves nothing.
 *
 * Only new items are made: an item with the same name, or whose code is already an item's code or alias, is "already an
 * item" (unchanged), never updated.
 */
final class ItemImportSession implements ImportSession
{
    use ReadsCells;

    private ?User $uploader;

    private ?int $batchId;

    private bool $mayCreate = false;

    private bool $inventoryDesk = false;

    private ItemService $items;

    /** @var array<string, string> name / code / alias (normalised) => "ITM-00012 Hex Bolt" for the company's items */
    private array $existing = [];

    /** @var array<string, int> name / code (normalised) => the row of this file that used it */
    private array $seen = [];

    /** @var array<string, int> */
    private array $groups = [];

    /** @var array<string, int> */
    private array $units = [];

    /** @var array<int, Unit> */
    private array $unitModels = [];

    /** @var array<string, int> */
    private array $brands = [];

    /** @var array<string, int> */
    private array $counters = ['already_items' => 0, 'with_inventory' => 0, 'coded' => 0, 'with_purchase' => 0, 'other_units' => 0];

    /** @param  array<string, mixed>  $options */
    public function __construct(private readonly int $companyId, ?int $userId, array $options)
    {
        $this->items = app(ItemService::class);
        $this->uploader = $userId === null ? null : User::query()->where('is_active', true)->find($userId);
        $this->batchId = is_numeric($options['_batch_id'] ?? null) ? (int) $options['_batch_id'] : null;

        if ($this->uploader === null) {
            return;
        }

        $this->mayCreate = Gate::forUser($this->uploader)->allows('create', Item::class);
        $this->inventoryDesk = $this->uploader->can('item.edit') && $this->uploader->can('item.manage_inventory_stage');

        // Every item of the company, deleted ones too (a name or code stays taken): duplicates are judged company-wide.
        foreach (Item::withoutGlobalScopes(Tenancy::SCOPES)->withTrashed()->where('company_id', $companyId)->get(['code', 'name']) as $item) {
            $label = trim(($item->code ?? '').' '.$item->name);
            $this->existing['name|'.$this->identity($item->name)] = $label;

            if ($item->code !== null && $item->code !== '') {
                $this->existing['code|'.$this->identity($item->code)] = $label;
            }
        }

        foreach (DB::table('item_aliases')->join('items', 'items.id', '=', 'item_aliases.item_id')->where('item_aliases.company_id', $companyId)
            ->whereNull('item_aliases.deleted_at')->get(['item_aliases.alias', 'items.code', 'items.name']) as $alias) {
            $this->existing['code|'.$this->identity((string) $alias->alias)] ??= trim(($alias->code ?? '').' '.$alias->name);
        }

        $this->groups = $this->lookup(ItemGroup::class);
        $this->units = $this->lookup(Unit::class);
        $this->brands = $this->lookup(Brand::class);
    }

    public function prepareChunk(array $rows): void {}

    public function process(int $rowNumber, array $cells, bool $apply, ?int $userId): RowOutcome
    {
        if ($this->uploader === null) {
            return RowOutcome::error('The person who uploaded this file is no longer an active user, so it cannot be imported.');
        }

        if (! $this->mayCreate) {
            return RowOutcome::error('You may not start items: Purchase starts them.');
        }

        $cell = fn (string $key): string => (string) ($cells[$key] ?? '');
        $errors = [];

        // ---- duplicates first: already an item = unchanged, earlier in this file = an error ----
        $keys = array_values(array_filter([
            $cell('name') !== '' ? 'name|'.$this->identity($cell('name')) : null,
            $cell('code') !== '' ? 'code|'.$this->identity($cell('code')) : null,
        ]));

        foreach ($keys as $key) {
            if (isset($this->seen[$key])) {
                return RowOutcome::error("The same name or code is on row {$this->seen[$key]} of this file. Keep one of them.");
            }
        }

        foreach ($keys as $key) {
            if (isset($this->existing[$key])) {
                $this->counters['already_items']++;
                $this->remember($keys, $rowNumber);

                return RowOutcome::unchanged("Already an item: {$this->existing[$key]}");
            }
        }

        // ---- the Purchase part ----
        $groupId = $this->find($this->groups, 'Item Group', $cell('group'), 'an active item group', $errors);
        $unitId = $this->find($this->units, 'Base Unit', $cell('base_unit'), 'an active unit', $errors);
        $brandId = $this->find($this->brands, 'Brand', $cell('brand'), 'an active brand', $errors);

        $uoms = [];
        foreach ($this->listOf($cell('other_units')) as $part) {
            if (preg_match('/^(.+?)\s*=\s*([0-9.,]+)$/u', $part, $m) !== 1) {
                $errors[] = "Other Units: “{$part}” should look like “BOX=100” (the unit, “=”, how many base units).";

                continue;
            }

            $otherId = $this->units[$this->identity($m[1])] ?? null;
            if ($otherId === null) {
                $errors[] = "Other Units: “{$m[1]}” is not an active unit.";

                continue;
            }

            $uoms[] = ['unit_id' => (string) $otherId, 'factor' => $this->number($m[2])];
        }

        // ---- the Inventory part: given only when it says something ----
        $tracking = $this->yesNo($cell('tracking'));
        $expires = $this->yesNo($cell('has_expiry'));
        foreach (['tracking' => [$tracking, 'Batch Tracking'], 'has_expiry' => [$expires, 'Expires']] as $key => [$value, $heading]) {
            if ($cell($key) !== '' && $value === null) {
                $errors[] = "{$heading} “{$cell($key)}” should be Yes or No.";
            }
        }

        $inventoryGiven = $cell('code') !== '' || $cell('aliases') !== '' || $cell('shelf_life_days') !== '' || $tracking === true || $expires === true;
        $complete = $cell('hsn_code') !== '' && $cell('gst_rate') !== '';

        if ($inventoryGiven && ! $this->inventoryDesk) {
            $errors[] = 'Item Code, Aliases, Batch Tracking, Expires and Shelf Life are Inventory’s part: leave them empty (you do not work the Inventory desk).';
        } elseif ($inventoryGiven && ! $complete) {
            $errors[] = 'Inventory’s part (code, aliases…) needs the Purchase details complete first: give the HSN Code and the GST Rate.';
        }

        if ($errors !== []) {
            return RowOutcome::error($errors);
        }

        $purchase = ['item' => [
            'name' => $cell('name'), 'description' => $cell('description'), 'item_group_id' => (string) $groupId, 'brand_id' => (string) ($brandId ?? ''),
            'industry_template_id' => '', 'standard_cost' => $this->number($cell('standard_cost')), 'base_unit_id' => (string) $unitId,
            'po_tolerance_percent' => $cell('po_tolerance') !== '' ? str_replace('%', '', $cell('po_tolerance')) : '0',
            'hsn_code' => $cell('hsn_code'), 'gst_rate' => str_replace('%', '', $cell('gst_rate')),
        ], 'uoms' => $uoms];

        $inventory = ['inventory' => [
            'code' => $cell('code'), 'tracking' => $tracking === true ? 'batch' : 'none', 'has_expiry' => $expires === true, 'shelf_life_days' => $cell('shelf_life_days'),
        ], 'aliases' => array_map(fn (string $alias) => ['alias' => $alias], $this->listOf($cell('aliases'))), 'locations' => []];

        // ---- exactly the rules of the item form, both parts ----
        try {
            $this->items->validatePurchase($purchase, null);

            if ($inventoryGiven) {
                $probe = new Item;
                $probe->forceFill(['name' => $cell('name'), 'company_id' => $this->companyId, 'base_unit_id' => $unitId]);
                $probe->setRelation('baseUnit', $this->unitModels[$unitId] ??= Unit::query()->findOrFail($unitId));   // the quantity rules read the unit
                $this->items->validateInventory($inventory, $probe, $this->uploader);
            }
        } catch (ValidationException $e) {
            return RowOutcome::error($this->messages($e->errors()));
        }

        $stage = ItemStage::PurchaseDraft;

        if ($apply) {
            try {
                $item = $this->items->savePurchaseStage(null, $purchase, $this->uploader);

                if ($complete && Gate::forUser($this->uploader)->allows('sendToInventory', $item)) {
                    $item = app(ItemWorkflow::class)->sendToInventory($item, $this->uploader);
                }

                if ($inventoryGiven && Gate::forUser($this->uploader)->allows('editInventory', $item)) {
                    $item = $this->items->saveInventoryStage($item, $inventory, $this->uploader);
                }

                $stage = $item->workflow_stage;
            } catch (ValidationException $e) {
                return RowOutcome::error($this->messages($e->errors()));
            } catch (ApprovalStateException $e) {
                return RowOutcome::error($e->getMessage());
            }

            if ($this->batchId !== null) {
                app(ImportedRecords::class)->remember($this->batchId, $item, $rowNumber);
            }
        } elseif ($complete && Gate::forUser($this->uploader)->allows('sendToInventory', $this->probeInPurchase())) {
            $stage = ItemStage::InventoryPending;
        }

        // Only now — the row has succeeded — does it affect the rows after it.
        $this->remember($keys, $rowNumber);
        $this->counters['other_units'] += count($uoms);
        $this->counters[$stage === ItemStage::PurchaseDraft ? 'with_purchase' : 'with_inventory']++;
        if ($inventoryGiven && $cell('code') !== '') {
            $this->counters['coded']++;
        }

        $where = $stage === ItemStage::PurchaseDraft ? 'stays with Purchase (no HSN or GST rate)' : ($cell('code') !== '' ? "with Inventory, code {$cell('code')}" : 'with Inventory, no code yet');

        return RowOutcome::created("New item: {$cell('name')} — {$where}, a draft");
    }

    public function counters(): array
    {
        return $this->counters;
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** @param  list<string>  $keys */
    private function remember(array $keys, int $rowNumber): void
    {
        foreach ($keys as $key) {
            $this->seen[$key] ??= $rowNumber;
        }
    }

    /**
     * Active rows of a plain master by name and by code (a name shared by two rows is left out: the code must be used).
     *
     * @param  class-string<ItemGroup|Unit|Brand>  $class
     * @return array<string, int>
     */
    private function lookup(string $class): array
    {
        $byName = [];
        $byCode = [];
        $taken = [];

        foreach ($class::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $this->companyId)->where('status', 'active')->get(['id', 'code', 'name']) as $row) {
            $name = $this->identity((string) $row->name);
            isset($byName[$name]) ? $taken[$name] = true : $byName[$name] = (int) $row->id;

            if (trim((string) $row->code) !== '') {
                $byCode[$this->identity((string) $row->code)] = (int) $row->id;
            }
        }

        return [...array_diff_key($byName, $taken), ...$byCode];
    }

    /**
     * @param  array<string, int>  $options
     * @param  list<string>  $errors
     */
    private function find(array $options, string $heading, string $value, string $what, array &$errors): ?int
    {
        if ($value === '') {
            return null;   // a required one is reported by the item form's own rules
        }

        $id = $options[$this->identity($value)] ?? null;

        if ($id === null) {
            $errors[] = "{$heading} “{$value}” is not {$what} (by name or code). If two have that name, use the code.";
        }

        return $id;
    }

    /** A stand-in item in the Purchase stage, for asking the policy during a check (nothing is saved). */
    private function probeInPurchase(): Item
    {
        $probe = new Item;
        $probe->forceFill(['company_id' => $this->companyId, 'workflow_stage' => ItemStage::PurchaseDraft, 'approval_status' => 'draft']);

        return $probe;
    }
}
