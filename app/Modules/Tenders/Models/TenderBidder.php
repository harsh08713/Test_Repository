<?php

namespace App\Modules\Tenders\Models;

use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Another firm that bid for the same tender and what it quoted, as published when the bids were opened (the comparative statement). Kept for the record and
 * for knowing the competition; written only by TenderService while the tender is still open.
 *
 * @property int $tender_id
 * @property string $name
 * @property string|null $quoted_value
 * @property int|null $rank
 * @property bool $qualified
 * @property string|null $note
 * @property int|null $created_by
 */
class TenderBidder extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['quoted_value' => 'decimal:2', 'rank' => 'integer', 'qualified' => 'boolean'];
    }

    /** @return BelongsTo<Tender, $this> */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }
}
