<?php

namespace App\Modules\Accounting\Models;

use App\Models\User;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One change of a ledger's freeze: frozen (nothing may be posted to it — an account under dispute, a closed bank account) or thawed, with the reason.
 * **Append-only**: the newest row of a ledger is in force. Written only by LedgerFreezes. Kept apart from the ledger itself, so freezing an account does
 * not re-open the ledger's own approval.
 *
 * @property int $id
 * @property int $company_id
 * @property int $ledger_id
 * @property bool $frozen
 * @property string $reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable([])]
class LedgerFreeze extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A freeze is history: change it by adding a new one.'));
        static::deleting(fn () => throw new LogicException('A freeze is history: it is never removed.'));
    }

    protected function casts(): array
    {
        return ['frozen' => 'boolean', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
