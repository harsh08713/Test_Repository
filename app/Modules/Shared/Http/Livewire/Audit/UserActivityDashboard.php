<?php

namespace App\Modules\Shared\Http\Livewire\Audit;

use App\Modules\Shared\Services\UserActivity;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/** Who is using the system: sign-ins, changes made, what people mostly work on, and the accounts that have gone quiet. Read-only; needs the audit log right. */
#[Title('User activity')]
class UserActivityDashboard extends Component
{
    #[Url(as: 'days')]
    public string $days = '30';

    public function mount(): void
    {
        Gate::authorize('audit_log.view');
    }

    public function render(UserActivity $activity): View
    {
        $days = ctype_digit($this->days) && in_array((int) $this->days, UserActivity::PERIODS, true) ? (int) $this->days : 30;

        return view('shared.audit.user-activity', ['report' => $activity->forPeriod($days), 'periods' => UserActivity::PERIODS, 'dormantDays' => UserActivity::DORMANT_DAYS]);
    }
}
