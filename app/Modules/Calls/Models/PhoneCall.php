<?php

namespace App\Modules\Calls\Models;

use App\Models\User;
use App\Modules\Calls\Policies\PhoneCallPolicy;
use App\Modules\CRM\Models\Lead;
use App\Modules\Shared\Models\Concerns\BelongsToCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One call on one person's phone: incoming or outgoing, what came of it, the number, when, and how long they talked. Evidence: what happened never
 * changes and a call is never deleted. Only what is added afterwards may be written later — a recording, the stamp that a missed call was got
 * through to, the stamps that somebody was told about it.
 *
 * Written only by CallService (a screen, a phone app over the API, the demo); who may see a call is CallAccess.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property string $direction incoming|outgoing
 * @property string $outcome connected|missed|rejected|not_answered|busy
 * @property string $channel sim|whatsapp|other
 * @property string $phone
 * @property Carbon $started_at
 * @property int $duration_seconds
 * @property int|null $lead_id
 * @property string $source manual|device
 * @property string|null $device_call_id
 * @property string|null $notes
 * @property string|null $recording_path
 * @property string|null $recording_name
 * @property string|null $recording_mime
 * @property int|null $recording_size
 * @property Carbon|null $recording_added_at
 * @property int|null $recording_added_by
 * @property Carbon|null $returned_at
 * @property int|null $returned_by_call_id
 * @property Carbon|null $alerted_at
 * @property Carbon|null $escalated_at
 * @property int|null $created_by
 */
#[UsePolicy(PhoneCallPolicy::class)]
class PhoneCall extends Model
{
    use BelongsToCompany;

    public const DIRECTIONS = ['outgoing' => 'Outgoing', 'incoming' => 'Incoming'];

    public const OUTCOMES = [
        'connected' => 'Connected', 'missed' => 'Missed', 'rejected' => 'Rejected', 'not_answered' => 'Not answered', 'busy' => 'Busy',
    ];

    /** What can come of a call each way: a call someone rang you with was taken, missed or rejected; one you made got through, was not answered or was busy (or cut). */
    public const OUTCOMES_FOR = [
        'incoming' => ['connected', 'missed', 'rejected'],
        'outgoing' => ['connected', 'not_answered', 'busy', 'rejected'],
    ];

    public const CHANNELS = ['sim' => 'Phone (SIM)', 'whatsapp' => 'WhatsApp', 'other' => 'Other app'];

    public const SOURCES = ['manual' => 'Typed in', 'device' => 'From the phone'];

    /** Incoming calls nobody answered: what the call-back list is made of. */
    public const MISSED = ['missed', 'rejected'];

    /** The only columns that may be written after a call is recorded. */
    private const ADDED_LATER = [
        'recording_path', 'recording_name', 'recording_mime', 'recording_size', 'recording_added_at', 'recording_added_by',
        'returned_at', 'returned_by_call_id', 'alerted_at', 'escalated_at', 'updated_at',
    ];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'duration_seconds' => 'integer',
            'recording_size' => 'integer',
            'recording_added_at' => 'datetime',
            'returned_at' => 'datetime',
            'alerted_at' => 'datetime',
            'escalated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PhoneCall $call) {
            $changed = array_diff(array_keys($call->getDirty()), self::ADDED_LATER);

            if ($changed !== []) {
                throw new LogicException('What happened on a call is never changed (tried: '.implode(', ', $changed).').');
            }
        });
        static::deleting(fn () => throw new LogicException('A call is never deleted.'));
    }

    /** @return BelongsTo<User, $this> whose phone it was */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return HasOne<CallReview, $this> */
    public function review(): HasOne
    {
        return $this->hasOne(CallReview::class);
    }

    public function isMissed(): bool
    {
        return $this->direction === 'incoming' && in_array($this->outcome, self::MISSED, true);
    }

    public function isConnected(): bool
    {
        return $this->outcome === 'connected';
    }

    public function hasRecording(): bool
    {
        return $this->recording_path !== null;
    }

    /** "Incoming · Missed", "Outgoing · Connected". */
    public function label(): string
    {
        return (self::DIRECTIONS[$this->direction] ?? $this->direction).' · '.(self::OUTCOMES[$this->outcome] ?? $this->outcome);
    }

    /** "4m 05s", "52s", "—" for a call nobody talked on. */
    public static function talk(int $seconds): string
    {
        if ($seconds <= 0) {
            return '—';
        }

        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return $h > 0 ? sprintf('%dh %02dm', $h, $m) : ($m > 0 ? sprintf('%dm %02ds', $m, $s) : "{$s}s");
    }

    /**
     * Missed calls nobody has got through to since: an incoming call that was missed or rejected, in the last `$days` days, with no **later
     * connected** call with the same number by anyone in the company. Worked out when asked (not from the sweep's stamp), so the list is right
     * the moment the call-back gets through. The call-back list, the Today tile and the alerts all use this one rule.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeToReturn(Builder $query, CarbonInterface $now, int $days): Builder
    {
        $table = $this->getTable();

        return $query->where("{$table}.direction", 'incoming')
            ->whereIn("{$table}.outcome", self::MISSED)
            ->where("{$table}.started_at", '>=', $now->copy()->subDays($days))
            ->where("{$table}.started_at", '<=', $now)
            ->whereNotExists(fn (QueryBuilder $later) => $later->selectRaw('1')->from("{$table} as later")
                ->whereColumn('later.company_id', "{$table}.company_id")
                ->whereColumn('later.phone', "{$table}.phone")
                ->whereColumn('later.started_at', '>', "{$table}.started_at")
                ->where('later.outcome', 'connected'));
    }
}
