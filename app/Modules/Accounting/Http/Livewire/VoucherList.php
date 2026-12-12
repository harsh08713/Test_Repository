<?php

namespace App\Modules\Accounting\Http\Livewire;

use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Policies\VoucherPolicy;
use App\Modules\Shared\Models\Location;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Vouchers of the branches the person works in — only the kinds they may see (each kind has its own rights). */
#[Title('Vouchers')]
class VoucherList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'type')]
    public string $kind = '';

    #[Url(as: 'state')]
    public string $state = '';

    #[Url(as: 'branch')]
    public string $branch = '';

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    public function mount(): void
    {
        Gate::authorize('viewAny', Voucher::class);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'kind', 'state', 'branch', 'from', 'to'], true)) {
            $this->resetPage();
        }
    }

    public function render(): View
    {
        $user = Auth::user();
        $visible = array_map(fn (VoucherType $t) => $t->value, VoucherPolicy::kindsFor($user, 'view'));
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';
        $date = fn (string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1;

        $vouchers = Voucher::query()->with(['location:id,name', 'headLedger:id,name', 'lines.ledger:id,name'])
            ->whereIn('voucher_type', $visible)
            ->when(in_array($this->kind, $visible, true), fn (Builder $q) => $q->where('voucher_type', $this->kind))
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('voucher_number', 'like', $like)->orWhere('narration', 'like', $like)->orWhere('reference_no', 'like', $like)))
            ->when($this->state === 'draft', fn (Builder $q) => $q->whereNull('cancelled_at')->whereIn('approval_status', ['draft', 'rejected']))
            ->when($this->state === 'pending', fn (Builder $q) => $q->where('approval_status', 'pending'))
            ->when($this->state === 'unposted', fn (Builder $q) => $q->where('approval_status', 'approved')->whereNull('posted_at'))
            ->when($this->state === 'posted', fn (Builder $q) => $q->whereNotNull('posted_at'))
            ->when($this->state === 'cancelled', fn (Builder $q) => $q->whereNotNull('cancelled_at'))
            ->when(ctype_digit($this->branch), fn (Builder $q) => $q->where('location_id', (int) $this->branch))
            ->when($date($this->from), fn (Builder $q) => $q->where('voucher_date', '>=', $this->from))
            ->when($date($this->to), fn (Builder $q) => $q->where('voucher_date', '<=', $this->to))
            ->orderByDesc('voucher_date')->orderByDesc('id')->paginate(self::PER_PAGE);

        return view('accounts.voucher-list', [
            'vouchers' => $vouchers,
            'kinds' => array_filter(VoucherType::ordered(), fn (VoucherType $t) => in_array($t->value, $visible, true)),
            'creatable' => VoucherPolicy::kindsFor($user, 'create'),
            'branches' => Location::query()->orderBy('name')->pluck('name', 'id')->all(),
        ]);
    }
}
