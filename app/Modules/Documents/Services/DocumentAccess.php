<?php

namespace App\Modules\Documents\Services;

use App\Models\User;
use App\Modules\Documents\Models\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Who may do what with a document — always through the record it is on:
 *
 *  - **see** it (and download it): `document.view` and the right to open the record;
 *  - **add** one to a record: `document.create` and the right to open the record — also an approved or locked record, because a document is not part of what was approved;
 *  - **change** it (its details, a new version): `document.edit`, or the person who added it holding `document.create`;
 *  - **remove** it: `document.delete`.
 *
 * Never a role name. The documents list is `restrict()`, which asks each kind of record for the ids the person may see.
 */
final class DocumentAccess
{
    public function __construct(private readonly DocumentSubjects $subjects) {}

    /** The record a document is on, through its company- and branch-scoped model (so another company's or branch's record is not found). */
    public function subject(Document $document): ?Model
    {
        $class = $this->subjects->modelClass($document->subject_type);

        return $class === null ? null : $class::query()->find($document->subject_id);
    }

    public function opens(User $user, ?Model $record): bool
    {
        return $record !== null && $this->subjects->supports($record->getMorphClass()) && Gate::forUser($user)->allows('view', $record);
    }

    /** A record handed in (the page already has it) must be the document's own; otherwise it is looked up. */
    public function sees(User $user, Document $document, ?Model $record = null): bool
    {
        if (! $document->isPresent() || ! $user->can('document.view')) {
            return false;
        }

        $record ??= $this->subject($document);

        return $record !== null && $record->getMorphClass() === $document->subject_type && (int) $record->getKey() === (int) $document->subject_id
            && (int) $record->getAttribute('company_id') === (int) $document->company_id && $this->opens($user, $record);
    }

    public function mayAdd(User $user, ?Model $record): bool
    {
        return $user->can('document.create') && $this->opens($user, $record);
    }

    public function mayChange(User $user, Document $document, ?Model $record = null): bool
    {
        return $this->sees($user, $document, $record)
            && ($user->can('document.edit') || ((int) $document->created_by === (int) $user->getKey() && $user->can('document.create')));
    }

    public function mayRemove(User $user, Document $document, ?Model $record = null): bool
    {
        return $this->sees($user, $document, $record) && $user->can('document.delete');
    }

    /**
     * The present documents a person may see, of the current company: those on records of a kind they may see, whose record is among the ones they may see.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function restrict(Builder $query, User $user): Builder
    {
        $query->whereNull('documents.removed_at');

        if (! $user->can('document.view')) {
            return $query->whereRaw('1 = 0');
        }

        $visible = [];

        foreach (array_keys($this->subjects->all()) as $type) {
            $ids = $this->subjects->visibleIds($type, $user);

            if ($ids !== null) {
                $visible[$type] = $ids;
            }
        }

        if ($visible === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($visible) {
            foreach ($visible as $type => $ids) {
                $q->orWhere(fn (Builder $w) => $w->where('documents.subject_type', $type)->whereIn('documents.subject_id', $ids));
            }
        });
    }
}
