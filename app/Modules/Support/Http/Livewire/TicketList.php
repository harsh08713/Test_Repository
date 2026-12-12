<?php

namespace App\Modules\Support\Http\Livewire;

use App\Modules\Shared\Models\Location;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketCategory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Support tickets at the branches the person works in: the queue (unassigned), their own and everyone's, the urgent and the oldest first. */
#[Title('Support tickets')]
class TicketList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    public const SHOW = ['mine' => 'Mine', 'queue' => 'Unassigned', 'all' => 'Everyone’s'];

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'show')]
    public string $show = 'all';

    #[Url(as: 'state')]
    public string $state = 'live';

    #[Url(as: 'priority')]
    public string $priority = '';

    #[Url(as: 'category')]
    public string $category = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Ticket::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'show', 'state', 'priority', 'category', 'branch'], true)) {
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $tickets = Ticket::query()->with(['category:id,name', 'owner:id,name', 'location:id,name'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('ticket_number', 'like', $like)->orWhere('party_name', 'like', $like)->orWhere('subject', 'like', $like)))
            ->when($this->show === 'mine', fn (Builder $q) => $q->where('owner_id', Auth::id()))
            ->when($this->show === 'queue', fn (Builder $q) => $q->whereNull('owner_id'))
            ->when($this->state === 'live', fn (Builder $q) => $q->whereIn('state', Ticket::LIVE))
            ->when(array_key_exists($this->state, Ticket::STATES), fn (Builder $q) => $q->where('state', $this->state))
            ->when(array_key_exists($this->priority, Ticket::PRIORITIES), fn (Builder $q) => $q->where('priority', $this->priority))
            ->when(ctype_digit($this->category), fn (Builder $q) => $q->where('category_id', (int) $this->category))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")->orderBy('created_at')->orderBy('id')
            ->paginate(self::PER_PAGE);

        return view('support.list', [
            'tickets' => $tickets,
            'states' => Ticket::STATES,
            'priorities' => Ticket::PRIORITIES,
            'shows' => self::SHOW,
            'categories' => TicketCategory::query()->orderBy('name')->pluck('name', 'id')->all(),
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
            'canCreate' => Gate::allows('create', Ticket::class),
        ]);
    }
}
