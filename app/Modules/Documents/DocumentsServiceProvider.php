<?php

namespace App\Modules\Documents;

use App\Modules\Documents\Console\RemindExpiringDocuments;
use App\Modules\Documents\Contracts\FileScanner;
use App\Modules\Documents\Http\Livewire\DocumentsPanel;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentVersion;
use App\Modules\Documents\Services\NoFileScanner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/** Documents (D1): files kept on records — drawings, certificates, agreements, delivery notes — with versions, a "valid until" and a reminder before it runs out. */
class DocumentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // no scanner connected: files are recorded as "not scanned" (an installation binds a real scanner here)
        $this->app->bindIf(FileScanner::class, NoFileScanner::class);
    }

    public function boot(): void
    {
        Relation::enforceMorphMap([
            'document' => Document::class,
            'document_version' => DocumentVersion::class,
        ]);

        Livewire::component('documents.panel', DocumentsPanel::class);

        if ($this->app->runningInConsole()) {
            $this->commands([RemindExpiringDocuments::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // once a day, early: each "valid until" is told about once however often it runs
            $schedule->command('documents:expiry-reminders')->dailyAt('07:15')->withoutOverlapping();
        });

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
