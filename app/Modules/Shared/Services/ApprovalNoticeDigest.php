<?php

namespace App\Modules\Shared\Services;

use App\Models\User;
use App\Modules\Shared\Notifications\ApprovalRequestedNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sending many documents for approval at once (the records of an import, M0) would otherwise send every approver one
 * in-app notice and one e-mail **per document** — 500 e-mails for a customer list. Inside `gather()` the approval-requested
 * notices are held instead, and when the work is over each approver gets **one** notice naming how many records wait for
 * them. Outside `gather()` nothing changes: `NotifyApprovers` sends one notice per document as before.
 *
 * Bound as a singleton; `gather()` always stops holding (and sends what it held) even when the work throws, because the
 * documents submitted before the failure are committed and their approvers must still hear about them.
 */
final class ApprovalNoticeDigest
{
    /** @var array<int, array{user: User, count: int, level: int}>|null user id => what is held for them; null = not gathering */
    private ?array $held = null;

    /**
     * Stop gathering and hand back what was held.
     *
     * @return array<int, array{user: User, count: int, level: int}>
     */
    private function release(): array
    {
        $held = $this->held ?? [];
        $this->held = null;

        return $held;
    }

    public function collecting(): bool
    {
        return $this->held !== null;
    }

    /** @param  Collection<int, User>  $approvers */
    public function hold(Collection $approvers, int $level): void
    {
        if ($this->held === null) {
            return;
        }

        foreach ($approvers as $approver) {
            $id = (int) $approver->getKey();
            $this->held[$id] ??= ['user' => $approver, 'count' => 0, 'level' => $level];
            $this->held[$id]['count']++;
            $this->held[$id]['level'] = min($this->held[$id]['level'], $level);
        }
    }

    /**
     * Run $work holding approval notices, then tell each approver once: "{count} {noun}s {what}".
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  string  $noun  one record, e.g. "ledger"
     * @param  string  $what  e.g. "from the import “customers.xlsx”"
     * @return T
     */
    public function gather(callable $work, string $noun, string $what, string $requestedBy, ?string $url): mixed
    {
        if ($this->held !== null) {
            return $work();   // already gathering: the outer call sends the digest
        }

        $this->held = [];

        try {
            return $work();
        } finally {
            foreach ($this->release() as $entry) {
                $title = $entry['count'].' '.($entry['count'] === 1 ? $noun : str($noun)->plural()).' '.$what;

                try {
                    $entry['user']->notify(new ApprovalRequestedNotification($title, $url, $requestedBy, $entry['level']));
                } catch (Throwable $e) {
                    // A notice that cannot be sent never undoes the submissions: they are committed and in the approver's inbox.
                    Log::warning('Approval digest could not be sent.', ['user_id' => $entry['user']->getKey(), 'error' => $e->getMessage()]);
                }
            }
        }
    }
}
