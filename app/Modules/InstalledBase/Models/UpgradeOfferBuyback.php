<?php

namespace App\Modules\InstalledBase\Models;

use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * An old machine the company offers to take back against an upgrade offer, at a value: the suggestion worked out from its age and condition (BuybackValuer)
 * and the value offered (a higher one needs a reason). Written only by UpgradeOfferService; while the offer waits for approval or is approved only the
 * collection (`picked_up_on`) and the live flag change. Never deleted except with its draft.
 *
 * @property int $upgrade_offer_id
 * @property int $installed_machine_id
 * @property int $line_no
 * @property string $description
 * @property string $age_years
 * @property string $condition a|b|c|d|dead
 * @property string|null $suggested_value
 * @property string $buyback_value
 * @property string|null $value_reason
 * @property Carbon|null $picked_up_on
 * @property string|null $picked_up_note
 * @property int|null $live_flag
 */
class UpgradeOfferBuyback extends Model
{
    use BelongsToCompany;

    public const CONDITIONS = ['a' => 'A — as new, fully working', 'b' => 'B — good, normal wear', 'c' => 'C — fair, needs service', 'd' => 'D — poor, parts missing', 'dead' => 'Not working'];

    private const AFTER_APPROVAL = ['picked_up_on', 'picked_up_note', 'live_flag', 'updated_by', 'updated_at'];

    protected $guarded = ['id', 'company_id'];

    protected static function booted(): void
    {
        $draft = fn (self $line) => in_array(DB::table('upgrade_offers')->where('id', $line->upgrade_offer_id)->value('approval_status'), ['draft', 'rejected'], true);

        // block closures that return nothing: a "-ing" listener that returns a value stops the other listeners (the company stamp among them)
        static::creating(function (self $line) use ($draft) {
            $draft($line) || throw new LogicException('The buybacks of an upgrade offer that is waiting for approval or approved cannot be changed.');
        });
        static::deleting(function (self $line) use ($draft) {
            $draft($line) || throw new LogicException('The buybacks of an upgrade offer that is waiting for approval or approved cannot be changed.');
        });
        static::updating(function (self $line) use ($draft) {
            if (! $draft($line) && array_diff(array_keys($line->getDirty()), self::AFTER_APPROVAL) !== []) {
                throw new LogicException('The buybacks of an upgrade offer that is waiting for approval or approved cannot be changed.');
            }
        });
    }

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'age_years' => 'decimal:1', 'suggested_value' => 'decimal:2', 'buyback_value' => 'decimal:2', 'picked_up_on' => 'date:Y-m-d', 'live_flag' => 'integer'];
    }

    /** @return BelongsTo<UpgradeOffer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(UpgradeOffer::class, 'upgrade_offer_id');
    }

    /** @return BelongsTo<InstalledMachine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(InstalledMachine::class, 'installed_machine_id');
    }

    public function isAboveSuggestion(): bool
    {
        return $this->suggested_value === null || bccomp((string) $this->buyback_value, (string) $this->suggested_value, 2) > 0;
    }
}
