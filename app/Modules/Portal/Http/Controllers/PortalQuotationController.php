<?php

namespace App\Modules\Portal\Http\Controllers;

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Portal\Models\PortalUser;
use App\Modules\Portal\Services\PortalAccess;
use App\Modules\Portal\Services\PortalLog;
use App\Modules\Portal\Services\PortalNotifier;
use App\Modules\Sales\Enums\QuotationState;
use App\Modules\Sales\Models\Quotation;
use App\Modules\Sales\Services\QuotationDelivery;
use App\Modules\Sales\Services\QuotationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The customer's quotations: every revision that was sent to them, its lines and PDF, and — when the company lets customers answer here
 * (`portal.quotation_answers`) — accepting or declining the latest sent revision while it is valid. The answer goes through `QuotationService`, the same
 * door as a salesperson recording it, and names the customer's person in the history.
 */
class PortalQuotationController
{
    public function __construct(private readonly PortalAccess $access) {}

    public function index(Request $request): View
    {
        $account = $this->account($request);

        return view('portal.quotations', [
            'quotations' => $this->access->quotations($account)->orderByDesc('sent_at')->orderByDesc('id')->paginate(20),
        ]);
    }

    public function show(Request $request, int $quotation): View
    {
        $account = $this->account($request);
        $model = $this->access->quotation($account, $quotation);
        $model->load(['items.unit:id,code']);

        return view('portal.quotation', [
            'q' => $model,
            'answerable' => $this->answerable($model, $account),
            'mayAnswer' => $this->access->mayAnswerQuotations($account),
        ]);
    }

    public function pdf(Request $request, int $quotation, QuotationDelivery $delivery, PortalLog $log): Response
    {
        $account = $this->account($request);
        $model = $this->access->quotation($account, $quotation);
        $log->record($account, 'downloaded', $model, 'Quotation '.$model->displayNumber());

        return response($delivery->pdf($model), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$delivery->filename($model).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function accept(Request $request, int $quotation, QuotationService $service, PortalLog $log, PortalNotifier $notifier): RedirectResponse
    {
        return $this->answer($request, $quotation, true, $service, $log, $notifier);
    }

    public function decline(Request $request, int $quotation, QuotationService $service, PortalLog $log, PortalNotifier $notifier): RedirectResponse
    {
        return $this->answer($request, $quotation, false, $service, $log, $notifier);
    }

    private function answer(Request $request, int $quotation, bool $accept, QuotationService $service, PortalLog $log, PortalNotifier $notifier): RedirectResponse
    {
        $account = $this->account($request);
        $model = $this->access->quotation($account, $quotation);

        if (! $this->access->mayAnswerQuotations($account)) {
            abort(403, 'Quotations are answered through your usual contact, not here.');
        }

        $note = $request->input($accept ? 'note' : 'reason');
        $note = is_string($note) ? $note : null;

        try {
            $done = $service->answerForCustomer($model, $accept, $note, $account);
        } catch (FieldRuleException $e) {
            return back()->withErrors(['portal' => $e->getMessage()]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }

        $log->record($account, $accept ? 'quotation_accepted' : 'quotation_declined', $done, $done->displayNumber().($note !== null && trim($note) !== '' ? ': '.$note : ''));
        $notifier->quotationAnswered($done, $account, $accept);

        return redirect()->route('portal.quotations.show', $done->id)
            ->with('status', $accept ? 'Thank you — we have your acceptance of quotation '.$done->displayNumber().'. We will be in touch about the order.' : 'Thank you for letting us know. The quotation is marked as declined.');
    }

    private function answerable(Quotation $q, PortalUser $account): bool
    {
        return $this->access->mayAnswerQuotations($account) && $q->state === QuotationState::Sent && $q->isLatestRevision() && ! $q->isPastValidity();
    }

    private function account(Request $request): PortalUser
    {
        $account = $request->user('portal');
        abort_unless($account instanceof PortalUser, 403);

        return $account;
    }
}
