<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Shared\Models\Concerns\Auditable;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which account an automatic entry uses (A3a): for the company (no item, no group), for one item group, or for one item — sales and sales returns may be
 * narrowed so, the GST and round-off accounts are the company's. Written only by PostingRules; a change applies to what is posted from then on (a posted
 * voucher keeps its lines). Removing one is real and audited.
 *
 * @property int $id
 * @property int $company_id
 * @property string $rule
 * @property int|null $item_id
 * @property int|null $item_group_id
 * @property int $ledger_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
#[Fillable([])]
class PostingRule extends Model
{
    use Auditable, BelongsToCompany;

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class);
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<ItemGroup, $this> */
    public function itemGroup(): BelongsTo
    {
        return $this->belongsTo(ItemGroup::class);
    }

    protected function auditLogName(): string
    {
        return 'posting_rules';
    }
}
