<?php

namespace App\Modules\Masters\Http\Livewire\Imports;

use App\Modules\Shared\Http\Livewire\ImportWizard;
use Livewire\Attributes\Title;

/** M0 onboarding: import ledgers from a spreadsheet as drafts, then send them for approval together (see docs/imports.md). */
#[Title('Import ledgers')]
class LedgerImport extends ImportWizard
{
    protected function importerKey(): string
    {
        return 'ledgers';
    }

    protected function tabsView(): ?string
    {
        return 'masters.ledgers.partials.import-back';
    }
}
