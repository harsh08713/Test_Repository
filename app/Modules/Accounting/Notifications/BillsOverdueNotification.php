<?php

namespace App\Modules\Accounting\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** "These invoices of your customers fell due and are not paid" — to the invoice's salesperson, once per bill, in the app. Plain values only. */
class BillsOverdueNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  list<string>  $examples  "SI/AHD/26-27/00012 – Krishna Tools – ₹1,20,000.00" */
    public function __construct(
        public readonly int $count,
        public readonly string $total,
        public readonly array $examples,
        public readonly string $url,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $more = $this->count > count($this->examples) ? ' and '.($this->count - count($this->examples)).' more' : '';

        return [
            'kind' => 'bills_overdue',
            'title' => $this->count === 1 ? 'An invoice is overdue' : "{$this->count} invoices are overdue",
            'message' => "Not paid by the due date ({$this->total} in all): ".implode('; ', $this->examples).$more.'. Follow up with the customers.',
            'url' => $this->url,
        ];
    }
}
