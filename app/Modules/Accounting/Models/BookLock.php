<?php

namespace App\Modules\Accounting\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use App\Modules\Shared\Models\Location;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One change of a book lock: "nothing dated on or before this day may be posted" for the company (no branch) or for one branch — or, with no date, the
 * lock lifted. **Append-only**: the newest row of each scope is in force, the older ones are the history (who, when, why). Written only by BookLocks.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $location_id
 * @property Carbon|null $locked_through
 * @property string $reason
 * @property int|null $created_by
 * @property Carbon|null $created_at
 */
#[Fillable([])]
class BookLock extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A book lock is history: change it by adding a new one.'));
        static::deleting(fn () => throw new LogicException('A book lock is history: it is never removed.'));
    }

    protected function casts(): array
    {
        return ['locked_through' => 'date:Y-m-d', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
