<?php

namespace App\Modules\Masters\Http\Livewire\Imports;

use App\Modules\Shared\Http\Livewire\ImportWizard;
use Livewire\Attributes\Title;

/** M0 onboarding: import rates from a spreadsheet as drafts, then send them for approval together (see docs/imports.md). */
#[Title('Import rates')]
class RateImport extends ImportWizard
{
    protected function importerKey(): string
    {
        return 'rates';
    }

    protected function tabsView(): ?string
    {
        return 'masters.rates.partials.import-back';
    }
}
