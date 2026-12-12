<?php

namespace App\Modules\Calls\Models;

use App\Modules\Calls\Policies\CallCheckPolicy;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;

/**
 * One point of the company's call checklist — "Greeted and said who is calling", "Found out what the customer needs", "Agreed the next step" — with a weight
 * (1–10). A plain master; a review copies the active checks onto its own lines, so changing the checklist never changes a review already made.
 *
 * @property string $code
 * @property string $name
 * @property int $weight
 * @property int $sort_order
 */
#[Fillable(['code', 'name', 'weight', 'sort_order', 'status', 'remarks'])]
#[UsePolicy(CallCheckPolicy::class)]
class CallCheck extends TenantModel
{
    protected function casts(): array
    {
        return ['weight' => 'integer', 'sort_order' => 'integer'];
    }
}
