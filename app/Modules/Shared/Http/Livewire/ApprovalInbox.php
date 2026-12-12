<?php

namespace App\Modules\Shared\Http\Livewire;

use App\Models\User;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Imports\ImportedRecords;
use App\Modules\Shared\Models\Approval;
use App\Modules\Shared\Models\ImportBatch;
use App\Modules\Shared\Services\ApprovalService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Everything currently waiting for the signed-in user to approve or reject.
 *
 * @property-read Collection<int, Approval> $items
 * @property-read Collection<int, array{batch: ImportBatch, count: int}> $imports
 */
#[Title('Pending approvals')]
class ApprovalInbox extends Component
{
    public ?int $deciding = null;      // approval row being rejected (comment box open)

    public string $comment = '';

    /** What the last *Approve all* did. */
    #[Locked]
    public string $notice = '';

    /** @return Collection<int, Approval> */
    #[Computed]
    public function items(): Collection
    {
        return app(ApprovalService::class)->pendingFor(Auth::user());
    }

    /**
     * The spreadsheet imports among what waits for this person, so a whole import can be approved in one click.
     *
     * @return Collection<int, array{batch: ImportBatch, count: int}>
     */
    #[Computed]
    public function imports(): Collection
    {
        $counts = app(ImportedRecords::class)->batchesOf($this->items->map(fn (Approval $a) => $a->approvable)->filter());

        if ($counts === []) {
            return collect();
        }

        return ImportBatch::query()->with('uploader')->whereIn('id', array_keys($counts))->orderBy('id')->get()
            ->map(fn (ImportBatch $b) => ['batch' => $b, 'count' => $counts[$b->id]])->values();
    }

    /** Approve, one by one through ApprovalService, every record of one import that waits for this person. */
    public function approveImport(int $batchId, ImportedRecords $records): void
    {
        $batch = ImportBatch::query()->findOrFail($batchId);
        /** @var User $user */
        $user = Auth::user();

        $result = $records->approveAll($batch, $user);

        $this->notice = number_format($result['approved']).' approved from “'.$batch->original_filename.'”.'
            .($result['left'] > 0 ? ' '.number_format($result['left']).' more: press the button again.' : '');
        foreach ($result['problems'] as $problem) {
            $this->addError('inbox', $problem);
        }

        unset($this->items, $this->imports);
    }

    public function approve(int $approvalId, ApprovalService $service): void
    {
        $this->decide($approvalId, fn ($document) => $service->approve($document, Auth::user()));
    }

    public function startReject(int $approvalId): void
    {
        $this->deciding = $approvalId;
        $this->comment = '';
    }

    public function reject(ApprovalService $service): void
    {
        $this->validate(['comment' => ['required', 'string', 'min:3', 'max:1000']]);

        $this->decide((int) $this->deciding, fn ($document) => $service->reject($document, Auth::user(), $this->comment));
    }

    private function decide(int $approvalId, callable $action): void
    {
        $approval = $this->items->firstWhere('id', $approvalId);

        if ($approval === null) {
            $this->addError('inbox', 'That item is no longer waiting for you.');
            unset($this->items);

            return;
        }

        try {
            $action($approval->approvable);
        } catch (ApprovalStateException|AuthorizationException $e) {
            $this->addError('inbox', $e->getMessage());
        }

        $this->deciding = null;
        $this->comment = '';
        unset($this->items);
    }

    public function render(): View
    {
        return view('shared.approval-inbox');
    }
}
