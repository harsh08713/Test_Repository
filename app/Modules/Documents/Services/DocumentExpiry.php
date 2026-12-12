<?php

namespace App\Modules\Documents\Services;

use App\Models\User;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Notifications\DocumentNotice;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the person who added a document that it is about to run out (`documents.expiry_notice_days` before its "valid until", 30 by default) — once for each date: a document is claimed by a
 * conditional update of `expiry_notified_at`, so two runs at the same moment tell once, and changing the date (DocumentService::update) clears it. Only an active login that may still see the
 * record is told; a failed notice is logged and never undoes the claim. Run inside a company.
 */
final class DocumentExpiry
{
    public function __construct(private readonly DocumentAccess $access, private readonly SettingsService $settings, private readonly TenantContext $tenant) {}

    /** @return int how many documents were claimed */
    public function run(): int
    {
        $companyId = $this->tenant->activeCompanyId();

        if ($companyId === null) {
            return 0;
        }

        $days = max(1, (int) $this->settings->get('documents.expiry_notice_days', $companyId));
        $horizon = now()->startOfDay()->addDays($days)->toDateString();
        $claimed = 0;

        $due = Document::query()->whereNull('removed_at')->whereNull('expiry_notified_at')->whereNotNull('valid_until')->where('valid_until', '<=', $horizon)
            ->orderBy('valid_until')->orderBy('id')->limit(500)->get();

        foreach ($due as $document) {
            $won = DB::table('documents')->where('id', $document->id)->whereNull('removed_at')->whereNull('expiry_notified_at')->update(['expiry_notified_at' => now()]);

            if ($won === 0) {
                continue;   // another run took it, or it was removed meanwhile
            }

            $claimed++;
            $this->tell($document);
        }

        return $claimed;
    }

    private function tell(Document $document): void
    {
        $who = $document->created_by === null ? null : User::query()->where('is_active', true)->find($document->created_by);
        $class = app(DocumentSubjects::class)->modelClass($document->subject_type);
        // a sweep: the record is found in its company whoever runs it; whether the person may see it is then asked for that person
        $record = $class === null ? null : $class::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $document->company_id)->find($document->subject_id);

        if ($who === null || $record === null || ! $this->access->sees($who, $document, $record)) {
            return;
        }

        $left = $document->daysLeft();
        $when = $left === null ? '' : ($left < 0 ? 'ran out '.abs($left).' day'.(abs($left) === 1 ? '' : 's').' ago' : ($left === 0 ? 'runs out today' : 'runs out in '.$left.' day'.($left === 1 ? '' : 's')));
        $url = app(DocumentSubjects::class)->url($record) ?? route('documents.index');

        try {
            $who->notify(new DocumentNotice('document_expiry', '“'.$document->title.'” '.$when, '“'.$document->title.'” on '.app(DocumentSubjects::class)->name($record).' '.$when
                .' (valid until '.$document->valid_until?->format('d-m-Y').'). Add the new one as a version when you have it.', $url));
        } catch (Throwable $e) {
            Log::warning('Document expiry notice could not be sent', ['document' => $document->id, 'user' => $who->id, 'error' => $e->getMessage()]);
        }
    }
}
