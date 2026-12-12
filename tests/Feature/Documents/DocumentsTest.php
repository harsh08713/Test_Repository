<?php

use App\Models\User;
use App\Modules\CRM\Exceptions\FieldRuleException;
use App\Modules\Documents\Contracts\FileScanner;
use App\Modules\Documents\Http\Livewire\DocumentList;
use App\Modules\Documents\Http\Livewire\DocumentsPanel;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentVersion;
use App\Modules\Documents\Notifications\DocumentNotice;
use App\Modules\Documents\Services\DocumentService;
use App\Modules\Maintenance\Services\AssetService;
use App\Modules\Reports\Services\ReportCatalog;
use App\Modules\Reports\Support\ReportInput;
use App\Modules\Shared\Models\ActivityLog;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * D1: documents on records. Two assets — a press at Ahmedabad and a forklift at Mumbai — and two leads of two salespeople, one of them on the manager's team. Who sees a document is the
 * record's business: the Mumbai technician sees the forklift's manual and never the press's; a salesperson sees the documents of their own lead only; the team's manager sees both.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-10-12 09:30:00');
    Notification::fake();
    Storage::fake('local');

    $this->acme = makeCompany('ACME');
    $this->globex = makeCompany('GLOBEX');
    seedDefaults($this->acme);
    $this->ahd = makeLocation($this->acme, 'AHD');
    $this->mum = makeLocation($this->acme, 'MUM');

    $this->mm = makeUser(['Maintenance Manager'], [$this->acme]);
    $this->mumTech = makeUser(['Maintenance Technician'], [$this->acme], [$this->mum]);
    $this->manager = makeUser(['Sales Manager'], [$this->acme]);
    $this->bde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->otherBde = makeUser(['BDE / Field Salesperson'], [$this->acme], [$this->ahd]);
    $this->outsider = makeUser(['Maintenance Manager'], [$this->globex]);
    makeTeam($this->acme, $this->manager, [$this->bde]);

    $this->do = fn (callable $call) => inCompany($this->acme, $call);
    $this->as = function ($user) {
        $this->actingAs($user);
        app(TenantContext::class)->flush();

        return $user;
    };
    $asset = fn (string $code, string $name, $location) => ($this->do)(function () use ($code, $name, $location) {
        ($this->as)($this->mm);

        return app(AssetService::class)->create(['code' => $code, 'name' => $name, 'location_id' => (string) $location->id, 'category' => 'machine', 'make_model' => '', 'serial_no' => '',
            'installed_on' => '2020-03-01', 'criticality' => 'high', 'cost_center_id' => '', 'remarks' => ''], $this->mm);
    });
    $this->press = $asset('PRESS-01', 'Hydraulic press', $this->ahd);
    $this->forklift = $asset('FORK-02', 'Forklift', $this->mum);
    $this->lead = makeLead($this->acme, $this->bde, $this->ahd);
    $this->otherLead = makeLead($this->acme, $this->otherBde, $this->ahd);

    $this->pdf = fn (string $name = 'manual.pdf', int $kb = 120) => UploadedFile::fake()->create($name, $kb, 'application/pdf');
    $this->add = fn ($record, array $details = [], $by = null, $file = null) => ($this->do)(function () use ($record, $details, $by, $file) {
        ($this->as)($by ?? $this->mm);

        return app(DocumentService::class)->add($record, $file ?? ($this->pdf)(), $details + ['title' => 'Operator manual', 'category' => 'manual'], $by ?? $this->mm);
    });
    $this->service = fn (callable $call, $by = null) => ($this->do)(function () use ($call, $by) {
        ($this->as)($by ?? $this->mm);

        return $call(app(DocumentService::class), $by ?? $this->mm);
    });
});

afterEach(fn () => Carbon::setTestNow());

// ---- adding, versions, details, removing ----------------------------------------------------------------------------------------------------------------

it('keeps a document on the private disk, hands the same bytes back, and records who added it', function () {
    $doc = ($this->add)($this->press, ['valid_until' => '2027-03-31', 'note' => 'From the maker']);
    $version = DocumentVersion::withoutGlobalScopes(Tenancy::SCOPES)->sole();

    expect($doc->subject_type)->toBe('asset')->and($doc->subject_id)->toBe($this->press->id)->and($doc->version_count)->toBe(1)->and($doc->valid_until->toDateString())->toBe('2027-03-31')
        ->and($version->version)->toBe(1)->and($version->name)->toBe('manual.pdf')->and($version->note)->toBe('From the maker')
        ->and($version->path)->toStartWith("documents/{$this->acme->id}/asset/{$this->press->id}/")->not->toContain('manual')   // a random name on disk
        ->and($version->sha256)->toBe(hash('sha256', Storage::disk('local')->get($version->path)))
        ->and(ActivityLog::query()->withoutGlobalScopes()->where('event', 'document_added')->where('subject_id', $this->press->id)->exists())->toBeTrue();

    $download = $this->actingAs($this->mm)->get(route('documents.download', [$doc->id, 1]));
    $download->assertOk();

    expect($download->streamedContent())->toBe(Storage::disk('local')->get($version->path))
        ->and($download->headers->get('content-type'))->toBe('application/octet-stream')
        ->and($download->headers->get('content-disposition'))->toContain('manual.pdf');
});

it('adds versions without changing the earlier ones, and changes the details only for those who may', function () {
    $doc = ($this->add)($this->press);
    $v2 = ($this->service)(fn ($s, $by) => $s->addVersion($doc, ($this->pdf)('manual-rev-b.pdf'), 'Revision B', $by));

    expect($v2->version)->toBe(2)->and($doc->fresh()->version_count)->toBe(2)
        ->and($this->actingAs($this->mm)->get(route('documents.download', [$doc->id, 1]))->assertOk()->headers->get('content-disposition'))->toContain('manual.pdf')
        ->and(fn () => $v2->forceFill(['note' => 'changed'])->save())->toThrow(LogicException::class)
        ->and(fn () => $v2->delete())->toThrow(LogicException::class)
        ->and(fn () => $doc->fresh()->delete())->toThrow(LogicException::class);

    $changed = ($this->service)(fn ($s, $by) => $s->update($doc->fresh(), ['title' => 'Press manual', 'category' => 'manual', 'valid_until' => '2027-01-31'], $by));
    expect($changed->title)->toBe('Press manual')->and($changed->valid_until->toDateString())->toBe('2027-01-31');

    // a technician who added nothing may read it but not change it; the one who added a document may change their own
    expect(fn () => ($this->service)(fn ($s, $by) => $s->update($doc->fresh(), ['title' => 'x', 'category' => 'manual'], $by), $this->mumTech))->toThrow(AuthorizationException::class);
    $own = ($this->add)($this->forklift, ['title' => 'Battery photo', 'category' => 'photo'], $this->mumTech);
    expect(($this->service)(fn ($s, $by) => $s->update($own, ['title' => 'Battery terminal photo', 'category' => 'photo'], $by), $this->mumTech)->title)->toBe('Battery terminal photo');
});

it('refuses a file of the wrong kind, a file that is not what its name says, a missing title and a bad date', function () {
    $refused = function ($file, array $details = []) {
        try {
            ($this->add)($this->press, $details, null, $file);
        } catch (FieldRuleException|ValidationException $e) {
            return $e instanceof ValidationException ? array_keys($e->errors())[0] : $e->getMessage();
        }

        return null;
    };

    expect($refused(UploadedFile::fake()->create('tool.exe', 10, 'application/x-msdownload')))->toContain('not accepted')
        ->and($refused(UploadedFile::fake()->create('drawing.pdf', 10, 'image/png')))->toContain('does not match its name')
        ->and($refused(UploadedFile::fake()->create('huge.pdf', DocumentService::MAX_KB + 1, 'application/pdf')))->toContain('larger than 20 MB')
        ->and($refused(($this->pdf)(), ['category' => 'nonsense']))->toBe('category')
        ->and($refused(($this->pdf)(), ['valid_until' => '31-03-2027']))->toBe('valid_until')
        ->and(Document::withoutGlobalScopes(Tenancy::SCOPES)->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('documents'))->toBe([]);                               // a refused file is not left behind
});

it('asks the virus scanner about every file: refuses what it flags, and records "not scanned" when none is connected', function () {
    $doc = ($this->add)($this->press);
    expect(DocumentVersion::withoutGlobalScopes(Tenancy::SCOPES)->sole()->scan_status)->toBe('not_scanned');

    app()->instance(FileScanner::class, new class implements FileScanner
    {
        public function scan(string $absolutePath): string
        {
            return str_contains((string) file_get_contents($absolutePath), 'FLAG-ME-AS-INFECTED') ? self::INFECTED : self::CLEAN;
        }

        public function connected(): bool
        {
            return true;
        }
    });

    // Real files on disk, as an upload is. Not the standard EICAR test string: the machine's own antivirus blocks a file holding it the moment it is written, and nothing can open it.
    $file = function (string $name, string $content): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    };

    $infected = $file('invoice.txt', 'Invoice 1234 FLAG-ME-AS-INFECTED');
    expect(fn () => ($this->service)(fn ($s, $by) => $s->addVersion($doc, $infected, null, $by)))->toThrow(FieldRuleException::class, 'virus scanner flagged')
        ->and(Storage::disk('local')->allFiles('documents'))->toHaveCount(1);                       // only the first version's file

    $clean = ($this->service)(fn ($s, $by) => $s->addVersion($doc, $file('notes.txt', 'Torque 45 Nm'), null, $by));
    expect($clean->scan_status)->toBe('clean')->and($doc->fresh()->version_count)->toBe(2);
});

it('removes a document with a reason, hides it and keeps its files', function () {
    $doc = ($this->add)($this->press);
    $path = DocumentVersion::withoutGlobalScopes(Tenancy::SCOPES)->sole()->path;

    // removing is `document.delete`: not the maintenance manager who added it, nor a technician; the Company Admin may
    $admin = makeUser(['Company Admin'], [$this->acme]);

    expect(fn () => ($this->service)(fn ($s, $by) => $s->remove($doc, 'Wrong machine', $by)))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->service)(fn ($s, $by) => $s->remove($doc, 'Wrong machine', $by), $this->mumTech))->toThrow(AuthorizationException::class)
        ->and(fn () => ($this->service)(fn ($s, $by) => $s->remove($doc, 'x', $by), $admin))->toThrow(ValidationException::class);

    $removed = ($this->service)(fn ($s, $by) => $s->remove($doc, 'Wrong machine', $by), $admin);

    expect($removed->removed_at)->not->toBeNull()->and($removed->remove_reason)->toBe('Wrong machine')
        ->and(Storage::disk('local')->exists($path))->toBeTrue()
        ->and(fn () => ($this->service)(fn ($s, $by) => $s->addVersion($removed, ($this->pdf)(), null, $by), $admin))->toThrow(AuthorizationException::class);

    $this->actingAs($admin)->get(route('documents.download', [$doc->id, 1]))->assertNotFound();
    Livewire::actingAs($this->mm)->test(DocumentsPanel::class, ['type' => 'asset', 'id' => $this->press->id])->assertSee('No documents on this record.');
});

it('holds at most fifty documents on a record', function () {
    $now = now();
    DB::table('documents')->insert(array_map(fn (int $n) => ['company_id' => $this->acme->id, 'subject_type' => 'asset', 'subject_id' => $this->press->id, 'category' => 'photo', 'title' => "Photo {$n}",
        'version_count' => 1, 'created_at' => $now, 'updated_at' => $now], range(1, DocumentService::MAX_PER_RECORD)));

    expect(fn () => ($this->add)($this->press))->toThrow(FieldRuleException::class, 'at most 50 documents')
        ->and(Storage::disk('local')->allFiles('documents'))->toBe([]);
});

// ---- who sees what ------------------------------------------------------------------------------------------------------------------------------------

it('lets a person see the documents of the records they may open, and no others', function () {
    $pressManual = ($this->add)($this->press);
    $forkManual = ($this->add)($this->forklift, ['title' => 'Forklift manual']);
    $leadDrawing = ($this->add)($this->lead, ['title' => 'Customer drawing', 'category' => 'drawing'], $this->bde);
    $otherDrawing = ($this->add)($this->otherLead, ['title' => 'Other drawing', 'category' => 'drawing'], $this->otherBde);

    $get = fn (User $u, Document $d) => $this->actingAs($u)->get(route('documents.download', [$d->id, 1]))->getStatusCode();

    expect($get($this->mumTech, $forkManual))->toBe(200)->and($get($this->mumTech, $pressManual))->toBe(403)      // another branch's asset
        ->and($get($this->bde, $leadDrawing))->toBe(200)->and($get($this->bde, $otherDrawing))->toBe(403)          // a colleague's lead
        ->and($get($this->manager, $leadDrawing))->toBe(200)                                                     // the team's manager
        ->and($get($this->bde, $pressManual))->toBe(403)                                                         // no right to assets
        ->and($get($this->outsider, $pressManual))->toBe(404);                                                   // another company

    $listed = fn (User $u) => collect(Livewire::actingAs($u)->test(DocumentList::class)->viewData('documents')->items())->pluck('title')->sort()->values()->all();

    expect($listed($this->mumTech))->toBe(['Forklift manual'])
        ->and($listed($this->mm))->toBe(['Forklift manual', 'Operator manual'])
        ->and($listed($this->bde))->toBe(['Customer drawing'])
        ->and($listed($this->manager))->toBe(['Customer drawing']);                                             // the other BDE is not on the team

    // the panel: someone who may open the asset but holds no document right sees nothing of it
    $viewer = makeUser([], [$this->acme]);
    $viewer->givePermissionTo('asset.view');
    Livewire::actingAs($viewer)->test(DocumentsPanel::class, ['type' => 'asset', 'id' => $this->press->id])->assertOk()->assertDontSee('Operator manual')->assertDontSee('Documents');
    Livewire::actingAs($this->bde)->test(DocumentsPanel::class, ['type' => 'asset', 'id' => $this->press->id])->assertForbidden();
});

it('adds, versions and removes from the record’s own page', function () {
    $panel = Livewire::actingAs($this->mm)->test(DocumentsPanel::class, ['type' => 'asset', 'id' => $this->press->id])->assertSee('No documents on this record.')
        ->call('startAdding')->set('upload', ($this->pdf)('wiring.pdf'))->set('title', 'Wiring diagram')->set('category', 'drawing')->set('validUntil', '')
        ->call('addDocument')->assertHasNoErrors()->assertSee('Wiring diagram')->assertSee('Document added.');

    $doc = Document::withoutGlobalScopes(Tenancy::SCOPES)->sole();
    $panel->call('startVersion', $doc->id)->set('versionUpload', ($this->pdf)('wiring-b.pdf'))->set('versionNote', 'Panel 2 added')->call('addVersion')->assertHasNoErrors()
        ->assertSee('All 2 versions')->call('toggleVersions', $doc->id)->assertSee('Panel 2 added');

    // a file of the wrong kind is said on the form, not thrown
    $panel->call('startAdding')->set('upload', UploadedFile::fake()->create('virus.exe', 5, 'application/x-msdownload'))->call('addDocument')->assertHasErrors('upload');

    expect($doc->fresh()->version_count)->toBe(2);
});

it('never repeats the page’s own message: the panel says only what it did itself', function () {
    // the page flashed something (a save, a move): it is the page's to say, once — the panel must not echo it (found in a real browser: lead and deal pages said it twice)
    // the lead page prints its own message (the layout then keeps quiet): with the panel echoing it, it was said twice
    $html = $this->actingAs($this->bde)->withSession(['status' => 'The lead is now Contacted.'])->get(route('crm.leads.show', $this->lead->id))->assertOk()->getContent();

    expect(substr_count($html, 'The lead is now Contacted.'))->toBe(1)->and($html)->toContain('aria-labelledby="docs-lead-'.$this->lead->id.'"');   // the panel is there
});

// ---- expiry: the reminder, the list filter, the report ------------------------------------------------------------------------------------------------------

it('tells the person who added a document once before it runs out, and again only for a new date', function () {
    $soon = ($this->add)($this->press, ['title' => 'Boiler certificate', 'category' => 'certificate', 'valid_until' => '2026-10-30']);   // 18 days: inside 30
    ($this->add)($this->press, ['title' => 'Insurance', 'category' => 'certificate', 'valid_until' => '2027-06-30']);                     // far away
    $gone = ($this->add)($this->forklift, ['title' => 'Forklift fitness', 'category' => 'certificate', 'valid_until' => '2026-10-20'], $this->mumTech);
    DB::table('users')->where('id', $this->mumTech->id)->update(['is_active' => false]);   // left: claimed, nobody told

    Artisan::call('documents:expiry-reminders');
    Artisan::call('documents:expiry-reminders');

    Notification::assertSentToTimes($this->mm, DocumentNotice::class, 1);
    Notification::assertSentTo($this->mm, DocumentNotice::class, fn (DocumentNotice $n) => str_contains($n->subject, 'Boiler certificate') && str_contains($n->subject, 'runs out in 18 days'));
    Notification::assertNotSentTo($this->mumTech, DocumentNotice::class);
    expect($gone->fresh()->expiry_notified_at)->not->toBeNull();

    // renewed: a new date is told about again when its time comes
    ($this->service)(fn ($s, $by) => $s->update($soon->fresh(), ['title' => 'Boiler certificate', 'category' => 'certificate', 'valid_until' => '2026-11-05'], $by));
    Artisan::call('documents:expiry-reminders');
    Notification::assertSentToTimes($this->mm, DocumentNotice::class, 2);
});

it('lists and reports the documents that are running out, for those who may see them', function () {
    ($this->add)($this->press, ['title' => 'Boiler certificate', 'category' => 'certificate', 'valid_until' => '2026-10-30']);
    ($this->add)($this->press, ['title' => 'Old calibration', 'category' => 'certificate', 'valid_until' => '2026-09-30']);
    ($this->add)($this->forklift, ['title' => 'Forklift fitness', 'category' => 'certificate', 'valid_until' => '2026-11-05']);   // 24 days: inside the 30
    ($this->add)($this->press, ['title' => 'Pump certificate', 'category' => 'certificate', 'valid_until' => '2026-11-20']);    // 39 days: not "soon", but in the report's period
    ($this->add)($this->press, ['title' => 'Manual']);

    $titles = fn (User $u, string $expiry) => collect(Livewire::actingAs($u)->withQueryParams(['expiry' => $expiry])->test(DocumentList::class)->viewData('documents')->items())->pluck('title')->all();

    expect($titles($this->mm, 'expired'))->toBe(['Old calibration'])
        ->and($titles($this->mm, 'expiring'))->toBe(['Boiler certificate', 'Forklift fitness'])
        ->and($titles($this->mumTech, 'expiring'))->toBe(['Forklift fitness']);

    $rows = fn (User $u, array $filters) => ($this->do)(function () use ($u, $filters) {
        ($this->as)($u);
        $report = app(ReportCatalog::class)->find('document-expiry');

        return collect(iterator_to_array($report->rows(ReportInput::resolve($report, $filters, $u), $u), false));
    });

    $mumManager = makeUser(['Maintenance Manager'], [$this->acme], [$this->mum]);   // reports, but Mumbai only

    expect($rows($this->mm, ['from' => '2026-10-01', 'to' => '2026-11-30'])->pluck('title')->all())->toBe(['Boiler certificate', 'Forklift fitness', 'Pump certificate'])
        ->and($rows($this->mm, ['from' => '2026-10-01', 'to' => '2026-11-30'])->first()['days_left'])->toBe('18')
        ->and($rows($this->mm, ['choice' => 'expired'])->pluck('title')->all())->toBe(['Old calibration'])
        ->and($rows($mumManager, ['from' => '2026-10-01', 'to' => '2026-11-30'])->pluck('title')->all())->toBe(['Forklift fitness']);
});
