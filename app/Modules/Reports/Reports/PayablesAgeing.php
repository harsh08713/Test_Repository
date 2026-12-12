<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use Illuminate\Support\Facades\Gate;

/** What we owe suppliers, aged (A2): needs the books as well as outstanding (`outstanding.side`). */
final class PayablesAgeing extends PartyAgeing
{
    public function key(): string
    {
        return 'payables-ageing';
    }

    public function title(): string
    {
        return 'Payables ageing';
    }

    public function description(): string
    {
        return 'What we owe each supplier, bill by bill, in buckets of days overdue — with advances paid to them and the net. By branch.';
    }

    public function filters(): array
    {
        return ['date', 'branch'];
    }

    public function canRun(User $user): bool
    {
        return parent::canRun($user) && Gate::forUser($user)->allows('outstanding.side', Bill::PAYABLE);
    }

    protected function side(): string
    {
        return Bill::PAYABLE;
    }
}
