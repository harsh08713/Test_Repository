<?php

namespace App\Modules\JobWork\Models;

use App\Modules\Masters\Models\Item;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One item to send on a job work order: how much (`planned_quantity`, base units) and how much of it one processed unit takes (`per_output`). Written with the order by `JobWorkService`.
 *
 * @property int $job_work_order_id
 * @property int $line_no
 * @property int $item_id
 * @property string $item_name
 * @property string $planned_quantity
 * @property string $per_output
 */
class JobWorkLine extends TenantModel
{
    /** The table has no active/inactive status of its own. */
    protected $attributes = [];

    protected function casts(): array
    {
        return ['planned_quantity' => 'decimal:3', 'per_output' => 'decimal:6'];
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<JobWorkOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(JobWorkOrder::class, 'job_work_order_id');
    }
}
