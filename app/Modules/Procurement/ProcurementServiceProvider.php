<?php

namespace App\Modules\Procurement;

use App\Modules\Procurement\Console\PostGrnsCommand;
use App\Modules\Procurement\Console\PostPurchaseReturnsCommand;
use App\Modules\Procurement\Listeners\PostApprovedGrn;
use App\Modules\Procurement\Listeners\PostApprovedPurchaseReturn;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\GrnItem;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\PurchaseRequisitionItem;
use App\Modules\Procurement\Models\PurchaseReturn;
use App\Modules\Procurement\Models\PurchaseReturnItem;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Models\RfqItem;
use App\Modules\Procurement\Models\RfqQuoteLine;
use App\Modules\Procurement\Models\RfqSupplier;
use App\Modules\Shared\Events\DocumentApproved;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Procurement (Loss Intelligence L3): purchase orders, goods receipts with the PO tolerance, posting receipts to stock, reorder suggestions. */
class ProcurementServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'purchase_order' => PurchaseOrder::class,
            'purchase_order_item' => PurchaseOrderItem::class,
            'grn' => Grn::class,
            'grn_item' => GrnItem::class,
            'purchase_return' => PurchaseReturn::class,
            'purchase_return_item' => PurchaseReturnItem::class,
            'purchase_requisition' => PurchaseRequisition::class,
            'purchase_requisition_item' => PurchaseRequisitionItem::class,
            'rfq' => Rfq::class,
            'rfq_item' => RfqItem::class,
            'rfq_supplier' => RfqSupplier::class,
            'rfq_quote_line' => RfqQuoteLine::class,
        ]);

        // An approved goods receipt puts its accepted goods into stock (once); an approved purchase return takes its accepted goods out (once).
        Event::listen(DocumentApproved::class, PostApprovedGrn::class);
        Event::listen(DocumentApproved::class, PostApprovedPurchaseReturn::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PostGrnsCommand::class, PostPurchaseReturnsCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // The retries for an approval whose stock could not be posted at the time; each poster posts a document once however often it runs.
            $schedule->command('procurement:post-grns')->everyFifteenMinutes()->withoutOverlapping();
            $schedule->command('procurement:post-returns')->everyFifteenMinutes()->withoutOverlapping();
        });

        Route::middleware('web')->group(__DIR__.'/routes/web.php');
    }
}
