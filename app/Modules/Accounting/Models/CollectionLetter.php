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
 * A statement of a customer's open and overdue bills that was made (downloaded) or e-mailed (A2) — with the bills as the letter listed them. Append-only.
 *
 * @property int $id
 * @property int $company_id
 * @property int $ledger_id
 * @property string $channel pdf|email
 * @property string|null $sent_to
 * @property Carbon $as_on
 * @property string $outstanding
 * @property string $overdue
 * @property list<array<string, string|int|null>> $bills
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable([])]
class CollectionLetter extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A collection letter is a record of what was sent: it never changes.'));
        static::deleting(fn () => throw new LogicException('A collection letter is a record of what was sent: it is never removed.'));
    }

    protected function casts(): array
    {
        return ['as_on' => 'date:Y-m-d', 'outstanding' => 'decimal:2', 'overdue' => 'decimal:2', 'bills' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
