<?php

namespace App\Modules\Accounting;

use App\Models\User;
use App\Modules\Accounting\Console\AutoPostCommand;
use App\Modules\Accounting\Console\CollectionNoticesCommand;
use App\Modules\Accounting\Console\PostVouchersCommand;
use App\Modules\Accounting\Console\SyncBillsCommand;
use App\Modules\Accounting\Listeners\ApplyApprovedReturn;
use App\Modules\Accounting\Listeners\PostApprovedReturn;
use App\Modules\Accounting\Listeners\PostApprovedVoucher;
use App\Modules\Accounting\Models\Bill;
use App\Modules\Accounting\Models\BillAllocation;
use App\Modules\Accounting\Models\BookLock;
use App\Modules\Accounting\Models\CollectionLetter;
use App\Modules\Accounting\Models\FinancialYear;
use App\Modules\Accounting\Models\LedgerEntry;
use App\Modules\Accounting\Models\LedgerFreeze;
use App\Modules\Accounting\Models\PostingRule;
use App\Modules\Accounting\Models\PostingSetup;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Models\VoucherLine;
use App\Modules\Accounting\Models\VoucherLineBill;
use App\Modules\Accounting\Policies\VoucherPolicy;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * The books of account (A1): financial years, vouchers (payment, receipt, contra, journal, opening balances) with approval, posting once to the books
 * (`ledger_entries`), reversals, book locks and account freezes, and the books' figures (day book, ledger statement, trial balance — as reports).
 *
 * A2: bills (receivable and payable), money set against them, outstanding and ageing, collection letters and overdue notices.
 *
 * A3a: posting rules, and sales to the books automatically — an issued invoice is a sales voucher, an approved return a credit note voucher, a cancelled
 * invoice's voucher is reversed (SalesPosting), once the company switches automatic posting on.
 */
class AccountingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'voucher' => Voucher::class,
            'voucher_line' => VoucherLine::class,
            'financial_year' => FinancialYear::class,
            'ledger_entry' => LedgerEntry::class,
            'book_lock' => BookLock::class,
            'ledger_freeze' => LedgerFreeze::class,
            'bill' => Bill::class,
            'bill_allocation' => BillAllocation::class,
            'voucher_line_bill' => VoucherLineBill::class,
            'collection_letter' => CollectionLetter::class,
            'posting_rule' => PostingRule::class,
            'posting_setup' => PostingSetup::class,
        ]);

        // the menu's "Vouchers" entry: the person may see at least one kind of voucher
        Gate::define('vouchers.list', fn (User $user) => VoucherPolicy::kindsFor($user, 'view') !== []);

        // Receivables and payables (A2): who sees which side, who settles, who sends collection letters
        Gate::define('outstanding.side', fn (User $user, string $side) => $user->can('outstanding.view') && ($side === Bill::RECEIVABLE || ($side === Bill::PAYABLE && $user->can('books.view'))));
        Gate::define('outstanding.list', fn (User $user) => $user->can('outstanding.view'));

        // An approved voucher is posted to the books (once).
        Event::listen(DocumentApproved::class, PostApprovedVoucher::class);

        // An approved sales return (credit note) is set against its invoice's bill (once).
        Event::listen(DocumentApproved::class, ApplyApprovedReturn::class);

        // A3a: an approved sales return is posted to the books as a credit note voucher (once), when automatic posting is on.
        Event::listen(DocumentApproved::class, PostApprovedReturn::class);

        // An invoice makes its bill when it is made, and its bill is cancelled with it — after the invoice's transaction commits; the sweep catches anything missed.
        // A3a: then it is posted to the books (a sales voucher), or its voucher reversed — once automatic posting is on; accounts:auto-post catches anything missed.
        $bill = fn (SalesInvoice $invoice) => DB::afterCommit(function () use ($invoice) {
            try {
                app(BillBook::class)->syncInvoice((int) $invoice->getKey());
            } catch (Throwable $e) {
                Log::warning('The bill of an invoice could not be made or cancelled now; accounts:sync-bills will do it.', ['invoice' => $invoice->getKey(), 'error' => $e->getMessage()]);
            }

            try {
                $posting = app(SalesPosting::class);
                $invoice->status === SalesInvoice::CANCELLED ? $posting->cancelInvoice((int) $invoice->getKey()) : $posting->postInvoice((int) $invoice->getKey());
            } catch (Throwable $e) {
                Log::warning('An invoice could not be put in the books now; accounts:auto-post will try again.', ['invoice' => $invoice->getKey(), 'error' => $e->getMessage()]);
            }
        });
        SalesInvoice::created($bill);
        SalesInvoice::updated(fn (SalesInvoice $invoice) => $invoice->wasChanged('status') ? $bill($invoice) : null);

        if ($this->app->runningInConsole()) {
            $this->commands([PostVouchersCommand::class, SyncBillsCommand::class, CollectionNoticesCommand::class, AutoPostCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // the retry for an approved voucher that could not be posted at the time; each voucher is posted once however often it runs
            $schedule->command('accounts:post-vouchers')->everyFifteenMinutes()->withoutOverlapping();
            // bills of invoices and credit notes that were missed when they happened; each is made once however often it runs
            $schedule->command('accounts:sync-bills')->everyFifteenMinutes()->withoutOverlapping();
            // A3a: invoices, returns and cancellations not yet in the books (a rule was missing, a lock, a year not opened); each is posted once however often it runs
            $schedule->command('accounts:auto-post')->everyFifteenMinutes()->withoutOverlapping();
            // salespeople are told, once per invoice, when their customers' invoices fall due unpaid
            $schedule->command('accounts:collection-notices')->dailyAt('08:30')->withoutOverlapping();
        });

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
