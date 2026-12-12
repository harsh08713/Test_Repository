<?php

namespace App\Modules\Reports\Reports;

use App\Modules\Accounting\Models\Bill;

/** What customers owe us, aged (A2). */
final class ReceivablesAgeing extends PartyAgeing
{
    public function key(): string
    {
        return 'receivables-ageing';
    }

    public function title(): string
    {
        return 'Receivables ageing';
    }

    public function description(): string
    {
        return 'What each customer owes, bill by bill, in buckets of days overdue — with money of theirs on account and the net. By branch and salesperson.';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'person'];
    }

    protected function side(): string
    {
        return Bill::RECEIVABLE;
    }
}
