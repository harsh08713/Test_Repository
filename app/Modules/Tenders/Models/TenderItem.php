<?php

namespace App\Modules\Tenders\Models;

use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use App\Modules\Tenders\Policies\TenderChildPolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One item of a bid: what we offer (make / model, compliance), how many, our rate before GST and the GST rate copied from the item when saved. The bid's lines
 * change only while it is a draft or sent back; afterwards only the lowest rate quoted (`l1_rate`, once the price bids are opened) is written onto them.
 *
 * @property int $tender_id
 * @property int $line_no
 * @property int $item_id
 * @property int $unit_id
 * @property string $item_name
 * @property string|null $make_model
 * @property string|null $specification
 * @property string $quantity
 * @property string $rate
 * @property string $gst_rate
 * @property string $taxable
 * @property string $tax
 * @property string $total
 * @property string|null $l1_rate
 */
#[UsePolicy(TenderChildPolicy::class)]
class TenderItem extends TenantModel
{
    use ValidatesParentCompany;

    private const AFTER_APPROVAL = ['l1_rate', 'updated_by', 'updated_at'];

    protected $attributes = [];

    protected static function booted(): void
    {
        $draft = fn (self $line) => in_array(DB::table('tenders')->where('id', $line->tender_id)->value('approval_status'), ['draft', 'rejected'], true);

        static::creating(function (self $line) use ($draft) {
            $draft($line) || throw new LogicException('The lines of a tender bid that is waiting for approval or approved cannot be changed.');
        });
        static::deleting(function (self $line) use ($draft) {
            $draft($line) || throw new LogicException('The lines of a tender bid that is waiting for approval or approved cannot be changed.');
        });
        static::updating(function (self $line) use ($draft) {
            if (! $draft($line) && array_diff(array_keys($line->getDirty()), self::AFTER_APPROVAL) !== []) {
                throw new LogicException('The lines of a tender bid that is waiting for approval or approved cannot be changed.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer', 'quantity' => 'decimal:3', 'rate' => 'decimal:4', 'gst_rate' => 'decimal:2', 'taxable' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2',
            'l1_rate' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Tender, $this> */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** How far our rate was above the lowest one (percent, one decimal), once the price bids are known; null when it cannot be said. */
    public function aboveL1Percent(): ?string
    {
        if ($this->l1_rate === null || bccomp((string) $this->l1_rate, '0', 4) <= 0) {
            return null;
        }

        return bcdiv(bcmul(bcsub((string) $this->rate, (string) $this->l1_rate, 4), '100', 4), (string) $this->l1_rate, 1);
    }

    protected function companyScopedParents(): array
    {
        return ['item_id' => Item::class, 'tender_id' => Tender::class];
    }
}
