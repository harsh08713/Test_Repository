<?php

namespace App\Modules\Shared\Models;

use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * "This import made that record" (M0). Written only by `ImportedRecords::remember()` while an import is applied, read to send the batch for
 * approval and to group it in the approval inbox. **Append-only**: never changed, never removed (it goes only with its batch).
 *
 * @property int $id
 * @property int $company_id
 * @property int $import_batch_id
 * @property string $record_type
 * @property int $record_id
 * @property int $row_number
 * @property Carbon|null $created_at
 */
#[Fillable([])]
class ImportBatchRecord extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('An import record is evidence of what the import made: it is never changed.'));
        static::deleting(fn () => throw new LogicException('An import record is evidence of what the import made: it is never removed.'));
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    /** @return MorphTo<Model, $this> */
    public function record(): MorphTo
    {
        return $this->morphTo('record', 'record_type', 'record_id');
    }
}
