<?php

namespace App\Modules\Calls\Http\Livewire;

use App\Modules\Calls\Models\CallCheck;
use App\Modules\Masters\Http\Livewire\SimpleMasterList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;

/** The company's call checklist: what a good call has, each point with a weight. Reviews copy it, so a change applies to the next review only. */
#[Title('Call checklist')]
class CallCheckList extends SimpleMasterList
{
    protected function modelClass(): string
    {
        return CallCheck::class;
    }

    protected function title(): string
    {
        return 'Call checklist';
    }

    protected function description(): string
    {
        return 'What a good call has — the points a manager rates when reviewing a call, each with a weight (1–10; a heavier point counts more in the score). Switching a point off leaves it out of the next reviews; reviews already made keep the checklist they were made with.';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'uppercase' => true, 'placeholder' => 'e.g. GREET', 'help' => 'Letters, digits and . _ - / only; unique within the company.'],
            ['name' => 'name', 'label' => 'What the call should have', 'type' => 'text', 'rules' => ['required', 'string', 'max:150'], 'placeholder' => 'Greeted and said who is calling'],
            ['name' => 'weight', 'label' => 'Weight (1–10)', 'type' => 'number', 'default' => '1', 'rules' => ['required', 'integer', 'min:1', 'max:10']],
            ['name' => 'sort_order', 'label' => 'Order on the review', 'type' => 'number', 'default' => '0', 'rules' => ['required', 'integer', 'min:0', 'max:999']],
            ['name' => 'remarks', 'label' => 'What to listen for', 'type' => 'textarea', 'rules' => ['nullable', 'string', 'max:1000']],
            $this->statusField(),
        ];
    }

    protected function columns(): array
    {
        return ['sort_order' => 'Order', 'code' => 'Code', 'name' => 'Check', 'weight' => 'Weight'];
    }

    protected function listQuery(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('code');
    }

    protected function usageBlocker(Model $model): ?string
    {
        return DB::table('call_review_lines')->where('call_check_id', $model->getKey())->exists() ? 'Reviews were made with this check: switch it off instead.' : null;
    }
}
