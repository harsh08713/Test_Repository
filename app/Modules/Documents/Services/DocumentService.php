<?php

namespace App\Modules\Documents\Services;

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Documents\Contracts\FileScanner;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentVersion;
use App\Modules\Shared\Support\AcceptedFiles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The one door for documents: **add** one to a record, upload a **new version**, change its **details** (title, kind, valid until), **remove** it (with a reason). Files go to the private disk
 * under a random name and are handed over only by `DocumentDownloadController`. Nothing is deleted: a removed document is hidden and keeps its files; a version never changes.
 *
 * Every call checks `DocumentAccess` itself (it is the door, not the screen). The file is stored first; the rows are written in a transaction that takes the record's row lock (a cap per
 * record) or the document's (version numbers, with `unique(document_id, version)` as the backstop); if that fails the file just stored is removed again.
 */
final class DocumentService
{
    public const DISK = 'local';

    public const MAX_KB = 20480;

    public const MAX_PER_RECORD = 50;

    public const MAX_VERSIONS = 50;

    public function __construct(private readonly DocumentAccess $access, private readonly FileScanner $scanner) {}

    /**
     * @param  array<string, mixed>  $details  title (blank: the file's name), category, valid_until (Y-m-d or blank), note
     *
     * @throws AuthorizationException|ValidationException|FieldRuleException
     */
    public function add(Model $record, UploadedFile $file, array $details, User $actor): Document
    {
        if (! $this->access->mayAdd($actor, $record)) {
            throw new AuthorizationException('You may not add documents to this record.');
        }

        $clean = $this->details($details + ['title' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)], requireTitle: false);
        $note = $this->note($details['note'] ?? null);
        $stored = $this->store($file, (int) $record->getAttribute('company_id'), $record->getMorphClass(), (int) $record->getKey());

        try {
            return DB::transaction(function () use ($record, $clean, $note, $stored, $actor) {
                $record::query()->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                $present = Document::query()->where('subject_type', $record->getMorphClass())->where('subject_id', $record->getKey())->whereNull('removed_at')->count();

                if ($present >= self::MAX_PER_RECORD) {
                    throw new FieldRuleException('A record holds at most '.self::MAX_PER_RECORD.' documents. Remove one first, or add a new version of one that is there.');
                }

                $document = new Document;
                $document->forceFill([
                    'company_id' => $record->getAttribute('company_id'), 'subject_type' => $record->getMorphClass(), 'subject_id' => $record->getKey(),
                    'category' => $clean['category'], 'title' => $clean['title'], 'valid_until' => $clean['valid_until'], 'version_count' => 1, 'created_by' => $actor->getKey(),
                ])->save();

                $this->version($document, 1, $stored, $note, $actor);

                activity('documents')->causedBy($actor)->performedOn($record)->event('document_added')
                    ->withProperties(['document' => $document->id, 'title' => $document->title, 'file' => $stored['name'], 'sha256' => $stored['sha256']])->log('Document added');

                return $document->refresh();
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($stored['path']);

            throw $e;
        }
    }

    /** @throws AuthorizationException|ValidationException|FieldRuleException */
    public function addVersion(Document $document, UploadedFile $file, ?string $note, User $actor): DocumentVersion
    {
        $record = $this->access->subject($document);

        if (! $this->access->mayChange($actor, $document, $record)) {
            throw new AuthorizationException('You may not add a version to this document.');
        }

        $note = $this->note($note);
        $stored = $this->store($file, (int) $document->company_id, $document->subject_type, (int) $document->subject_id);

        try {
            return DB::transaction(function () use ($document, $stored, $note, $actor, $record) {
                $fresh = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

                if (! $fresh->isPresent()) {
                    throw new FieldRuleException('That document has been removed.');
                }

                if ($fresh->version_count >= self::MAX_VERSIONS) {
                    throw new FieldRuleException('A document keeps at most '.self::MAX_VERSIONS.' versions. Add the file as a new document instead.');
                }

                $number = $fresh->version_count + 1;
                $version = $this->version($fresh, $number, $stored, $note, $actor);
                $fresh->forceFill(['version_count' => $number])->save();

                activity('documents')->causedBy($actor)->performedOn($record ?? $fresh)->event('document_version_added')
                    ->withProperties(['document' => $fresh->id, 'title' => $fresh->title, 'version' => $number, 'file' => $stored['name'], 'sha256' => $stored['sha256']])->log('Document version added');

                return $version;
            });
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($stored['path']);

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $details  title, category, valid_until
     *
     * @throws AuthorizationException|ValidationException|FieldRuleException
     */
    public function update(Document $document, array $details, User $actor): Document
    {
        $record = $this->access->subject($document);

        if (! $this->access->mayChange($actor, $document, $record)) {
            throw new AuthorizationException('You may not change this document.');
        }

        $clean = $this->details($details, requireTitle: true);

        return DB::transaction(function () use ($document, $clean, $actor, $record) {
            $fresh = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->isPresent()) {
                throw new FieldRuleException('That document has been removed.');
            }

            $before = ['title' => $fresh->title, 'category' => $fresh->category, 'valid_until' => $fresh->valid_until?->toDateString()];
            $fresh->forceFill(['title' => $clean['title'], 'category' => $clean['category'], 'valid_until' => $clean['valid_until']]);

            if ($before['valid_until'] !== $clean['valid_until']) {
                $fresh->expiry_notified_at = null;   // a new date is told about again
            }

            if ($fresh->isDirty()) {
                $fresh->save();
                activity('documents')->causedBy($actor)->performedOn($record ?? $fresh)->event('document_changed')
                    ->withProperties(['document' => $fresh->id, 'old' => $before, 'new' => $clean])->log('Document details changed');
            }

            return $fresh->refresh();
        });
    }

    /** @throws AuthorizationException|ValidationException|FieldRuleException */
    public function remove(Document $document, string $reason, User $actor): Document
    {
        $record = $this->access->subject($document);

        if (! $this->access->mayRemove($actor, $document, $record)) {
            throw new AuthorizationException('You may not remove this document.');
        }

        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300) {
            throw ValidationException::withMessages(['reason' => 'Say why it is removed (3 to 300 characters).']);
        }

        return DB::transaction(function () use ($document, $reason, $actor, $record) {
            $fresh = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if (! $fresh->isPresent()) {
                throw new FieldRuleException('That document has already been removed.');
            }

            $fresh->forceFill(['removed_at' => now(), 'removed_by' => $actor->getKey(), 'remove_reason' => $reason])->save();
            activity('documents')->causedBy($actor)->performedOn($record ?? $fresh)->event('document_removed')
                ->withProperties(['document' => $fresh->id, 'title' => $fresh->title, 'reason' => $reason])->log('Document removed');

            return $fresh->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array{title: string, category: string, valid_until: string|null}
     *
     * @throws ValidationException
     */
    private function details(array $details, bool $requireTitle): array
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) ($details['title'] ?? '')));
        $category = (string) ($details['category'] ?? '');
        $until = trim((string) ($details['valid_until'] ?? ''));
        $errors = [];

        if ($title === '' && ! $requireTitle) {
            $title = 'Document';
        }

        if ($title === '' || mb_strlen($title) > 150) {
            $errors['title'] = 'Give the document a title (up to 150 characters).';
        }

        if (! array_key_exists($category, Document::CATEGORIES)) {
            $errors['category'] = 'Choose what kind of document it is.';
        }

        $date = null;

        if ($until !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $until);

            if ($parsed === false || $parsed->format('Y-m-d') !== $until || (int) $parsed->format('Y') < 2000 || (int) $parsed->format('Y') > 2200) {
                $errors['valid_until'] = 'Enter the date it is valid until, or leave it blank.';
            } else {
                $date = $until;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['title' => $title, 'category' => $category, 'valid_until' => $date];
    }

    /** @throws ValidationException */
    private function note(mixed $note): ?string
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', (string) $note));

        if (mb_strlen($note) > 300) {
            throw ValidationException::withMessages(['note' => 'Keep the note to 300 characters.']);
        }

        return $note === '' ? null : $note;
    }

    /**
     * @return array{path: string, name: string, mime: string, size: int, sha256: string, scan: string}
     *
     * @throws FieldRuleException
     */
    private function store(UploadedFile $file, int $companyId, string $type, int $id): array
    {
        ['extension' => $extension, 'mime' => $mime] = AcceptedFiles::check($file, self::MAX_KB);

        $scan = $this->scanner->scan((string) $file->getRealPath());

        if ($scan === FileScanner::INFECTED) {
            throw new FieldRuleException('The virus scanner flagged this file, so it was not kept.');
        }

        $sha = hash_file('sha256', (string) $file->getRealPath());
        $path = "documents/{$companyId}/{$type}/{$id}/".Str::uuid()->toString().".{$extension}";

        if (Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path)) === false) {
            throw new FieldRuleException('The file could not be stored. Try again.');
        }

        return ['path' => $path, 'name' => AcceptedFiles::cleanName($file->getClientOriginalName(), $extension), 'mime' => $mime, 'size' => (int) $file->getSize(), 'sha256' => (string) $sha,
            'scan' => $scan === FileScanner::CLEAN ? FileScanner::CLEAN : FileScanner::NOT_SCANNED];
    }

    /** @param  array{path: string, name: string, mime: string, size: int, sha256: string, scan: string}  $stored */
    private function version(Document $document, int $number, array $stored, ?string $note, User $actor): DocumentVersion
    {
        $version = new DocumentVersion;
        $version->forceFill([
            'company_id' => $document->company_id, 'document_id' => $document->id, 'version' => $number, 'name' => $stored['name'], 'path' => $stored['path'], 'mime' => $stored['mime'],
            'size' => $stored['size'], 'sha256' => $stored['sha256'], 'scan_status' => $stored['scan'], 'note' => $note, 'uploaded_by' => $actor->getKey(), 'created_at' => now(),
        ])->save();

        return $version;
    }
}
