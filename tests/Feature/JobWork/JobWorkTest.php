<?php

use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Inventory\Exceptions\StockException;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\StockService;
use App\Modules\JobWork\Http\Livewire\JobWorkForm;
use App\Modules\JobWork\Http\Livewire\JobWorkList;
use App\Modules\JobWork\Http\Livewire\JobWorkShow;
use App\Modules\JobWork\Models\JobWorkEntry;
use App\Modules\JobWork\Models\JobWorkEntryLine;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkFigures;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\NavigationMenu;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * Job work (sub-contracting). Hand-calculated, today 12 Oct 2026, tolerance 5 %:
 *  Order: plate 1,000 black bolts with 10 kg of zinc into 1,000 plated bolts, ₹0.50 a bolt. Per plated bolt: 1 black bolt and 0.01 kg zinc.
 *  Stock: 1,200 black bolts at ₹4 and 20 kg zinc at ₹80. Sending 1,000 bolts and 10 kg zinc takes ₹4,000 + ₹800 = ₹4,800 out of stock.
 *  Receipt 1: 600 good and 20 rejected = 620 made, using 620 bolts (₹2,480) and 6.2 kg zinc (₹496): ₹2,976 of material + ₹300 job charge = ₹3,276 → ₹5.46 a plated bolt.
 *    Left with the job worker: 380 bolts (₹1,520) and 3.8 kg zinc (₹304) = ₹1,824.
 *  Receipt 2: 370 good (990 made in all), 5 bolts back unused, 0.1 kg zinc lost: 370 bolts (₹1,480) + 3.7 kg zinc (₹296) + ₹185 = ₹1,961 → ₹5.30 a bolt.
 *    Left: 5 bolts (₹20); zinc fully accounted. Completing writes the 5 bolts off.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();

    $this->acme = makeCompany('ACME');
    $this->globex = makeCompany('GLOBEX');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->pm = makeUser(['Production Manager'], [$this->acme]);
    $this->store = makeUser(['Inventory User'], [$this->acme]);
    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->accounts = makeUser(['Accounts User'], [$this->acme]);
    $this->mumStore = makeUser(['Inventory User'], [$this->acme], [$this->mum]);   // Mumbai only
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);
    $this->outsider = makeUser(['Production Manager'], [$this->globex]);

    $make = fn (string $name, string $unit = 'NOS', array $inv = []) => makeItem($this->acme, $this->purchase, ['item' => ['name' => $name, 'base_unit_id' => (string) unitId($this->acme, $unit)], 'uoms' => [], 'inventory' => $inv], 'approved');
    $this->black = $make('Hex bolt (black)');
    $this->zinc = $make('Zinc', 'KG');
    $this->plated = $make('Hex bolt (zinc plated)');
    $this->resin = $make('Resin', 'KG', ['tracking' => 'batch']);
    $this->platedBatch = $make('Plated tablet', 'NOS', ['tracking' => 'batch', 'has_expiry' => true]);

    $this->platers = makeLedger($this->acme, $this->purchase, 'supplier', ['ledger' => ['name' => 'Precision Platers', 'lead_time_days' => '5']], true, $this->accounts);
    $this->customer = makeLedger($this->acme, $this->accounts, 'customer', [], true);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->stockIn = fn ($item, string $qty, string $cost, $batch = null, int $line = 1) => ($this->do)(fn () => app(StockService::class)->receive($item, $this->ahd->id, $qty, $cost, $batch, 'test', random_int(1, 999999), $line));
    $this->onHand = fn ($item) => (string) DB::table('stock_balances')->where('item_id', $item->id)->where('location_id', $this->ahd->id)->sum('quantity');
    $this->valueOf = fn ($item) => (string) DB::table('stock_balances')->where('item_id', $item->id)->where('location_id', $this->ahd->id)->sum('value');

    $this->input = fn (array $over = [], ?array $lines = null) => [
        'location_id' => (string) $this->ahd->id, 'supplier_ledger_id' => (string) $this->platers->id, 'process' => 'Zinc plating', 'output_item_id' => (string) $this->plated->id,
        'expected_quantity' => '1000', 'rate' => '0.50', 'order_date' => '2026-10-12', 'expected_date' => '', 'remarks' => '',
        'lines' => $lines ?? [['item_id' => (string) $this->black->id, 'planned_quantity' => '1000'], ['item_id' => (string) $this->zinc->id, 'planned_quantity' => '10']],
        ...$over,
    ];
    $this->make = fn (array $over = [], ?array $lines = null, $by = null) => ($this->do)(function () use ($over, $lines, $by) {
        ($this->as)($by ?? $this->pm);

        return app(JobWorkService::class)->create(($this->input)($over, $lines), $by ?? $this->pm);
    });
    $this->lineOf = fn (JobWorkOrder $o, $item) => $o->lines()->where('item_id', $item->id)->firstOrFail();
    $this->send = fn (JobWorkOrder $o, array $lines, string $key = 'send-key-0001', $by = null) => ($this->do)(function () use ($o, $lines, $key, $by) {
        ($this->as)($by ?? $this->store);

        return app(JobWorkService::class)->dispatch($o->fresh(), $lines, $key, $by ?? $this->store);
    });
    $this->receive = fn (JobWorkOrder $o, array $input, string $key = 'recv-key-0001', $by = null) => ($this->do)(function () use ($o, $input, $key, $by) {
        ($this->as)($by ?? $this->store);

        return app(JobWorkService::class)->receive($o->fresh(), $input, $key, $by ?? $this->store);
    });
    $this->figures = fn (JobWorkOrder $o, $today = null) => ($this->do)(fn () => app(JobWorkFigures::class)->forOrder($o->fresh(), $today));
    $this->sentOrder = function () {
        ($this->stockIn)($this->black, '1200', '4');
        ($this->stockIn)($this->zinc, '20', '80', null, 2);
        $order = ($this->make)();
        ($this->send)($order, [($this->lineOf)($order, $this->black)->id => ['quantity' => '1000'], ($this->lineOf)($order, $this->zinc)->id => ['quantity' => '10']]);

        return $order->fresh();
    };
});

afterEach(fn () => Carbon::setTestNow());

// ---- making an order --------------------------------------------------------------------------------------------------------------------

it('makes a numbered order with how much of each input one processed unit takes', function () {
    $order = ($this->make)();

    expect($order->order_number)->toBe('JW/AHD/26-27/00001')->and($order->state)->toBe('draft')->and($order->supplier_name)->toBe('Precision Platers')
        ->and($order->output_item_name)->toBe('Hex bolt (zinc plated)')->and((string) $order->expected_quantity)->toBe('1000.000')->and((string) $order->rate)->toBe('0.5000')
        ->and($order->expected_date->toDateString())->toBe('2026-10-17')   // five days' lead time
        ->and((string) ($this->lineOf)($order, $this->black)->per_output)->toBe('1.000000')
        ->and((string) ($this->lineOf)($order, $this->zinc)->per_output)->toBe('0.010000');
});

it('refuses an order that is not sensible', function () {
    $try = fn (array $over = [], ?array $lines = null) => fn () => ($this->make)($over, $lines);
    $draft = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Not approved yet']]);

    expect($try(['supplier_ledger_id' => (string) $this->customer->id]))->toThrow(ValidationException::class)        // a customer is not a job worker
        ->and($try(['output_item_id' => (string) $draft->id]))->toThrow(ValidationException::class)                  // an item that is not approved
        ->and($try(['expected_quantity' => '0']))->toThrow(ValidationException::class)
        ->and($try(['process' => 'x']))->toThrow(ValidationException::class)
        ->and($try(['rate' => '-1']))->toThrow(ValidationException::class)
        ->and($try(['order_date' => '2026-10-13']))->toThrow(ValidationException::class)                             // tomorrow
        ->and($try(['expected_date' => '2026-10-01']))->toThrow(ValidationException::class)                          // before the order
        ->and($try(['location_id' => '999999']))->toThrow(ValidationException::class)
        ->and($try([], []))->toThrow(ValidationException::class)                                                     // nothing to send
        ->and($try([], [['item_id' => (string) $this->black->id, 'planned_quantity' => '5'], ['item_id' => (string) $this->black->id, 'planned_quantity' => '6']]))->toThrow(ValidationException::class)
        ->and(JobWorkOrder::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0);
});

it('lets a draft be changed, and nothing else', function () {
    $order = ($this->make)();
    $changed = ($this->do)(fn () => app(JobWorkService::class)->update($order, ($this->input)(['expected_quantity' => '500'], [['item_id' => (string) $this->black->id, 'planned_quantity' => '500']]), $this->pm));

    expect($changed->lines()->count())->toBe(1)->and((string) $changed->expected_quantity)->toBe('500.000')->and($changed->order_number)->toBe($order->order_number);

    // the same line saved again keeps working (the replaced line freed its keys)
    ($this->do)(fn () => app(JobWorkService::class)->update($changed, ($this->input)(['expected_quantity' => '500'], [['item_id' => (string) $this->black->id, 'planned_quantity' => '400']]), $this->pm));

    ($this->stockIn)($this->black, '500', '4');
    ($this->send)($changed, [($this->lineOf)($changed, $this->black)->id => ['quantity' => '100']]);

    expect(fn () => ($this->do)(fn () => app(JobWorkService::class)->update($changed->fresh(), ($this->input)(), $this->pm)))->toThrow(FieldRuleException::class);
});

// ---- sending -------------------------------------------------------------------------------------------------------------------------------

it('sends material out of stock on a numbered challan and moves the order to the job worker', function () {
    $order = ($this->sentOrder)();
    $f = ($this->figures)($order);
    $dispatch = JobWorkEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('kind', 'dispatch')->sole();

    expect($order->state)->toBe('sent')->and($order->sent_at)->not->toBeNull()
        ->and($dispatch->challan_no)->toBe('JW/AHD/26-27/00001-1')
        ->and(($this->onHand)($this->black))->toBe('200.000')->and(($this->onHand)($this->zinc))->toBe('10.000')
        ->and($f['with_worker_value'])->toBe('4800.00')->and($f['first_sent_at'])->toBe('2026-10-12')->and($f['due_back_by'])->toBe('2027-10-12')->and($f['overdue'])->toBeFalse()
        ->and(collect($f['lines'])->firstWhere('item_id', $this->black->id))->toMatchArray(['sent' => '1000.000', 'sent_value' => '4000.00', 'average_cost' => '4.0000', 'with_worker' => '1000.000', 'may_send' => '50.000'])
        ->and(collect($f['lines'])->firstWhere('item_id', $this->zinc->id))->toMatchArray(['sent' => '10.000', 'sent_value' => '800.00', 'may_send' => '0.500']);
});

it('sends up to the plan plus the tolerance, and once for a double click', function () {
    ($this->stockIn)($this->black, '2000', '4');
    ($this->stockIn)($this->zinc, '20', '80', null, 2);
    $order = ($this->make)();
    $black = ($this->lineOf)($order, $this->black)->id;

    expect(fn () => ($this->send)($order, [$black => ['quantity' => '1051']]))->toThrow(ValidationException::class);   // 1,000 + 5 % = 1,050

    $first = ($this->send)($order, [$black => ['quantity' => '600']], 'same-key-0001');
    $again = ($this->send)($order, [$black => ['quantity' => '600']], 'same-key-0001');                                   // retried: the same entry, no second movement

    expect($again->id)->toBe($first->id)->and(JobWorkEntry::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(1)->and(($this->onHand)($this->black))->toBe('1400.000')
        ->and(fn () => ($this->send)($order, [$black => ['quantity' => '451']], 'next-key-0002'))->toThrow(ValidationException::class)   // 600 + 451 > 1,050
        ->and(fn () => ($this->send)($order, [], 'next-key-0003'))->toThrow(ValidationException::class)                                  // nothing to send
        ->and(fn () => ($this->send)($order, [$black => ['quantity' => 'a lot']], 'next-key-0004'))->toThrow(ValidationException::class);

    expect(($this->send)($order, [$black => ['quantity' => '450']], 'next-key-0005')->challan_no)->toBe('JW/AHD/26-27/00001-2');
});

it('refuses to send more than is on hand, and leaves nothing half done', function () {
    ($this->stockIn)($this->black, '100', '4');
    ($this->stockIn)($this->zinc, '20', '80', null, 2);
    $order = ($this->make)();

    expect(fn () => ($this->send)($order, [($this->lineOf)($order, $this->zinc)->id => ['quantity' => '10'], ($this->lineOf)($order, $this->black)->id => ['quantity' => '500']]))->toThrow(StockException::class)
        ->and(JobWorkEntry::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0)
        ->and(($this->onHand)($this->zinc))->toBe('20.000')->and($order->fresh()->state)->toBe('draft');
});

it('needs the batch of an item tracked by batch, and returns it only into a batch it was sent from', function () {
    $batch = ($this->do)(function () {
        $b = new Batch;
        $b->forceFill(['company_id' => $this->acme->id, 'item_id' => $this->resin->id, 'batch_no' => 'R-1', 'status' => 'active'])->save();

        return $b;
    });
    $other = ($this->do)(function () {
        $b = new Batch;
        $b->forceFill(['company_id' => $this->acme->id, 'item_id' => $this->resin->id, 'batch_no' => 'R-2', 'status' => 'active'])->save();

        return $b;
    });
    ($this->stockIn)($this->resin, '50', '30', $batch);
    ($this->stockIn)($this->resin, '50', '30', $other, 2);
    $order = ($this->make)([], [['item_id' => (string) $this->resin->id, 'planned_quantity' => '40']]);
    $line = ($this->lineOf)($order, $this->resin)->id;

    expect(fn () => ($this->send)($order, [$line => ['quantity' => '40']]))->toThrow(ValidationException::class);

    ($this->send)($order, [$line => ['quantity' => '40', 'batch_id' => (string) $batch->id]]);

    expect(fn () => ($this->receive)($order, ['returned' => [$line => ['quantity' => '5', 'batch_id' => (string) $other->id]]]))->toThrow(ValidationException::class);

    ($this->receive)($order, ['returned' => [$line => ['quantity' => '5', 'batch_id' => (string) $batch->id]]]);

    expect((string) DB::table('stock_balances')->where('batch_id', $batch->id)->value('quantity'))->toBe('15.000');   // 50 − 40 + 5
});

// ---- receiving -----------------------------------------------------------------------------------------------------------------------------

it('receives processed goods at the material they used plus the job charge', function () {
    $order = ($this->sentOrder)();
    $entry = ($this->receive)($order, ['good_quantity' => '600', 'rejected_quantity' => '20', 'reject_reason' => 'Patchy plating', 'document_no' => 'PP/77']);
    $f = ($this->figures)($order);

    expect((string) $entry->unit_cost)->toBe('5.4600')->and((string) $entry->charge_amount)->toBe('300.00')->and($entry->document_no)->toBe('PP/77')
        ->and(($this->onHand)($this->plated))->toBe('600.000')->and(($this->valueOf)($this->plated))->toBe('3276.00')
        ->and($f)->toMatchArray(['good' => '600.000', 'rejected' => '20.000', 'still_expected' => '380.000', 'may_receive' => '430.000', 'charges' => '300.00', 'with_worker_value' => '1824.00', 'accounted' => false])
        ->and(collect($f['lines'])->firstWhere('item_id', $this->black->id))->toMatchArray(['consumed' => '620.000', 'consumed_value' => '2480.00', 'with_worker' => '380.000', 'with_worker_value' => '1520.00'])
        ->and(collect($f['lines'])->firstWhere('item_id', $this->zinc->id))->toMatchArray(['consumed' => '6.200', 'with_worker' => '3.800', 'with_worker_value' => '304.00']);
});

it('takes back unused material at its cost and writes off what was lost', function () {
    $order = ($this->sentOrder)();
    ($this->receive)($order, ['good_quantity' => '600', 'rejected_quantity' => '20', 'reject_reason' => 'Patchy plating']);
    $black = ($this->lineOf)($order, $this->black)->id;
    $zinc = ($this->lineOf)($order, $this->zinc)->id;

    $second = ($this->receive)($order, ['good_quantity' => '370', 'returned' => [$black => ['quantity' => '5']], 'wasted' => [$zinc => '0.1']], 'recv-key-0002');
    $f = ($this->figures)($order);

    expect((string) $second->unit_cost)->toBe('5.3000')->and((string) $second->charge_amount)->toBe('185.00')
        ->and(($this->onHand)($this->black))->toBe('205.000')                                       // 1,200 − 1,000 + 5
        ->and(($this->valueOf)($this->plated))->toBe('5237.00')                                     // 3,276 + 1,961
        ->and(collect($f['lines'])->firstWhere('item_id', $this->black->id))->toMatchArray(['returned' => '5.000', 'returned_value' => '20.00', 'consumed' => '990.000', 'with_worker' => '5.000'])
        ->and(collect($f['lines'])->firstWhere('item_id', $this->zinc->id))->toMatchArray(['wasted' => '0.100', 'wasted_value' => '8.00', 'consumed' => '9.900', 'with_worker' => '0.000'])
        ->and($f['with_worker_value'])->toBe('20.00');
});

it('refuses a receipt that does not add up', function () {
    $order = ($this->sentOrder)();
    $black = ($this->lineOf)($order, $this->black)->id;
    $try = fn (array $input, string $key) => fn () => ($this->receive)($order, $input, $key);

    expect($try(['good_quantity' => '1051'], 'bad-key-0001'))->toThrow(ValidationException::class)                       // more than the material can make (1,000 + 5 %)
        ->and($try(['rejected_quantity' => '5'], 'bad-key-0002'))->toThrow(ValidationException::class)                     // a reject needs a reason
        ->and($try([], 'bad-key-0003'))->toThrow(ValidationException::class)                                               // nothing came back
        ->and($try(['good_quantity' => '995', 'returned' => [$black => ['quantity' => '6']]], 'bad-key-0004'))->toThrow(ValidationException::class)   // only 5 left after 995 used
        ->and($try(['good_quantity' => 'x'], 'bad-key-0005'))->toThrow(ValidationException::class)
        ->and($try(['good_quantity' => '1'], 'bad'))->toThrow(ValidationException::class)                                  // a stale form
        ->and(JobWorkEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('kind', 'receipt')->count())->toBe(0);

    $draft = ($this->make)();
    expect(fn () => ($this->receive)($draft, ['good_quantity' => '1']))->toThrow(FieldRuleException::class);              // nothing has been sent on it
});

it('receives a batch-tracked processed item into its batch', function () {
    ($this->stockIn)($this->black, '100', '4');
    $order = ($this->make)(['output_item_id' => (string) $this->platedBatch->id, 'expected_quantity' => '100'], [['item_id' => (string) $this->black->id, 'planned_quantity' => '100']]);
    ($this->send)($order, [($this->lineOf)($order, $this->black)->id => ['quantity' => '100']]);

    expect(fn () => ($this->receive)($order, ['good_quantity' => '50'], 'need-batch-01'))->toThrow(ValidationException::class);

    $entry = ($this->receive)($order, ['good_quantity' => '50', 'batch_no' => 'pt-7', 'expiry_date' => '2027-12-31'], 'with-batch-01');

    expect($entry->batch->batch_no)->toBe('PT-7')->and($entry->batch->expiry_date->toDateString())->toBe('2027-12-31');
});

// ---- finishing ----------------------------------------------------------------------------------------------------------------------------------

it('completes only when everything sent is accounted for, or writes the rest off with a reason', function () {
    $order = ($this->sentOrder)();
    ($this->receive)($order, ['good_quantity' => '600', 'rejected_quantity' => '20', 'reject_reason' => 'Patchy plating']);
    ($this->receive)($order, ['good_quantity' => '370', 'returned' => [($this->lineOf)($order, $this->black)->id => ['quantity' => '5']], 'wasted' => [($this->lineOf)($order, $this->zinc)->id => '0.1']], 'recv-key-0002');

    $complete = fn (string $note, bool $writeOff) => ($this->do)(fn () => app(JobWorkService::class)->complete($order->fresh(), $note, $writeOff, $this->pm));

    expect(fn () => $complete('', false))->toThrow(FieldRuleException::class, '5 of Hex bolt (black)')     // 5 bolts are still out
        ->and(fn () => $complete('', true))->toThrow(ValidationException::class);                           // a write-off needs a reason

    $done = $complete('The job worker lost five bolts in the tank', true);
    $f = ($this->figures)($done);

    expect($done->state)->toBe('completed')->and($f['accounted'])->toBeTrue()->and($f['with_worker_value'])->toBe('0.00')
        ->and(collect($f['lines'])->firstWhere('item_id', $this->black->id))->toMatchArray(['wasted' => '5.000', 'wasted_value' => '20.00'])
        ->and(fn () => ($this->receive)($done, ['good_quantity' => '1'], 'late-key-0001'))->toThrow(FieldRuleException::class)
        ->and(fn () => $done->forceFill(['process' => 'x'])->save())->toThrow(LogicException::class);
});

it('cancels only an order on which nothing was sent', function () {
    $draft = ($this->make)();
    $cancel = fn (JobWorkOrder $o, string $reason = 'Customer cancelled the batch') => ($this->do)(fn () => app(JobWorkService::class)->cancel($o->fresh(), $reason, $this->pm));

    expect(fn () => $cancel($draft, ''))->toThrow(ValidationException::class);
    expect($cancel($draft)->state)->toBe('cancelled');

    $sent = ($this->sentOrder)();
    expect(fn () => $cancel($sent))->toThrow(FieldRuleException::class);
});

it('keeps entries as evidence that never change', function () {
    $order = ($this->sentOrder)();
    $entry = JobWorkEntry::withoutGlobalScopes(Tenancy::SCOPES)->firstOrFail();
    $line = JobWorkEntryLine::withoutGlobalScopes(Tenancy::SCOPES)->firstOrFail();

    expect(fn () => $entry->forceFill(['challan_no' => 'X'])->save())->toThrow(LogicException::class)
        ->and(fn () => $entry->delete())->toThrow(LogicException::class)
        ->and(fn () => $line->forceFill(['quantity' => '1'])->save())->toThrow(LogicException::class)
        ->and(fn () => $order->delete())->toThrow(LogicException::class);
});

it('says when material has been away longer than the company allows', function () {
    $order = ($this->sentOrder)();

    $later = ($this->figures)($order, Carbon::parse('2027-10-20'));

    expect($later['overdue'])->toBeTrue()->and($later['days_out'])->toBe(373);
});

// ---- who may do what ------------------------------------------------------------------------------------------------------------------------------

it('lets planners make orders and the stores move the stock, and keeps others out', function () {
    $order = ($this->make)();

    expect($this->pm->can('create', JobWorkOrder::class))->toBeTrue()->and($this->purchase->can('create', JobWorkOrder::class))->toBeTrue()
        ->and($this->store->can('moveStock', $order))->toBeTrue()->and($this->purchase->can('moveStock', $order))->toBeFalse()
        ->and($this->accounts->can('view', $order))->toBeTrue()->and($this->accounts->can('create', JobWorkOrder::class))->toBeFalse()
        ->and($this->bde->can('viewAny', JobWorkOrder::class))->toBeFalse()
        ->and($this->mumStore->can('view', $order))->toBeFalse()                     // an Ahmedabad order, a Mumbai person
        ->and($this->outsider->can('view', $order))->toBeFalse();

    Livewire::actingAs($this->bde)->test(JobWorkList::class)->assertForbidden();
    Livewire::actingAs($this->mumStore)->test(JobWorkShow::class, ['order' => $order])->assertForbidden();
});

// ---- the screens --------------------------------------------------------------------------------------------------------------------------------------

it('makes an order from the form, sends and receives from its page, and completes it', function () {
    ($this->stockIn)($this->black, '1200', '4');
    ($this->stockIn)($this->zinc, '20', '80', null, 2);

    Livewire::actingAs($this->pm)->test(JobWorkForm::class)->assertOk()
        ->set('form.location_id', (string) $this->ahd->id)->set('form.supplier_ledger_id', (string) $this->platers->id)->set('form.process', 'Zinc plating')
        ->set('form.output_item_id', (string) $this->plated->id)->set('form.expected_quantity', '1000')->set('form.rate', '0.5')
        ->set('lines.0.item_id', (string) $this->black->id)->set('lines.0.planned_quantity', '1000')
        ->call('addLine')->set('lines.1.item_id', (string) $this->zinc->id)->set('lines.1.planned_quantity', '10')
        ->call('save')->assertHasNoErrors()->assertRedirect();

    $order = JobWorkOrder::withoutGlobalScopes(Tenancy::SCOPES)->sole();
    $black = ($this->lineOf)($order, $this->black)->id;
    $zinc = ($this->lineOf)($order, $this->zinc)->id;

    Livewire::actingAs($this->store)->test(JobWorkShow::class, ['order' => $order])->assertOk()->assertSee('Send material')->assertDontSee('Receive from the job worker')
        ->set("sendLines.$black.quantity", '1000')->set("sendLines.$zinc.quantity", '10')->call('sendMaterial')->assertHasNoErrors()
        ->assertSee('Challan JW/AHD/26-27/00001-1')->assertSee('Receive from the job worker')->assertSee('4,800.00')
        ->set('goodQuantity', '600')->set('rejectedQuantity', '20')->set('rejectReason', 'Patchy plating')->call('receiveGoods')->assertHasNoErrors()->assertSee('5.46')
        ->set('goodQuantity', '2000')->call('receiveGoods')->assertHasErrors(['good_quantity']);

    Livewire::actingAs($this->store)->test(JobWorkShow::class, ['order' => $order->fresh()])
        ->call('openDialog', 'complete')->assertSee('Some material is still with the job worker')
        ->call('finishOrder')->assertSee('still with the job worker')
        ->set('writeOff', true)->set('note', 'Rest written off by agreement')->call('finishOrder')->assertHasNoErrors();

    expect($order->fresh()->state)->toBe('completed');
    Livewire::actingAs($this->accounts)->test(JobWorkList::class)->assertOk()->assertSee($order->order_number)->assertSee('Completed');
});

it('prints the delivery challan as a PDF for those who may see the order', function () {
    $order = ($this->sentOrder)();
    $dispatch = JobWorkEntry::withoutGlobalScopes(Tenancy::SCOPES)->where('kind', 'dispatch')->sole();

    $pdf = $this->actingAs($this->store)->get(route('job-work.challan', $dispatch->id));
    $pdf->assertOk();

    expect($pdf->headers->get('content-type'))->toContain('application/pdf')->and(substr((string) $pdf->getContent(), 0, 4))->toBe('%PDF')
        ->and($pdf->headers->get('content-disposition'))->toContain('jw-ahd-26-27-00001-1.pdf');

    $this->actingAs($this->bde)->get(route('job-work.challan', $dispatch->id))->assertForbidden();
    $this->actingAs($this->mumStore)->get(route('job-work.challan', $dispatch->id))->assertNotFound();   // a branch they do not work in: not found, not "forbidden"
});

// ---- reports and the menu -----------------------------------------------------------------------------------------------------------------------------

it('lists orders and the material away, with its age and due date', function () {
    $order = ($this->sentOrder)();
    ($this->receive)($order, ['good_quantity' => '600', 'rejected_quantity' => '20', 'reject_reason' => 'Patchy plating']);

    $rows = fn (string $key, array $raw = []) => ($this->do)(function () use ($key, $raw) {
        ($this->as)($this->accounts);
        $report = app(ReportCatalog::class)->find($key);

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, $raw, $this->accounts), $this->accounts), false));
    });

    $register = $rows('job-work-register', ['from' => '2026-10-01', 'to' => '2026-10-31']);
    $away = $rows('material-at-job-workers');

    expect($register)->toHaveCount(1)->and($register[0])->toMatchArray(['order_number' => 'JW/AHD/26-27/00001', 'good' => '600', 'rejected' => '20', 'charges' => '300.00', 'with_worker_value' => '1824.00', 'state_label' => 'With the job worker'])
        ->and($away)->toHaveCount(2)
        ->and($away->firstWhere('item_name', 'Hex bolt (black)'))->toMatchArray(['supplier_name' => 'Precision Platers', 'quantity' => '380', 'value' => '1520.00', 'first_sent_at' => '2026-10-12', 'band' => 'Up to 90 days', 'due_back_by' => '2027-10-12', 'overdue' => ''])
        ->and(app(ReportCatalog::class)->find('material-at-job-workers')->canRun($this->bde))->toBeFalse();

    $menu = fn ($user) => collect(app(NavigationMenu::class)->for($user))->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->all();
    expect($menu($this->store))->toContain('Job work')->and($menu($this->bde))->not->toContain('Job work');
});
