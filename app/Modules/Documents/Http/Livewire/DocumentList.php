<?php

namespace App\Modules\Documents\Http\Livewire;

use App\Models\User;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Services\DocumentAccess;
use App\Modules\Documents\Services\DocumentSubjects;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Every document a person may see, across the records it is on: searched by title or file name, narrowed by kind and record, and — for certificates, licences and agreements — by whether
 * it has run out or is about to. The list is `DocumentAccess::restrict()` (each kind of record says which of its records the person may see); each row's record is then asked again, so a
 * row is never shown to someone the record's own page would refuse.
 */
#[Title('Documents')]
class DocumentList extends Component
{
    use WithPagination;

    public const PER_PAGE = 25;

    public const EXPIRY = ['expiring' => 'Running out soon', 'expired' => 'Run out', 'dated' => 'With a “valid until”'];

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'kind')]
    public string $category = '';

    #[Url(as: 'on')]
    public string $recordType = '';

    #[Url(as: 'expiry')]
    public string $expiry = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('document.view') === true, 403);
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'category', 'recordType', 'expiry'], true)) {
            $this->resetPage();
        }
    }

    public function render(DocumentAccess $access, DocumentSubjects $subjects, SettingsService $settings, TenantContext $tenant): View
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $soon = max(1, (int) $settings->get('documents.expiry_notice_days', $tenant->activeCompanyId()));
        $today = now()->toDateString();
        $term = trim($this->search);
        $like = '%'.addcslashes($term, '%_\\').'%';

        $documents = $access->restrict(Document::query(), $user)
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('documents.title', 'like', $like)
                ->orWhereExists(fn ($v) => $v->selectRaw('1')->from('document_versions')->whereColumn('document_versions.document_id', 'documents.id')->where('document_versions.name', 'like', $like))))
            ->when(array_key_exists($this->category, Document::CATEGORIES), fn (Builder $q) => $q->where('documents.category', $this->category))
            ->when($subjects->supports($this->recordType), fn (Builder $q) => $q->where('documents.subject_type', $this->recordType))
            ->when($this->expiry === 'expired', fn (Builder $q) => $q->where('documents.valid_until', '<', $today))
            ->when($this->expiry === 'expiring', fn (Builder $q) => $q->whereBetween('documents.valid_until', [$today, now()->addDays($soon)->toDateString()]))
            ->when($this->expiry === 'dated', fn (Builder $q) => $q->whereNotNull('documents.valid_until'))
            ->with(['versions.uploader:id,name'])
            ->when(array_key_exists($this->expiry, self::EXPIRY), fn (Builder $q) => $q->orderBy('documents.valid_until'), fn (Builder $q) => $q->orderByDesc('documents.updated_at'))
            ->orderByDesc('documents.id')
            ->paginate(self::PER_PAGE);

        // the records the rows are on, looked up once per kind through their scoped models, then each asked again (the backstop)
        $records = [];

        foreach ($documents->getCollection()->groupBy('subject_type') as $type => $rows) {
            $class = $subjects->modelClass((string) $type);
            $found = $class === null ? collect() : $class::query()->whereKey($rows->pluck('subject_id')->all())->get()->keyBy(fn (Model $m) => (int) $m->getKey());

            foreach ($rows as $doc) {
                $record = $found->get((int) $doc->subject_id);
                $records[$doc->id] = $record !== null && $access->opens($user, $record) ? $record : null;
            }
        }

        return view('documents.list', [
            'documents' => $documents,
            'records' => $records,
            'subjects' => $subjects,
            'categories' => Document::CATEGORIES,
            'types' => collect($subjects->all())->filter(fn (array $s) => $user->can($s['form'].'.view'))->map(fn (array $s) => $s['label'])->all(),
            'expiries' => self::EXPIRY,
            'soonDays' => $soon,
        ]);
    }
}
