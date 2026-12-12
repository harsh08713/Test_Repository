<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Shared\Models\Concerns\Auditable;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A company's automatic posting switch (A3a): the day from which issued invoices and approved returns post themselves to the books (null = off). Written
 * only by PostingRules.
 *
 * @property int $id
 * @property int $company_id
 * @property Carbon|null $auto_post_from
 * @property int|null $created_by
 * @property int|null $updated_by
 */
#[Fillable([])]
class PostingSetup extends Model
{
    use Auditable, BelongsToCompany;

    protected function casts(): array
    {
        return ['auto_post_from' => 'date:Y-m-d'];
    }

    protected function auditLogName(): string
    {
        return 'posting_rules';
    }
}
