<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Mail\CollectionLetterMail;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\CollectionLetter;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use stdClass;

/**
 * A customer's statement of open bills — the **collection letter** (A2): every open bill with its due date and days overdue, money of theirs on account, and the
 * net, as on today, at the branches the person works in. Made as a PDF (downloaded) or e-mailed to the customer's address on their ledger; each one is recorded
 * (`collection_letters`, with the bills it listed). It carries the **company's** identity, not the product's. Figures only from `Outstanding`.
 */
final class CollectionLetters
{
    public function __construct(private readonly Outstanding $figures, private readonly TenantContext $tenant) {}

    /**
     * @return array{company: Company|null, ledger: Ledger, address: string|null, as_on: string, bills: list<array<string, mixed>>, money: list<array<string, mixed>>,
     *     outstanding: string, overdue: string, on_account: string, net: string}
     */
    public function statement(Ledger $ledger, User $viewer): array
    {
        $companyId = (int) $ledger->company_id;
        $today = now()->toDateString();
        $p = $this->figures->position($companyId, (int) $ledger->getKey(), Bill::RECEIVABLE, $today, $this->tenant->accessibleLocationIdsFor($viewer, $companyId));
        $address = DB::table('ledger_addresses as a')->leftJoin('states as s', 's.id', '=', 'a.state_id')->where('a.ledger_id', $ledger->getKey())->whereNull('a.deleted_at')
            ->orderByDesc('a.is_default_billing')->orderBy('a.id')->first(['a.line1', 'a.line2', 'a.city', 'a.pin_code', 's.name as state']);

        return [
            'company' => Company::withoutGlobalScopes()->find($companyId), 'ledger' => $ledger, 'as_on' => $today,
            'address' => $address === null ? null : collect([$address->line1, $address->line2, trim(($address->city ?? '').' '.($address->pin_code ?? '')), $address->state])->filter()->implode(', '),
            'bills' => $p['bills']->map(fn (stdClass $b) => [
                'number' => $b->bill_number, 'date' => (string) $b->bill_date, 'due' => (string) $b->due_date, 'amount' => (string) $b->amount, 'settled' => (string) $b->settled,
                'outstanding' => (string) $b->outstanding, 'days_overdue' => max(0, (int) $b->days_overdue),
            ])->values()->all(),
            'money' => $p['money']->map(fn (stdClass $m) => ['number' => $m->number, 'date' => (string) $m->on_date, 'unallocated' => (string) $m->unallocated])->values()->all(),
            'outstanding' => $p['outstanding'], 'overdue' => $p['overdue'], 'on_account' => $p['on_account'], 'net' => $p['net'],
        ];
    }

    /** @param  array<string, mixed>  $statement */
    public function pdf(array $statement): string
    {
        return Pdf::loadView('accounts.collection-letter-pdf', $statement)->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans')->output();
    }

    /** @param  array<string, mixed>  $statement */
    public function filename(array $statement): string
    {
        return 'statement-'.Str::slug((string) $statement['ledger']->name).'-'.$statement['as_on'].'.pdf';
    }

    /** @param  array<string, mixed>  $statement */
    public function record(Ledger $ledger, string $channel, ?string $sentTo, array $statement, User $actor): CollectionLetter
    {
        $letter = new CollectionLetter;
        $letter->forceFill([
            'company_id' => (int) $ledger->company_id, 'ledger_id' => (int) $ledger->getKey(), 'channel' => $channel, 'sent_to' => $sentTo, 'as_on' => $statement['as_on'],
            'outstanding' => $statement['outstanding'], 'overdue' => $statement['overdue'], 'bills' => $statement['bills'], 'created_by' => $actor->getKey(),
        ])->save();

        return $letter;
    }

    /**
     * E-mail the statement to the customer (the address on their ledger), with a short note of the person's own, and record it. Sent at once: the person is told
     * if it fails.
     *
     * @throws FieldRuleException
     */
    public function email(Ledger $ledger, User $actor, ?string $note): CollectionLetter
    {
        $to = trim((string) $ledger->email);

        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new FieldRuleException('There is no valid e-mail address on '.$ledger->name.'’s ledger: add one, or download the letter and send it yourself.');
        }

        $statement = $this->statement($ledger, $actor);

        if ($statement['bills'] === []) {
            throw new FieldRuleException('Nothing is due from '.$ledger->name.' at your branches: there is no letter to send.');
        }

        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $note));
        $company = $statement['company'];

        Mail::to($to)->send(new CollectionLetterMail(
            subjectLine: 'Statement of account – '.($company?->legal_name ?: $company?->name).' – as on '.now()->format('d-m-Y'),
            customerName: (string) $ledger->name, companyName: (string) ($company?->legal_name ?: $company?->name), note: $note === '' ? null : mb_substr($note, 0, 1000),
            outstanding: $statement['outstanding'], overdue: $statement['overdue'], senderName: (string) $actor->name, senderEmail: (string) $actor->email,
            pdf: $this->pdf($statement), filename: $this->filename($statement),
        ));

        $letter = $this->record($ledger, 'email', $to, $statement, $actor);
        activity('bills')->causedBy($actor)->performedOn($ledger)->event('collection_letter_sent')->withProperties(['to' => $to, 'outstanding' => $statement['outstanding']])->log('collection letter e-mailed');

        return $letter;
    }
}
