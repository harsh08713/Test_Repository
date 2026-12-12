<?php

namespace App\Modules\Analytics\Http\Livewire;

use App\Models\User;
use App\Modules\Analytics\Services\TodayBoard;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * The "Today" panel at the top of the home dashboard: the late and waiting work (`TodayBoard`) and the person's latest notifications. It is embedded in another page, so it
 * never prints the page's flash message (`<x-status />`).
 */
class TodayPanel extends Component
{
    public const NOTIFICATIONS = 6;

    /** @return Collection<int, DatabaseNotification> */
    #[Computed]
    public function notices(): Collection
    {
        return $this->user()->notifications()->limit(self::NOTIFICATIONS)->get();
    }

    #[Computed]
    public function unread(): int
    {
        return $this->user()->unreadNotifications()->count();
    }

    /** Opens a notification's own link (only a relative one, as the bell does) and marks it read. */
    public function readNotification(string $id): void
    {
        $notification = $this->user()->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();
        $url = $notification->data['url'] ?? null;

        if (is_string($url) && str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            $this->redirect($url, navigate: false);

            return;
        }

        unset($this->notices, $this->unread);
        $this->dispatch('notifications-read');
    }

    public function markAllRead(): void
    {
        $this->user()->unreadNotifications->markAsRead();
        unset($this->notices, $this->unread);
        $this->dispatch('notifications-read');
    }

    public function render(TodayBoard $board): View
    {
        return view('analytics.today-panel', ['tiles' => $board->tiles($this->user())]);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
