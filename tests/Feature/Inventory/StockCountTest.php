<?php

use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Http\Livewire\StockCountForm;
use App\Modules\Inventory\Http\Livewire\StockCountList;
use App\Modules\Inventory\Http\Livewire\StockCountShow;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\StockCountFigures;
use App\Modules\Inventory\Services\StockCountPoster;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Loss\Radar\ScrapDetector;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Enums\DocumentType;
use App\Modules\Shared\Exceptions\ApprovalStateException;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Services\NavigationMenu;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Stock counts (I1): a snapshot of the book stock of a branch, what people found, the difference reviewed and approved by somebody else, and posted to
 * the stock ledger exactly once. A stock pool (item × batch at a branch) is on at most one open count. A blind count hides the books until counting is
 * finished. See docs/stock-counts.md.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    $this->globex = makeCompany('GLOBEX');
    seedDefaults($this->acme);
    seedDefaults($this->globex);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme], [$this->ahd]);       // Ahmedabad only
    $this->mumStore = makeUser(['Inventory User'], [$this->acme], [$this->mum]);    // Mumbai only
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->operations = makeUser(['Operations User'], [$this->acme]);
    $this->capa = makeUser(['CAPA Owner'], [$this->acme]);                          // neither stock nor counts

    $fast = itemGroupId($this->acme, 'FAST', 'Fasteners');
    $nuts = inCompany($this->acme, function () use ($fast) {
        $g = (new ItemGroup(['code' => 'NUTS', 'name' => 'Nuts', 'parent_id' => $fast]))->forceFill(['company_id' => $this->acme->id]);
        $g->save();

        return $g->id;
    });

    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10', 'item_group_id' => (string) $fast], 'inventory' => ['code' => 'ITM-BOLT']], 'approved');
    $this->nut = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Hex Nut M10', 'item_group_id' => (string) $nuts], 'inventory' => ['code' => 'ITM-NUT']], 'approved');
    $this->pipe = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'GI Pipe', 'item_group_id' => (string) itemGroupId($this->acme, 'PIPE', 'Pipes')], 'inventory' => ['code' => 'ITM-PIPE']], 'approved');
    $this->drug = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Paracetamol 500'], 'uoms' => [], 'inventory' => ['code' => 'ITM-PCM', 'tracking' => 'batch', 'has_expiry' => true]], 'approved');
    $this->washer = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Spring Washer'], 'inventory' => ['code' => 'ITM-WSH']], 'approved');   // no stock, no standard cost

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->counts = fn () => app(StockCountService::class);
    $this->batch = fn (string $no) => ($this->do)(function () use ($no) {
        $b = new Batch;
        $b->forceFill(['company_id' => $this->acme->id, 'item_id' => $this->drug->id, 'batch_no' => $no, 'expiry_date' => '2027-06-30', 'status' => 'active'])->save();

        return $b;
    });
    $this->receive = fn ($item, $location, string $qty, string $cost = '10', ?Batch $batch = null) => ($this->do)(fn () => app(StockService::class)
        ->receive($item, $location->id, $qty, $cost, $batch, 'test', random_int(1, 999999), 1));
    $this->start = fn (array $input = [], $by = null) => ($this->do)(fn () => ($this->counts)()->create([
        'location_id' => (string) $this->ahd->id, 'count_date' => '2026-10-12', 'scope' => 'all', ...$input,
    ], $by ?? $this->store));
    $this->line = fn (StockCount $count, $item, ?Batch $batch = null) => StockCountLine::withoutGlobalScopes()->where('stock_count_id', $count->id)
        ->where('item_id', $item->id)->where('batch_key', $batch?->id ?? 0)->firstOrFail();
    $this->record = fn (StockCount $count, $item, string $qty, ?Batch $batch = null, $by = null) => ($this->do)(fn () => ($this->counts)()
        ->record($count->fresh(), ($this->line)($count, $item, $batch)->id, $qty, $by ?? $this->store));
    $this->onHand = fn ($item, $location, ?Batch $batch = null) => (string) DB::table('stock_balances')
        ->where(['location_id' => $location->id, 'item_id' => $item->id, 'batch_key' => $batch?->id ?? 0])->value('quantity');

    // Ahmedabad: 100 bolts at ₹10, 40 nuts at ₹2.50, 30 pipes at ₹80, and two batches of the drug at ₹4. Mumbai has bolts of its own.
    $this->b1 = ($this->batch)('B-1');
    $this->b2 = ($this->batch)('B-2');
    ($this->receive)($this->bolt, $this->ahd, '100', '10');
    ($this->receive)($this->nut, $this->ahd, '40', '2.5');
    ($this->receive)($this->pipe, $this->ahd, '30', '80');
    ($this->receive)($this->drug, $this->ahd, '50', '4', $this->b1);
    ($this->receive)($this->drug, $this->ahd, '20', '4', $this->b2);
    ($this->receive)($this->bolt, $this->mum, '7', '10');

    /** Count everything at Ahmedabad: bolt 97 (3 short), nut 40, pipe 30, drug B-1 52 (2 over), B-2 20; finish counting. */
    $this->countAndFinish = function (StockCount $count) {
        ($this->record)($count, $this->bolt, '97');
        ($this->record)($count, $this->nut, '40');
        ($this->record)($count, $this->pipe, '30');
        ($this->record)($count, $this->drug, '52', $this->b1);
        ($this->record)($count, $this->drug, '20', $this->b2);

        return ($this->do)(fn () => ($this->counts)()->finishCounting($count->fresh(), $this->store));
    };
});

afterEach(fn () => Carbon::setTestNow());

// ---- starting a count -----------------------------------------------------------------------------------------------------------------

it('starts a count with a snapshot of the books at each pool’s average cost, numbered per branch', function () {
    ($this->receive)($this->washer, $this->mum, '5', '1');   // another branch: not on an Ahmedabad count
    $made = ($this->start)(['remarks' => 'Year-end count']);
    $count = $made['count'];
    $lines = StockCountLine::withoutGlobalScopes()->where('stock_count_id', $count->id)->orderBy('item_name')->orderBy('batch_key')->get();

    expect($count->count_number)->toStartWith('SC/AHD/')->and($count->stage)->toBe('counting')->and($count->state)->toBe('open')->and($count->blind)->toBeTrue()
        ->and($count->approval_status->value)->toBe('draft')->and($count->snapshot_at->toDateTimeString())->toBe('2026-10-12 09:30:00')->and($made['skipped'])->toBe(0)
        ->and($lines->map(fn ($l) => [$l->item_code, $l->batch_no, (string) $l->book_quantity, (string) $l->unit_cost, $l->unit_code])->all())->toBe([
            ['ITM-PIPE', null, '30.000', '80.0000', 'NOS'],
            ['ITM-NUT', null, '40.000', '2.5000', 'NOS'],
            ['ITM-BOLT', null, '100.000', '10.0000', 'NOS'],
            ['ITM-PCM', 'B-1', '50.000', '4.0000', 'NOS'],
            ['ITM-PCM', 'B-2', '20.000', '4.0000', 'NOS'],
        ])
        ->and($lines->every(fn ($l) => $l->counted_quantity === null && $l->open_flag === 1 && ! $l->added))->toBeTrue()
        ->and(DocumentType::StockCount->hasValue())->toBeTrue()->and(DocumentType::StockCount->prefix())->toBe('SC');
});

it('counts one item group with its sub-groups, or a cycle of the items not counted lately', function () {
    $group = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'FAST')])['count'];

    expect($group->lines()->withoutGlobalScopes()->pluck('item_code')->sort()->values()->all())->toBe(['ITM-BOLT', 'ITM-NUT']);   // the nut is in a sub-group; the pipe is not

    ($this->do)(fn () => ($this->counts)()->cancel($group->fresh(), 'Started the wrong branch', $this->store));

    // a cycle: the pipe was counted (and posted) 10 days ago; the rest never were
    Carbon::setTestNow('2026-10-02 10:00:00');
    $earlier = ($this->start)(['scope' => 'chosen', 'count_date' => '2026-10-02'])['count'];
    ($this->do)(fn () => ($this->counts)()->addLine($earlier->fresh(), $this->pipe, null, null, $this->store));
    ($this->record)($earlier, $this->pipe, '30');
    ($this->do)(fn () => ($this->counts)()->finishCounting($earlier->fresh(), $this->store));
    approveDocument($this->acme, $earlier->fresh(), $this->store, $this->accounts);
    Carbon::setTestNow('2026-10-12 09:30:00');

    $within = ($this->start)(['scope' => 'cycle', 'cycle_days' => '30', 'max_items' => '10'])['count'];
    expect($within->lines()->withoutGlobalScopes()->pluck('item_code')->unique()->sort()->values()->all())->toBe(['ITM-BOLT', 'ITM-NUT', 'ITM-PCM']);
    ($this->do)(fn () => ($this->counts)()->cancel($within->fresh(), 'Only trying the cycle', $this->store));

    $older = ($this->start)(['scope' => 'cycle', 'cycle_days' => '5', 'max_items' => '10'])['count'];   // counted 10 days ago is older than 5 days: back in
    expect($older->lines()->withoutGlobalScopes()->pluck('item_code')->unique()->sort()->values()->all())->toBe(['ITM-BOLT', 'ITM-NUT', 'ITM-PCM', 'ITM-PIPE']);
    ($this->do)(fn () => ($this->counts)()->cancel($older->fresh(), 'Only trying the cycle', $this->store));

    $two = ($this->start)(['scope' => 'cycle', 'cycle_days' => '5', 'max_items' => '2'])['count'];   // the never-counted come first
    expect($two->lines()->withoutGlobalScopes()->pluck('item_code')->unique()->each(fn ($c) => expect($c)->not->toBe('ITM-PIPE'))->count())->toBe(2);
});

it('refuses a branch the person does not work in, a future date and a scope with nothing in it', function () {
    expect(fn () => ($this->start)(['location_id' => (string) $this->mum->id]))->toThrow(ValidationException::class, 'Choose an active branch you work in.')
        ->and(fn () => ($this->start)(['count_date' => '2026-10-13']))->toThrow(ValidationException::class, 'cannot be dated in the future')
        ->and(fn () => ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'EMPTY', 'Empty')]))->toThrow(StockException::class, 'no stock on hand in that scope')
        ->and(fn () => ($this->start)([], $this->capa))->toThrow(AuthorizationException::class)
        ->and(StockCount::withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('number_series')->where('document_type', 'stock_count')->value('last_number'))->toBeIn([null, 0]);   // a refused count gives its number back
});

it('never puts one stock pool on two open counts, and frees them when a count is cancelled', function () {
    $first = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'FAST')])['count'];   // bolt + nut
    $second = ($this->start)();   // everything: the bolt and the nut are left out

    expect($second['skipped'])->toBe(2)->and($second['count']->lines()->withoutGlobalScopes()->pluck('item_code')->unique()->sort()->values()->all())->toBe(['ITM-PCM', 'ITM-PIPE']);

    expect(fn () => ($this->start)())->toThrow(StockException::class, 'already on another open count');

    $chosen = ($this->start)(['scope' => 'chosen'])['count'];
    expect(fn () => ($this->do)(fn () => ($this->counts)()->addLine($chosen->fresh(), $this->bolt, null, null, $this->store)))
        ->toThrow(StockException::class, "already being counted on {$first->count_number}");

    // the database says so too
    expect(fn () => DB::table('stock_count_lines')->insert([
        'company_id' => $this->acme->id, 'stock_count_id' => $chosen->id, 'location_id' => $this->ahd->id, 'item_id' => $this->bolt->id, 'batch_key' => 0,
        'item_name' => 'x', 'book_quantity' => 0, 'book_taken_at' => now(), 'open_flag' => 1,
    ]))->toThrow(UniqueConstraintViolationException::class);

    ($this->do)(fn () => ($this->counts)()->cancel($first->fresh(), 'Counting it all at once instead', $this->store));
    $line = ($this->do)(fn () => ($this->counts)()->addLine($chosen->fresh(), $this->bolt, null, null, $this->store));

    expect($line->added)->toBeTrue()->and((string) $line->book_quantity)->toBe('100.000')
        ->and(StockCountLine::withoutGlobalScopes()->where('stock_count_id', $first->id)->whereNotNull('open_flag')->count())->toBe(0);
});

// ---- counting ----------------------------------------------------------------------------------------------------------------------------

it('records what was found, refuses a wrong quantity, and finishes counting only when every line is counted', function () {
    $count = ($this->start)()['count'];

    $line = ($this->record)($count, $this->bolt, '97.5');
    expect((string) $line->counted_quantity)->toBe('97.500')->and($line->counted_by)->toBe($this->store->id)->and($line->counted_at)->not->toBeNull();

    foreach (['-1', 'abc', '1.2345', ''] as $bad) {
        expect(fn () => ($this->record)($count, $this->bolt, $bad))->toThrow(StockException::class, 'Enter the quantity found');
    }

    $other = ($this->start)(['scope' => 'chosen'])['count'];
    expect(fn () => ($this->do)(fn () => ($this->counts)()->record($other->fresh(), ($this->line)($count, $this->bolt)->id, '1', $this->store)))->toThrow(StockException::class, 'not on this count')
        ->and(fn () => ($this->do)(fn () => ($this->counts)()->finishCounting($count->fresh(), $this->store)))->toThrow(StockException::class, '4 lines are not counted yet')
        ->and(fn () => ($this->record)($count, $this->bolt, '5', null, $this->accounts))->toThrow(AuthorizationException::class);   // Accounts decides counts, it does not count

    ($this->countAndFinish)($count);

    expect($count->fresh()->stage)->toBe('review')->and($count->fresh()->counting_finished_at)->not->toBeNull()
        ->and(fn () => ($this->record)($count, $this->bolt, '1'))->toThrow(StockException::class, 'Counting is finished');
});

it('adds stock found on the floor at today’s book figure, asks for a cost when there is none, and takes off only what was added', function () {
    $count = ($this->start)(['scope' => 'chosen'])['count'];
    $add = fn ($item, ?Batch $batch = null, ?string $cost = null) => ($this->do)(fn () => ($this->counts)()->addLine($count->fresh(), $item, $batch, $cost, $this->store));

    expect(fn () => $add($this->washer))->toThrow(StockException::class, 'enter a cost per unit')
        ->and(fn () => $add($this->drug))->toThrow(StockException::class, 'scan or choose the batch')
        ->and(fn () => $add($this->bolt, $this->b1))->toThrow(StockException::class, 'not tracked by batch');

    $washer = $add($this->washer, null, '1.25');
    $drug = $add($this->drug, $this->b1);

    expect([(string) $washer->book_quantity, (string) $washer->unit_cost])->toBe(['0.000', '1.2500'])
        ->and([(string) $drug->book_quantity, (string) $drug->unit_cost, $drug->batch_no])->toBe(['50.000', '4.0000', 'B-1'])
        ->and(fn () => $add($this->washer, null, '1'))->toThrow(StockException::class, 'already on this count');

    ($this->do)(fn () => ($this->counts)()->removeLine($count->fresh(), $washer->id, $this->store));
    ($this->record)($count, $this->drug, '50', $this->b1);

    expect(StockCountLine::withoutGlobalScopes()->whereKey($washer->id)->exists())->toBeFalse()
        ->and(fn () => ($this->do)(fn () => ($this->counts)()->removeLine($count->fresh(), $drug->id, $this->store)))->toThrow(StockException::class, 'not counted yet can be taken off');

    $all = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'PIPE')])['count'];
    expect(fn () => ($this->do)(fn () => ($this->counts)()->removeLine($all->fresh(), ($this->line)($all, $this->pipe)->id, $this->store)))->toThrow(StockException::class, 'Only a line you added');
});

it('reviews the differences, counts a line again keeping the first figure, and can go back to counting', function () {
    $count = ($this->countAndFinish)(($this->start)()['count']);
    $bolt = ($this->line)($count, $this->bolt);

    expect(fn () => ($this->do)(fn () => ($this->counts)()->recount($count->fresh(), $bolt->id, '99', '', $this->store)))->toThrow(StockException::class, 'Say why it was counted again');

    ($this->do)(fn () => ($this->counts)()->recount($count->fresh(), $bolt->id, '99', 'Second bin behind the rack', $this->store));
    ($this->do)(fn () => ($this->counts)()->recount($count->fresh(), $bolt->id, '98', 'Third look', $this->store));
    $bolt->refresh();

    expect([(string) $bolt->first_counted_quantity, (string) $bolt->counted_quantity, $bolt->recount_note])->toBe(['97.000', '98.000', 'Third look'])
        ->and(DB::table('activity_log')->where('subject_id', $count->id)->where('event', 'recounted')->count())->toBe(2);

    ($this->do)(fn () => ($this->counts)()->backToCounting($count->fresh(), $this->store));
    ($this->record)($count, $this->bolt, '96');

    expect($count->fresh()->stage)->toBe('counting')->and((string) $bolt->fresh()->counted_quantity)->toBe('96.000');
});

it('works out each difference, its value, the totals and how accurate the books were', function () {
    $count = ($this->countAndFinish)(($this->start)()['count']);
    $figures = app(StockCountFigures::class);

    $rows = ($this->do)(fn () => $figures->lines($count)->orderBy('id')->get())->mapWithKeys(fn ($l) => [($l->item_code.'|'.$l->batch_no) => [(string) $l->difference, $l->variance_value === null ? null : (string) $l->variance_value]]);

    expect($rows->all())->toMatchArray([
        'ITM-BOLT|' => ['-3.000', '-30.00'], 'ITM-PCM|B-1' => ['2.000', '8.00'], 'ITM-PCM|B-2' => ['0.000', '0.00'], 'ITM-NUT|' => ['0.000', '0.00'],
    ])->and($figures->summary($count))->toBe([
        'lines' => 5, 'counted' => 5, 'uncounted' => 0, 'differing' => 2, 'recounted' => 0, 'uncosted' => 0,
        'shortage_value' => '30.00', 'excess_value' => '8.00', 'net_value' => '-22.00', 'gross_value' => '38.00', 'accuracy' => '60.0',
    ])->and($count->fresh()->approvalAmount())->toBe('38.00')
        ->and(($this->do)(fn () => $figures->needingRecount($figures->lines($count), 3)->pluck('item_code')->all()))->toBe(['ITM-PCM']);   // B-1 is 4 % over; the bolt 3 % short is not more than 3 %

    // a value is rounded to the paisa, half away from zero, both ways
    DB::table('stock_count_lines')->where('id', ($this->line)($count, $this->nut)->id)->update(['unit_cost' => '0.0050', 'counted_quantity' => '41']);
    DB::table('stock_count_lines')->where('id', ($this->line)($count, $this->pipe)->id)->update(['unit_cost' => '0.0050', 'counted_quantity' => '29']);

    expect(($this->do)(fn () => $figures->lines($count)->whereIn('item_code', ['ITM-NUT', 'ITM-PIPE'])->orderBy('item_code')->pluck('variance_value')->map(fn ($v) => (string) $v)->all()))->toBe(['0.01', '-0.01']);
});

// ---- approval and posting ----------------------------------------------------------------------------------------------------------------

it('goes for approval only once counting is finished, is decided by somebody else, and posts the difference to stock once', function () {
    $count = ($this->start)()['count'];
    $submit = fn ($by) => ($this->do)(fn () => app(ApprovalService::class)->submit($count->fresh(), $by));

    expect(fn () => $submit($this->store))->toThrow(ApprovalStateException::class, 'Finish counting first');

    ($this->countAndFinish)($count);
    $submit($this->store);

    expect(fn () => ($this->do)(fn () => app(ApprovalService::class)->approve($count->fresh(), $this->store)))->toThrow(Exception::class)   // the maker (and an Inventory User cannot approve)
        ->and(fn () => ($this->record)($count, $this->bolt, '1'))->toThrow(AuthorizationException::class);   // locked: nobody may change it

    ($this->do)(fn () => app(ApprovalService::class)->approve($count->fresh(), $this->accounts));
    $count->refresh();

    $moves = StockMovement::withoutGlobalScopes()->where('source_type', 'stock_count')->where('source_id', $count->id)->orderBy('id')->get();

    expect($count->posted_at)->not->toBeNull()->and($count->post_error)->toBeNull()
        ->and($moves->map(fn ($m) => [$m->movement_type, (string) $m->quantity, (string) $m->value])->all())->toBe([
            ['adjustment_out', '-3.000', '-30.00'], ['adjustment_in', '2.000', '8.00'],
        ])
        ->and($moves->first()->reason)->toContain("Stock count {$count->count_number}: counted 97, the books said 100")
        ->and(($this->onHand)($this->bolt, $this->ahd))->toBe('97.000')->and(($this->onHand)($this->drug, $this->ahd, $this->b1))->toBe('52.000')
        ->and(($this->onHand)($this->drug, $this->ahd, $this->b2))->toBe('20.000')
        ->and(app(StockCountFigures::class)->posted($count))->toBe(['found_value' => '8.00', 'lost_value' => '30.00', 'movements' => 2])
        ->and(StockCountLine::withoutGlobalScopes()->where('stock_count_id', $count->id)->whereNotNull('open_flag')->count())->toBe(0);

    // asking again posts nothing more, from the poster or the retry command
    expect(app(StockCountPoster::class)->post($count->id))->toBeFalse();
    Artisan::call('stock:post-counts');
    expect(StockMovement::withoutGlobalScopes()->where('source_type', 'stock_count')->count())->toBe(2);

    // the pools are free: the next count copies the new book figures
    $next = ($this->start)()['count'];
    expect((string) ($this->line)($next, $this->bolt)->book_quantity)->toBe('97.000');
});

it('shows a shortage to the Leakage radar as stock adjusted out, with the count named', function () {
    $count = ($this->countAndFinish)(($this->start)()['count']);
    approveDocument($this->acme, $count->fresh(), $this->store, $this->accounts);

    $out = StockMovement::withoutGlobalScopes()->where('source_type', 'stock_count')->where('movement_type', 'adjustment_out')->value('id');
    $candidates = ($this->do)(fn () => collect(iterator_to_array((new ScrapDetector)->candidates(now(), 30), false)));

    expect($candidates->contains(['stock_movement', $out]))->toBeTrue();
});

it('writes a posting that fails on the count, keeps the approval, says what moved since, and retries it', function () {
    $count = ($this->countAndFinish)(($this->start)()['count']);   // bolt: 3 short

    Carbon::setTestNow('2026-10-12 11:00:00');
    ($this->do)(fn () => app(StockService::class)->adjustOut($this->bolt, $this->ahd->id, '99', null, 'Issued to the line after the count began', $this->store));   // 1 left

    expect(app(StockCountFigures::class)->movedSince($count->fresh()))->toBe(1);

    approveDocument($this->acme, $count->fresh(), $this->store, $this->accounts);
    $count->refresh();

    expect($count->isApproved())->toBeTrue()->and($count->posted_at)->toBeNull()->and($count->post_error)->toContain('Only 1 of MS Hex Bolt M10 is on hand')
        ->and(StockMovement::withoutGlobalScopes()->where('source_type', 'stock_count')->count())->toBe(0)   // nothing half-posted
        ->and(($this->onHand)($this->drug, $this->ahd, $this->b1))->toBe('50.000');

    ($this->receive)($this->bolt, $this->ahd, '10', '10');
    Artisan::call('stock:post-counts');

    expect($count->fresh()->posted_at)->not->toBeNull()->and($count->fresh()->post_error)->toBeNull()->and(($this->onHand)($this->bolt, $this->ahd))->toBe('8.000');
});

it('locks a count once it waits for approval, never deletes one, and a cancelled count never changes', function () {
    $count = ($this->countAndFinish)(($this->start)()['count']);
    ($this->do)(fn () => app(ApprovalService::class)->submit($count->fresh(), $this->store));
    $line = ($this->line)($count, $this->bolt);

    expect(fn () => ($this->do)(fn () => $count->fresh()->forceFill(['remarks' => 'changed'])->save()))->toThrow(LogicException::class, 'cannot be changed')
        ->and(fn () => ($this->do)(fn () => $line->forceFill(['counted_quantity' => '1'])->save()))->toThrow(LogicException::class, 'cannot be changed')
        ->and(fn () => ($this->do)(fn () => $count->fresh()->delete()))->toThrow(LogicException::class, 'never deleted')
        ->and(fn () => ($this->do)(fn () => ($this->counts)()->cancel($count->fresh(), 'Too late', $this->store)))->toThrow(AuthorizationException::class);

    ($this->do)(fn () => app(ApprovalService::class)->reject($count->fresh(), $this->accounts, 'Count the bolts again'));
    ($this->do)(fn () => ($this->counts)()->cancel($count->fresh(), 'Recounting next week', $this->store));
    $count->refresh();

    expect($count->state)->toBe('cancelled')->and($count->cancel_reason)->toBe('Recounting next week')
        ->and(fn () => ($this->do)(fn () => $count->forceFill(['remarks' => 'x'])->save()))->toThrow(LogicException::class, 'cancelled stock count never changes')
        ->and(fn () => ($this->record)($count, $this->bolt, '1'))->toThrow(StockException::class, 'cancelled')
        ->and(fn () => ($this->do)(fn () => ($this->counts)()->cancel($count->fresh(), 'Twice', $this->store)))->toThrow(StockException::class, 'cancelled')
        ->and(app(StockCountPoster::class)->post($count->id))->toBeFalse();
});

// ---- who sees what -------------------------------------------------------------------------------------------------------------------------

it('keeps counts to the branches the person works in and to the company', function () {
    $count = ($this->start)()['count'];
    $mumbai = ($this->start)(['location_id' => (string) $this->mum->id], $this->mumStore)['count'];

    $this->actingAs($this->store)->get(route('inventory.counts.show', $count))->assertOk();
    $this->actingAs($this->store)->get(route('inventory.counts.show', $mumbai))->assertNotFound();
    $this->actingAs($this->operations)->get(route('inventory.counts.show', $mumbai))->assertOk();
    $this->actingAs($this->capa)->get(route('inventory.counts.index'))->assertForbidden();
    $this->actingAs(makeUser(['Inventory User'], [$this->globex]))->get(route('inventory.counts.show', $count))->assertNotFound();

    Livewire::actingAs($this->store)->test(StockCountList::class)->assertOk()
        ->assertSeeHtml('wire:key="sc-'.$count->id.'"')->assertDontSeeHtml('wire:key="sc-'.$mumbai->id.'"');

    expect(fn () => ($this->do)(fn () => ($this->counts)()->record($mumbai->fresh(), ($this->line)($mumbai, $this->bolt)->id, '7', $this->store)))->toThrow(AuthorizationException::class);
});

it('puts stock counts in the menu for those who may see them, and the right roles approve them', function () {
    $menu = fn ($user) => collect(app(NavigationMenu::class)->for($user))->flatMap(fn ($s) => $s['items'])->pluck('label')->all();

    expect($menu($this->store))->toContain('Stock counts')->and($menu($this->operations))->toContain('Stock counts')->and($menu($this->capa))->not->toContain('Stock counts')
        ->and($this->store->can('stock_count.create') && $this->store->can('stock_count.edit') && ! $this->store->can('stock_count.approve'))->toBeTrue()
        ->and($this->accounts->can('stock_count.approve') && ! $this->accounts->can('stock_count.edit'))->toBeTrue()
        ->and($this->operations->can('stock_count.view') && ! $this->operations->can('stock_count.edit'))->toBeTrue()
        ->and(makeUser(['Approver'], [$this->acme])->can('stock_count.approve'))->toBeTrue();
});

// ---- the screens ---------------------------------------------------------------------------------------------------------------------------

it('starts a count from the form and says how many lines it has', function () {
    Livewire::actingAs($this->store)->test(StockCountForm::class)
        ->assertSet('locationId', (string) $this->ahd->id)->assertSet('countDate', '2026-10-12')->assertSet('cycleDays', '90')
        ->set('scope', 'group')->call('save')->assertHasErrors(['itemGroupId'])
        ->set('itemGroupId', (string) itemGroupId($this->acme, 'FAST'))->call('save')->assertHasNoErrors()->assertRedirect();

    $count = StockCount::withoutGlobalScopes()->latest('id')->firstOrFail();

    expect($count->scope)->toBe('group')->and($count->lines()->withoutGlobalScopes()->count())->toBe(2)
        ->and(session('status'))->toBe("Count {$count->count_number} started with 2 lines.");
});

it('hides the books on a blind count until counting is finished, then shows the differences', function () {
    ($this->receive)($this->washer, $this->ahd, '123.5', '1');
    $count = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'RM')])['count'];   // the drug's two batches and the washer
    $washer = ($this->line)($count, $this->washer);

    $page = Livewire::actingAs($this->store)->test(StockCountShow::class, ['stockCount' => $count])->assertOk()
        ->assertSee('A blind count')->assertDontSee('123.5')->assertDontSee('>Books<', false)
        ->call('record', $washer->id, '120')->assertHasNoErrors()
        ->call('record', $washer->id, 'lots')->assertHasErrors(['line-'.$washer->id])
        ->call('finishCounting')->assertHasErrors(['form']);

    expect((string) $washer->fresh()->counted_quantity)->toBe('120.000');

    ($this->record)($count, $this->drug, '50', $this->b1);
    ($this->record)($count, $this->drug, '20', $this->b2);

    $page->call('finishCounting')->assertHasNoErrors()->assertSee('Counting is finished')->assertSee('123.5')->assertSee('-3.5')->assertSee('Count again');

    $this->actingAs($this->store)->get(route('inventory.counts.show', $count))->assertOk()->assertSee('123.5');
});

it('finds a scanned line, or offers to add what is not on the count', function () {
    $count = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'FAST')])['count'];   // bolt and nut

    Livewire::actingAs($this->store)->test(StockCountShow::class, ['stockCount' => $count])
        ->set('scan', "itm-nut\r\n")->call('scanned')->assertSet('search', 'ITM-NUT')->assertDispatched('count-line-found', id: ($this->line)($count, $this->nut)->id)
        ->set('scan', 'ITM-PCM|B-2')->call('scanned')->assertSet('addItemId', (string) $this->drug->id)->assertSet('addBatchId', (string) $this->b2->id)->assertSee('is not on this count')
        ->call('addFound')->assertHasNoErrors()->assertSet('search', 'B-2')
        ->set('scan', 'NOPE')->call('scanned')->assertSee('Nothing answers to');

    expect(($this->line)($count, $this->drug, $this->b2)->added)->toBeTrue();
});

it('prints a count sheet without the books on a blind count, only for those who may see the count', function () {
    $count = ($this->start)()['count'];

    $pdf = $this->actingAs($this->store)->get(route('inventory.counts.sheet', $count));
    $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
    expect(str_starts_with((string) $pdf->getContent(), '%PDF'))->toBeTrue();

    $this->actingAs($this->mumStore)->get(route('inventory.counts.sheet', $count))->assertNotFound();
    $this->actingAs($this->capa)->get(route('inventory.counts.sheet', $count))->assertForbidden();
});

// ---- the report ------------------------------------------------------------------------------------------------------------------------------

it('reports the counted lines with the count’s own figures, and nothing of a blind count still being counted', function () {
    $finished = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'FAST')])['count'];
    ($this->record)($finished, $this->bolt, '97');
    ($this->record)($finished, $this->nut, '40');
    ($this->do)(fn () => ($this->counts)()->finishCounting($finished->fresh(), $this->store));

    $blind = ($this->start)(['scope' => 'group', 'item_group_id' => (string) itemGroupId($this->acme, 'PIPE')])['count'];
    ($this->record)($blind, $this->pipe, '29');

    $report = app(ReportCatalog::class)->find('stock-count-variances');
    $rows = fn (array $raw = []) => collect(iterator_to_array($report->rows(ReportInput::resolve($report, $raw, $this->accounts), $this->accounts), false));

    expect($report->canRun($this->accounts))->toBeTrue()->and($report->canRun($this->store))->toBeFalse()   // the Inventory User has no report.view
        ->and($rows()->map(fn ($r) => [$r['item_code'], $r['book_text'], $r['counted_text'], $r['difference_text'], $r['variance_value'], $r['standing']])->all())->toBe([
            ['ITM-NUT', '40', '40', '0', '0.00', 'In review'],
            ['ITM-BOLT', '100', '97', '-3', '-30.00', 'In review'],
        ])
        ->and($rows(['choice' => 'differing'])->pluck('item_code')->all())->toBe(['ITM-BOLT'])
        ->and($report->summary(ReportInput::resolve($report, [], $this->accounts), $this->accounts))->toMatchArray(['Lines counted' => '2', 'With a difference' => '1', 'Lines that matched' => '50.0 %', 'Short (estimate, ₹)' => '30.00']);
});
