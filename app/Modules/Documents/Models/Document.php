<?php

namespace App\Modules\Documents\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A document kept on a record. Written only by `DocumentService`; who may see it is the record's business (`DocumentAccess`). A removed document is hidden, never deleted, and does not
 * come back; its versions stay as they were.
 *
 * @property int $id
 * @property int $company_id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $category
 * @property string $title
 * @property Carbon|null $valid_until
 * @property int $version_count
 * @property Carbon|null $expiry_notified_at
 * @property int|null $created_by
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property string|null $remove_reason
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Document extends Model
{
    use BelongsToCompany;

    /** The kinds of document a company keeps. */
    public const CATEGORIES = [
        'drawing' => 'Drawing / specification',
        'certificate' => 'Certificate / licence',
        'agreement' => 'Agreement / contract',
        'offer' => 'Quotation / offer',
        'invoice' => 'Invoice / bill',
        'delivery' => 'Delivery note / proof of delivery',
        'test_report' => 'Test or inspection report',
        'photo' => 'Photo',
        'manual' => 'Manual / warranty',
        'other' => 'Other',
    ];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'expiry_notified_at' => 'datetime', 'removed_at' => 'datetime', 'version_count' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $doc) {
            if ($doc->getRawOriginal('removed_at') !== null) {
                throw new LogicException('A removed document does not change.');
            }
        });

        static::deleting(fn () => throw new LogicException('A document is never deleted: remove it (with a reason) instead.'));
    }

    public function isPresent(): bool
    {
        return $this->removed_at === null;
    }

    /** Days until it runs out (negative once it has), or null when it has no end. */
    public function daysLeft(?Carbon $today = null): ?int
    {
        return $this->valid_until === null ? null : (int) ($today ?? now())->copy()->startOfDay()->diffInDays($this->valid_until->copy()->startOfDay(), false);
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<DocumentVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(DocumentVersion::class)->orderByDesc('version');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }
}
