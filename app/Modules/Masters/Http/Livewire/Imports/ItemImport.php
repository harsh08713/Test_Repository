<?php

namespace App\Modules\Masters\Http\Livewire\Imports;

use App\Modules\Shared\Http\Livewire\ImportWizard;
use Livewire\Attributes\Title;

/** M0 onboarding: import items from a spreadsheet as drafts, then send them for approval together (see docs/imports.md). */
#[Title('Import items')]
class ItemImport extends ImportWizard
{
    protected function importerKey(): string
    {
        return 'items';
    }

    protected function tabsView(): ?string
    {
        return 'masters.items.partials.import-back';
    }
}
