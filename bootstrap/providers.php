<?php

use App\Modules\Accounting\AccountingServiceProvider;
use App\Modules\Analytics\AnalyticsServiceProvider;
use App\Modules\Api\ApiServiceProvider;
use App\Modules\Calls\CallsServiceProvider;
use App\Modules\Commission\CommissionServiceProvider;
use App\Modules\CRM\CRMServiceProvider;
use App\Modules\Delivery\DeliveryServiceProvider;
use App\Modules\Documents\DocumentsServiceProvider;
use App\Modules\Finance\FinanceServiceProvider;
use App\Modules\HR\HRServiceProvider;
use App\Modules\Industry\IndustryServiceProvider;
use App\Modules\InstalledBase\InstalledBaseServiceProvider;
use App\Modules\Integrations\IntegrationsServiceProvider;
use App\Modules\Inventory\InventoryServiceProvider;
use App\Modules\JobWork\JobWorkServiceProvider;
use App\Modules\Loss\LossServiceProvider;
use App\Modules\Maintenance\MaintenanceServiceProvider;
use App\Modules\Marketing\MarketingServiceProvider;
use App\Modules\Masters\MastersServiceProvider;
use App\Modules\Portal\PortalServiceProvider;
use App\Modules\Procurement\ProcurementServiceProvider;
use App\Modules\Production\ProductionServiceProvider;
use App\Modules\Quality\QualityServiceProvider;
use App\Modules\Reports\ReportsServiceProvider;
use App\Modules\Sales\SalesServiceProvider;
use App\Modules\Shared\SharedServiceProvider;
use App\Modules\Support\SupportServiceProvider;
use App\Modules\Tenders\TendersServiceProvider;
use App\Modules\Workspace\WorkspaceServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    SharedServiceProvider::class,
    MastersServiceProvider::class,
    CRMServiceProvider::class,
    ApiServiceProvider::class,
    IntegrationsServiceProvider::class,
    SalesServiceProvider::class,
    ReportsServiceProvider::class,
    WorkspaceServiceProvider::class,
    MarketingServiceProvider::class,
    IndustryServiceProvider::class,
    InventoryServiceProvider::class,
    ProcurementServiceProvider::class,
    LossServiceProvider::class,
    FinanceServiceProvider::class,
    AnalyticsServiceProvider::class,
    HRServiceProvider::class,
    ProductionServiceProvider::class,
    QualityServiceProvider::class,
    MaintenanceServiceProvider::class,
    JobWorkServiceProvider::class,
    DocumentsServiceProvider::class,
    SupportServiceProvider::class,
    CommissionServiceProvider::class,
    PortalServiceProvider::class,
    CallsServiceProvider::class,
    DeliveryServiceProvider::class,
    TendersServiceProvider::class,
    InstalledBaseServiceProvider::class,
    AccountingServiceProvider::class,
];
