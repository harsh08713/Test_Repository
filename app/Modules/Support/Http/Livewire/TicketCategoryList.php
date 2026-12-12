<?php

namespace App\Modules\Support\Http\Livewire;

use App\Modules\Masters\Http\Livewire\SimpleMasterList;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Title;

/** The kinds of support ticket the company takes (complaint, installation, warranty claim…), each with the priority a new ticket of the kind starts at. */
#[Title('Ticket categories')]
class TicketCategoryList extends SimpleMasterList
{
    protected function modelClass(): string
    {
        return TicketCategory::class;
    }

    protected function title(): string
    {
        return 'Ticket categories';
    }

    protected function description(): string
    {
        return 'What a support ticket is about — a complaint, an installation, a warranty claim… — and the priority a new ticket of the kind starts at (it can be changed on the ticket).';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'uppercase' => true, 'placeholder' => 'e.g. COMPLAINT', 'help' => 'Letters, digits and . _ - / only; unique within the company.'],
            ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'rules' => ['required', 'string', 'max:150']],
            ['name' => 'default_priority', 'label' => 'Starts at priority', 'type' => 'select', 'rules' => ['required', 'in:'.implode(',', array_keys(Ticket::PRIORITIES))], 'default' => 'normal'],
            ['name' => 'remarks', 'label' => 'Remarks', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:1000']],
            $this->statusField(),
        ];
    }

    protected function columns(): array
    {
        return ['code' => 'Code', 'name' => 'Name', 'default_priority' => 'Starts at'];
    }

    protected function options(string $field): array
    {
        return $field === 'default_priority' ? Ticket::PRIORITIES : parent::options($field);
    }

    protected function cell(Model $model, string $column): string
    {
        return $column === 'default_priority' ? (Ticket::PRIORITIES[(string) $model->getAttribute($column)] ?? '') : parent::cell($model, $column);
    }

    protected function usageBlocker(Model $model): ?string
    {
        return Ticket::query()->where('category_id', $model->getKey())->exists() ? 'Tickets use this category: switch it off instead.' : null;
    }
}
