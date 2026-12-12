<?php

namespace App\Modules\Documents\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One upload of a document. Append-only: written once by `DocumentService`, never changed, never deleted (a new upload is a new version).
 *
 * @property int $id
 * @property int $company_id
 * @property int $document_id
 * @property int $version
 * @property string $name
 * @property string $path
 * @property string $mime
 * @property int $size
 * @property string $sha256
 * @property string $scan_status clean|not_scanned (an infected file is never kept)
 * @property string|null $note
 * @property int|null $uploaded_by
 * @property Carbon $created_at
 */
class DocumentVersion extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'size' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A document version never changes: upload a new version instead.'));
        static::deleting(fn () => throw new LogicException('A document version is never deleted.'));
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
