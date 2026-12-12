<?php

namespace App\Modules\Reports\Reports\Concerns;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

/** What the receivables / payables reports (A2) share: the company, the person's branches, the day "as on" and the side the person may see. */
trait ReadsOutstanding
{
    /** @return array{0: int, 1: list<int>|null} company id and the person's branches (null = all) */
    protected function reach(User $user): array
    {
        $tenant = app(TenantContext::class);
        $companyId = (int) $tenant->activeCompanyId();

        return [$companyId, $tenant->accessibleLocationIdsFor($user, $companyId)];
    }

    /** The "to" date, never after today; today when none. */
    protected function asOn(ReportInput $input): string
    {
        $today = now()->toDateString();

        return $input->to !== null && $input->to < $today ? $input->to : $today;
    }

    /** The side asked for, if the person may see it; otherwise what customers owe (which everyone with `outstanding.view` sees). */
    protected function sideFor(ReportInput $input, User $user): string
    {
        return $input->choice === Bill::PAYABLE && Gate::forUser($user)->allows('outstanding.side', Bill::PAYABLE) ? Bill::PAYABLE : Bill::RECEIVABLE;
    }

    /** @return array<string, string> */
    protected function sideChoices(): array
    {
        return [Bill::RECEIVABLE => 'Customers owe us', Bill::PAYABLE => 'We owe suppliers'];
    }
}
