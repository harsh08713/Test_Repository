<?php

use App\Modules\Inventory\Http\Livewire\StockLabels;
use App\Modules\Inventory\Http\Livewire\StockScan;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Services\CodeResolver;
use App\Modules\Inventory\Services\LabelCodes;
use App\Modules\Inventory\Services\StockService;
use App\Modules\Shared\Services\NavigationMenu;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Labels and scanning. A label carries one payload: an item's code, or CODE|BATCH for a batch. The barcode is Code 128 when the text is plain printable ASCII (what a keyboard scanner types);
 * the QR code is always printed. A scan reads the payload back, by code or by an alias, and shows what is on hand at the person's branches only.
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

    $this->store = makeUser(['Inventory User'], [$this->acme], [$this->ahd]);   // Ahmedabad only
    $this->admin = makeUser(['Company Admin'], [$this->acme]);
    $this->purchase = makeUser(['Purchase User'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme]);   // may see items, not stock
    $this->capa = makeUser(['CAPA Owner'], [$this->acme]);              // may see neither

    $this->bolt = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'MS Hex Bolt M10'], 'inventory' => ['code' => 'ITM-BOLT'], 'aliases' => [['id' => '', 'alias' => '8901234567890']]], 'approved');
    $this->drug = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Paracetamol 500'], 'uoms' => [], 'inventory' => ['code' => 'ITM-PCM', 'tracking' => 'batch', 'has_expiry' => true]], 'approved');
    $this->noCode = makeItem($this->acme, $this->purchase, ['item' => ['name' => 'Washer (no code yet)']]);   // still on the Purchase stage: no code
    $this->foreign = makeItem($this->globex, makeUser(['Purchase User'], [$this->globex]), ['item' => ['name' => 'Foreign bolt'], 'inventory' => ['code' => 'ITM-FOREIGN']], 'approved');

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $this->batch = fn (string $no, ?string $expiry, string $status = 'active') => ($this->do)(function () use ($no, $expiry, $status) {
        $b = new Batch;
        $b->forceFill(['company_id' => $this->acme->id, 'item_id' => $this->drug->id, 'batch_no' => $no, 'expiry_date' => $expiry, 'status' => $status])->save();

        return $b;
    });
    $this->receive = fn ($item, $location, string $qty, ?Batch $batch = null, int $line = 1) => ($this->do)(fn () => app(StockService::class)->receive($item, $location->id, $qty, '10', $batch, 'test', random_int(1, 999999), $line));
    $this->resolve = fn (string $scanned, $user = null) => ($this->do)(function () use ($scanned, $user) {
        ($this->as)($user ?? $this->admin);

        return app(CodeResolver::class)->resolve($scanned);
    });
});

afterEach(fn () => Carbon::setTestNow());

// ---- the codes ----------------------------------------------------------------------------------------------------------------------

it('makes a Code 128 barcode and a QR code as pictures that cannot run a script', function () {
    $codes = app(LabelCodes::class);
    $barcode = $codes->barcodeUri('ITM-BOLT');
    $qr = $codes->qrUri('ITM-BOLT|B-17');

    expect($barcode)->toStartWith('data:image/svg+xml;base64,')->and($qr)->toStartWith('data:image/svg+xml;base64,');

    $bars = base64_decode(substr($barcode, strlen('data:image/svg+xml;base64,')));
    $square = base64_decode(substr($qr, strlen('data:image/svg+xml;base64,')));

    expect($bars)->toContain('<svg')->toContain('<desc>ITM-BOLT</desc>')->and(substr_count($bars, '<rect'))->toBeGreaterThan(20)
        ->and($bars)->not->toContain('<script')
        ->and($square)->toContain('<svg')->not->toContain('<script');
});

it('prints a barcode only for plain printable text, and always a QR code', function () {
    $codes = app(LabelCodes::class);

    expect($codes->barcodeable('ITM-BOLT|B-17'))->toBeTrue()->and($codes->barcodeable(''))->toBeFalse()->and($codes->barcodeable('Café'))->toBeFalse()
        ->and($codes->barcodeable(str_repeat('A', 61)))->toBeFalse()->and($codes->barcodeable("line\nbreak"))->toBeFalse()
        ->and($codes->barcodeUri('Café'))->toBeNull()->and($codes->qrUri('Café'))->toStartWith('data:image/svg+xml');
});

it('reads an item’s code, and a batch as CODE|BATCH, and leaves out what has no code', function () {
    $batch = ($this->batch)('B-17', '2027-03-31');
    $codes = app(LabelCodes::class);

    $items = ($this->do)(fn () => $codes->forItems(collect([$this->bolt->load('baseUnit'), $this->noCode])));
    $batches = ($this->do)(fn () => $codes->forBatches(collect([$batch->load('item')])));

    expect($items['labels'])->toHaveCount(1)->and($items['labels'][0])->toMatchArray(['title' => 'MS Hex Bolt M10', 'code' => 'ITM-BOLT', 'payload' => 'ITM-BOLT', 'detail' => 'Unit: NOS'])
        ->and($items['labels'][0]['barcode'])->not->toBeNull()->and($items['skipped'])->toBe(['Washer (no code yet)'])
        ->and($batches['labels'][0])->toMatchArray(['title' => 'Paracetamol 500', 'code' => 'ITM-PCM|B-17', 'detail' => 'Batch B-17 · Exp 31-03-2027']);
});

// ---- reading a scan back --------------------------------------------------------------------------------------------------------------

it('finds an item by its code however the scanner wrote it, or by an alias', function () {
    foreach (['ITM-BOLT', "ITM-BOLT\r\n", '  itm-bolt  ', "ITM-BOLT\t", '8901234567890'] as $typed) {
        expect(($this->resolve)($typed)['item']->id)->toBe($this->bolt->id);
    }

    expect(($this->resolve)('NOPE-1'))->toBeNull()->and(($this->resolve)(''))->toBeNull()->and(($this->resolve)("\r\n"))->toBeNull()
        ->and(($this->resolve)('ITM-FOREIGN'))->toBeNull();   // another company's item is simply not found
});

it('finds a batch as CODE|BATCH, and says so when the batch is not known', function () {
    ($this->batch)('B-17', '2027-03-31');

    $found = ($this->resolve)('ITM-PCM|B-17');
    $missing = ($this->resolve)('ITM-PCM|B-99');

    expect($found['item']->id)->toBe($this->drug->id)->and($found['batch']->batch_no)->toBe('B-17')->and($found['note'])->toBeNull()
        ->and($missing['item']->id)->toBe($this->drug->id)->and($missing['batch'])->toBeNull()->and($missing['note'])->toBe('Batch B-99 is not known for this item.');
});

it('cuts a very long scan short rather than looking it up', function () {
    $resolver = app(CodeResolver::class);

    expect(mb_strlen($resolver->clean(str_repeat('A', 500))))->toBe(CodeResolver::MAX_LENGTH)->and($resolver->clean("A\x00B\x1FC"))->toBe('ABC');
});

it('shows only the stock at the branches the person works in', function () {
    ($this->receive)($this->bolt, $this->ahd, '40');
    ($this->receive)($this->bolt, $this->mum, '25', null, 2);

    $mine = ($this->do)(function () {
        ($this->as)($this->store);

        return app(CodeResolver::class)->stock($this->bolt)->map(fn ($r) => [$r->location->name, (string) $r->quantity])->all();
    });
    $all = ($this->do)(function () {
        ($this->as)($this->admin);

        return app(CodeResolver::class)->stock($this->bolt)->map(fn ($r) => [$r->location->name, (string) $r->quantity])->all();
    });

    expect($mine)->toBe([['AHD Branch', '40.000']])->and($all)->toBe([['AHD Branch', '40.000'], ['MUM Branch', '25.000']]);
});

// ---- the scan page ------------------------------------------------------------------------------------------------------------------------

it('shows an item and what is on hand when a code is typed or scanned', function () {
    ($this->receive)($this->bolt, $this->ahd, '40');
    ($this->receive)($this->bolt, $this->mum, '25', null, 2);

    Livewire::actingAs($this->store)->test(StockScan::class)->assertOk()
        ->set('code', "ITM-BOLT\n")->call('lookup')->assertSet('code', 'ITM-BOLT')->assertSee('MS Hex Bolt M10')->assertSee('AHD Branch')->assertSee('40')->assertDontSee('MUM Branch')->assertSee('Print label')
        ->call('clear')->assertSet('code', '')->assertDontSee('MS Hex Bolt M10');
});

it('shows a batch with its expiry and status, and says plainly when nothing answers', function () {
    $batch = ($this->batch)('B-17', '2027-03-31', 'quarantine');
    ($this->receive)($this->drug, $this->ahd, '12', $batch);

    Livewire::actingAs($this->store)->test(StockScan::class)->set('code', 'ITM-PCM|B-17')->call('lookup')
        ->assertSee('B-17')->assertSee('31-03-2027')->assertSee('On hold')->assertSee('12');
    Livewire::actingAs($this->store)->test(StockScan::class)->set('code', 'ITM-PCM|B-99')->call('lookup')->assertSee('Batch B-99 is not known for this item.');
    Livewire::actingAs($this->store)->test(StockScan::class)->set('code', 'ZZZ')->call('lookup')->assertSee('Nothing answers to');
    Livewire::actingAs($this->store)->test(StockScan::class)->set('code', 'ITM-FOREIGN')->call('lookup')->assertSee('Nothing answers to')->assertDontSee('Foreign bolt');
});

it('keeps the scan page to people who may see stock', function () {
    Livewire::actingAs($this->bde)->test(StockScan::class)->assertForbidden();
    $this->actingAs($this->bde)->get('/inventory/scan')->assertForbidden();
});

// ---- printing labels ----------------------------------------------------------------------------------------------------------------------------

it('prints a sheet of labels the browser can print, one per copy, with a barcode and a QR code each', function () {
    $page = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id, 'copies' => 3]));

    $page->assertOk()->assertSee('Print 3 labels')->assertSee('MS Hex Bolt M10')->assertSee('ITM-BOLT')->assertSee('Unit: NOS');

    expect(substr_count($page->getContent(), 'class="bars"'))->toBe(3)->and(substr_count($page->getContent(), 'class="qr"'))->toBe(3)
        ->and($page->getContent())->toContain('size: A4');
});

it('prints one label per page for a roll printer', function () {
    $page = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id.','.$this->drug->id, 'layout' => 'small']));

    $page->assertOk()->assertSee('Print 2 labels')->assertSee('50 × 25 mm');
    expect($page->getContent())->toContain('size: 50mm 25mm')->and(substr_count($page->getContent(), 'class="page"'))->toBe(2);
});

it('prints a batch label that reads CODE|BATCH', function () {
    $batch = ($this->batch)('B-17', '2027-03-31');

    $page = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'batch', 'ids' => $batch->id]));

    $page->assertOk()->assertSee('ITM-PCM|B-17')->assertSee('Batch B-17')->assertSee('Exp 31-03-2027');
});

it('leaves out an item that has no code, and says so', function () {
    $page = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id.','.$this->noCode->id]));

    $page->assertOk()->assertSee('Print 1 label')->assertSee('Left out because there is no item code to print: Washer (no code yet)');

    $only = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->noCode->id]));
    $only->assertOk()->assertSee('Nothing to print.');
    $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->noCode->id, 'format' => 'pdf']))->assertStatus(422);
});

it('makes a PDF of the labels', function () {
    $response = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id, 'copies' => 2, 'format' => 'pdf']));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/pdf')->and(substr($response->getContent(), 0, 4))->toBe('%PDF')
        ->and($response->headers->get('content-disposition'))->toContain('labels-items-');
});

it('keeps every label on its own page or sheet position, never spilling onto extra pages', function () {
    // Found by rendering the PDF: a roll label once ran onto three pages (a cell taller than the page) and a sheet's QR codes were clipped. Pages are counted in the PDF itself.
    $pages = function (array $query): int {
        $response = $this->actingAs($this->store)->get(route('inventory.labels.print', [...$query, 'format' => 'pdf']));
        $response->assertOk();

        return (int) preg_match_all('/\/Type\s*\/Page(?!s)/', (string) $response->getContent());
    };

    expect($pages(['kind' => 'item', 'ids' => $this->bolt->id.','.$this->drug->id, 'layout' => 'small']))->toBe(2)         // one label per page
        ->and($pages(['kind' => 'item', 'ids' => $this->bolt->id, 'copies' => 24]))->toBe(1)                                 // a full sheet of 24 is one page
        ->and($pages(['kind' => 'item', 'ids' => $this->bolt->id, 'copies' => 25]))->toBe(2);                                // the 25th starts the next
});

it('caps a print and never prints another company’s records', function () {
    // one item with the most copies allowed: 50, within the cap of 200
    $page = $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id, 'copies' => 50]));
    expect(substr_count($page->getContent(), 'class="qr"'))->toBe(50);

    // another company's id, and an id that does not exist, are not found
    $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => (string) $this->foreign->id]))->assertNotFound();
    $this->actingAs($this->store)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => '999999']))->assertNotFound();
});

it('refuses a request that is not shaped like one, and people who may not see what is printed', function () {
    $user = $this->actingAs($this->store);

    foreach ([['kind' => 'rate', 'ids' => '1'], ['kind' => 'item', 'ids' => 'abc'], ['kind' => 'item', 'ids' => '1,'], ['kind' => 'item'], ['kind' => 'item', 'ids' => '1', 'copies' => '0'], ['kind' => 'item', 'ids' => '1', 'copies' => '51'],
        ['kind' => 'item', 'ids' => '1', 'layout' => 'huge'], ['kind' => 'item', 'ids' => '1', 'format' => 'docx']] as $query) {
        $user->getJson(route('inventory.labels.print', $query))->assertStatus(422);
    }

    // item labels need the right to see items; batch labels the right to see stock; someone with neither gets nothing
    $batch = ($this->batch)('B-17', '2027-03-31');
    $this->actingAs($this->bde)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id]))->assertOk();
    $this->actingAs($this->bde)->get(route('inventory.labels.print', ['kind' => 'batch', 'ids' => $batch->id]))->assertForbidden();
    $this->actingAs($this->capa)->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id]))->assertForbidden();
});

it('sends a guest to sign in rather than printing', function () {
    $this->get(route('inventory.labels.print', ['kind' => 'item', 'ids' => $this->bolt->id]))->assertRedirect();
    $this->get('/inventory/scan')->assertRedirect();
});

// ---- choosing what to print -------------------------------------------------------------------------------------------------------------------

it('lets a person tick items and builds the print and PDF links from the choice', function () {
    $screen = Livewire::actingAs($this->store)->test(StockLabels::class)->assertOk()->assertSee('MS Hex Bolt M10')->assertSee('Paracetamol 500')->assertSee('no code yet');

    $screen->assertDontSee('Print or preview')->set('selected', [(string) $this->bolt->id, (string) $this->drug->id])->set('copies', '2')->set('layout', 'small')
        ->assertSee('Print or preview 2 chosen')->assertSeeHtml('kind=item')->assertSeeHtml('layout=small')->assertSeeHtml('copies=2')->assertSeeHtml('format=pdf');

    $screen->set('search', 'bolt')->assertSee('MS Hex Bolt M10')->assertDontSee('Paracetamol 500');
});

it('lists only batches that have stock, and clears the choice when the kind changes', function () {
    $held = ($this->batch)('B-17', '2027-03-31');
    ($this->batch)('B-EMPTY', '2027-03-31');
    ($this->receive)($this->drug, $this->ahd, '12', $held);

    Livewire::actingAs($this->store)->test(StockLabels::class)->set('selected', [(string) $this->bolt->id])->set('kind', 'batch')
        ->assertSet('selected', [])->assertSee('B-17')->assertSee('ITM-PCM|B-17')->assertDontSee('B-EMPTY')->assertDontSee('Washer');
});

it('ignores ids that are not numbers, and trims a choice to the cap', function () {
    $many = array_map('strval', range(1, 300));

    $screen = Livewire::actingAs($this->store)->test(StockLabels::class)->set('selected', ['abc', '-5', '0', (string) $this->bolt->id, ['x']]);
    $screen->assertSee('Print or preview 1 chosen');

    Livewire::actingAs($this->store)->test(StockLabels::class)->set('selected', $many)->assertSee('Print or preview '.LabelCodes::MAX_LABELS.' chosen');
});

it('keeps the picker to people who may see items or stock, and puts both pages on the menu', function () {
    Livewire::actingAs($this->capa)->test(StockLabels::class)->assertForbidden();
    // a salesperson may see items, so may print their labels, but is offered no batches and no scan page
    Livewire::actingAs($this->bde)->test(StockLabels::class)->assertOk()->assertSet('kind', 'item')->assertDontSee('Batches with stock');

    $menu = fn ($user) => collect(app(NavigationMenu::class)->for($user))->flatMap(fn ($s) => collect($s['items'])->pluck('label'))->all();

    expect($menu($this->store))->toContain('Scan')->toContain('Labels')->and($menu($this->bde))->not->toContain('Scan')->not->toContain('Labels');
});
