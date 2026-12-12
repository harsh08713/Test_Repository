<?php

namespace App\Modules\Documents\Http\Livewire;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Documents\Contracts\FileScanner;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Services\DocumentAccess;
use App\Modules\Documents\Services\DocumentService;
use App\Modules\Documents\Services\DocumentSubjects;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Support\AcceptedFiles;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * The documents kept on one record, on that record's page:
 *
 *     <livewire:documents.panel type="purchase_order" :id="$order->id" :key="'docs-'.$order->id" />
 *
 * Every request re-finds the record through its scoped model and asks its policy (`view`); what a person may do with a document is `DocumentAccess`, and the change itself is
 * `DocumentService`. Someone without `document.view` sees nothing at all.
 */
class DocumentsPanel extends Component
{
    use WithFileUploads;

    #[Locked]
    public string $recordType = '';

    #[Locked]
    public int $recordId = 0;

    public bool $adding = false;

    /** @var TemporaryUploadedFile|null */
    public $upload = null;

    public string $title = '';

    public string $category = 'other';

    public string $validUntil = '';

    public string $note = '';

    #[Locked]
    public int $versionOf = 0;

    /** @var TemporaryUploadedFile|null */
    public $versionUpload = null;

    public string $versionNote = '';

    #[Locked]
    public int $editing = 0;

    public string $editTitle = '';

    public string $editCategory = 'other';

    public string $editValidUntil = '';

    #[Locked]
    public int $removing = 0;

    public string $removeReason = '';

    #[Locked]
    public int $showingVersions = 0;

    /** What the panel itself last did (shown in the panel only; the page's own messages are the page's). */
    #[Locked]
    public string $notice = '';

    public function mount(string $type, int $id): void
    {
        $this->recordType = $type;
        $this->recordId = $id;
        $this->record();
    }

    private function record(): Model
    {
        $class = app(DocumentSubjects::class)->modelClass($this->recordType);
        abort_if($class === null, 404);

        $record = $class::query()->findOrFail($this->recordId);
        Gate::authorize('view', $record);

        return $record;
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** A present document of this record, or 404. */
    private function document(int $id): Document
    {
        return Document::query()->whereNull('removed_at')->where('subject_type', $this->recordType)->where('subject_id', $this->recordId)->findOrFail($id);
    }

    public function startAdding(): void
    {
        abort_unless(app(DocumentAccess::class)->mayAdd($this->user(), $this->record()), 403);
        $this->reset('upload', 'title', 'validUntil', 'note');
        $this->category = 'other';
        $this->adding = true;
        $this->resetErrorBag();
    }

    public function cancelAdding(): void
    {
        $this->reset('adding', 'upload', 'title', 'validUntil', 'note');
        $this->resetErrorBag();
    }

    public function addDocument(DocumentService $service): void
    {
        $this->resetErrorBag();
        $this->validate(['upload' => ['required', 'file', 'max:'.DocumentService::MAX_KB]], ['upload.required' => 'Choose a file.', 'upload.max' => 'The file is larger than '.(DocumentService::MAX_KB / 1024).' MB.']);
        $record = $this->record();

        if ($this->attempt(fn () => $service->add($record, $this->upload, ['title' => $this->title, 'category' => $this->category, 'valid_until' => $this->validUntil, 'note' => $this->note], $this->user()),
            ['title' => 'title', 'category' => 'category', 'valid_until' => 'validUntil', 'note' => 'note'], 'upload')) {
            $this->cancelAdding();
            $this->notice = 'Document added.';
        }
    }

    public function startVersion(int $document): void
    {
        abort_unless(app(DocumentAccess::class)->mayChange($this->user(), $this->document($document), $this->record()), 403);
        $this->versionOf = $document;
        $this->reset('versionUpload', 'versionNote');
        $this->resetErrorBag();
    }

    public function cancelVersion(): void
    {
        $this->reset('versionOf', 'versionUpload', 'versionNote');
        $this->resetErrorBag();
    }

    public function addVersion(DocumentService $service): void
    {
        $this->resetErrorBag();
        $this->validate(['versionUpload' => ['required', 'file', 'max:'.DocumentService::MAX_KB]], ['versionUpload.required' => 'Choose the new file.', 'versionUpload.max' => 'The file is larger than '.(DocumentService::MAX_KB / 1024).' MB.']);
        $document = $this->document($this->versionOf);

        if ($this->attempt(fn () => $service->addVersion($document, $this->versionUpload, $this->versionNote, $this->user()), ['note' => 'versionNote'], 'versionUpload')) {
            $this->cancelVersion();
            $this->notice = 'New version added.';
        }
    }

    public function startEditing(int $document): void
    {
        $doc = $this->document($document);
        abort_unless(app(DocumentAccess::class)->mayChange($this->user(), $doc, $this->record()), 403);
        $this->editing = $doc->id;
        $this->editTitle = $doc->title;
        $this->editCategory = $doc->category;
        $this->editValidUntil = $doc->valid_until?->toDateString() ?? '';
        $this->resetErrorBag();
    }

    public function cancelEditing(): void
    {
        $this->reset('editing', 'editTitle', 'editValidUntil');
        $this->editCategory = 'other';
        $this->resetErrorBag();
    }

    public function saveDetails(DocumentService $service): void
    {
        $this->resetErrorBag();
        $document = $this->document($this->editing);

        if ($this->attempt(fn () => $service->update($document, ['title' => $this->editTitle, 'category' => $this->editCategory, 'valid_until' => $this->editValidUntil], $this->user()),
            ['title' => 'editTitle', 'category' => 'editCategory', 'valid_until' => 'editValidUntil'])) {
            $this->cancelEditing();
            $this->notice = 'Document details saved.';
        }
    }

    public function askToRemove(int $document): void
    {
        abort_unless(app(DocumentAccess::class)->mayRemove($this->user(), $this->document($document), $this->record()), 403);
        $this->removing = $document;
        $this->removeReason = '';
        $this->resetErrorBag();
    }

    public function keepDocument(): void
    {
        $this->reset('removing', 'removeReason');
        $this->resetErrorBag();
    }

    public function removeDocument(DocumentService $service): void
    {
        $this->resetErrorBag();
        $document = $this->document($this->removing);

        if ($this->attempt(fn () => $service->remove($document, $this->removeReason, $this->user()), ['reason' => 'removeReason'])) {
            $this->keepDocument();
            $this->notice = 'Document removed.';
        }
    }

    public function toggleVersions(int $document): void
    {
        $this->showingVersions = $this->showingVersions === $document ? 0 : $this->document($document)->id;
    }

    /**
     * Runs a service call and puts its refusal on the form: field errors under the panel's own names, a rule under `$general`.
     *
     * @param  array<string, string>  $fields  service field => panel property
     */
    private function attempt(Closure $call, array $fields, string $general = 'panel'): bool
    {
        $this->notice = '';

        try {
            $call();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($fields[$key] ?? $general, $messages[0] ?? 'Check this.');
            }

            return false;
        } catch (FieldRuleException $e) {
            $this->addError($general, $e->getMessage());

            return false;
        } catch (AuthorizationException) {
            abort(403);
        }

        return true;
    }

    public function render(DocumentAccess $access, SettingsService $settings): View
    {
        $record = $this->record();
        $user = $this->user();

        if (! $user->can('document.view')) {
            return view('documents.panel', ['visible' => false]);
        }

        $documents = Document::query()->whereNull('removed_at')->where('subject_type', $this->recordType)->where('subject_id', $this->recordId)
            ->with(['versions.uploader:id,name'])->orderBy('title')->orderBy('id')->get();

        return view('documents.panel', [
            'visible' => true,
            'documents' => $documents,
            'canAdd' => $access->mayAdd($user, $record),
            'canChange' => $documents->mapWithKeys(fn (Document $d) => [$d->id => $access->mayChange($user, $d, $record)])->all(),
            'canRemove' => $documents->mapWithKeys(fn (Document $d) => [$d->id => $access->mayRemove($user, $d, $record)])->all(),
            'categories' => Document::CATEGORIES,
            'soonDays' => max(1, (int) $settings->get('documents.expiry_notice_days', (int) $record->getAttribute('company_id'))),
            'accept' => AcceptedFiles::accept(),
            'scanned' => app(FileScanner::class)->connected(),
            'maxMb' => DocumentService::MAX_KB / 1024,
        ]);
    }
}
