<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Models\VoucherLine;
use App\Modules\Accounting\Models\VoucherLineBill;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Finance\Models\CostCenter;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Support\Format;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes and changes vouchers — the one door for their data (screens, the demo and later the automatic postings of A3 all come through here).
 *
 * A voucher is the **whole double entry**: for a payment, receipt or contra the cash / bank account at its head is line 1 and takes the total on its side
 * (credited by a payment or contra, debited by a receipt), the typed lines take the other side; a journal and opening balances are typed debit by credit.
 * Whatever is typed, the saved lines always balance — checked here, again before approval, and the database refuses a line that is both or neither side.
 *
 * Rules (all on the server, whatever the browser sent):
 *  - the branch is one the person works in; the date is not in the future, falls in an **opened financial year** and after the branch's **book lock**;
 *    opening balances are dated the day the books begin (the first year's first day);
 *  - every account is an approved, active ledger of the company that is **not frozen**; a payment / receipt head is a cash or bank account, its lines are
 *    not (a movement between cash and bank is a contra, whose lines are cash or bank and never the head itself); a journal never touches cash or bank;
 *  - amounts are positive, to the paisa; a cost centre is an active one of the company;
 *  - the number is taken first (the type's series, the branch, the voucher's year) — so the type, the branch and the year of a voucher never change.
 *
 * Bills (A2): a line on a customer or supplier may also say what it does to bills — a line that **charges** the party (a customer debited, a supplier
 * credited) may enter a **new bill** (`bill_mode` new, its number, date and due date; otherwise it is not bill by bill); a line that **pays** (a customer
 * credited, a supplier debited) is set against **named** bills (`bills` => [bill id => amount], each at most what is due less what other waiting vouchers
 * reserved), the **oldest** bills first (the default for a payment or a receipt), or left **on account** (the default for a journal and opening balances).
 * Leaving the bill fields out keeps the old behaviour. The choice is saved with the line, signed by the approver and applied by BillBook when posted.
 *
 * Automatic vouchers (A3a: sales, credit notes) do not come through preview / create: SalesPosting builds their lines from the document and hands them to
 * `createAutomatic()`, which writes them already approved under the document's number; they are posted by VoucherPoster like any other. A person can neither
 * make one of those kinds nor reverse one (its invoice's cancellation reverses it).
 *
 * Input: ['voucher_type', 'location_id', 'voucher_date', 'head_ledger_id', 'reference_no', 'reference_date', 'narration',
 *         'lines' => [['ledger_id', 'amount' (payment / receipt / contra) | 'debit' + 'credit' (journal / opening), 'cost_center_id', 'narration',
 *                      'bill_mode', 'bill_reference', 'bill_date', 'bill_due_date', 'bills' => [bill id => amount]], …]]
 */
final class VoucherService
{
    public const MAX_LINES = 100;

    public const MAX_AMOUNT = '9999999999999.99';

    private const AMOUNT = '/^\d{1,13}(\.\d{1,2})?$/';

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
        private readonly FinancialYears $years,
        private readonly BookLocks $locks,
        private readonly LedgerFreezes $freezes,
        private readonly Outstanding $outstanding,
    ) {}

    /**
     * Check and work out a voucher without saving: what the form shows while it is filled in, and what create() and update() save.
     *
     * @param  array<string, mixed>  $input
     * @return array{type: VoucherType|null, location_id: int|null, date: string|null, year: FinancialYear|null, head_ledger_id: int|null,
     *     lines: list<array{ledger_id: int, cost_center_id: int|null, debit: string, credit: string, narration: string|null, bill?: array<string, mixed>}>,
     *     debit: string, credit: string, header: array{reference_no: string|null, reference_date: string|null, narration: string|null}, errors: array<string, string>}
     */
    public function preview(array $input, User $actor, ?Voucher $editing = null): array
    {
        $errors = [];
        $text = fn (mixed $v, int $max): ?string => ($v = trim((string) preg_replace('/\s+/u', ' ', (string) ($v ?? '')))) === '' ? null : mb_substr($v, 0, $max + 1);
        $companyId = $editing !== null ? (int) $editing->company_id : (int) $this->tenant->activeCompanyId();

        // the kind and the branch: fixed once the voucher has a number
        $type = $editing !== null ? $editing->voucher_type : VoucherType::tryFrom((string) ($input['voucher_type'] ?? ''));

        if ($type === null) {
            $errors['voucher_type'] = 'Choose the kind of voucher.';
        } elseif ($type->isAutomatic()) {
            $errors['voucher_type'] = 'A '.strtolower($type->label()).' voucher is made automatically from its invoice or return; it is not entered by hand.';
        }

        $locationId = $editing !== null ? (int) $editing->location_id : (ctype_digit((string) ($input['location_id'] ?? '')) ? (int) $input['location_id'] : null);
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if ($locationId === null || ! Location::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereKey($locationId)->where('status', 'active')->exists()
            || ($reach !== null && ! in_array($locationId, $reach, true))) {
            $errors['location_id'] = 'Choose a branch you work in.';
            $locationId = null;
        }

        // the date and its year
        [$date, $year] = $this->dated($type, (string) ($input['voucher_date'] ?? ''), $companyId, $editing, $errors);

        if ($date !== null && $locationId !== null && ($locked = $this->locks->problem($companyId, $locationId, $date)) !== null) {
            $errors['voucher_date'] = $locked;
        }

        // the head (cash or bank) of a payment, receipt or contra
        $headId = null;

        if ($type?->hasHead()) {
            $head = ctype_digit((string) ($input['head_ledger_id'] ?? '')) ? $this->usableLedger($companyId, (int) $input['head_ledger_id']) : null;

            if ($head === null || ! in_array($head->ledger_type, [LedgerType::Cash, LedgerType::Bank], true)) {
                $errors['head_ledger_id'] = 'Choose a cash or bank account.';
            } else {
                $headId = (int) $head->getKey();
            }
        }

        // the lines
        // Rows keep the form's own positions (an error points at the row the person sees); blank rows are left out.
        $lines = [];
        $rows = array_filter(array_values((array) ($input['lines'] ?? [])), fn ($r) => is_array($r) && ! $this->blankRow($r));

        if (count($rows) > self::MAX_LINES) {
            $errors['lines'] = 'A voucher has at most '.self::MAX_LINES.' lines.';
            $rows = array_slice($rows, 0, self::MAX_LINES, true);
        }

        $debit = '0.00';
        $credit = '0.00';
        $refs = [];

        foreach ($rows as $i => $row) {
            $ledger = ctype_digit((string) ($row['ledger_id'] ?? '')) ? $this->usableLedger($companyId, (int) $row['ledger_id']) : null;
            $cash = $ledger !== null && in_array($ledger->ledger_type, [LedgerType::Cash, LedgerType::Bank], true);

            if ($ledger === null) {
                $errors["lines.$i.ledger_id"] = 'Choose an account.';
            } elseif (in_array($type, [VoucherType::Payment, VoucherType::Receipt], true) && $cash) {
                $errors["lines.$i.ledger_id"] = 'Money between cash and bank accounts is a contra voucher, not a '.strtolower($type->label()).'.';
            } elseif ($type === VoucherType::Contra && ! $cash) {
                $errors["lines.$i.ledger_id"] = 'A contra moves money between cash and bank accounts only.';
            } elseif ($type === VoucherType::Contra && (int) $ledger->getKey() === $headId) {
                $errors["lines.$i.ledger_id"] = 'Money cannot move from an account into itself.';
            } elseif ($type === VoucherType::Journal && $cash) {
                $errors["lines.$i.ledger_id"] = 'Cash and bank accounts go on a payment, receipt or contra voucher, not a journal.';
            }

            [$dr, $cr] = $this->amounts($type, $row, $i, $errors);

            $costCenterId = null;
            $typed = (string) ($row['cost_center_id'] ?? '');

            if ($typed !== '') {
                if (! ctype_digit($typed) || ! CostCenter::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereKey((int) $typed)->where('status', 'active')->exists()) {
                    $errors["lines.$i.cost_center_id"] = 'Choose an active cost centre, or none.';
                } else {
                    $costCenterId = (int) $typed;
                }
            }

            $note = $text($row['narration'] ?? null, 300);

            if ($note !== null && mb_strlen($note) > 300) {
                $errors["lines.$i.narration"] = 'At most 300 characters.';
            }

            $bill = $this->billPart($type, $ledger, $dr, $cr, $row, $i, $companyId, $editing, $date, $reach, $errors, $refs);

            if ($ledger !== null && $dr !== null) {
                $lines[] = ['ledger_id' => (int) $ledger->getKey(), 'cost_center_id' => $costCenterId, 'debit' => $dr, 'credit' => $cr, 'narration' => $note, 'bill' => $bill];
                $debit = bcadd($debit, $dr, 2);
                $credit = bcadd($credit, $cr, 2);
            }
        }

        // the head line takes the total on its side, so the voucher balances by construction
        if ($type?->hasHead()) {
            $total = $type->headSide() === 'credit' ? $debit : $credit;

            if ($rows === []) {
                $errors['lines'] ??= 'Add at least one line.';
            } elseif ($headId !== null && bccomp($total, '0', 2) > 0 && count($lines) === count($rows)) {
                array_unshift($lines, ['ledger_id' => $headId, 'cost_center_id' => null, 'debit' => $type->headSide() === 'debit' ? $total : '0.00',
                    'credit' => $type->headSide() === 'credit' ? $total : '0.00', 'narration' => null]);
                $debit = $credit = $total;
            }
        } elseif ($type !== null) {
            if (count($rows) < 2) {
                $errors['lines'] ??= 'A '.strtolower($type->label()).' entry needs at least two lines: something debited and something credited.';
            } elseif (count($lines) === count($rows) && bccomp($debit, $credit, 2) !== 0) {
                $errors['lines'] ??= 'The debits ('.Format::number($debit, 2).') and the credits ('.Format::number($credit, 2).') must be equal: they differ by '.Format::number(bcsub($debit, $credit, 2), 2).'.';
            } elseif (count($lines) === count($rows) && (bccomp($debit, '0', 2) === 0 || ! collect($lines)->contains(fn ($l) => bccomp($l['debit'], '0', 2) > 0) || ! collect($lines)->contains(fn ($l) => bccomp($l['credit'], '0', 2) > 0))) {
                $errors['lines'] ??= 'An entry needs at least one debit and one credit.';
            }
        }

        if (bccomp($debit, self::MAX_AMOUNT, 2) > 0) {
            $errors['lines'] = 'The amounts add up to more than the system can hold.';
        }

        // no account may be frozen
        $frozen = $this->freezes->frozenAmong($companyId, array_column($lines, 'ledger_id'));

        if ($frozen !== []) {
            $names = Ledger::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('id', $frozen)->orderBy('name')->pluck('name')->implode(', ');
            $errors['lines'] = "These accounts are frozen and take no new entries: {$names}.";
        }

        // what was typed about the voucher as a whole
        $reference = $text($input['reference_no'] ?? null, 60);
        $narration = $text($input['narration'] ?? null, 1000);
        $refDate = trim((string) ($input['reference_date'] ?? ''));

        if ($reference !== null && mb_strlen($reference) > 60) {
            $errors['reference_no'] = 'At most 60 characters.';
        }

        if ($narration !== null && mb_strlen($narration) > 1000) {
            $errors['narration'] = 'At most 1000 characters.';
        }

        if ($refDate !== '' && ! $this->isDate($refDate)) {
            $errors['reference_date'] = 'Enter a valid date, or leave it empty.';
        }

        return [
            'type' => $type, 'location_id' => $locationId, 'date' => $date, 'year' => $year, 'head_ledger_id' => $headId,
            'lines' => $lines, 'debit' => $debit, 'credit' => $credit,
            'header' => ['reference_no' => $reference, 'reference_date' => $refDate === '' ? null : $refDate, 'narration' => $narration],
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input, User $actor): Voucher
    {
        return DB::transaction(function () use ($input, $actor) {
            $p = $this->checked($this->preview($input, $actor));

            // The number first, before anything else is written: the type's series, at the branch, in the voucher's year.
            $number = $this->numbers->next($p['type']->documentType(), $p['location_id'], Carbon::parse($p['date']));

            $voucher = new Voucher;
            $voucher->forceFill([
                'company_id' => (int) $this->tenant->activeCompanyId(), 'location_id' => $p['location_id'], 'voucher_type' => $p['type'], 'voucher_number' => $number,
                'voucher_date' => $p['date'], 'financial_year_id' => $p['year']->getKey(), 'head_ledger_id' => $p['head_ledger_id'], 'total_amount' => $p['debit'],
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ] + $p['header'])->save();

            $this->writeLines($voucher, $p['lines'], (int) $actor->getKey());

            activity('vouchers')->causedBy($actor)->performedOn($voucher)->event('created')
                ->withProperties(['number' => $number, 'type' => $p['type']->value, 'total' => $p['debit']])->log('created');

            return $voucher->refresh();
        }, 3);
    }

    /**
     * Change a draft (or a voucher sent back). Its type, branch and financial year stay (they are in its number).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function update(Voucher $voucher, array $input, User $actor): Voucher
    {
        return DB::transaction(function () use ($voucher, $input, $actor) {
            $fresh = Voucher::query()->lockForUpdate()->findOrFail($voucher->getKey());

            if (! $fresh->isEditableByWorkflow()) {
                throw new FieldRuleException('Only a draft voucher, or one sent back, can be changed.');
            }

            if ($fresh->isReversal()) {
                throw new FieldRuleException('A reversal mirrors the voucher it reverses and is not changed: cancel it and reverse the voucher again.');
            }

            $p = $this->checked($this->preview($input, $actor, $fresh));

            $fresh->lines()->get()->each->forceDelete();   // outright, not soft: the old lines must free their line numbers
            $fresh->forceFill(['voucher_date' => $p['date'], 'head_ledger_id' => $p['head_ledger_id'], 'total_amount' => $p['debit'], 'updated_by' => $actor->getKey()] + $p['header'])->save();
            $this->writeLines($fresh, $p['lines'], (int) $actor->getKey());

            activity('vouchers')->causedBy($actor)->performedOn($fresh)->event('updated')->withProperties(['total' => $p['debit']])->log('updated');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Give up a draft (or a voucher sent back): it keeps its number, is marked cancelled with the reason and never reaches the books.
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function cancel(Voucher $voucher, string $reason, User $actor): Voucher
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say why (3 to 500 characters).']);
        }

        return DB::transaction(function () use ($voucher, $reason, $actor) {
            $fresh = Voucher::query()->lockForUpdate()->findOrFail($voucher->getKey());

            if (! $fresh->isEditableByWorkflow()) {
                throw new FieldRuleException('Only a draft voucher, or one sent back, can be cancelled. A posted voucher is reversed.');
            }

            $fresh->forceFill(['cancelled_at' => now(), 'cancelled_by' => $actor->getKey(), 'cancel_reason' => $reason, 'updated_by' => $actor->getKey()])->save();

            activity('vouchers')->causedBy($actor)->performedOn($fresh)->event('cancelled')->withProperties(['reason' => $reason])->log('cancelled');

            return $fresh->refresh();
        }, 3);
    }

    /**
     * Put a posted voucher right: a new voucher of the same kind, at the same branch, with every line on the other side, dated `$date` (not before the original),
     * that goes for approval like any other. When it is posted the original is marked reversed. One live reversal of a voucher at a time (the original's row
     * lock, a locking read and the unique key on the live reversal).
     *
     * @throws FieldRuleException
     * @throws ValidationException
     */
    public function reverse(Voucher $original, string $date, string $reason, User $actor): Voucher
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        $date = trim($date) === '' ? now()->toDateString() : trim($date);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say why it is reversed (5 to 500 characters).']);
        }

        return DB::transaction(function () use ($original, $date, $reason, $actor) {
            $fresh = Voucher::query()->lockForUpdate()->findOrFail($original->getKey());
            $companyId = (int) $fresh->company_id;
            $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

            if ($reach !== null && ! in_array((int) $fresh->location_id, $reach, true)) {
                throw new FieldRuleException('This is in a branch you do not work in.');
            }

            if (! $fresh->isPosted() || $fresh->reversed_at !== null) {
                throw new FieldRuleException($fresh->reversed_at !== null ? 'This voucher has already been reversed.' : 'Only a voucher that is in the books can be reversed; a draft is changed or cancelled.');
            }

            if ($fresh->voucher_type === VoucherType::Opening) {
                throw new FieldRuleException('Opening balances are put right by another opening-balance voucher, not reversed.');
            }

            if ($fresh->isAutomatic()) {
                throw new FieldRuleException('This voucher was made automatically from its '.($fresh->voucher_type === VoucherType::Sales ? 'invoice' : 'return').': it is reversed when that is cancelled, not by hand.');
            }

            if (Voucher::query()->where('reverses_voucher_id', $fresh->getKey())->whereNull('cancelled_at')->lockForUpdate()->exists()) {
                throw new FieldRuleException('A reversal of this voucher is already waiting: finish or cancel it first.');
            }

            $year = $this->isDate($date) ? $this->years->containing($companyId, $date) : null;
            $problem = match (true) {
                ! $this->isDate($date) => 'Enter a valid date.',
                $date < $fresh->voucher_date->toDateString() || $date > now()->toDateString() => 'The reversal is dated between the voucher’s own date and today.',
                $year === null => 'No financial year is open for that date.',
                default => $this->locks->problem($companyId, (int) $fresh->location_id, $date),
            };

            if ($problem !== null || $year === null) {
                throw ValidationException::withMessages(['date' => (string) $problem]);
            }

            $number = $this->numbers->next($fresh->voucher_type->documentType(), (int) $fresh->location_id, Carbon::parse($date));

            $reversal = new Voucher;
            $reversal->forceFill([
                'company_id' => $companyId, 'location_id' => (int) $fresh->location_id, 'voucher_type' => $fresh->voucher_type, 'voucher_number' => $number,
                'voucher_date' => $date, 'financial_year_id' => $year->getKey(), 'head_ledger_id' => $fresh->head_ledger_id, 'total_amount' => (string) $fresh->total_amount,
                'reference_no' => $fresh->voucher_number, 'reference_date' => $fresh->voucher_date->toDateString(),
                'narration' => mb_substr("Reversal of {$fresh->voucher_number}: {$reason}", 0, 1000), 'reverses_voucher_id' => $fresh->getKey(),
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();

            $this->writeLines($reversal, $fresh->lines()->get()->toBase()->map(fn (VoucherLine $l) => [
                'ledger_id' => (int) $l->ledger_id, 'cost_center_id' => $l->cost_center_id, 'debit' => (string) $l->credit, 'credit' => (string) $l->debit, 'narration' => $l->narration,
            ])->all(), (int) $actor->getKey());

            activity('vouchers')->causedBy($actor)->performedOn($fresh)->event('reversal_started')->withProperties(['reversal' => $number, 'reason' => $reason])->log('reversal started');

            return $reversal->refresh();
        }, 3);
    }

    /**
     * Write a voucher the system makes from an approved document (A3a) — **already approved**, under the document's own number, naming its source (unique:
     * a second caller fails on the key). The caller (SalesPosting) has built balanced lines, checked the books and holds the document's row lock; posting is
     * VoucherPoster's, as for every voucher. Lines may carry `bill_mode` (`source`: the document settles bills itself, as a return does).
     *
     * @param  array{company_id: int, location_id: int, voucher_type: VoucherType, voucher_number: string, voucher_date: string, financial_year_id: int,
     *     reference_no: string|null, reference_date: string|null, narration: string, source_type: string, source_id: int, source_event: string,
     *     reverses_voucher_id?: int|null}  $header
     * @param  list<array{ledger_id: int, debit: string, credit: string, narration: string|null, bill_mode?: string|null}>  $lines
     */
    public function createAutomatic(array $header, array $lines, ?int $approvedBy, ?int $madeBy): Voucher
    {
        if (! $header['voucher_type']->isAutomatic() || count($lines) < 2) {
            throw new \LogicException('Only a sales or credit note voucher of two lines or more is made automatically.');
        }

        $debit = array_reduce($lines, fn (string $c, array $l) => bcadd($c, $l['debit'], 2), '0.00');
        $credit = array_reduce($lines, fn (string $c, array $l) => bcadd($c, $l['credit'], 2), '0.00');

        if (bccomp($debit, $credit, 2) !== 0 || bccomp($debit, '0', 2) <= 0) {
            throw new \LogicException("An automatic voucher must balance: debits {$debit}, credits {$credit}.");
        }

        return DB::transaction(function () use ($header, $lines, $debit, $approvedBy, $madeBy) {
            $voucher = new Voucher;
            $voucher->forceFill([
                'company_id' => $header['company_id'], 'location_id' => $header['location_id'], 'voucher_type' => $header['voucher_type'], 'voucher_number' => $header['voucher_number'],
                'voucher_date' => $header['voucher_date'], 'financial_year_id' => $header['financial_year_id'], 'head_ledger_id' => null, 'total_amount' => $debit,
                'reference_no' => $header['reference_no'], 'reference_date' => $header['reference_date'], 'narration' => mb_substr($header['narration'], 0, 1000),
                'reverses_voucher_id' => $header['reverses_voucher_id'] ?? null,
                'origin' => Voucher::AUTOMATIC, 'source_type' => $header['source_type'], 'source_id' => $header['source_id'], 'source_event' => $header['source_event'],
                // a draft while its lines are written (the lines refuse an approved voucher), then approved — inside this transaction, so nobody sees the draft
                'approval_status' => 'draft', 'created_by' => $madeBy, 'updated_by' => $madeBy,
            ])->save();

            $this->writeLines($voucher, array_map(fn (array $l) => [
                'ledger_id' => $l['ledger_id'], 'cost_center_id' => null, 'debit' => $l['debit'], 'credit' => $l['credit'], 'narration' => $l['narration'],
                'bill' => ['mode' => $l['bill_mode'] ?? null],
            ], $lines), $madeBy);

            $voucher->forceFill(['approval_status' => 'approved', 'approved_by' => $approvedBy, 'approved_at' => now()])->save();

            activity('vouchers')->performedOn($voucher)->event('created')
                ->withProperties(['number' => $voucher->voucher_number, 'type' => $voucher->voucher_type->value, 'total' => $debit, 'source' => "{$header['source_type']}:{$header['source_id']}:{$header['source_event']}"])
                ->log('made automatically');

            return $voucher->refresh();
        }, 3);
    }

    /** Withdraw an automatic voucher that has not reached the books (its invoice was cancelled before it could be posted). The caller holds its row lock. */
    public function withdrawAutomatic(Voucher $voucher, string $reason, ?int $by): void
    {
        if (! $voucher->isAutomatic() || $voucher->isPosted() || $voucher->isCancelled()) {
            return;
        }

        $voucher->forceFill(['cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => mb_substr($reason, 0, 500), 'updated_by' => $by])->save();

        activity('vouchers')->performedOn($voucher)->event('cancelled')->withProperties(['reason' => $reason])->log('withdrawn: its source was cancelled before it was posted');
    }

    /** Why a voucher cannot be sent for approval right now, or null. Asked by the model when it is submitted (and again by the poster when it is posted). */
    public function problemBeforeSubmit(Voucher $voucher): ?string
    {
        if ($voucher->isCancelled()) {
            return 'A cancelled voucher cannot be sent for approval.';
        }

        $companyId = (int) $voucher->company_id;
        $lines = $voucher->lines()->get();
        $debit = $lines->reduce(fn (string $c, VoucherLine $l) => bcadd($c, (string) $l->debit, 2), '0.00');
        $credit = $lines->reduce(fn (string $c, VoucherLine $l) => bcadd($c, (string) $l->credit, 2), '0.00');

        if ($lines->count() < 2 || bccomp($debit, '0', 2) <= 0 || bccomp($debit, $credit, 2) !== 0 || bccomp($debit, (string) $voucher->total_amount, 2) !== 0) {
            return 'The voucher does not balance: its debits and credits must be equal and more than nothing.';
        }

        return $this->problemWithBooks($voucher, $lines->pluck('ledger_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            ?? $this->billProblem($voucher, $lines)
            ?? ($voucher->isReversal() && ! Voucher::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($voucher->reverses_voucher_id)->whereNotNull('posted_at')->whereNull('reversed_at')->exists()
                ? 'The voucher this reverses is no longer in the books as it was: it has been reversed already.' : null);
    }

    /**
     * What would stop these accounts being posted on the voucher's date at its branch now: no financial year, a book lock, an account that is not usable
     * or is frozen. Shared by the submission check and the poster.
     *
     * @param  list<int>  $ledgerIds
     */
    public function problemWithBooks(Voucher $voucher, array $ledgerIds): ?string
    {
        $companyId = (int) $voucher->company_id;
        $date = $voucher->voucher_date->toDateString();
        $year = $this->years->containing($companyId, $date);

        if ($year === null || (int) $year->getKey() !== (int) $voucher->financial_year_id) {
            return 'The voucher’s date is not in its financial year any more.';
        }

        if (($locked = $this->locks->problem($companyId, (int) $voucher->location_id, $date)) !== null) {
            return $locked;
        }

        $usable = Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereIn('id', $ledgerIds)
            ->where('approval_status', 'approved')->where('status', 'active')->count();

        if ($usable !== count($ledgerIds)) {
            return 'An account on this voucher is no longer approved and active: change the voucher (or re-approve the account) first.';
        }

        $frozen = $this->freezes->frozenAmong($companyId, $ledgerIds);

        if ($frozen !== []) {
            return 'These accounts are frozen and take no new entries: '.Ledger::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('id', $frozen)->orderBy('name')->pluck('name')->implode(', ').'.';
        }

        return null;
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function checked(array $p): array
    {
        if ($p['errors'] !== []) {
            throw ValidationException::withMessages($p['errors']);
        }

        return $p;
    }

    /**
     * The voucher's date and its financial year (opening balances: the day the books begin).
     *
     * @param  array<string, string>  $errors
     * @return array{0: string|null, 1: FinancialYear|null}
     */
    private function dated(?VoucherType $type, string $typed, int $companyId, ?Voucher $editing, array &$errors): array
    {
        if ($type === VoucherType::Opening) {
            $first = $this->years->first($companyId);

            if ($first === null) {
                $errors['voucher_date'] = 'Open the first financial year (Accounts → Books and controls) before entering opening balances.';

                return [null, null];
            }

            return [$first->starts_on->toDateString(), $first];
        }

        $date = trim($typed);

        if (! $this->isDate($date)) {
            $errors['voucher_date'] = 'Enter the voucher’s date.';

            return [null, null];
        }

        if ($date > now()->toDateString()) {
            $errors['voucher_date'] = 'A voucher cannot be dated in the future.';

            return [null, null];
        }

        $year = $this->years->containing($companyId, $date);

        if ($year === null) {
            $start = $this->years->booksStart($companyId);
            $errors['voucher_date'] = $start !== null && $date < $start
                ? 'The books begin on '.Format::date($start).': nothing is dated before it (balances from before are opening balances).'
                : 'No financial year is open for this date: open it under Accounts → Books and controls.';

            return [null, null];
        }

        if ($editing !== null && (int) $year->getKey() !== (int) $editing->financial_year_id) {
            $errors['voucher_date'] = 'The date must stay in the voucher’s financial year ('.$editing->financialYear?->label.'): its number belongs to that year.';

            return [null, null];
        }

        return [$date, $year];
    }

    /**
     * The debit and credit of a typed row, or [null, null] with the error recorded.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $errors
     * @return array{0: string|null, 1: string|null}
     */
    private function amounts(?VoucherType $type, array $row, int $i, array &$errors): array
    {
        $money = fn (mixed $v): string => str_replace([',', ' ', '₹'], '', trim((string) ($v ?? '')));

        if ($type === null || $type->hasHead()) {
            $amount = $money($row['amount'] ?? '');

            if (preg_match(self::AMOUNT, $amount) !== 1 || bccomp($amount, '0', 2) <= 0) {
                $errors["lines.$i.amount"] = 'Enter an amount greater than zero, to the paisa.';

                return [null, null];
            }

            $amount = bcadd($amount, '0', 2);

            return $type?->headSide() === 'debit' ? ['0.00', $amount] : [$amount, '0.00'];
        }

        $dr = $money($row['debit'] ?? '');
        $cr = $money($row['credit'] ?? '');

        if (($dr !== '' && preg_match(self::AMOUNT, $dr) !== 1) || ($cr !== '' && preg_match(self::AMOUNT, $cr) !== 1)) {
            $errors["lines.$i.debit"] = 'Enter amounts as figures, to the paisa (for example 12500.50).';

            return [null, null];
        }

        $isDr = $dr !== '' && bccomp($dr, '0', 2) > 0;
        $isCr = $cr !== '' && bccomp($cr, '0', 2) > 0;

        if ($isDr === $isCr) {
            $errors["lines.$i.debit"] = $isDr ? 'A line is a debit or a credit, not both: split it into two lines.' : 'Enter the amount as a debit or as a credit.';

            return [null, null];
        }

        return $isDr ? [bcadd($dr, '0', 2), '0.00'] : ['0.00', bcadd($cr, '0', 2)];
    }

    /** @param  array<string, mixed>  $row */
    private function blankRow(array $row): bool
    {
        foreach (['ledger_id', 'amount', 'debit', 'credit', 'narration', 'cost_center_id'] as $key) {
            if (trim((string) ($row[$key] ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    private function usableLedger(int $companyId, int $id): ?Ledger
    {
        return Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereKey($id)
            ->where('approval_status', 'approved')->where('status', 'active')->first(['id', 'company_id', 'name', 'ledger_type', 'credit_days']);
    }

    private function isDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    /** @param  list<array{ledger_id: int, cost_center_id: int|null, debit: string, credit: string, narration: string|null, bill?: array<string, mixed>}>  $lines */
    private function writeLines(Voucher $voucher, array $lines, ?int $actorId): void
    {
        foreach ($lines as $n => $line) {
            $bill = $line['bill'] ?? [];
            $row = new VoucherLine;
            $row->forceFill([
                'company_id' => (int) $voucher->company_id, 'voucher_id' => $voucher->getKey(), 'line_no' => $n + 1, 'ledger_id' => $line['ledger_id'],
                'cost_center_id' => $line['cost_center_id'], 'debit' => $line['debit'], 'credit' => $line['credit'], 'narration' => $line['narration'],
                'bill_mode' => $bill['mode'] ?? null, 'bill_reference' => $bill['reference'] ?? null, 'bill_date' => $bill['bill_date'] ?? null, 'bill_due_date' => $bill['due_date'] ?? null,
                'created_by' => $actorId, 'updated_by' => $actorId,
            ])->save();

            foreach ((array) ($bill['bills'] ?? []) as $billId => $amount) {
                $named = new VoucherLineBill;
                $named->forceFill(['company_id' => (int) $voucher->company_id, 'voucher_line_id' => $row->getKey(), 'bill_id' => (int) $billId, 'amount' => $amount])->save();
            }
        }
    }

    /**
     * What a line says about bills, checked (A2) — see the class note. Only a line on a customer or supplier has a bill part; for any other account the bill
     * fields are ignored.
     *
     * @param  array<string, mixed>  $row
     * @param  list<int>|null  $reach
     * @param  array<string, string>  $errors
     * @param  array<string, true>  $refs  the new bill numbers seen so far on this voucher, per party
     * @return array{mode: string|null, reference: string|null, bill_date: string|null, due_date: string|null, bills: array<int, string>}
     */
    private function billPart(?VoucherType $type, ?Ledger $ledger, ?string $dr, ?string $cr, array $row, int $i, int $companyId, ?Voucher $editing, ?string $date, ?array $reach, array &$errors, array &$refs): array
    {
        $none = ['mode' => null, 'reference' => null, 'bill_date' => null, 'due_date' => null, 'bills' => []];

        if ($type === null || $ledger === null || $dr === null || $cr === null) {
            return $none;
        }

        $isDebit = bccomp($dr, '0', 2) > 0;
        $role = BillBook::roleOf($ledger->ledger_type->value, $isDebit);
        $side = BillBook::sideForType($ledger->ledger_type->value);

        if ($role === null || $side === null) {
            return $none;
        }

        $typed = trim((string) ($row['bill_mode'] ?? ''));
        $amount = $isDebit ? $dr : $cr;

        if ($role === 'charge') {
            if (! in_array($typed, ['', 'none', 'new'], true)) {
                $errors["lines.$i.bill_mode"] = 'Choose a new bill, or not bill by bill.';

                return $none;
            }

            if ($typed !== 'new') {
                return $none;
            }

            $reference = trim((string) preg_replace('/\s+/u', ' ', (string) ($row['bill_reference'] ?? '')));
            $billDate = trim((string) ($row['bill_date'] ?? ''));
            $due = trim((string) ($row['bill_due_date'] ?? ''));

            if (mb_strlen($reference) > 60) {
                $errors["lines.$i.bill_reference"] = 'At most 60 characters.';
            }

            if ($billDate !== '' && (! $this->isDate($billDate) || ($date !== null && $billDate > $date))) {
                $errors["lines.$i.bill_date"] = 'The bill’s date is a valid date, not after the voucher’s.';
                $billDate = '';
            }

            if ($due !== '' && (! $this->isDate($due) || $due < ($billDate !== '' ? $billDate : (string) $date))) {
                $errors["lines.$i.bill_due_date"] = 'The due date is a valid date, not before the bill’s date.';
            }

            $key = $ledger->getKey().'|'.mb_strtolower($reference === '' ? '#' : $reference);

            if (isset($refs[$key])) {
                $errors["lines.$i.bill_reference"] = "Give each new bill of {$ledger->name} on this voucher its own number.";
            } elseif ($reference !== '' && Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('ledger_id', $ledger->getKey())->where('side', $side)->where('bill_number', $reference)->whereNull('cancelled_at')->exists()) {
                $errors["lines.$i.bill_reference"] = "{$ledger->name} already has a bill numbered {$reference}.";
            }

            $refs[$key] = true;

            return ['mode' => 'new', 'reference' => $reference === '' ? null : $reference, 'bill_date' => $billDate === '' ? null : $billDate, 'due_date' => $due === '' ? null : $due, 'bills' => []];
        }

        if ($typed !== '' && ! in_array($typed, ['named', 'oldest', 'on_account'], true)) {
            $errors["lines.$i.bill_mode"] = 'Choose the bills it pays, the oldest bills first, or on account.';

            return $none;
        }

        if ($type === VoucherType::Opening && in_array($typed, ['named', 'oldest'], true)) {
            $errors["lines.$i.bill_mode"] = 'Where the books begin there are no bills to settle yet: an advance is on account.';

            return $none;
        }

        $mode = (string) BillBook::modeFor($type, 'pay', $typed === '' ? null : $typed);

        if ($mode !== 'named') {
            return ['mode' => $mode, 'reference' => null, 'bill_date' => null, 'due_date' => null, 'bills' => []];
        }

        $named = [];

        foreach ((array) ($row['bills'] ?? []) as $billId => $value) {
            $value = str_replace([',', ' ', '₹'], '', trim((string) $value));

            if ($value === '') {
                continue;
            }

            if (! ctype_digit((string) $billId) || preg_match(self::AMOUNT, $value) !== 1) {
                $errors["lines.$i.bills"] = 'Enter each amount against a bill as a figure, to the paisa.';

                return $none;
            }

            if (bccomp($value, '0', 2) > 0) {
                $named[(int) $billId] = bcadd($value, '0', 2);
            }
        }

        if ($named === []) {
            $errors["lines.$i.bills"] = 'Enter how much goes against at least one bill — or choose the oldest bills first, or on account.';

            return $none;
        }

        $bills = Bill::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereIn('id', array_keys($named))->get()->keyBy('id');
        $due = $this->outstanding->dueNow(array_keys($named), false);
        $reserved = $this->outstanding->reserved(array_keys($named), $editing?->getKey());
        $total = '0.00';

        foreach ($named as $billId => $value) {
            $bill = $bills->get($billId);

            if ($bill === null || (int) $bill->ledger_id !== (int) $ledger->getKey() || $bill->side !== $side || $bill->isCancelled()
                || ($reach !== null && ! in_array((int) $bill->location_id, $reach, true))) {
                $errors["lines.$i.bills"] = 'Only open bills of '.$ledger->name.' at your branches can be named.';

                return $none;
            }

            if ($date !== null && $bill->bill_date->toDateString() > $date) {
                $errors["lines.$i.bills"] = "Bill {$bill->bill_number} is dated after this voucher.";

                return $none;
            }

            $available = bcsub($due[$billId], $reserved[$billId] ?? '0.00', 2);

            if (bccomp($value, $available, 2) > 0) {
                $errors["lines.$i.bills"] = 'Only ₹'.Format::number(bccomp($available, '0', 2) > 0 ? $available : '0', 2)." can go against {$bill->bill_number}: what is due, less what other vouchers waiting for approval have named.";

                return $none;
            }

            $total = bcadd($total, $value, 2);
        }

        if (bccomp($total, $amount, 2) > 0) {
            $errors["lines.$i.bills"] = 'The bills named take ₹'.Format::number($total, 2).', more than the line’s ₹'.Format::number($amount, 2).'.';

            return $none;
        }

        return ['mode' => 'named', 'reference' => null, 'bill_date' => null, 'due_date' => null, 'bills' => $named];
    }

    /**
     * At submission, under the parties' row locks and with locking reads: a new bill's number still free, and every named bill still able to take what the
     * voucher names (what is due, less what other waiting vouchers reserved).
     *
     * @param  Collection<int, VoucherLine>  $lines
     */
    private function billProblem(Voucher $voucher, Collection $lines): ?string
    {
        $billed = $lines->filter(fn (VoucherLine $l) => in_array($l->bill_mode, ['new', 'named'], true));

        if ($billed->isEmpty()) {
            return null;
        }

        $ids = $billed->pluck('ledger_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        DB::table('ledgers')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        $types = DB::table('ledgers')->whereIn('id', $ids)->pluck('ledger_type', 'id');

        foreach ($billed->where('bill_mode', 'new') as $line) {
            $side = BillBook::sideForType((string) ($types[$line->ledger_id] ?? ''));

            if ($side !== null && $line->bill_reference !== null
                && DB::table('bills')->where('ledger_id', $line->ledger_id)->where('side', $side)->where('bill_number', $line->bill_reference)->whereNull('cancelled_at')->lockForUpdate()->exists()) {
                return "Line {$line->line_no}: the party already has a bill numbered {$line->bill_reference}. Change the voucher.";
            }
        }

        $named = DB::table('voucher_line_bills')->whereIn('voucher_line_id', $billed->where('bill_mode', 'named')->pluck('id')->all() ?: [0])->get(['bill_id', 'amount']);

        if ($named->isEmpty()) {
            return null;
        }

        $billIds = $named->pluck('bill_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $due = $this->outstanding->dueNow($billIds);
        $reserved = $this->outstanding->reserved($billIds, (int) $voucher->getKey(), true);
        $wanted = [];

        foreach ($named as $row) {
            $wanted[(int) $row->bill_id] = bcadd($wanted[(int) $row->bill_id] ?? '0.00', (string) $row->amount, 2);
        }

        foreach ($wanted as $billId => $amount) {
            if (bccomp($amount, bcsub($due[$billId], $reserved[$billId] ?? '0.00', 2), 2) > 0) {
                $number = DB::table('bills')->where('id', $billId)->value('bill_number');

                return "Bill {$number} cannot take ₹".Format::number($amount, 2).' any more: it has been settled (or named by another voucher) since this voucher was entered. Change the voucher.';
            }
        }

        return null;
    }
}
