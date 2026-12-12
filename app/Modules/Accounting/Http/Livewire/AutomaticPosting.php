<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Modules\Accounting\Models\PostingRule;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\PostingRules;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Accounting\Services\VoucherPoster;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Masters\Services\ItemLookup;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

/**
 * Automatic posting (A3a): the day sales start posting themselves, the accounts each automatic entry uses (with exceptions by item group or item), and what
 * should be in the books and is not — with why, and *Post now*. Seeing it is `posting_rule.view`; changing anything and posting again `posting_rule.edit`.
 */
#[Title('Automatic posting')]
class AutomaticPosting extends Component
{
    public string $startOn = '';

    /** @var array<string, string> rule => ledger id (the company's account for each rule; '' = none) */
    public array $accounts = [];

    public string $exRule = 'sales';

    /** item_group | item */
    public string $exScope = 'item_group';

    public string $exGroup = '';

    public string $exItemSearch = '';

    #[Locked]
    public ?int $exItemId = null;

    public string $exLedger = '';

    #[Locked]
    public string $notice = '';

    public function mount(PostingRules $rules): void
    {
        abort_unless(Auth::user()->can('posting_rule.view'), 403);

        $this->startOn = (string) $rules->start($this->companyId());
        $this->loadAccounts($rules);
    }

    public function saveStart(PostingRules $rules): void
    {
        $this->mayEdit();
        $this->resetErrorBag();

        try {
            $rules->setStart($this->startOn === '' ? null : $this->startOn, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());

            return;
        }

        $this->notice = $this->startOn === ''
            ? 'Automatic posting is off: invoices and returns are no longer put in the books by themselves.'
            : 'Sales post themselves from '.date('d-m-Y', (int) strtotime($this->startOn)).'. Invoices and returns already made from that day are posted at the next run, or press Post all now.';
    }

    public function saveAccounts(PostingRules $rules): void
    {
        $this->mayEdit();
        $this->resetErrorBag();
        $companyId = $this->companyId();
        $current = $this->companyRules($companyId);
        $changed = 0;

        foreach (array_keys(PostingRules::RULES) as $rule) {
            $chosen = (string) ($this->accounts[$rule] ?? '');
            $existing = $current[$rule] ?? null;

            try {
                if ($chosen === '' && $existing !== null) {
                    $rules->remove((int) $existing->id, Auth::user());
                    $changed++;
                } elseif ($chosen !== '' && (! ctype_digit($chosen) || (int) $chosen !== (int) $existing?->ledger_id)) {
                    $rules->save($rule, null, null, ctype_digit($chosen) ? (int) $chosen : 0, Auth::user());
                    $changed++;
                }
            } catch (ValidationException $e) {
                $this->addError("accounts.{$rule}", (string) collect($e->errors())->flatten()->first());
            } catch (FieldRuleException $e) {
                $this->addError("accounts.{$rule}", $e->getMessage());
            }
        }

        $this->loadAccounts($rules);
        $this->notice = $this->getErrorBag()->isEmpty() ? ($changed === 0 ? 'Nothing changed.' : 'The accounts are saved: what is posted from now on uses them.') : '';
    }

    /** Choose the item an exception is for, from the search results. */
    public function pickItem(int $id, ItemLookup $items): void
    {
        $item = $items->usable($id);
        $this->exItemId = $item?->id;
        $this->exItemSearch = $item === null ? '' : "{$item->code} – {$item->name}";
    }

    public function addException(PostingRules $rules): void
    {
        $this->mayEdit();
        $this->resetErrorBag();

        if (! in_array($this->exRule, ['sales', 'sales_return'], true) || ! in_array($this->exScope, ['item', 'item_group'], true)) {
            $this->addError('exception', 'Choose sales or sales returns, and an item group or an item.');

            return;
        }

        $itemId = $this->exScope === 'item' ? $this->exItemId : null;
        $groupId = $this->exScope === 'item_group' && ctype_digit($this->exGroup) ? (int) $this->exGroup : null;

        if ($itemId === null && $groupId === null) {
            $this->addError('exception', $this->exScope === 'item' ? 'Find the item and pick it from the list.' : 'Choose the item group.');

            return;
        }

        try {
            $rules->save($this->exRule, $itemId, $groupId, ctype_digit($this->exLedger) ? (int) $this->exLedger : 0, Auth::user());
        } catch (ValidationException $e) {
            $this->addError('exception', (string) collect($e->errors())->flatten()->first());

            return;
        }

        $this->notice = 'The exception is saved.';
        $this->reset('exGroup', 'exItemSearch', 'exItemId', 'exLedger');
    }

    public function removeRule(int $id, PostingRules $rules): void
    {
        $this->mayEdit();
        $this->resetErrorBag();

        try {
            $rules->remove($id, Auth::user());
        } catch (FieldRuleException $e) {
            $this->addError('exception', $e->getMessage());

            return;
        }

        $this->loadAccounts($rules);
        $this->notice = 'The rule is removed.';
    }

    /** Try one waiting document again (or post an automatic voucher that is made but not in the books). */
    public function postWaiting(string $kind, int $id, SalesPosting $posting, VoucherPoster $poster): void
    {
        $this->mayEdit();
        $this->resetErrorBag();
        $companyId = $this->companyId();
        $reach = app(TenantContext::class)->accessibleLocationIdsFor(Auth::user(), $companyId);

        // only what this screen listed for the person: their company, their branches
        $row = $posting->waiting($companyId, $reach, 500)->first(fn ($r) => $r->kind === $kind && ($kind === 'unposted' ? (int) $r->voucher_id === $id : (int) $r->id === $id));

        if ($row === null) {
            $this->notice = 'That is no longer waiting.';

            return;
        }

        try {
            $made = match ($kind) {
                'invoice' => $posting->postInvoice($id),
                'return' => $posting->postReturn($id),
                'cancel' => $posting->cancelInvoice($id),
                default => $poster->post($id) ? Voucher::query()->find($id) : null,
            };
        } catch (Throwable $e) {
            $this->addError('waiting', 'It still cannot be posted: '.($kind === 'unposted' ? (string) Voucher::query()->whereKey($id)->value('post_error') : $e->getMessage()));

            return;
        }

        $this->notice = $made !== null && $made->isPosted() ? "{$made->voucher_number} is in the books." : 'It still cannot be posted: see the reason in the list.';
    }

    public function postAll(SalesPosting $posting): void
    {
        $this->mayEdit();
        $done = $posting->sweep($this->companyId());
        $this->notice = "Posted {$done['invoices']} ".($done['invoices'] === 1 ? 'invoice' : 'invoices').", {$done['returns']} ".($done['returns'] === 1 ? 'return' : 'returns')
            .", {$done['reversals']} ".($done['reversals'] === 1 ? 'cancellation' : 'cancellations').'.'.($done['waiting'] > 0 ? " {$done['waiting']} still waiting: see why below." : '');
    }

    public function render(PostingRules $rules, SalesPosting $posting, FinancialYears $years, ItemLookup $items): View
    {
        $companyId = $this->companyId();
        $all = $rules->rules($companyId);
        $reach = app(TenantContext::class)->accessibleLocationIdsFor(Auth::user(), $companyId);

        return view('accounts.automatic-posting', [
            'definitions' => PostingRules::RULES,
            'eligible' => collect(array_keys(PostingRules::RULES))->mapWithKeys(fn (string $rule) => [$rule => $rules->eligible($companyId, $rule)])->all(),
            'exceptions' => $all->filter(fn (PostingRule $r) => $r->item_id !== null || $r->item_group_id !== null)->values(),
            'itemGroups' => ItemGroup::query()->orderBy('name')->get(['id', 'code', 'name']),
            'itemResults' => $this->exScope === 'item' && $this->exItemId === null && mb_strlen(trim($this->exItemSearch)) >= 2 ? $items->search(trim($this->exItemSearch), 8) : collect(),
            'booksStart' => $years->booksStart($companyId),
            'saved' => $rules->start($companyId),
            'waitingRows' => $posting->waiting($companyId, $reach),
            'posted' => DB::table('vouchers')->where('company_id', $companyId)->where('origin', Voucher::AUTOMATIC)->whereNotNull('posted_at')->whereNull('deleted_at')
                ->selectRaw('voucher_type, COUNT(*) AS n')->groupBy('voucher_type')->pluck('n', 'voucher_type')->all(),
            'canEdit' => Auth::user()->can('posting_rule.edit'),
            'seesVouchers' => Auth::user()->can('sales_voucher.view'),
        ]);
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    private function loadAccounts(PostingRules $rules): void
    {
        $current = $this->companyRules($this->companyId());
        $this->accounts = collect(array_keys(PostingRules::RULES))->mapWithKeys(fn (string $rule) => [$rule => isset($current[$rule]) ? (string) $current[$rule]->ledger_id : ''])->all();
    }

    /** @return array<string, PostingRule> the company-wide rule of each kind */
    private function companyRules(int $companyId): array
    {
        return PostingRule::query()->where('company_id', $companyId)->whereNull('item_id')->whereNull('item_group_id')->get()->keyBy('rule')->all();
    }

    private function mayEdit(): void
    {
        abort_unless(Auth::user()->can('posting_rule.edit'), 403);
    }

    private function companyId(): int
    {
        return (int) app(TenantContext::class)->activeCompanyId();
    }
}
