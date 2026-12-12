<?php

namespace App\Modules\Calls\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "A call to you was missed — call back": to the person whose phone it rang on (in the app), and, when nobody has got through to the number after the
 * company's time, to their team's manager (in the app and by e-mail). Once each, plain values only.
 */
class MissedCallNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $from,      // "Krishna Tools (LD/AHD/26-27/00004)" or "98250 12345"
        public readonly string $when,      // "24-11-2026 10:42"
        public readonly string $url,
        public readonly ?string $person = null,   // set when it goes to the manager: whose phone it rang on
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->person === null ? ['database'] : ['database', 'mail'];
    }

    private function headline(): string
    {
        return $this->person === null
            ? "You missed a call from {$this->from} at {$this->when}. Call back before the enquiry goes elsewhere"
            : "{$this->person} missed a call from {$this->from} at {$this->when}, and nobody has got through to the number since";
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Missed call not returned: {$this->from}")
            ->greeting("Hello {$notifiable->name},")
            ->line($this->headline().'.')
            ->action('Open the call-back list', url($this->url));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->person === null ? 'missed_call' : 'missed_call_escalated',
            'title' => 'Missed call: '.$this->from,
            'message' => $this->headline().'.',
            'url' => $this->url,
        ];
    }
}
