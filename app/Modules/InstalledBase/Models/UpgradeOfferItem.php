<?php

namespace App\Modules\InstalledBase\Models;

use App\Modules\InstalledBase\Policies\UpgradeOfferChildPolicy;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\Unit;
use App\Modules\Shared\Models\Concerns\ValidatesParentCompany;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A new machine on an upgrade offer: the rate master's rate when it was saved and the rate offered (the same, or an audited override with a reason), GST
 * from the item. Changed only while the offer is a draft or sent back.
 *
 * @property int $upgrade_offer_id
 * @property int $line_no
 * @property int $item_id
 * @property int $unit_id
 * @property string $item_name
 * @property string $quantity
 * @property string $list_rate
 * @property string $rate
 * @property string|null $rate_reason
 * @property string $gst_rate
 * @property string $taxable
 * @property string $tax
 * @property string $total
 */
#[UsePolicy(UpgradeOfferChildPolicy::class)]
class UpgradeOfferItem extends TenantModel
{
    use ValidatesParentCompany;

    protected $attributes = [];

    protected static function booted(): void
    {
        $guard = function (self $line) {
            if (! in_array(DB::table('upgrade_offers')->where('id', $line->upgrade_offer_id)->value('approval_status'), ['draft', 'rejected'], true)) {
                throw new LogicException('The lines of an upgrade offer that is waiting for approval or approved cannot be changed.');
            }
        };

        static::creating($guard);
        static::updating($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer', 'quantity' => 'decimal:3', 'list_rate' => 'decimal:4', 'rate' => 'decimal:4', 'gst_rate' => 'decimal:2', 'taxable' => 'decimal:2', 'tax' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<UpgradeOffer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(UpgradeOffer::class, 'upgrade_offer_id');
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

    public function isOverridden(): bool
    {
        return bccomp((string) $this->rate, (string) $this->list_rate, 4) !== 0;
    }

    protected function companyScopedParents(): array
    {
        return ['item_id' => Item::class, 'upgrade_offer_id' => UpgradeOffer::class];
    }
}
