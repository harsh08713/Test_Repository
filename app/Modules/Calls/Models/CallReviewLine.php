<?php

namespace App\Modules\Calls\Models;

use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One check of a review: the check's name and weight as they were when the review was made, and how the call did on it.
 *
 * @property int $id
 * @property int $call_review_id
 * @property int|null $call_check_id
 * @property string $check_name
 * @property int $weight
 * @property string $rating yes|partly|no|na
 * @property int $line_no
 */
class CallReviewLine extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['weight' => 'integer', 'line_no' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A call review is never changed.'));
        static::deleting(fn () => throw new LogicException('A call review is never deleted.'));
    }
}
