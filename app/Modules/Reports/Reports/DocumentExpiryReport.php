<?php

namespace App\Modules\Reports\Reports;

use App\Models\User;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Services\DocumentAccess;
use App\Modules\Documents\Services\DocumentSubjects;
use App\Modules\Reports\Support\ReportColumn as C;
use App\Modules\Reports\Support\ReportInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Certificates, licences and agreements by the day they run out, within the period — or every one that has already run out. Only documents the person may see (`DocumentAccess::restrict`,
 * then each record asked again, as on the documents page). Read only.
 */
final class DocumentExpiryReport extends Report
{
    public function key(): string
    {
        return 'document-expiry';
    }

    public function title(): string
    {
        return 'Documents running out';
    }

    public function description(): string
    {
        return 'Certificates, licences, agreements and other documents with a “valid until”, by the day they run out — to renew them in time.';
    }

    public function group(): string
    {
        return 'Control';
    }

    public function permission(): string
    {
        return 'document.view';
    }

    public function filters(): array
    {
        return ['date', 'choice'];
    }

    public function dateLabel(): string
    {
        return 'Valid until';
    }

    public function choiceLabel(): string
    {
        return 'Show';
    }

    public function choices(): array
    {
        return ['period' => 'Running out in the period', 'expired' => 'Already run out (any date)'];
    }

    public function defaultChoice(): string
    {
        return 'period';
    }

    public function columns(): array
    {
        return [
            new C('valid_until', 'Valid until', C::DATE), new C('days_left', 'Days left'), new C('title', 'Document'), new C('kind', 'Kind'), new C('record_type', 'On'),
            new C('record_name', 'Record'), new C('file', 'Latest file'), new C('added_by', 'Added by'),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function collection(ReportInput $input, User $user): Collection
    {
        $access = app(DocumentAccess::class);
        $subjects = app(DocumentSubjects::class);
        $expired = ($input->choice ?? $this->defaultChoice()) === 'expired';

        $query = $access->restrict(Document::query(), $user)->whereNotNull('documents.valid_until')->with(['versions', 'creator:id,name'])
            ->orderBy('documents.valid_until')->orderBy('documents.id');

        if ($expired) {
            $query->where('documents.valid_until', '<', now()->toDateString());
        } else {
            $this->between($query, 'documents.valid_until', $input);
        }

        $documents = $query->get();
        $records = [];

        foreach ($documents->groupBy('subject_type') as $type => $rows) {
            $class = $subjects->modelClass((string) $type);
            $found = $class === null ? collect() : $class::query()->whereKey($rows->pluck('subject_id')->all())->get()->keyBy(fn (Model $m) => (int) $m->getKey());

            foreach ($rows as $doc) {
                $record = $found->get((int) $doc->subject_id);
                $records[$doc->id] = $record !== null && $access->opens($user, $record) ? $record : null;
            }
        }

        return $documents->filter(fn (Document $d) => $records[$d->id] !== null)->map(function (Document $d) use ($records, $subjects): stdClass {
            $record = $records[$d->id];
            $latest = $d->versions->first();

            return $this->asRow([
                'valid_until' => $d->valid_until?->toDateString(), 'days_left' => (string) $d->daysLeft(), 'title' => $d->title, 'kind' => Document::CATEGORIES[$d->category] ?? $d->category,
                'record_type' => $subjects->label($d->subject_type), 'record_name' => $record === null ? '' : $subjects->name($record),
                'file' => $latest === null ? '' : 'v'.$latest->version.' · '.$latest->name, 'added_by' => $d->creator?->name,
            ]);
        })->values();
    }
}
