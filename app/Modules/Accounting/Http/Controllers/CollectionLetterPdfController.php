<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Models\User;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Services\CollectionLetters;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Ledger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads a customer's statement of open bills (the collection letter) as a PDF, for a person with `outstanding.remind`, at their branches — and records that it
 * was made. The ledger is found through the tenant scopes, so another company's id is a 404; a supplier is a 404 too (a letter is for customers).
 */
class CollectionLetterPdfController
{
    public function __invoke(Request $request, int $party, CollectionLetters $letters): Response
    {
        $ledger = Ledger::query()->findOrFail($party);
        abort_unless($ledger->ledger_type === LedgerType::Customer, 404);
        Gate::authorize('outstanding.side', Bill::RECEIVABLE);
        abort_unless($request->user()?->can('outstanding.remind'), 403);

        /** @var User $user */
        $user = $request->user();
        $statement = $letters->statement($ledger, $user);
        $pdf = $letters->pdf($statement);
        $letters->record($ledger, 'pdf', null, $statement, $user);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$letters->filename($statement).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
