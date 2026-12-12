<?php

namespace App\Modules\Portal\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * The e-mail that carries a portal link: an invitation (choose a password) or a password reset. **Not queued on purpose**: a queued notification would
 * keep the link — a secret — in the jobs table, and staff must hear at once when the invitation could not be sent.
 */
class PortalLink extends Notification
{
    public function __construct(
        public readonly string $purpose,
        public readonly string $url,
        public readonly string $companyName,
        public readonly ?Carbon $expiresAt,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $until = $this->expiresAt?->format('d-m-Y H:i');

        if ($this->purpose === 'reset') {
            return (new MailMessage)->subject("A new password for the {$this->companyName} customer portal")
                ->greeting("Hello {$notifiable->name},")
                ->line('Somebody asked for a new password for your customer portal account. If it was you, choose one here:')
                ->action('Choose a new password', $this->url)
                ->line("The link works once and runs out at {$until}. If you did not ask for it, ignore this e-mail: your password stays as it is.");
        }

        return (new MailMessage)->subject("Your access to the {$this->companyName} customer portal")
            ->greeting("Hello {$notifiable->name},")
            ->line("{$this->companyName} has opened its customer portal to you: your quotations, orders, invoices and support tickets in one place.")
            ->action('Choose your password', $this->url)
            ->line("The link works once and runs out at {$until}. Please do not forward it: whoever uses it can act for your company.");
    }
}
