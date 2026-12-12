<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Models\PostingRule;
use App\Modules\Accounting\Models\PostingSetup;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Posting rules (A3a) — **the one door** for them and for the day automatic posting starts: which account each automatic entry uses, and from when.
 *
 * A rule names a ledger for one kind of entry. Sales and sales returns may be set for the company, for an item group or for one item; when a line is posted
 * the **most specific** wins: the item's own rule, else its group's, else the nearest parent group's (up the tree), else the company's. A sales return with no
 * rule of its own at any of those levels uses the sales account (the return then reduces sales). The GST and round-off accounts are the company's.
 *
 * What a rule may name: an approved, active ledger of the company, not a customer, supplier, cash or bank account, under an account group of the right nature
 * (sales: income; sales returns: income or expense; output GST: a liability; round-off: income or expense).
 *
 * Changing a rule changes what is posted from then on; a voucher already made keeps its lines. Every change is audited.
 */
final class PostingRules
{
    /** @var array<string, array{label: string, natures: list<string>, scoped: bool, help: string}> */
    public const RULES = [
        'sales' => ['label' => 'Sales', 'natures' => ['income'], 'scoped' => true, 'help' => 'Credited with each invoice line’s taxable value (after discount, before GST).'],
        'sales_return' => ['label' => 'Sales returns', 'natures' => ['income', 'expense'], 'scoped' => true, 'help' => 'Debited with each returned line’s taxable value. Leave it empty to reduce the sales account itself.'],
        'output_cgst' => ['label' => 'Output CGST', 'natures' => ['liability'], 'scoped' => false, 'help' => 'Credited with an invoice’s CGST (sales within the state); debited by a return.'],
        'output_sgst' => ['label' => 'Output SGST', 'natures' => ['liability'], 'scoped' => false, 'help' => 'Credited with an invoice’s SGST (sales within the state); debited by a return.'],
        'output_igst' => ['label' => 'Output IGST', 'natures' => ['liability'], 'scoped' => false, 'help' => 'Credited with an invoice’s IGST (sales to another state); debited by a return.'],
        'round_off' => ['label' => 'Round-off', 'natures' => ['income', 'expense'], 'scoped' => false, 'help' => 'Takes the paise an invoice’s grand total was rounded by, either way.'],
    ];

    public function __construct(private readonly TenantContext $tenant, private readonly FinancialYears $years) {}

    /** The day from which sales post themselves, or null (off). */
    public function start(int $companyId): ?string
    {
        $value = DB::table('posting_setups')->where('company_id', $companyId)->value('auto_post_from');

        return $value === null ? null : substr((string) $value, 0, 10);
    }

    /**
     * Switch automatic posting on from a day (or off, with null). The day is on or after the day the books begin; invoices and returns dated from then on are
     * posted (the sweep posts those already made), earlier ones never.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function setStart(?string $date, User $actor): void
    {
        $this->authorise($actor);
        $companyId = (int) $this->tenant->activeCompanyId();
        $date = $date === null || trim($date) === '' ? null : trim($date);
        $begins = $this->years->booksStart($companyId);

        if ($date !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

            $problem = match (true) {
                $parsed === false || $parsed->format('Y-m-d') !== $date => 'Enter a valid date.',
                $begins === null => 'Open the first financial year (Books and controls) before sales can post to the books.',
                $date < $begins => 'Sales can post only from the day the books begin ('.date('d-m-Y', (int) strtotime($begins)).') or later.',
                default => null,
            };

            if ($problem !== null) {
                throw ValidationException::withMessages(['startOn' => $problem]);
            }
        }

        $setup = PostingSetup::query()->where('company_id', $companyId)->first() ?? new PostingSetup;
        $before = $setup->exists ? $setup->auto_post_from?->toDateString() : null;
        $setup->forceFill(['company_id' => $companyId, 'auto_post_from' => $date, 'updated_by' => $actor->getKey()] + ($setup->exists ? [] : ['created_by' => $actor->getKey()]))->save();

        activity('posting_rules')->causedBy($actor)->performedOn($setup)->event('updated')->withProperties(['from' => $before, 'to' => $date])
            ->log($date === null ? 'automatic posting switched off' : 'sales post automatically from '.$date);
    }

    /** @return Collection<int, PostingRule> every rule of the company, with its ledger, item and item group */
    public function rules(int $companyId): Collection
    {
        return PostingRule::query()->where('company_id', $companyId)->with(['ledger:id,code,name', 'item:id,code,name', 'itemGroup:id,code,name'])
            ->orderBy('rule')->orderByRaw('item_id IS NULL, item_group_id IS NULL')->orderBy('id')->get();
    }

    /**
     * The ledgers a rule may name: approved, active, not a party / cash / bank account, under a group of the rule's nature.
     *
     * @return Collection<int, Ledger>
     */
    public function eligible(int $companyId, string $rule): Collection
    {
        $natures = self::RULES[$rule]['natures'] ?? [];

        return Ledger::query()->where('ledgers.company_id', $companyId)->where('ledgers.approval_status', 'approved')->where('ledgers.status', 'active')
            ->whereIn('ledgers.ledger_type', ['general', 'expense'])
            ->whereIn('ledgers.account_group_id', DB::table('account_groups')->where('company_id', $companyId)->whereIn('nature', $natures === [] ? ['-'] : $natures)->select('id'))
            ->orderBy('ledgers.name')->get(['ledgers.id', 'ledgers.code', 'ledgers.name']);
    }

    /**
     * Set the account of a rule for the company, an item group or an item (one of the two ids, or neither): a rule already there for that scope is changed.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function save(string $rule, ?int $itemId, ?int $itemGroupId, int $ledgerId, User $actor): PostingRule
    {
        $this->authorise($actor);
        $companyId = (int) $this->tenant->activeCompanyId();
        $definition = self::RULES[$rule] ?? null;

        if ($definition === null) {
            throw ValidationException::withMessages(['rule' => 'Choose what the account is for.']);
        }

        if (($itemId !== null || $itemGroupId !== null) && ! $definition['scoped']) {
            throw ValidationException::withMessages(['rule' => "The {$definition['label']} account is the company’s, not set per item."]);
        }

        if ($itemId !== null && $itemGroupId !== null) {
            throw ValidationException::withMessages(['scope' => 'A rule is for an item or for an item group, not both.']);
        }

        if ($itemId !== null && ! Item::query()->whereKey($itemId)->exists()) {
            throw ValidationException::withMessages(['scope' => 'Choose an item of this company.']);
        }

        if ($itemGroupId !== null && ! ItemGroup::query()->whereKey($itemGroupId)->exists()) {
            throw ValidationException::withMessages(['scope' => 'Choose an item group of this company.']);
        }

        if (! $this->eligible($companyId, $rule)->contains('id', $ledgerId)) {
            throw ValidationException::withMessages(['ledger' => 'Choose an approved, active account of the right kind ('.implode(' or ', $definition['natures']).').']);
        }

        return DB::transaction(function () use ($companyId, $rule, $itemId, $itemGroupId, $ledgerId, $actor) {
            $existing = PostingRule::query()->where('company_id', $companyId)->where('rule', $rule)
                ->where('item_id', $itemId)->where('item_group_id', $itemGroupId)->lockForUpdate()->first();
            $row = $existing ?? new PostingRule;
            $row->forceFill(['company_id' => $companyId, 'rule' => $rule, 'item_id' => $itemId, 'item_group_id' => $itemGroupId, 'ledger_id' => $ledgerId, 'updated_by' => $actor->getKey()]
                + ($existing === null ? ['created_by' => $actor->getKey()] : []))->save();

            return $row;
        }, 3);
    }

    /**
     * @throws AuthorizationException
     * @throws FieldRuleException
     */
    public function remove(int $ruleId, User $actor): void
    {
        $this->authorise($actor);
        $row = PostingRule::query()->where('company_id', (int) $this->tenant->activeCompanyId())->find($ruleId);

        if ($row === null) {
            throw new FieldRuleException('That rule is no longer there.');
        }

        $row->delete();
    }

    /**
     * A resolver for one company: (rule, item id or null) → the ledger to use, or null when nothing is set. The most specific rule wins (item, its group,
     * the group's parents nearest first, the company's). Reads the rules once.
     *
     * @return Closure(string, int|null): (int|null)
     */
    public function resolver(int $companyId): Closure
    {
        $rows = DB::table('posting_rules')->where('company_id', $companyId)->get(['rule', 'item_id', 'item_group_id', 'ledger_id']);
        $byItem = [];
        $byGroup = [];
        $byCompany = [];

        foreach ($rows as $r) {
            match (true) {
                $r->item_id !== null => $byItem[$r->rule][(int) $r->item_id] = (int) $r->ledger_id,
                $r->item_group_id !== null => $byGroup[$r->rule][(int) $r->item_group_id] = (int) $r->ledger_id,
                default => $byCompany[$r->rule] = (int) $r->ledger_id,
            };
        }

        $parents = DB::table('item_groups')->where('company_id', $companyId)->pluck('parent_id', 'id')->all();
        $groupOf = [];

        return function (string $rule, ?int $itemId) use ($byItem, $byGroup, $byCompany, $parents, &$groupOf): ?int {
            if ($itemId !== null) {
                if (isset($byItem[$rule][$itemId])) {
                    return $byItem[$rule][$itemId];
                }

                $group = $groupOf[$itemId] ??= (int) (DB::table('items')->where('id', $itemId)->value('item_group_id') ?? 0);

                for ($depth = 0; $group > 0 && $depth < 20; $depth++) {   // nearest group first, up the tree (a depth cap guards a damaged tree)
                    if (isset($byGroup[$rule][$group])) {
                        return $byGroup[$rule][$group];
                    }

                    $group = (int) ($parents[$group] ?? 0);
                }
            }

            return $byCompany[$rule] ?? null;
        };
    }

    /** @throws AuthorizationException */
    private function authorise(User $actor): void
    {
        if (! $actor->can('posting_rule.edit')) {
            throw new AuthorizationException('Only someone who may set the posting rules can change them.');
        }
    }
}
