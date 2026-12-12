<?php

namespace App\Modules\Sales\Services;

use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\Outstanding;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Sales\Enums\CreditResult;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Support\Format;

/**
 * The credit check a sales order carries: this customer's credit limit against what is already out plus this order, treated as the company's
 * `credit_limit.behaviour` setting says (warn and allow, block, or do not check).
 *
 * **What "already out" means.** Once the company's books have begun (A1) and bills are kept (A2), it is what the customer **really owes**: the
 * outstanding on their bills at every branch, less their money on account (`Outstanding::position`), plus their *other* orders that are waiting
 * for approval or approved and **not yet invoiced** (an invoiced order is already a bill) — never below zero.
 *
 * Before the books begin the old assumption stands, because nothing records what was paid: the customer's *other* orders that are waiting for
 * approval or approved, not cancelled, and whose order date is still inside the customer's **credit days** (ledger field) — goods sold on credit
 * are treated as unpaid until their credit period is over; with no credit days, only the orders of today. A customer whose ledger has no credit
 * limit (or a limit of zero) has nothing to exceed either way. Only `outOn()` knows the difference.
 */
final class CreditCheck
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly FinancialYears $years,
        private readonly Outstanding $outstanding,
    ) {}

    /**
     * @return array{result: CreditResult, limit: string|null, exposure: string}
     */
    public function evaluate(SalesOrder $order): array
    {
        $companyId = (int) $order->company_id;
        $behaviour = (string) $this->settings->get('credit_limit.behaviour', $companyId);
        $ledger = Ledger::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->find($order->customer_ledger_id);
        $limit = $ledger?->credit_limit;
        $limit = $limit === null || bccomp((string) $limit, '0', 2) <= 0 ? null : bcadd((string) $limit, '0', 2);
        $exposure = $this->exposure($order, (int) ($ledger->credit_days ?? 0));

        if ($behaviour === 'ignore') {
            return ['result' => CreditResult::Ignored, 'limit' => $limit, 'exposure' => $exposure];
        }

        if ($limit === null) {
            return ['result' => CreditResult::NoLimit, 'limit' => null, 'exposure' => $exposure];
        }

        if (bccomp(bcadd($exposure, (string) $order->grand_total, 2), $limit, 2) <= 0) {
            return ['result' => CreditResult::Ok, 'limit' => $limit, 'exposure' => $exposure];
        }

        $result = match (true) {
            $behaviour === 'block' && $order->credit_override_reason !== null => CreditResult::Overridden,
            $behaviour === 'block' => CreditResult::Blocked,
            default => CreditResult::Warn,
        };

        return ['result' => $result, 'limit' => $limit, 'exposure' => $exposure];
    }

    /** Work the answer out now and keep it on the order (what the approver will see). */
    public function refresh(SalesOrder $order): CreditResult
    {
        $answer = $this->evaluate($order);

        $order->forceFill([
            'credit_result' => $answer['result']->value, 'credit_limit' => $answer['limit'], 'credit_exposure' => $answer['exposure'], 'credit_checked_at' => now(),
        ])->save();

        return $answer['result'];
    }

    /** What the customer already has out, leaving this order aside (see the class note). */
    public function exposure(SalesOrder $order, int $creditDays): string
    {
        return $this->outOn((int) $order->company_id, (int) $order->customer_ledger_id, $creditDays, $order->exists ? (int) $order->getKey() : null);
    }

    /** What a customer has out, for a screen that shows the customer rather than an order (Customer 360). The same rule as `exposure()`. */
    public function exposureOf(Ledger $ledger): string
    {
        return $this->outOn((int) $ledger->company_id, (int) $ledger->getKey(), (int) ($ledger->credit_days ?? 0), null);
    }

    /** Is "already out" read from the customer's bills (true once the company's books have begun) rather than from recent orders? */
    public function readsBills(int $companyId): bool
    {
        return $this->years->booksStart($companyId) !== null;
    }

    private function outOn(int $companyId, int $ledgerId, int $creditDays, ?int $exceptOrderId): string
    {
        $orders = SalesOrder::withoutGlobalScopes(Tenancy::SCOPES)
            ->where('company_id', $companyId)->where('customer_ledger_id', $ledgerId)
            ->where('state', '<>', 'cancelled')->whereIn('approval_status', ['pending', 'approved'])
            ->when($exceptOrderId !== null, fn ($q) => $q->whereKeyNot($exceptOrderId));

        if (! $this->readsBills($companyId)) {
            $since = now()->startOfDay()->subDays(max(0, $creditDays))->toDateString();
            $sum = $orders->where('order_date', '>=', $since)->toBase()->selectRaw('coalesce(sum(grand_total), 0) as total')->value('total');

            return bcadd((string) $sum, '0', 2);
        }

        $net = $this->outstanding->position($companyId, $ledgerId, Bill::RECEIVABLE)['net'];
        $notInvoiced = $orders->where('state', 'open')->toBase()->selectRaw('coalesce(sum(grand_total), 0) as total')->value('total');
        $total = bcadd($net, (string) $notInvoiced, 2);

        return bccomp($total, '0', 2) > 0 ? $total : '0.00';
    }

    /** In words, for a message: "limit ₹5,00,000.00; ₹4,20,000.00 already out; this order ₹1,00,000.00". */
    public function describe(SalesOrder $order): string
    {
        $answer = $this->evaluate($order);

        return 'limit '.Format::inr($answer['limit'] ?? '0').'; '.Format::inr($answer['exposure']).' already out; this order '.Format::inr($order->grand_total);
    }
}
