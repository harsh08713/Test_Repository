<?php

namespace App\Modules\Calls\Services;

use App\Models\User;
use App\Modules\Calls\Models\PhoneCall;
use App\Modules\CRM\Services\SalesScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose calls a person may see, listen to and review — the one rule the policy, the lists, the dashboard, the reports and the Today board share.
 *
 *  - **See** a call (its number, time, talk time, lead, review): one's own; the calls of the people one manages (the active teams one runs — SalesScope);
 *    everyone's with `sales.scope_all`. A call has no branch: it is the person's, like their attendance.
 *  - **Listen** to a recording: one's own; anyone else's in reach only with `phone_call.listen`. A recording is somebody's voice, so it needs a right of
 *    its own beyond seeing that the call happened.
 *  - **Review** a call: `phone_call.review`, a call in reach, connected (there was a conversation), not one's own and not reviewed yet.
 *
 * The lead a call was with is shown only to someone who may open that lead (LeadAccess) — seeing a call never opens a lead.
 */
final class CallAccess
{
    public function __construct(private readonly SalesScope $scope) {}

    public function sees(User $user, PhoneCall $call): bool
    {
        return $user->can('phone_call.view') && $this->scope->sees($user, (int) $call->user_id);
    }

    public function mayListen(User $user, PhoneCall $call): bool
    {
        if (! $call->hasRecording() || ! $this->sees($user, $call)) {
            return false;
        }

        return (int) $call->user_id === (int) $user->getKey() || $user->can('phone_call.listen');
    }

    /** May $user add a recording to this call? The person whose call it was, or someone who may listen to the calls of the people they manage. */
    public function mayAddRecording(User $user, PhoneCall $call): bool
    {
        if ($call->hasRecording() || ! $call->isConnected() || ! $this->sees($user, $call)) {
            return false;
        }

        return ((int) $call->user_id === (int) $user->getKey() && $user->can('phone_call.create')) || $user->can('phone_call.listen');
    }

    /** Why $user may not review this call, or null when they may. */
    public function reviewProblem(User $user, PhoneCall $call): ?string
    {
        return match (true) {
            ! $user->can('phone_call.review') => 'You do not review calls.',
            ! $this->sees($user, $call) => 'This call is not one of the calls you look after.',
            (int) $call->user_id === (int) $user->getKey() => 'Nobody reviews their own calls.',
            ! $call->isConnected() || $call->duration_seconds <= 0 => 'Only a call where somebody talked can be reviewed.',
            $call->review()->exists() => 'This call has already been reviewed.',
            default => null,
        };
    }

    /**
     * Limit a call query to what $user may see.
     *
     * @param  Builder<PhoneCall>  $query
     * @return Builder<PhoneCall>
     */
    public function restrict(Builder $query, User $user): Builder
    {
        if (! $user->can('phone_call.view')) {
            return $query->whereRaw('1 = 0');
        }

        $visible = $this->scope->visibleUserIds($user);

        return $visible === null ? $query : $query->whereIn($query->getModel()->qualifyColumn('user_id'), $visible);
    }

    /**
     * The people whose calls $user may see, for a picker: null = everyone.
     *
     * @return list<int>|null
     */
    public function people(User $user): ?array
    {
        return $this->scope->visibleUserIds($user);
    }
}
