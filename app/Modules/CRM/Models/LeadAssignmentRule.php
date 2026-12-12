<?php

namespace App\Modules\CRM\Models;

use App\Models\User;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\TenantModel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A rule that hands new leads in a branch's pool to a list of people, in turn (`round_robin`) or to whoever has the fewest open leads (`fewest_open`),
 * optionally only leads from some sources. It acts as the person who saved it (`run_as`) through LeadTransferService, so a hand-over by a rule is
 * checked, recorded and told exactly like one made on the screen. Written only by LeadAssigner.
 *
 * @property int $location_id
 * @property string $name
 * @property list<int>|null $source_ids
 * @property list<int> $member_ids
 * @property string $method round_robin|fewest_open
 * @property bool $skip_on_leave
 * @property int $priority
 * @property int $run_as
 * @property Carbon $starts_at
 * @property int|null $last_user_id
 * @property Carbon|null $last_assigned_at
 * @property int $assigned_count
 * @property string|null $last_problem
 * @property Carbon|null $last_problem_at
 */
#[Fillable(['name', 'method', 'skip_on_leave', 'priority', 'status', 'remarks'])]
class LeadAssignmentRule extends TenantModel
{
    use BelongsToLocation;

    protected function casts(): array
    {
        return [
            'source_ids' => 'array',
            'member_ids' => 'array',
            'skip_on_leave' => 'boolean',
            'priority' => 'integer',
            'starts_at' => 'datetime',
            'last_assigned_at' => 'datetime',
            'last_problem_at' => 'datetime',
            'assigned_count' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function runAs(): BelongsTo
    {
        return $this->belongsTo(User::class, 'run_as');
    }

    /** @return BelongsTo<User, $this> */
    public function lastUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_user_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    protected function auditLogName(): string
    {
        return 'lead_assignment_rules';
    }
}
