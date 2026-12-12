<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Support\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;

/**
 * Support tickets raised in the period at the branches the person works in (the ticket screens' own reach), with how long the first reply and the resolution took and whether a service
 * level was missed (a breach in the SLA log). Read only.
 */
final class TicketRegister extends Report
{
    public function key(): string
    {
        return 'ticket-register';
    }

    public function title(): string
    {
        return 'Support tickets';
    }

    public function description(): string
    {
        return 'Tickets raised in the period: customer, category, priority, where each stands, who has it, how long the first reply and the resolution took, and whether a service level was missed.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function permission(): string
    {
        return 'ticket.view';
    }

    public function filters(): array
    {
        return ['date', 'branch', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Raised on';
    }

    public function choiceLabel(): string
    {
        return 'State';
    }

    public function choices(): array
    {
        return Ticket::STATES;
    }

    public function note(): string
    {
        return 'Hours are counted on the clock, not in working hours. “SLA missed” means a ticket clock ran out (the SLA log has it), whether it was answered late or not at all.';
    }

    public function columns(): array
    {
        return [
            new C('ticket_number', 'Ticket'), new C('raised_at', 'Raised', C::DATETIME), new C('branch', 'Branch'), new C('party_name', 'Customer'), new C('subject', 'Subject'),
            new C('category_name', 'Category'), new C('priority_label', 'Priority'), new C('state_label', 'State'), new C('owner_name', 'With'),
            new C('reply_hours', 'First reply (hours)'), new C('resolve_hours', 'Resolved in (hours)'), new C('sla_missed', 'SLA missed'),
        ];
    }

    public function query(ReportInput $input, User $user): Builder
    {
        $query = Ticket::query()
            ->leftJoin('ticket_categories', 'ticket_categories.id', '=', 'tickets.category_id')
            ->leftJoin('locations', 'locations.id', '=', 'tickets.location_id')
            ->leftJoin('users', 'users.id', '=', 'tickets.owner_id')
            ->select([
                'tickets.id', 'tickets.ticket_number', 'tickets.created_at as raised_at', 'tickets.party_name', 'tickets.subject', 'tickets.priority', 'tickets.state',
                'ticket_categories.name as category_name', 'locations.name as branch', 'users.name as owner_name',
            ])
            ->selectRaw('round(timestampdiff(minute, tickets.created_at, tickets.first_responded_at) / 60, 1) as reply_hours')
            ->selectRaw('round(timestampdiff(minute, tickets.created_at, tickets.resolved_at) / 60, 1) as resolve_hours')
            ->selectRaw("case when exists (select 1 from sla_breaches where sla_breaches.subject_type = 'ticket' and sla_breaches.subject_id = tickets.id) then 'Yes' else 'No' end as sla_missed");

        $this->between($query, 'tickets.created_at', $input, true);
        $input->branch === null || $query->where('tickets.location_id', $input->branch);
        $input->choice === null || $query->where('tickets.state', $input->choice);

        return $query->orderByDesc('tickets.created_at')->orderByDesc('tickets.id');
    }

    public function present(object $row): array
    {
        $out = parent::present($row);
        $out['priority_label'] = Ticket::PRIORITIES[(string) $row->getRawOriginal('priority')] ?? '';
        $out['state_label'] = Ticket::STATES[(string) $row->getRawOriginal('state')] ?? '';
        $out['owner_name'] ??= 'Nobody yet';

        return $out;
    }

    public function summary(ReportInput $input, User $user): array
    {
        $rows = $this->totals($this->query($input, $user), "count(*) as total, sum(case when tickets.state in ('open', 'in_progress', 'waiting_customer') then 1 else 0 end) as live, "
            .'round(avg(timestampdiff(minute, tickets.created_at, tickets.first_responded_at)) / 60, 1) as reply');

        return [
            'Tickets' => number_format((int) ($rows->total ?? 0)),
            'Still being dealt with' => number_format((int) ($rows->live ?? 0)),
            'Average first reply' => ($rows->reply ?? null) === null ? '—' : $rows->reply.' h',
        ];
    }
}
