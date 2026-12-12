<?php

namespace App\Modules\Delivery\Http\Livewire;

use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Masters\Http\Livewire\SimpleMasterList;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Title;

/** Who takes goods to customers: couriers, transporters, delivery platforms, our own vehicles, the customer collecting — each with its tracking page, when it has one. */
#[Title('Carriers')]
class CarrierList extends SimpleMasterList
{
    protected function modelClass(): string
    {
        return Carrier::class;
    }

    protected function title(): string
    {
        return 'Carriers';
    }

    protected function description(): string
    {
        return 'Couriers, transporters and delivery platforms the company sends goods with, our own vehicles, and the customer collecting. The tracking link opens the carrier’s own tracking page for a shipment: paste the carrier’s tracking address with {number} where the tracking number goes.';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'uppercase' => true, 'placeholder' => 'e.g. BLUEDART', 'help' => 'Letters, digits and . _ - / only; unique within the company.'],
            ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'rules' => ['required', 'string', 'max:120']],
            ['name' => 'kind', 'label' => 'Kind', 'type' => 'select', 'rules' => ['required', 'in:'.implode(',', array_keys(Carrier::KINDS))], 'default' => 'courier'],
            ['name' => 'tracking_url', 'label' => 'Tracking link', 'type' => 'text', 'placeholder' => 'https://…{number}…',
                'rules' => ['nullable', 'string', 'max:500', 'starts_with:https://', 'regex:/\{number\}/', 'not_regex:/\s/'], 'help' => 'An https address with {number} in it, or leave it blank.'],
            ['name' => 'phone', 'label' => 'Phone', 'type' => 'text', 'rules' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+ ()-]+$/']],
            ['name' => 'email', 'label' => 'E-mail', 'type' => 'text', 'rules' => ['nullable', 'email', 'max:150']],
            ['name' => 'remarks', 'label' => 'Remarks', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:1000']],
            $this->statusField(),
        ];
    }

    protected function columns(): array
    {
        return ['code' => 'Code', 'name' => 'Name', 'kind' => 'Kind', 'tracking_url' => 'Tracking link'];
    }

    protected function options(string $field): array
    {
        return $field === 'kind' ? Carrier::KINDS : parent::options($field);
    }

    protected function cell(Model $model, string $column): string
    {
        return match ($column) {
            'kind' => Carrier::KINDS[(string) $model->getAttribute('kind')] ?? '',
            'tracking_url' => $model->getAttribute('tracking_url') ? 'Set' : '—',
            default => parent::cell($model, $column),
        };
    }

    protected function usageBlocker(Model $model): ?string
    {
        return Shipment::query()->where('carrier_id', $model->getKey())->exists() ? 'Shipments name this carrier: switch it off instead.' : null;
    }
}
