<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Services\NumberSeriesService;
use App\Modules\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Stock counts — the one door for their data (docs/stock-counts.md).
 *
 *  - **Start** (`create`): a branch the person works in, a date, a scope (all stock on hand / one item group and its sub-groups / a cycle of the items
 *    not counted there lately / chosen items added while counting) and whether it is **blind**. The book stock of every pool in scope (item × batch with
 *    stock) is copied onto a line with its cost: that is the **snapshot** the count is compared with. A pool already on another open count is left out
 *    (and said so): two counts of one pool would both post their difference. Number first, then the branch's row lock, then locking reads.
 *  - **Count** (`record`): what was found, per line, in the item's base unit. Lines found on the floor are added (`addLine`) with today's book figure.
 *  - **Review** (`finishCounting` → every line counted): the differences are shown; a line can be **counted again** (`recount`, with a note — the first
 *    figure is kept) or the whole count sent back to counting.
 *  - **Approval** (ApprovalService, maker–checker; graded by the value of every difference). Approval posts the difference once (StockCountPoster).
 *  - **Cancel** (`cancel`, with a reason) while it is not waiting for approval or approved; its pools are free to be counted again.
 *
 * Every change takes the **count's row lock first**. Nothing here touches stock.
 */
final class StockCountService
{
    /** The most lines one count may hold: a bigger stock is counted one item group (or one cycle) at a time. */
    public const MAX_LINES = 3000;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly NumberSeriesService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $input  location_id, count_date, scope, item_group_id, cycle_days, max_items, blind, remarks
     * @return array{count: StockCount, skipped: int}
     *
     * @throws ValidationException
     * @throws StockException
     */
    public function create(array $input, User $actor): array
    {
        Gate::forUser($actor)->authorize('create', StockCount::class);

        $data = $this->validated($input, $actor);

        return DB::transaction(function () use ($data, $actor) {
            $number = $this->numbers->next(DocumentType::StockCount, $data['location_id'], $data['count_date']);
            DB::table('locations')->where('id', $data['location_id'])->lockForUpdate()->first();   // counts of one branch are made one at a time
            $snapshot = now();

            $count = new StockCount;
            $count->forceFill([
                'company_id' => $data['company_id'], 'location_id' => $data['location_id'], 'count_number' => $number, 'count_date' => $data['count_date'],
                'scope' => $data['scope'], 'item_group_id' => $data['item_group_id'], 'cycle_days' => $data['cycle_days'], 'blind' => $data['blind'],
                'remarks' => $data['remarks'], 'snapshot_at' => $snapshot, 'stage' => 'counting', 'state' => 'open',
                'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
            ])->save();

            [$rows, $skipped] = $this->pools($data, $snapshot->toImmutable());

            if ($rows === [] && $data['scope'] !== 'chosen') {
                throw new StockException(match (true) {
                    $skipped > 0 => 'Everything in that scope is already on another open count. Finish or cancel that count first.',
                    $data['scope'] === 'cycle' => "Every item with stock here has been on a posted count in the last {$data['cycle_days']} days.",
                    default => 'There is no stock on hand in that scope to count. Choose another scope, or "Chosen items" to add what you find.',
                });
            }

            if (count($rows) > self::MAX_LINES) {
                throw new StockException('That would be '.number_format(count($rows)).' lines; a count holds at most '.number_format(self::MAX_LINES).'. Count one item group, or a cycle, at a time.');
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('stock_count_lines')->insert(array_map(fn (array $r) => $r + [
                    'company_id' => $data['company_id'], 'stock_count_id' => $count->getKey(), 'location_id' => $data['location_id'],
                    'book_taken_at' => $snapshot, 'added' => false, 'open_flag' => 1, 'created_by' => $actor->getKey(), 'created_at' => $snapshot, 'updated_at' => $snapshot,
                ], $chunk));
            }

            activity('stock_counts')->causedBy($actor)->performedOn($count)->event('started')
                ->withProperties(['lines' => count($rows), 'left_out_on_other_counts' => $skipped, 'scope' => $data['scope']])->log('started');

            return ['count' => $count->refresh(), 'skipped' => $skipped];
        }, 3);
    }

    /**
     * Add a pool found on the floor that the snapshot did not list (or an item of a "chosen items" count). Its book figure is what the books say now.
     *
     * @throws StockException
     */
    public function addLine(StockCount $count, Item $item, ?Batch $batch, ?string $unitCost, User $actor): StockCountLine
    {
        Gate::forUser($actor)->authorize('update', $count);

        return DB::transaction(function () use ($count, $item, $batch, $unitCost, $actor) {
            $fresh = $this->locked($count, 'counting');
            DB::table('locations')->where('id', $fresh->location_id)->lockForUpdate()->first();

            if ((int) $item->company_id !== (int) $fresh->company_id || $item->approval_status->value !== 'approved') {
                throw new StockException('Choose an approved item of this company.');
            }

            if ($item->tracking === 'batch' && $batch === null) {
                throw new StockException("{$item->name} is tracked by batch: scan or choose the batch. A batch the system does not know arrives through a goods receipt or a stock entry.");
            }

            if ($item->tracking !== 'batch' && $batch !== null) {
                throw new StockException("{$item->name} is not tracked by batch.");
            }

            if ($batch !== null && (int) $batch->item_id !== (int) $item->getKey()) {
                throw new StockException('That batch is not a batch of this item.');
            }

            $batchKey = $batch?->getKey() ?? 0;

            if (DB::table('stock_count_lines')->where('stock_count_id', $fresh->getKey())->where('item_id', $item->getKey())->where('batch_key', $batchKey)->lockForUpdate()->exists()) {
                throw new StockException('That is already on this count: find it in the list.');
            }

            if (($other = $this->openCountOf((int) $fresh->company_id, (int) $fresh->location_id, (int) $item->getKey(), (int) $batchKey)) !== null) {
                throw new StockException("That stock is already being counted on {$other}.");
            }

            if (DB::table('stock_count_lines')->where('stock_count_id', $fresh->getKey())->count() >= self::MAX_LINES) {
                throw new StockException('This count already holds '.number_format(self::MAX_LINES).' lines, the most one count may hold.');
            }

            $balance = DB::table('stock_balances')->where(['company_id' => $fresh->company_id, 'location_id' => $fresh->location_id, 'item_id' => $item->getKey(), 'batch_key' => $batchKey])->sharedLock()->first();
            $book = $balance === null ? '0.000' : bcadd((string) $balance->quantity, '0', 3);
            $cost = $this->poolCost($balance) ?? ($item->standard_cost !== null ? bcadd((string) $item->standard_cost, '0', 4) : null);

            if ($cost === null) {
                $cost = $this->typedCost($unitCost, $item);
            }

            $line = new StockCountLine;
            $line->forceFill([
                'company_id' => $fresh->company_id, 'stock_count_id' => $fresh->getKey(), 'location_id' => $fresh->location_id, 'item_id' => $item->getKey(),
                'batch_id' => $batch?->getKey(), 'batch_key' => $batchKey, 'item_code' => $item->code, 'item_name' => $item->name, 'batch_no' => $batch?->batch_no,
                'unit_code' => DB::table('units')->where('id', $item->base_unit_id)->value('code'), 'book_quantity' => $book, 'book_taken_at' => now(), 'unit_cost' => $cost,
                'added' => true, 'open_flag' => 1, 'created_by' => $actor->getKey(),
            ]);

            try {
                $line->save();
            } catch (UniqueConstraintViolationException) {
                throw new StockException('That stock was put on a count a moment ago. Look again.');
            }

            activity('stock_counts')->causedBy($actor)->performedOn($fresh)->event('line_added')
                ->withProperties(['item' => $item->code ?? $item->name, 'batch' => $batch?->batch_no, 'book' => $book])->log('line_added');

            return $line;
        }, 3);
    }

    /** @throws StockException */
    public function removeLine(StockCount $count, int $lineId, User $actor): void
    {
        Gate::forUser($actor)->authorize('update', $count);

        DB::transaction(function () use ($count, $lineId, $actor) {
            $fresh = $this->locked($count, 'counting');
            $line = $this->lineOf($fresh, $lineId);

            if (! $line->added || $line->counted_quantity !== null) {
                throw new StockException('Only a line you added and have not counted yet can be taken off. A line from the snapshot is counted, even when nothing is there (0).');
            }

            $line->delete();

            activity('stock_counts')->causedBy($actor)->performedOn($fresh)->event('line_removed')->withProperties(['item' => $line->item_code ?? $line->item_name, 'batch' => $line->batch_no])->log('line_removed');
        }, 3);
    }

    /**
     * Record what was found on a line while counting (it may be changed until counting is finished).
     *
     * @throws StockException
     */
    public function record(StockCount $count, int $lineId, string $quantity, User $actor): StockCountLine
    {
        Gate::forUser($actor)->authorize('update', $count);
        $quantity = $this->quantity($quantity);

        return DB::transaction(function () use ($count, $lineId, $quantity, $actor) {
            $fresh = $this->locked($count, 'counting');
            $line = $this->lineOf($fresh, $lineId);

            $line->forceFill(['counted_quantity' => $quantity, 'counted_by' => $actor->getKey(), 'counted_at' => now()])->save();

            return $line;
        }, 3);
    }

    /**
     * Count a line again during review. The first figure is kept (`first_counted_quantity`) and the reason is written down.
     *
     * @throws StockException
     */
    public function recount(StockCount $count, int $lineId, string $quantity, string $note, User $actor): StockCountLine
    {
        Gate::forUser($actor)->authorize('update', $count);
        $quantity = $this->quantity($quantity);
        $note = $this->reason($note, 'Say why it was counted again');

        return DB::transaction(function () use ($count, $lineId, $quantity, $note, $actor) {
            $fresh = $this->locked($count, 'review');
            $line = $this->lineOf($fresh, $lineId);
            $before = $line->counted_quantity;

            $line->forceFill([
                'first_counted_quantity' => $line->first_counted_quantity ?? $line->counted_quantity,
                'counted_quantity' => $quantity, 'recount_note' => $note, 'counted_by' => $actor->getKey(), 'counted_at' => now(),
            ])->save();

            activity('stock_counts')->causedBy($actor)->performedOn($fresh)->event('recounted')
                ->withProperties(['item' => $line->item_code ?? $line->item_name, 'batch' => $line->batch_no, 'before' => $before, 'after' => $quantity, 'note' => $note])->log('recounted');

            return $line;
        }, 3);
    }

    /** @throws StockException */
    public function finishCounting(StockCount $count, User $actor): StockCount
    {
        Gate::forUser($actor)->authorize('update', $count);

        return DB::transaction(function () use ($count, $actor) {
            $fresh = $this->locked($count, 'counting');
            $summary = app(StockCountFigures::class)->summary($fresh);

            if ($summary['lines'] === 0) {
                throw new StockException('There is nothing on this count yet: add what you found.');
            }

            if ($summary['uncounted'] > 0) {
                throw new StockException(number_format($summary['uncounted']).' '.($summary['uncounted'] === 1 ? 'line is' : 'lines are').' not counted yet. Record 0 for anything that is not there.');
            }

            $fresh->forceFill(['stage' => 'review', 'counting_finished_at' => now(), 'updated_by' => $actor->getKey()])->save();
            activity('stock_counts')->causedBy($actor)->performedOn($fresh)->event('counting_finished')->withProperties(['differences' => $summary['differing']])->log('counting_finished');

            return $fresh;
        }, 3);
    }

    /** @throws StockException */
    public function backToCounting(StockCount $count, User $actor): StockCount
    {
        Gate::forUser($actor)->authorize('update', $count);

        return DB::transaction(function () use ($count, $actor) {
            $fresh = $this->locked($count, 'review');
            $fresh->forceFill(['stage' => 'counting', 'counting_finished_at' => null, 'updated_by' => $actor->getKey()])->save();
            activity('stock_counts')->causedBy($actor)->performedOn($fresh)->event('back_to_counting')->log('back_to_counting');

            return $fresh;
        }, 3);
    }

    /** @throws StockException */
    public function cancel(StockCount $count, string $reason, User $actor): StockCount
    {
        Gate::forUser($actor)->authorize('update', $count);
        $reason = $this->reason($reason, 'Say why the count is cancelled');

        return DB::transaction(function () use ($count, $reason, $actor) {
            $fresh = $this->locked($count, null);
            $fresh->forceFill(['state' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason, 'updated_by' => $actor->getKey()])->save();
            DB::table('stock_count_lines')->where('stock_count_id', $fresh->getKey())->update(['open_flag' => null]);   // its pools may be counted again

            activity('stock_counts')->causedBy($actor)->performedOn($fresh)->event('cancelled')->withProperties(['reason' => $reason])->log('cancelled');

            return $fresh;
        }, 3);
    }

    /**
     * Why the count cannot be sent for approval now, or null. Asked by the model's `beforeSubmitForApproval()` inside the submission; locks the count so the
     * answer holds until the submission commits.
     */
    public function problemBeforeSubmit(StockCount $count): ?string
    {
        $fresh = StockCount::query()->lockForUpdate()->find($count->getKey());

        if ($fresh === null || ! $fresh->isOpen()) {
            return 'This count has been cancelled.';
        }

        if ($fresh->stage !== 'review') {
            return 'Finish counting first: then the differences are shown and can be checked before they go for approval.';
        }

        $summary = app(StockCountFigures::class)->summary($fresh);

        if ($summary['lines'] === 0) {
            return 'There is nothing on this count.';
        }

        if ($summary['uncounted'] > 0) {
            return 'Every line must be counted before the count goes for approval.';
        }

        if ($summary['uncosted'] > 0) {
            return 'A line with a difference has no cost to value it at. Add the item’s standard cost, or take the line off and add it again with a cost.';
        }

        return null;
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $input
     * @return array{company_id: int, location_id: int, count_date: CarbonImmutable, scope: string, item_group_id: int|null, cycle_days: int|null, max_items: int|null, blind: bool, remarks: string|null}
     *
     * @throws ValidationException
     */
    private function validated(array $input, User $actor): array
    {
        $companyId = (int) $this->tenant->activeCompanyId();
        $errors = [];

        $locationId = ctype_digit((string) ($input['location_id'] ?? '')) ? (int) $input['location_id'] : 0;
        $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

        if ($locationId === 0 || ($reach !== null && ! in_array($locationId, $reach, true)) || ! Location::query()->whereKey($locationId)->where('status', 'active')->exists()) {
            $errors['location_id'] = 'Choose an active branch you work in.';
        }

        $date = null;
        $rawDate = (string) ($input['count_date'] ?? '');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) !== 1 || ! ($date = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate)) instanceof CarbonImmutable || $date->format('Y-m-d') !== $rawDate) {
            $errors['count_date'] = 'Enter the date of the count.';
            $date = null;
        } elseif ($date->isAfter(today())) {
            $errors['count_date'] = 'A count cannot be dated in the future.';
        }

        $scope = (string) ($input['scope'] ?? '');

        if (! array_key_exists($scope, StockCount::SCOPES)) {
            $errors['scope'] = 'Choose what to count.';
        }

        $groupId = null;
        $cycleDays = null;
        $maxItems = null;

        if ($scope === 'group') {
            $groupId = ctype_digit((string) ($input['item_group_id'] ?? '')) ? (int) $input['item_group_id'] : 0;

            if ($groupId === 0 || ! ItemGroup::query()->whereKey($groupId)->exists()) {
                $errors['item_group_id'] = 'Choose the item group.';
            }
        }

        if ($scope === 'cycle') {
            $cycleDays = ctype_digit((string) ($input['cycle_days'] ?? '')) ? (int) $input['cycle_days'] : 0;
            $maxItems = ctype_digit((string) ($input['max_items'] ?? '')) ? (int) $input['max_items'] : 0;

            if ($cycleDays < 1 || $cycleDays > 3650) {
                $errors['cycle_days'] = 'Enter a number of days from 1 to 3650.';
            }

            if ($maxItems < 1 || $maxItems > self::MAX_LINES) {
                $errors['max_items'] = 'Enter how many items to count, from 1 to '.number_format(self::MAX_LINES).'.';
            }
        }

        $remarks = trim((string) ($input['remarks'] ?? ''));

        if (mb_strlen($remarks) > 1000) {
            $errors['remarks'] = 'Keep the remarks under 1,000 characters.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var CarbonImmutable $date */
        return [
            'company_id' => $companyId, 'location_id' => $locationId, 'count_date' => $date, 'scope' => $scope, 'item_group_id' => $groupId,
            'cycle_days' => $cycleDays, 'max_items' => $maxItems, 'blind' => (bool) ($input['blind'] ?? true), 'remarks' => $remarks === '' ? null : $remarks,
        ];
    }

    /**
     * The pools of the branch in scope that have stock, as line rows, less those already on another open count (locking reads: they see what another
     * count committed a moment ago, not the transaction's first snapshot).
     *
     * @param  array{company_id: int, location_id: int, scope: string, item_group_id: int|null, cycle_days: int|null, max_items: int|null}  $data
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function pools(array $data, CarbonImmutable $now): array
    {
        if ($data['scope'] === 'chosen') {
            return [[], 0];
        }

        $taken = DB::table('stock_count_lines')->where('company_id', $data['company_id'])->where('location_id', $data['location_id'])->where('open_flag', 1)
            ->lockForUpdate()->get(['item_id', 'batch_key'])->mapWithKeys(fn (object $r) => ["{$r->item_id}:{$r->batch_key}" => true])->all();

        $query = DB::table('stock_balances as b')
            ->join('items as i', 'i.id', '=', 'b.item_id')
            ->leftJoin('batches as bt', 'bt.id', '=', 'b.batch_id')
            ->leftJoin('units as u', 'u.id', '=', 'i.base_unit_id')
            ->where('b.company_id', $data['company_id'])->where('b.location_id', $data['location_id'])->where('b.quantity', '>', 0)
            ->select(['b.item_id', 'b.batch_id', 'b.batch_key', 'b.quantity', 'b.value', 'i.code as item_code', 'i.name as item_name', 'bt.batch_no', 'u.code as unit_code']);

        if ($data['scope'] === 'group') {
            $query->whereIn('i.item_group_id', $this->groupAndBelow($data['company_id'], (int) $data['item_group_id']));
        }

        if ($data['scope'] === 'cycle') {
            $query->whereIn('b.item_id', $this->cycleItems($data, $now));
        }

        $rows = [];
        $skipped = 0;

        foreach ($query->orderBy('i.name')->orderBy('b.batch_key')->sharedLock()->get() as $b) {
            if (isset($taken["{$b->item_id}:{$b->batch_key}"])) {
                $skipped++;

                continue;
            }

            $rows[] = [
                'item_id' => (int) $b->item_id, 'batch_id' => $b->batch_id, 'batch_key' => (int) $b->batch_key, 'item_code' => $b->item_code, 'item_name' => $b->item_name,
                'batch_no' => $b->batch_no, 'unit_code' => $b->unit_code, 'book_quantity' => bcadd((string) $b->quantity, '0', 3), 'unit_cost' => $this->poolCost($b),
            ];
        }

        return [$rows, $skipped];
    }

    /**
     * The items with stock at the branch that have not been on a **posted** count there for `cycle_days`, the never-counted first, then the longest ago.
     *
     * @param  array{company_id: int, location_id: int, cycle_days: int|null, max_items: int|null}  $data
     * @return list<int>
     */
    private function cycleItems(array $data, CarbonImmutable $now): array
    {
        $last = DB::table('stock_count_lines as l')->join('stock_counts as c', 'c.id', '=', 'l.stock_count_id')
            ->whereColumn('l.company_id', 'b.company_id')->whereColumn('l.location_id', 'b.location_id')->whereColumn('l.item_id', 'b.item_id')
            ->whereNotNull('c.posted_at')->selectRaw('max(c.posted_at)');

        return DB::table('stock_balances as b')->where('b.company_id', $data['company_id'])->where('b.location_id', $data['location_id'])->where('b.quantity', '>', 0)
            ->select('b.item_id')->selectSub($last, 'last_counted')->groupBy('b.item_id', 'b.company_id', 'b.location_id')
            ->havingRaw('last_counted is null or last_counted < ?', [$now->subDays((int) $data['cycle_days'])->toDateTimeString()])
            ->orderByRaw('last_counted is not null')->orderBy('last_counted')->orderBy('b.item_id')
            ->limit((int) $data['max_items'])->pluck('item_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> the group and every group below it, walked within the company */
    private function groupAndBelow(int $companyId, int $groupId): array
    {
        $children = DB::table('item_groups')->where('company_id', $companyId)->whereNull('deleted_at')->whereNotNull('parent_id')->pluck('parent_id', 'id')
            ->groupBy(fn ($parent) => (int) $parent, preserveKeys: true)->map(fn (Collection $c) => $c->keys()->map(fn ($id) => (int) $id)->all());

        $out = [$groupId];

        for ($i = 0; $i < count($out); $i++) {
            foreach ($children->get($out[$i], []) as $child) {
                in_array($child, $out, true) || $out[] = $child;
            }
        }

        return $out;
    }

    /** The count, row-locked, open, not waiting for approval or approved, not posted — and at the stage asked for (null = either). */
    private function locked(StockCount $count, ?string $stage): StockCount
    {
        $fresh = StockCount::query()->lockForUpdate()->findOrFail($count->getKey());

        if ($fresh->isCancelled()) {
            throw new StockException('This count has been cancelled.');
        }

        if (! $fresh->isWorkable()) {
            throw new StockException('This count is waiting for approval or approved, so it cannot be changed.');
        }

        if ($stage === 'counting' && $fresh->stage !== 'counting') {
            throw new StockException('Counting is finished. Send the count back to counting to change it, or count a line again.');
        }

        if ($stage === 'review' && $fresh->stage !== 'review') {
            throw new StockException('Finish counting first.');
        }

        return $fresh;
    }

    private function lineOf(StockCount $count, int $lineId): StockCountLine
    {
        $line = StockCountLine::query()->where('stock_count_id', $count->getKey())->find($lineId);

        if ($line === null) {
            throw new StockException('That line is not on this count.');
        }

        return $line;
    }

    private function openCountOf(int $companyId, int $locationId, int $itemId, int $batchKey): ?string
    {
        $countId = DB::table('stock_count_lines')->where(['company_id' => $companyId, 'location_id' => $locationId, 'item_id' => $itemId, 'batch_key' => $batchKey, 'open_flag' => 1])
            ->lockForUpdate()->value('stock_count_id');

        return $countId === null ? null : (string) DB::table('stock_counts')->where('id', $countId)->value('count_number');
    }

    /** The pool's moving-average cost (value ÷ quantity, to 4 places), or null when it holds nothing. */
    private function poolCost(?object $balance): ?string
    {
        if ($balance === null || bccomp((string) $balance->quantity, '0', 3) <= 0) {
            return null;
        }

        return bcadd(bcdiv((string) $balance->value, (string) $balance->quantity, 10), '0.00005', 4);
    }

    /** @throws StockException */
    private function typedCost(?string $cost, Item $item): string
    {
        $cost = trim((string) $cost);

        if (preg_match('/^\d{1,14}(\.\d{1,4})?$/', $cost) !== 1) {
            throw new StockException("{$item->name} has no stock to average and no standard cost: enter a cost per unit to value what you found.");
        }

        return bcadd($cost, '0', 4);
    }

    /** @throws StockException */
    private function quantity(string $quantity): string
    {
        $quantity = trim($quantity);

        if (preg_match('/^\d{1,12}(\.\d{1,3})?$/', $quantity) !== 1) {
            throw new StockException('Enter the quantity found: 0 or more, with up to 3 decimals.');
        }

        return bcadd($quantity, '0', 3);
    }

    /** @throws StockException */
    private function reason(string $reason, string $ask): string
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));

        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new StockException("{$ask} (3 to 500 characters).");
        }

        return $reason;
    }
}
