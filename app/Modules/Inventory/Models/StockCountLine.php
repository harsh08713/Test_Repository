<?php

namespace App\Modules\Inventory\Models;

use App\Models\User;
use App\Modules\Masters\Models\Item;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One stock pool (item × batch at the count's branch) on a stock count: what the books said when the line was made, the cost it is valued at, and what was
 * counted (null = not yet). Written only by StockCountService (and its open flag by the poster); quantities are in the item's base unit.
 *
 * A line never changes once its count is waiting for approval or approved — except `open_flag`, which the posting clears.
 *
 * @property int $id
 * @property int $company_id
 * @property int $stock_count_id
 * @property int $location_id
 * @property int $item_id
 * @property int|null $batch_id
 * @property int $batch_key
 * @property string|null $item_code
 * @property string $item_name
 * @property string|null $batch_no
 * @property string|null $unit_code
 * @property string $book_quantity
 * @property Carbon $book_taken_at
 * @property string|null $unit_cost
 * @property string|null $counted_quantity
 * @property string|null $first_counted_quantity
 * @property int|null $counted_by
 * @property Carbon|null $counted_at
 * @property string|null $recount_note
 * @property bool $added
 * @property int|null $open_flag
 */
#[Fillable([])]
class StockCountLine extends Model
{
    use BelongsToCompany, BelongsToLocation;

    protected static function booted(): void
    {
        static::updating(function (self $line) {
            if (array_diff(array_keys($line->getDirty()), ['open_flag', 'updated_at']) === []) {
                return;
            }

            $approval = DB::table('stock_counts')->where('id', $line->stock_count_id)->value('approval_status');

            if (in_array($approval, ['pending', 'approved'], true)) {
                throw new LogicException('A line of a stock count that is waiting for approval or approved cannot be changed.');
            }
        });

        static::deleting(function (self $line) {
            if (! $line->added || $line->counted_quantity !== null) {
                throw new LogicException('Only a line added by hand and not counted yet can be taken off a count.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'book_quantity' => 'decimal:3', 'unit_cost' => 'decimal:4', 'counted_quantity' => 'decimal:3', 'first_counted_quantity' => 'decimal:3',
            'book_taken_at' => 'datetime', 'counted_at' => 'datetime', 'added' => 'boolean',
        ];
    }

    public function isCounted(): bool
    {
        return $this->counted_quantity !== null;
    }

    /** @return BelongsTo<StockCount, $this> */
    public function stockCount(): BelongsTo
    {
        return $this->belongsTo(StockCount::class);
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Batch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by');
    }
}
