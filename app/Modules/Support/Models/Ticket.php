<?php

namespace App\Modules\Support\Models;

use App\Models\User;
use App\Modules\CRM\Models\Lead;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Shared\Models\Concerns\BelongsToLocation;
use App\Modules\Shared\Models\TenantModel;
use App\Modules\Support\Policies\TicketPolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A customer's support ticket (brief §6.10). Changed only through `TicketService`: its state moves along `MOVES`, each move (and each change of owner) written to `ticket_history`. A closed or
 * cancelled ticket never changes; a resolved one can be opened again (with a reason) until it is closed. Never deleted.
 *
 * @property int $location_id
 * @property string $ticket_number
 * @property int $customer_ledger_id
 * @property string $party_name
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_email
 * @property int $category_id
 * @property string $priority low|normal|high|urgent
 * @property string $state open|in_progress|waiting_customer|resolved|closed|cancelled
 * @property string $subject
 * @property string $description
 * @property int|null $owner_id
 * @property int|null $sales_order_id
 * @property int|null $sales_invoice_id
 * @property int|null $lead_id
 * @property Carbon|null $first_responded_at
 * @property Carbon|null $reopened_at
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property string|null $resolution
 * @property Carbon|null $closed_at
 * @property string|null $cancel_reason
 */
#[UsePolicy(TicketPolicy::class)]
class Ticket extends TenantModel
{
    use BelongsToLocation;

    public const STATES = [
        'open' => 'Open', 'in_progress' => 'Being worked on', 'waiting_customer' => 'Waiting for the customer', 'resolved' => 'Resolved', 'closed' => 'Closed', 'cancelled' => 'Cancelled',
    ];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    /** state => the states it may move to by hand (resolving and cancelling have their own steps, which ask for a resolution or a reason). */
    public const MOVES = [
        'open' => ['in_progress', 'waiting_customer'],
        'in_progress' => ['waiting_customer', 'open'],
        'waiting_customer' => ['in_progress'],
    ];

    /** A ticket still being dealt with. */
    public const LIVE = ['open', 'in_progress', 'waiting_customer'];

    protected $attributes = ['state' => 'open', 'priority' => 'normal'];

    protected static function booted(): void
    {
        static::updating(function (self $ticket) {
            if (in_array((string) $ticket->getRawOriginal('state'), ['closed', 'cancelled'], true)) {
                throw new LogicException('A closed or cancelled ticket does not change.');
            }
        });

        static::deleting(fn () => throw new LogicException('A ticket is never deleted: cancel it instead.'));
    }

    protected function casts(): array
    {
        return [
            'first_responded_at' => 'datetime', 'reopened_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    public function isLive(): bool
    {
        return in_array($this->state, self::LIVE, true);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Ledger::class, 'customer_ledger_id');
    }

    /** @return BelongsTo<TicketCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(TicketCategory::class, 'category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    /** @return HasMany<TicketNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(TicketNote::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<TicketHistory, $this> */
    public function history(): HasMany
    {
        return $this->hasMany(TicketHistory::class)->orderBy('created_at')->orderBy('id');
    }
}
