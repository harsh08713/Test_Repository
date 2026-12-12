<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Models\LedgerFreeze;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Account freezes — the one door for them. A frozen ledger takes **no new postings**: a voucher touching it cannot be saved, sent for approval or posted
 * until it is thawed. What is already in the books stays. Every freeze and thaw is a row with a reason (append-only; the newest row of a ledger is in force).
 */
final class LedgerFreezes
{
    /**
     * Which of these ledgers are frozen now.
     *
     * @param  list<int>  $ledgerIds
     * @return list<int>
     */
    public function frozenAmong(int $companyId, array $ledgerIds): array
    {
        if ($ledgerIds === []) {
            return [];
        }

        $latest = LedgerFreeze::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereIn('ledger_id', array_values(array_unique($ledgerIds)))
            ->selectRaw('max(id) as id')->groupBy('ledger_id')->pluck('id');

        return LedgerFreeze::withoutGlobalScopes(Tenancy::SCOPES)->whereIn('id', $latest)->where('frozen', true)->pluck('ledger_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function isFrozen(int $companyId, int $ledgerId): bool
    {
        return $this->frozenAmong($companyId, [$ledgerId]) !== [];
    }

    /**
     * Freeze or thaw a ledger.
     *
     * @throws ValidationException
     */
    public function set(Ledger $ledger, bool $frozen, string $reason, User $actor): LedgerFreeze
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Say why (5 to 500 characters).']);
        }

        return DB::transaction(function () use ($ledger, $frozen, $reason, $actor) {
            Ledger::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($ledger->getKey())->lockForUpdate()->firstOrFail();   // two people at once: one row each, in turn

            if ($this->isFrozen((int) $ledger->company_id, (int) $ledger->getKey()) === $frozen) {
                throw ValidationException::withMessages(['reason' => $frozen ? 'This account is already frozen.' : 'This account is not frozen.']);
            }

            $row = new LedgerFreeze;
            $row->forceFill(['company_id' => (int) $ledger->company_id, 'ledger_id' => $ledger->getKey(), 'frozen' => $frozen, 'reason' => $reason, 'created_by' => $actor->getKey()])->save();

            activity('ledgers')->causedBy($actor)->performedOn($ledger)->event($frozen ? 'frozen' : 'thawed')
                ->withProperties(['reason' => $reason])->log($frozen ? 'account frozen' : 'account thawed');

            return $row;
        });
    }

    /**
     * The ledgers frozen now, with the freeze that is in force.
     *
     * @return Collection<int, LedgerFreeze>
     */
    public function frozen(int $companyId): Collection
    {
        $latest = LedgerFreeze::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->selectRaw('max(id) as id')->groupBy('ledger_id')->pluck('id');

        return LedgerFreeze::withoutGlobalScopes(Tenancy::SCOPES)->with(['ledger:id,code,name,ledger_type', 'author:id,name'])
            ->whereIn('id', $latest)->where('frozen', true)->orderByDesc('id')->get();
    }
}
