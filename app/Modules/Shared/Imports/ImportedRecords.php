<?php

namespace App\Modules\Shared\Imports;

use App\Models\User;
use App\Modules\Shared\Contracts\ApprovableDocument;
use App\Modules\Shared\Enums\ApprovalStatus;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Models\ImportBatch;
use App\Modules\Shared\Models\ImportBatchRecord;
use App\Modules\Shared\Services\ApprovalNoticeDigest;
use App\Modules\Shared\Services\ApprovalService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The records an import made (M0 onboarding imports), and sending them through approval **as a batch**.
 *
 * An import never approves anything and never submits anything by itself: every record it makes is a **draft**, exactly
 * as if it had been typed in. Afterwards the uploader may send the batch for approval in one click (each record is
 * submitted through `ApprovalService` on its own, with its own checks — an item still with Purchase, a rate that overlaps
 * another, a record someone has since changed is skipped and said so), and the approvers are told **once** per batch
 * (`ApprovalNoticeDigest`). An approver may approve the batch in one click from the approval inbox: again each record goes
 * through `ApprovalService::approve()` on its own, so maker–checker, levels, amounts and overrides all still apply.
 *
 * At most `MAX_PER_CLICK` records are sent or approved per click, so a request never runs for minutes; the button says how many are left.
 */
final class ImportedRecords
{
    public const MAX_PER_CLICK = 200;

    /** At most this many reasons are reported back from one click (the rest are counted). */
    private const MAX_PROBLEMS = 15;

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly ApprovalNoticeDigest $digest,
    ) {}

    /** Note that row $rowNumber of import $batchId made $record. Called by an import session after the record is saved. */
    public function remember(int $batchId, Model $record, int $rowNumber): void
    {
        $row = new ImportBatchRecord;
        $row->forceFill([
            'company_id' => $record->getAttribute('company_id'),
            'import_batch_id' => $batchId,
            'record_type' => $record->getMorphClass(),
            'record_id' => $record->getKey(),
            'row_number' => $rowNumber,
            'created_at' => now(),
        ])->save();
    }

    /**
     * The records an import made that still exist (a deleted draft is simply gone), oldest row first.
     *
     * @return Collection<int, Model&ApprovableDocument>
     */
    public function records(ImportBatch $batch): Collection
    {
        $rows = ImportBatchRecord::query()->where('import_batch_id', $batch->getKey())->orderBy('row_number')->orderBy('id')->get(['record_type', 'record_id', 'row_number']);
        $models = [];

        foreach ($rows->groupBy('record_type') as $type => $ofType) {
            $class = Relation::getMorphedModel((string) $type);

            if ($class !== null) {
                /** @var class-string<Model> $class */
                $models[$type] = $class::query()->whereKey($ofType->pluck('record_id')->all())->get()->keyBy(fn (Model $m) => (int) $m->getKey());
            }
        }

        // In the order of the file's rows.
        return $rows
            ->map(fn (ImportBatchRecord $row) => isset($models[$row->record_type]) ? $models[$row->record_type]->get($row->record_id) : null)
            ->filter(fn ($model) => $model instanceof ApprovableDocument)
            ->values();
    }

    /**
     * Where the batch stands: how many records are drafts (ready to send, or not ready yet), waiting, approved, rejected.
     *
     * @return array{total: int, draft: int, not_ready: int, pending: int, approved: int, rejected: int}
     */
    public function standing(ImportBatch $batch): array
    {
        $standing = ['total' => 0, 'draft' => 0, 'not_ready' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];

        foreach ($this->records($batch) as $record) {
            $standing['total']++;

            $key = match ($record->approvalStatus()) {
                ApprovalStatus::Draft => $this->readyToSend($record) ? 'draft' : 'not_ready',
                ApprovalStatus::Pending => 'pending',
                ApprovalStatus::Approved => 'approved',
                ApprovalStatus::Rejected => 'rejected',
            };

            $standing[$key]++;
        }

        return $standing;
    }

    /**
     * Send every draft of the batch that $by may send for approval, each on its own, telling each approver once.
     *
     * @return array{sent: int, problems: list<string>, more_problems: int, left: int}
     */
    public function sendForApproval(ImportBatch $batch, User $by): array
    {
        $drafts = $this->records($batch)->filter(fn (Model&ApprovableDocument $r) => $r->approvalStatus() === ApprovalStatus::Draft)->values();
        $result = ['sent' => 0, 'problems' => [], 'more_problems' => 0, 'left' => 0];

        $this->digest->gather(function () use ($drafts, $by, &$result) {
            foreach ($drafts as $record) {
                if ($result['sent'] >= self::MAX_PER_CLICK) {
                    $result['left']++;

                    continue;
                }

                if (! $this->readyToSend($record)) {
                    $this->problem($result, $record, $this->notReadyReason($record));

                    continue;
                }

                if (! Gate::forUser($by)->allows('submit', $record)) {
                    $this->problem($result, $record, 'you may not send it for approval.');

                    continue;
                }

                try {
                    $this->approvals->submit($record, $by);
                    $result['sent']++;
                } catch (ApprovalStateException|AuthorizationException|ValidationException $e) {
                    $this->problem($result, $record, $this->message($e));
                }
            }
        }, $this->noun($batch), 'from the import “'.$batch->original_filename.'”', $by->name, route('approvals.index', [], false));

        return $result;
    }

    /**
     * Approve every record of the batch that is waiting for **$by** at the level they may decide now. Each goes through
     * `ApprovalService::approve()` (maker–checker, levels, amounts, a record changed since it was sent are all still checked).
     *
     * @return array{approved: int, problems: list<string>, more_problems: int, left: int}
     */
    public function approveAll(ImportBatch $batch, User $by): array
    {
        $result = ['approved' => 0, 'problems' => [], 'more_problems' => 0, 'left' => 0];
        $comment = 'Approved together with the import “'.$batch->original_filename.'”.';

        foreach ($this->waitingFor($batch, $by) as $record) {
            if ($result['approved'] >= self::MAX_PER_CLICK) {
                $result['left']++;

                continue;
            }

            try {
                $this->approvals->approve($record, $by, $comment);
                $result['approved']++;
            } catch (ApprovalStateException|AuthorizationException|ValidationException $e) {
                $this->problem($result, $record, $this->message($e));
            }
        }

        return $result;
    }

    /**
     * The batch's records waiting for a decision that $by may take now (the approval inbox groups them by this).
     *
     * @return Collection<int, Model&ApprovableDocument>
     */
    public function waitingFor(ImportBatch $batch, User $by): Collection
    {
        return $this->records($batch)
            ->filter(fn (Model&ApprovableDocument $r) => $r->approvalStatus() === ApprovalStatus::Pending && $this->approvals->canAct($by, $r))
            ->values();
    }

    /**
     * Which imports the given waiting documents came from: batch id => how many of them.
     *
     * @param  iterable<Model>  $documents
     * @return array<int, int>
     */
    public function batchesOf(iterable $documents): array
    {
        $byType = [];
        foreach ($documents as $document) {
            $byType[$document->getMorphClass()][] = (int) $document->getKey();
        }

        if ($byType === []) {
            return [];
        }

        $query = ImportBatchRecord::query()->select('import_batch_id', DB::raw('count(*) as records'));
        $query->where(function ($q) use ($byType) {
            foreach ($byType as $type => $ids) {
                $q->orWhere(fn ($q) => $q->where('record_type', $type)->whereIn('record_id', $ids));
            }
        });

        return $query->groupBy('import_batch_id')->pluck('records', 'import_batch_id')->map(fn ($n) => (int) $n)->all();
    }

    // ---- helpers --------------------------------------------------------------------------------------------

    /** An item is sent for approval from the Inventory stage; everything else as soon as it is a draft. */
    private function readyToSend(Model&ApprovableDocument $record): bool
    {
        return ! method_exists($record, 'missingForApproval') || ($this->notReadyReason($record) === null);
    }

    private function notReadyReason(Model&ApprovableDocument $record): ?string
    {
        if (! method_exists($record, 'missingForApproval')) {
            return null;
        }

        if ($record->getAttribute('workflow_stage')?->value === 'purchase_draft') {
            return 'it is still with Purchase: Inventory finishes it on the item’s page (a code is needed).';
        }

        $missing = $record->missingForApproval();

        return $missing === [] ? null : 'it is not complete: '.implode('; ', $missing).'.';
    }

    /** @param  array{problems: list<string>, more_problems: int}  $result */
    private function problem(array &$result, Model&ApprovableDocument $record, string $reason): void
    {
        if (count($result['problems']) >= self::MAX_PROBLEMS) {
            $result['more_problems']++;

            return;
        }

        $result['problems'][] = $record->approvalTitle().': '.$reason;
    }

    private function message(ApprovalStateException|AuthorizationException|ValidationException $e): string
    {
        $text = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();

        return rtrim(lcfirst((string) $text), '.').'.';
    }

    private function noun(ImportBatch $batch): string
    {
        return match ($batch->importer) {
            'ledgers' => 'ledger',
            'items' => 'item',
            'rates' => 'rate',
            default => 'record',
        };
    }
}
