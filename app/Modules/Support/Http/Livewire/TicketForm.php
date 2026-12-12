<?php

namespace App\Modules\Support\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\CRM\Models\Lead;
use App\Modules\CRM\Services\LeadAccess;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Services\LedgerLookup;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesOrderAccess;
use App\Modules\Shared\Models\Location;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Services\TicketService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Raise a support ticket for a customer, or change one that is still being dealt with. Everything typed is checked again by `TicketService` (the customer is an approved one, the order,
 * invoice and enquiry are that customer's and ones the person may open, an owner works tickets in the branch). A ticket can be raised from a customer's, order's or invoice's page
 * (`?customer=`, `?order=`, `?invoice=`), which only fills the form in.
 */
#[Title('Support ticket')]
class TicketForm extends Component
{
    public const PICK_LIMIT = 50;

    #[Locked]
    public ?int $ticketId = null;

    /** @var array<string, string> */
    public array $t = [
        'location_id' => '', 'customer_ledger_id' => '', 'category_id' => '', 'priority' => '', 'subject' => '', 'description' => '', 'contact_name' => '', 'contact_phone' => '',
        'contact_email' => '', 'sales_order_id' => '', 'sales_invoice_id' => '', 'lead_id' => '', 'owner_id' => '',
    ];

    public string $customerSearch = '';

    /** For someone who does not assign tickets: take the new one oneself instead of leaving it in the queue. */
    public bool $takeIt = false;

    public function mount(?Ticket $editing = null): void
    {
        if ($editing !== null && $editing->exists) {
            Gate::authorize('work', $editing);
            $this->ticketId = $editing->id;
            $this->t = array_map(fn ($v) => (string) ($v ?? ''), [
                'location_id' => $editing->location_id, 'customer_ledger_id' => $editing->customer_ledger_id, 'category_id' => $editing->category_id, 'priority' => $editing->priority,
                'subject' => $editing->subject, 'description' => $editing->description, 'contact_name' => $editing->contact_name, 'contact_phone' => $editing->contact_phone,
                'contact_email' => $editing->contact_email, 'sales_order_id' => $editing->sales_order_id, 'sales_invoice_id' => $editing->sales_invoice_id, 'lead_id' => $editing->lead_id,
                'owner_id' => $editing->owner_id,
            ]);

            return;
        }

        Gate::authorize('create', Ticket::class);
        $branches = $this->branches();
        $this->t['location_id'] = count($branches) === 1 ? (string) array_key_first($branches) : '';

        // filled in from a record's page: only what the person may open is taken, and the service checks it again
        $order = ctype_digit((string) request()->query('order')) ? SalesOrder::query()->find((int) request()->query('order')) : null;
        $invoice = ctype_digit((string) request()->query('invoice')) ? SalesInvoice::query()->find((int) request()->query('invoice')) : null;
        $customer = ctype_digit((string) request()->query('customer')) ? (int) request()->query('customer') : null;

        if ($order !== null && Gate::allows('view', $order)) {
            $this->t['sales_order_id'] = (string) $order->id;
            $customer = $order->customer_ledger_id;
            $this->t['location_id'] = (string) $order->location_id;
        }

        if ($invoice !== null && Gate::allows('view', $invoice)) {
            $this->t['sales_invoice_id'] = (string) $invoice->id;
            $this->t['sales_order_id'] = (string) ($invoice->sales_order_id ?? $this->t['sales_order_id']);
            $customer = $invoice->customer_ledger_id;
            $this->t['location_id'] = (string) $invoice->location_id;
        }

        if ($customer !== null && app(LedgerLookup::class)->usable($customer, LedgerType::Customer) !== null) {
            $this->t['customer_ledger_id'] = (string) $customer;
        }
    }

    public function updatedT(mixed $value, string $field): void
    {
        if ($field === 'customer_ledger_id') {
            $this->t['sales_order_id'] = $this->t['sales_invoice_id'] = $this->t['lead_id'] = '';
        }

        if ($field === 'category_id' && $this->ticketId === null && ctype_digit((string) $value)) {
            $this->t['priority'] = (string) (TicketCategory::query()->whereKey((int) $value)->value('default_priority') ?? $this->t['priority']);
        }
    }

    public function save(TicketService $service): void
    {
        $this->resetErrorBag();
        $user = $this->user();

        if ($this->ticketId === null && ! $user->can('ticket.assign')) {
            $this->t['owner_id'] = $this->takeIt ? (string) $user->id : '';
        }

        try {
            $ticket = $this->ticketId === null
                ? $service->create($this->t, $user)
                : $service->update(Ticket::query()->findOrFail($this->ticketId), $this->t, $user);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('t.'.$key, $messages[0] ?? 'Check this.');
            }

            return;
        } catch (FieldRuleException $e) {
            $this->addError('form', $e->getMessage());

            return;
        }

        session()->flash('status', $this->ticketId === null ? 'Ticket '.$ticket->ticket_number.' raised.' : 'Ticket saved.');
        $this->redirectRoute('support.tickets.show', $ticket->id, navigate: true);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array<int, string> */
    private function branches(): array
    {
        return Location::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all();
    }

    public function render(LedgerLookup $ledgers, TicketService $service): View
    {
        $user = $this->user();
        $customerId = ctype_digit($this->t['customer_ledger_id']) ? (int) $this->t['customer_ledger_id'] : null;

        $customers = $ledgers->search(LedgerType::Customer, $this->customerSearch, self::PICK_LIMIT)->mapWithKeys(fn ($l): array => [(int) $l->id => (string) $l->name])->all();

        if ($customerId !== null && ! array_key_exists($customerId, $customers) && ($chosen = $ledgers->usable($customerId, LedgerType::Customer)) !== null) {
            $customers = [$chosen->id => $chosen->name] + $customers;
        }

        // the customer's orders, invoices and enquiries that this person may open
        $orders = $customerId === null ? [] : app(SalesOrderAccess::class)->restrict(SalesOrder::query(), $user)->where('customer_ledger_id', $customerId)
            ->latest('order_date')->limit(30)->pluck('so_number', 'id')->all();
        $invoices = $customerId === null ? [] : app(SalesOrderAccess::class)->restrictInvoices(SalesInvoice::query(), $user)->where('customer_ledger_id', $customerId)
            ->latest('invoice_date')->limit(30)->pluck('invoice_number', 'id')->all();
        $leads = $customerId === null ? [] : app(LeadAccess::class)->restrict(Lead::query(), $user)->where('customer_ledger_id', $customerId)
            ->latest('id')->limit(30)->pluck('lead_number', 'leads.id')->all();

        // who may be given it: active members who may work tickets in the branch (offered to those who assign)
        $owners = [];

        if ($this->ticketId === null && $user->can('ticket.assign') && ctype_digit($this->t['location_id'])) {
            $companyId = (int) Location::query()->whereKey((int) $this->t['location_id'])->value('company_id');
            $probe = new Ticket;
            $probe->forceFill(['company_id' => $companyId, 'location_id' => (int) $this->t['location_id']]);
            $owners = User::query()->whereIn('id', DB::table('company_user')->where('company_id', $companyId)->select('user_id'))->where('is_active', true)->orderBy('name')
                ->get(['id', 'name'])->filter(fn (User $u) => $service->mayOwn((int) $u->id, $probe))->pluck('name', 'id')->all();
        }

        return view('support.form', [
            'branches' => $this->branches(),
            'customers' => $customers,
            'categories' => TicketCategory::query()->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all(),
            'priorities' => Ticket::PRIORITIES,
            'orders' => $orders, 'invoices' => $invoices, 'leads' => $leads,
            'owners' => $owners,
            'canAssign' => $user->can('ticket.assign'),
            'editingNumber' => $this->ticketId === null ? null : Ticket::query()->whereKey($this->ticketId)->value('ticket_number'),
        ]);
    }
}
