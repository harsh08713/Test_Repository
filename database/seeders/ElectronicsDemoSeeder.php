<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\BillBook;
use App\Modules\Accounting\Services\FinancialYears;
use App\Modules\Accounting\Services\PostingRules;
use App\Modules\Accounting\Services\SalesPosting;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\Calls\Models\CallCheck;
use App\Modules\Calls\Services\CallService;
use App\Modules\Commission\Models\CommissionPlanVersion;
use App\Modules\Commission\Services\CommissionPlanService;
use App\Modules\Commission\Services\CommissionRunService;
use App\Modules\CRM\Enums\DealStage;
use App\Modules\CRM\Enums\LeadStage;
use App\Modules\CRM\Models\FollowupOutcome;
use App\Modules\CRM\Models\LeadSource;
use App\Modules\CRM\Models\LostReason;
use App\Modules\CRM\Services\DealService;
use App\Modules\CRM\Services\FollowupService;
use App\Modules\CRM\Services\LeadAssigner;
use App\Modules\CRM\Services\LeadService;
use App\Modules\CRM\Services\SalesTeamService;
use App\Modules\Delivery\Models\Carrier;
use App\Modules\Delivery\Services\ShipmentService;
use App\Modules\Finance\Models\CostCenter;
use App\Modules\Finance\Services\BudgetService;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\EmployeeService;
use App\Modules\Industry\Models\IndustryTemplate;
use App\Modules\Industry\Models\LossCategory;
use App\Modules\Industry\Services\IndustryTemplateService;
use App\Modules\InstalledBase\Models\InstalledMachine;
use App\Modules\InstalledBase\Services\InstalledBaseService;
use App\Modules\Inventory\Models\Batch;
use App\Modules\Inventory\Models\StockCountLine;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Inventory\Services\StockService;
use App\Modules\JobWork\Models\JobWorkOrder;
use App\Modules\JobWork\Services\JobWorkService;
use App\Modules\Loss\Services\LossCalculationService;
use App\Modules\Loss\Services\LossIncidentService;
use App\Modules\Loss\Services\LossWorkflowService;
use App\Modules\Maintenance\Models\Asset;
use App\Modules\Maintenance\Models\MaintenanceOrder;
use App\Modules\Maintenance\Services\AssetService;
use App\Modules\Maintenance\Services\MaintenanceOrderService;
use App\Modules\Maintenance\Services\MaintenancePlanService;
use App\Modules\Masters\Actions\SeedCompanyDefaults;
use App\Modules\Masters\Enums\LedgerType;
use App\Modules\Masters\Models\AccountGroup;
use App\Modules\Masters\Models\Department;
use App\Modules\Masters\Models\Designation;
use App\Modules\Masters\Models\Item;
use App\Modules\Masters\Models\ItemGroup;
use App\Modules\Masters\Models\Ledger;
use App\Modules\Masters\Models\State;
use App\Modules\Masters\Models\Unit;
use App\Modules\Masters\Services\ItemService;
use App\Modules\Masters\Services\ItemWorkflow;
use App\Modules\Masters\Services\LedgerService;
use App\Modules\Masters\Services\RateMaintenance;
use App\Modules\Procurement\Models\Grn;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseRequisition;
use App\Modules\Procurement\Models\Rfq;
use App\Modules\Procurement\Services\GrnService;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Services\PurchaseRequisitionService;
use App\Modules\Procurement\Services\PurchaseReturnService;
use App\Modules\Procurement\Services\RfqService;
use App\Modules\Production\Models\Bom;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\BomService;
use App\Modules\Production\Services\ProductionOrderService;
use App\Modules\Quality\Models\InspectionPlan;
use App\Modules\Quality\Models\NonConformance;
use App\Modules\Quality\Services\InspectionPlanService;
use App\Modules\Quality\Services\InspectionService;
use App\Modules\Quality\Services\NonConformanceService;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\OrderPricer;
use App\Modules\Sales\Services\QuotationPricer;
use App\Modules\Sales\Services\QuotationService;
use App\Modules\Sales\Services\SalesOrderService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Shared\Models\ApprovalLevel;
use App\Modules\Shared\Models\Company;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Rules\Gstin;
use App\Modules\Shared\Services\ApprovalService;
use App\Modules\Shared\Services\SettingsService;
use App\Modules\Shared\Tenancy\TenantContext;
use App\Modules\Support\Models\TicketCategory;
use App\Modules\Support\Services\TicketService;
use App\Modules\Workspace\Models\SlaPolicy;
use App\Modules\Workspace\Services\SlaSweep;
use App\Modules\Workspace\Services\TaskService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A demo company for an **electronics manufacturer**: **Navtej Electronics Pvt Ltd**, Ahmedabad, which makes power electronics in its own factory at Sanand
 * (online UPS, hybrid solar inverters, LiFePO4 battery packs, LED street lights and drivers, smart energy meters — control PCBAs made on its own SMT line), buys
 * in a few products to sell alongside them (10 kVA UPS, EV chargers, SMPS, flood lights, three-phase meters, 12 V lithium batteries) and sells through branches in
 * Mumbai, Delhi and Bengaluru to distributors, solar EPC companies, OEMs, a power distribution company, hospitals and IT parks. Built entirely through the real
 * services and approvals, at the moments things "happened" (Carbon::withTestNow), so every screen has history:
 *
 *  - 5 branches: Ahmedabad head office & sales, the Sanand factory (the main store), and Mumbai (Bhiwandi), Delhi (Okhla) and Bengaluru (Peenya) — the three
 *    outside Gujarat each with a GST registration of their own;
 *
 *  - 19 logins (`elx.*@zenvanta.test`), one for each job, so that maker and checker are always different people;
 *  - 19 suppliers (component distributors, PCB, magnetics, cells, VRLA batteries, sheet metal, a powder coater, packaging, OEMs), 16 customers, 2 banks and the
 *    accounts the entries need; 68 items through the three-stage item workflow (finished goods lot-tracked; cells, VRLA batteries, solder paste and coating
 *    with a shelf life) and a price list per branch;
 *  - leads from every source in every stage, deals, quotations (sent, revised, accepted, declined, waiting for approval), sales orders approved at one or two
 *    levels (the MD signs from ₹10 lakh) and the invoices they made, deliveries by courier, transporter, our own van and customer pick-up, a return and a credit note;
 *  - indents → supplier quotations → purchase orders (Accounts checks, the MD from ₹5 lakh) → goods receipts with rejections → debit notes, a cancelled order,
 *    late lines, an expired trial lot of solder paste, finished goods moved from the factory to the branches, a stock count;
 *  - multi-level bills of materials (PCBA → product), production orders from the SMT line to final assembly with rejects, a component shortage, powder coating
 *    by a job worker, incoming and final inspections with two non-conformances, losses under the Electronics template with budgets;
 *  - the factory's machines with preventive schedules and breakdowns, service tickets and the installed base at customers' sites, calls, a commission scheme with
 *    last month's run, the employee files, tasks, and the books: opening balances, every invoice and supplier bill, receipts, payments, salaries.
 *
 * Every firm, person, number, GSTIN, PAN, bank account and document reference is fictitious; GSTINs carry valid check characters so they pass validation. GST
 * rates and HSN codes are examples — check each against the current notification before use. Never run this in production.
 */
class ElectronicsDemoSeeder extends Seeder
{
    public const CODE = 'NEL';

    /** [code, name, city, state, GST state code, PIN, latitude, longitude] */
    private const BRANCHES = [
        ['AHD', 'Head Office & Sales, Ahmedabad', 'Ahmedabad', 'Gujarat', '24', '380015', 23.0258, 72.5073],
        ['SND', 'Factory – Sanand GIDC', 'Sanand', 'Gujarat', '24', '382110', 22.9926, 72.3818],
        ['MUM', 'Branch & Warehouse – Bhiwandi, Mumbai', 'Bhiwandi', 'Maharashtra', '27', '421302', 19.2813, 73.0483],
        ['DEL', 'Branch & Warehouse – Okhla, New Delhi', 'New Delhi', 'Delhi', '07', '110020', 28.5355, 77.2732],
        ['BLR', 'Branch & Service Centre – Peenya, Bengaluru', 'Bengaluru', 'Karnataka', '29', '560058', 13.0285, 77.5197],
    ];

    /** Each branch's price list against Ahmedabad's (per cent): the factory sells to OEMs a little lower, the branches outside Gujarat carry freight. */
    private const PRICE_FACTOR = ['AHD' => 0, 'SND' => -3, 'MUM' => 3, 'DEL' => 4, 'BLR' => 5];

    private const PO_TERMS = "Delivery to the Sanand factory stores (gate 2), 10:00–17:00.\nCertificate of conformity and RoHS declaration with every lot; date code not older than 6 months.\nPayment 45 days from receipt of material and invoice.\nRates are before GST; GST extra as applicable.";

    private CarbonImmutable $today;

    /** The real moment the seeder runs: nothing is dated later than this. */
    private CarbonImmutable $now;

    /** @var array<string, Location> */
    private array $sites = [];

    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, Ledger> */
    private array $ledgers = [];

    /** @var array<string, array{person: string, mobile: string, city: string, pin: string, state: string}> customer key => contact */
    private array $contacts = [];

    /** @var array<string, string> supplier key => GST state code */
    private array $supplierState = [];

    /** @var array<string, CostCenter> */
    private array $centres = [];

    /** @var array<string, Bom> */
    private array $boms = [];

    /** @var array<string, InspectionPlan> */
    private array $plans = [];

    /** @var array<string, PurchaseRequisition> */
    private array $requisitions = [];

    /** @var array<string, Rfq> */
    private array $rfqs = [];

    /** @var array<string, PurchaseOrder> */
    private array $orders = [];

    /** @var array<string, Grn> key "<order>#<days ago>" */
    private array $receipts = [];

    /** @var array<string, ProductionOrder> */
    private array $builds = [];

    /** @var array<string, array<string, mixed>> the sales stories: lead, deal, quotation, order, shipments */
    private array $sale = [];

    /** @var array<string, User> lead key => owner, for the pipeline leads */
    private array $pipeline = [];

    private ?JobWorkOrder $jobWork = null;

    /** @var array<string, MaintenanceOrder> */
    private array $workOrders = [];

    /** @var list<array{0: CarbonImmutable, 1: int, 2: \Closure(): mixed}> */
    private array $timeline = [];

    public function run(): void
    {
        $this->now = CarbonImmutable::now();
        $this->today = $this->now->startOfDay();

        // nobody may be "signed in" while another company is built: an earlier seeder's acting user is not a member of it, and the tenant checks run as them
        Auth::forgetGuards();
        app(TenantContext::class)->flush();

        $pan = 'AAFCN7716E';
        $company = Company::withoutGlobalScopes()->firstOrCreate(['code' => self::CODE], [
            'name' => 'Navtej Electronics Pvt Ltd', 'legal_name' => 'Navtej Electronics Private Limited', 'status' => 'active', 'base_currency' => 'INR',
            'financial_year_start_month' => 4, 'gstin' => $this->gstin('24', $pan), 'pan' => $pan, 'state' => 'Gujarat', 'state_code' => '24',
            'city' => 'Ahmedabad', 'pin_code' => '380015', 'email' => 'accounts@navtej-electronics.test', 'phone' => '079-47100000',
        ]);

        if (Item::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
            $this->addMissingInstalledBase($company);   // already seeded; a database whose roles got the installed-base rights later still gets its machines

            return;
        }

        foreach (self::BRANCHES as [$code, $name, $city, $state, $stateCode, $pin, $lat, $lng]) {
            $this->sites[$code] = $this->location($company, $code, $name, $city, $state, $stateCode, $pin, $lat, $lng);
        }

        app(SeedCompanyDefaults::class)->run($company);
        $this->masters($company);
        $this->users($company);

        app(TenantContext::class)->withCompany($company->id, function () use ($company) {
            $this->approvalLevels($company);
            $this->suppliers();
            $this->customers();
            $this->banksAndAccounts();
            $this->items();
            $this->rates();
            $this->costCentres();
            $this->salesTeams();

            // a courier and a road transporter besides our own van and customer pick-up (fictitious firms)
            foreach ([['SPEEDLINE', 'Speedline Express (courier)', 'courier'], ['TRANSINDIA', 'Trans-India Roadways (transporter)', 'transporter']] as [$code, $name, $kind]) {
                $carrier = Carrier::query()->firstOrNew(['code' => $code]);
                $carrier->fill(['name' => $name, 'kind' => $kind])->save();
            }

            $this->billsOfMaterials();
            $this->inspectionPlans();
            $this->factoryAssets();

            // the dated story of the last three months, played back in time order: buying, making, moving, selling
            $this->procurement();
            $this->production();
            $this->transfers();
            $this->jobWorkStory();
            $this->maintenanceStory();
            $this->inspections();
            $this->stockCounts();
            $this->salesStories();
            $this->pipelineLeads();
            $this->play();

            $this->losses();
            $this->budgets();
            $this->service();
            $this->calls();
            $this->commission();
            $this->employees();
            $this->books($company);
            $this->tasks();

            app(MaintenanceOrderService::class)->generateDue();   // preventive orders that fall due within their lead days
            app(SettingsService::class)->set('system.demo_data', true, $company->id);
            $electronics = IndustryTemplate::query()->where('code', 'electronics')->value('id');
            DB::table('items')->where('company_id', $company->id)->whereNull('industry_template_id')->update(['industry_template_id' => $electronics]);
        });

        Auth::forgetGuards();
    }

    // ---- company set-up ------------------------------------------------------------------------------------------------

    private function masters(Company $company): void
    {
        $make = function (string $class, array $attributes) use ($company): Model {
            $existing = $class::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $attributes['code'])->first();

            if ($existing !== null) {
                return $existing;
            }

            $model = new $class($attributes);
            $model->forceFill(['company_id' => $company->id])->save();

            return $model;
        };

        foreach ([['MGT', 'Management'], ['SAL', 'Sales & Marketing'], ['SVC', 'Service & Support'], ['PUR', 'Purchase'], ['STR', 'Stores & Logistics'],
            ['PRD', 'Production'], ['QAC', 'Quality Assurance'], ['MNT', 'Maintenance'], ['RND', 'R&D / Engineering'], ['ACC', 'Accounts & Finance'],
            ['HRA', 'HR & Admin'], ['ITS', 'IT & ERP']] as [$code, $name]) {
            $make(Department::class, ['code' => $code, 'name' => $name]);
        }

        foreach ([['MD', 'Managing Director'], ['SH', 'Head – Sales'], ['BDE', 'Business Development Executive'], ['TC', 'Inside Sales Executive'],
            ['PH', 'Plant Head'], ['PRM', 'Production Manager'], ['OPR', 'SMT / Assembly Operator'], ['TEC', 'Test Technician'], ['QM', 'Quality Manager'],
            ['ME', 'Maintenance Engineer'], ['SK', 'Store Keeper'], ['PO', 'Purchase Officer'], ['AC', 'Accountant'], ['SM', 'Service Manager'],
            ['SE', 'Service Engineer'], ['HRM', 'HR Manager'], ['DRV', 'Driver'], ['ADM', 'ERP Administrator']] as [$code, $name]) {
            $make(Designation::class, ['code' => $code, 'name' => $name]);
        }

        $finished = $make(ItemGroup::class, ['code' => 'EL-FG', 'name' => 'Finished Goods']);
        foreach ([['EL-UPS', 'UPS & Power Supplies'], ['EL-SOL', 'Solar Inverters'], ['EL-BAT', 'Lithium Battery Packs'], ['EL-LED', 'LED Lighting'],
            ['EL-MTR', 'Smart Energy Meters'], ['EL-EVC', 'EV Chargers']] as [$code, $name]) {
            $make(ItemGroup::class, ['code' => $code, 'name' => $name, 'parent_id' => $finished->getKey()]);
        }

        $make(ItemGroup::class, ['code' => 'EL-SUB', 'name' => 'Sub-assemblies (PCBA)']);

        $components = $make(ItemGroup::class, ['code' => 'EL-RM', 'name' => 'Components & Raw Material']);
        foreach ([['EL-SEM', 'Semiconductors & Modules'], ['EL-PAS', 'Passive Components'], ['EL-PCB', 'Bare PCBs'], ['EL-MAG', 'Magnetics'],
            ['EL-CEL', 'Cells & Batteries'], ['EL-MEC', 'Enclosures & Mechanical'], ['EL-CON', 'Connectors, Wire & Busbar'], ['EL-CHM', 'Solder & Chemicals'],
            ['EL-PKG', 'Packing Material']] as [$code, $name]) {
            $make(ItemGroup::class, ['code' => $code, 'name' => $name, 'parent_id' => $components->getKey()]);
        }

        $make(ItemGroup::class, ['code' => 'EL-SPR', 'name' => 'Machine Spares & Consumables']);
    }

    private function users(Company $company): void
    {
        // [key, name, e-mail, roles] — one login per job, so that the maker and the checker of every document are different people
        $people = [
            ['md', 'Rajendra Mehta (Managing Director)', 'elx.md@zenvanta.test', ['Management', 'Finance Controller', 'Approver']],
            ['sales', 'Sameer Kapoor (Head – Sales)', 'elx.sales@zenvanta.test', ['Sales Manager']],
            ['bde_ahd', 'Kunal Patel (Sales – Gujarat & OEM)', 'elx.bde.ahd@zenvanta.test', ['BDE / Field Salesperson']],
            ['bde_mum', 'Snehal Joshi (Sales – Maharashtra)', 'elx.bde.mum@zenvanta.test', ['BDE / Field Salesperson']],
            ['bde_del', 'Amit Sharma (Sales – North)', 'elx.bde.del@zenvanta.test', ['BDE / Field Salesperson']],
            ['bde_blr', 'Priya Nair (Sales – South)', 'elx.bde.blr@zenvanta.test', ['BDE / Field Salesperson']],
            ['tele', 'Neha Verma (Inside Sales)', 'elx.telecaller@zenvanta.test', ['Tele-caller']],
            ['purchase', 'Vikram Shah (Purchase)', 'elx.purchase@zenvanta.test', ['Purchase User']],
            ['store', 'Manoj Yadav (Stores & Dispatch)', 'elx.store@zenvanta.test', ['Inventory User']],
            ['production', 'Dhaval Desai (Production)', 'elx.production@zenvanta.test', ['Production Manager']],
            ['operator', 'Ravi Thakor (SMT Line Lead)', 'elx.operator@zenvanta.test', ['Production Operator']],
            ['qa', 'Anjali Iyer (Quality)', 'elx.qa@zenvanta.test', ['Quality/Loss Manager', 'Quality Inspector']],
            ['accounts', 'Pooja Agarwal (Accounts)', 'elx.accounts@zenvanta.test', ['Accounts User']],
            ['plant', 'Harish Pandya (Plant Head)', 'elx.plant@zenvanta.test', ['Operations User']],
            ['service', 'Imran Shaikh (Service Manager)', 'elx.service@zenvanta.test', ['Operations User']],
            ['maintenance', 'Jignesh Parmar (Maintenance)', 'elx.maintenance@zenvanta.test', ['Maintenance Manager']],
            ['hr', 'Kavita Rao (HR)', 'elx.hr@zenvanta.test', ['HR Manager']],
            ['driver', 'Ramesh Solanki (Delivery Van)', 'elx.driver@zenvanta.test', ['Delivery Staff']],
            ['admin', 'Nilesh Trivedi (ERP Administrator)', 'elx.admin@zenvanta.test', ['Company Admin']],
        ];

        foreach ($people as [$key, $name, $email, $roles]) {
            $user = User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'password' => 'password', 'default_company_id' => $company->id, 'is_active' => true]);
            $user->syncRoles($roles);
            DB::table('company_user')->updateOrInsert(['company_id' => $company->id, 'user_id' => $user->id], ['all_locations' => true, 'created_at' => now(), 'updated_at' => now()]);
            $this->people[$key] = $user;
        }

        // the demo Super Admin (when the main demo is seeded) can switch to this company too
        $admin = User::query()->where('email', 'admin@zenvanta.test')->first();
        $admin === null || DB::table('company_user')->updateOrInsert(['company_id' => $company->id, 'user_id' => $admin->id], ['all_locations' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Purchase orders: Accounts checks every order, the MD signs from ₹5 lakh. Sales orders: the Head of Sales approves, the MD signs from ₹10 lakh. */
    private function approvalLevels(Company $company): void
    {
        foreach ([
            ['purchase_order', 1, 'Accounts check (rates against the quotation and the indent)', 'Accounts User', null],
            ['purchase_order', 2, 'Managing Director (₹5 lakh and above)', 'Finance Controller', '500000'],
            ['sales_order', 1, 'Head – Sales (price, discount and delivery)', 'Sales Manager', null],
            ['sales_order', 2, 'Managing Director (₹10 lakh and above)', 'Approver', '1000000'],
        ] as [$type, $level, $name, $role, $from]) {
            ApprovalLevel::query()->create([
                'company_id' => $company->id, 'document_type' => $type, 'level' => $level, 'name' => $name, 'approver_role' => $role, 'due_hours' => 24, 'amount_from' => $from,
            ]);
        }
    }

    // ---- ledgers ---------------------------------------------------------------------------------------------------------

    private function suppliers(): void
    {
        // [key, name, state code, city, PIN, PAN, contact, designation, mobile, e-mail, bank, branch, account number, IFSC, credit days, lead days]
        $suppliers = [
            ['semi', 'Arihant Electronic Components Pvt Ltd', '27', 'Mumbai', '400004', 'AAECA5501B', 'Jatin Mehta', 'Key Account Manager', '9820055101', 'sales@arihantcomponents.test', 'HDFC Bank', 'Lamington Road', '50200055101001', 'HDFC0005510', '45', '7'],
            ['passive', 'Kaveri Components & Systems', '29', 'Bengaluru', '560002', 'AAFFK5502C', 'Raghav Rao', 'Partner', '9845055102', 'orders@kavericomponents.test', 'Canara Bank', 'S P Road', '0551020000102', 'CNRB0005510', '30', '10'],
            ['pcb', 'Shree Circuits Pvt Ltd', '24', 'Ahmedabad', '382445', 'AAMCS5503D', 'Nirav Patel', 'Sales Manager', '9825055103', 'cam@shreecircuits.test', 'ICICI Bank', 'Vatva GIDC', '005501055103', 'ICIC0000551', '45', '8'],
            ['magnetics', 'Ambica Transformers & Coils', '24', 'Vadodara', '390010', 'AAPFA5504E', 'Bharat Soni', 'Partner', '9825055104', 'works@ambicacoils.test', 'Bank of Baroda', 'Makarpura', '55040400005504', 'BARB0MAKARP', '45', '12'],
            ['cells', 'Voltcell Energy Imports Pvt Ltd', '33', 'Chennai', '600058', 'AAGCV5505F', 'Karthik Subramanian', 'Head – Sales', '9840055105', 'sales@voltcell.test', 'Axis Bank', 'Ambattur', '921020055105', 'UTIB0005510', '30', '30'],
            ['cells2', 'Sunrise Cell Technologies Pvt Ltd', '36', 'Hyderabad', '500037', 'AAQCS5506G', 'Srinivas Reddy', 'Business Manager', '9849055106', 'enquiry@sunrisecells.test', 'HDFC Bank', 'Balanagar', '50200055106001', 'HDFC0005511', '30', '45'],
            ['battery', 'Powerline VRLA Batteries Pvt Ltd', '24', 'Halol', '389350', 'AAHCP5507H', 'Mukesh Rana', 'Sales Manager', '9825055107', 'orders@powerlinevrla.test', 'State Bank of India', 'Halol', '35507055107', 'SBIN0005510', '45', '6'],
            ['battery2', 'Shakti VRLA Industries', '24', 'Rajkot', '360024', 'ABKFS5508J', 'Rajesh Kakadiya', 'Proprietor', '9825055108', 'shaktivrla@mail.test', 'Bank of Baroda', 'Aji GIDC', '55080400005508', 'BARB0AJIGID', '30', '5'],
            ['enclosure', 'Precision Sheet Metal Works', '24', 'Ahmedabad', '382445', 'AAPFP5509K', 'Hasmukh Prajapati', 'Partner', '9825055109', 'precisionsmw@mail.test', 'Kotak Mahindra Bank', 'Vatva', '5509055109', 'KKBK0005510', '30', '8'],
            ['mech', 'Unique Polymers & Die Casting LLP', '24', 'Rajkot', '360021', 'AAJFU5510L', 'Kishor Vaghasiya', 'Partner', '9825055110', 'sales@uniquepolymers.test', 'HDFC Bank', 'Shapar', '50200055110001', 'HDFC0005512', '45', '10'],
            ['wire', 'Gujarat Cables & Conductors Pvt Ltd', '24', 'Changodar', '382213', 'AAGCG5511M', 'Paresh Dave', 'Sales Head', '9825055111', 'orders@gujaratcables.test', 'ICICI Bank', 'Changodar', '005501055111', 'ICIC0000552', '30', '4'],
            ['chem', 'Solderite Chemicals India Pvt Ltd', '27', 'Pune', '411026', 'AASCS5512N', 'Ajit Kulkarni', 'Area Manager', '9822055112', 'sales@solderite.test', 'Bank of Maharashtra', 'Bhosari', '60055112000', 'MAHB0005510', '30', '5'],
            ['pack', 'Om Packaging Industries', '24', 'Sanand', '382110', 'AAOFO5513P', 'Mahesh Thakkar', 'Proprietor', '9825055113', 'ompackaging@mail.test', 'Bank of Baroda', 'Sanand', '55130400005513', 'BARB0SANAND', '30', '3'],
            ['oem', 'Lumen Power Technologies Pvt Ltd', '09', 'Noida', '201305', 'AALCL5514Q', 'Rahul Bansal', 'Channel Manager', '9810055114', 'channel@lumenpower.test', 'Yes Bank', 'Sector 62', '055140200005514', 'YESB0000551', '45', '10'],
            ['oem2', 'Brightway LED Lighting LLP', '07', 'New Delhi', '110020', 'AABFB5515R', 'Sandeep Arora', 'Partner', '9811055115', 'sales@brightwayled.test', 'Punjab National Bank', 'Okhla', '5515000100055150', 'PUNB0055100', '30', '7'],
            ['meter', 'Accumeter Instruments Pvt Ltd', '24', 'Gandhinagar', '382028', 'AAACA5516S', 'Dr. Ketan Vyas', 'Director', '9825055116', 'sales@accumeter.test', 'State Bank of India', 'Sector 11', '35516055116', 'SBIN0005511', '45', '7'],
            ['coater', 'Navrang Powder Coaters', '24', 'Sanand', '382170', 'AAWFN5517T', 'Yogesh Chavda', 'Proprietor', '9825055117', 'navrangcoaters@mail.test', 'Bank of Baroda', 'Sanand', '55170400005517', 'BARB0SANAND', '15', '10'],
            ['spares', 'Techno SMT Spares & Services', '33', 'Chennai', '600096', 'AAXFT5518U', 'Venkatesh Iyer', 'Service Head', '9840055118', 'spares@technosmt.test', 'ICICI Bank', 'Perungudi', '005501055118', 'ICIC0000553', '30', '6'],
            ['transport', 'Sanand Roadlines', '24', 'Sanand', '382110', 'ABZFS5519V', 'Gurmeet Singh', 'Proprietor', '9825055119', 'sanandroadlines@mail.test', 'State Bank of India', 'Sanand', '35519055119', 'SBIN0005512', '15', ''],
        ];

        foreach ($suppliers as [$key, $name, $state, $city, $pin, $pan, $person, $role, $mobile, $email, $bank, $branch, $number, $ifsc, $credit, $lead]) {
            // Accounts onboards suppliers (only it may keep bank details); the administrator checks the GST certificate and the cancelled cheque
            $ledger = $this->ledger(LedgerType::Supplier, $this->people['accounts'], [
                'group' => '2230', 'name' => $name, 'legal_name' => $name, 'gstin' => $this->gstin($state, $pan), 'pan' => $pan, 'email' => $email,
                'credit_days' => $credit, 'lead_time_days' => $lead, 'payment_preferences' => ['NEFT', 'RTGS'],
            ], [
                'addresses' => $this->address($state, 'Unit '.(10 + (int) substr($mobile, -2)).', Industrial Estate', $city, $pin),
                'contacts' => [['id' => '', 'name' => $person, 'designation' => $role, 'phone' => '', 'mobile' => $mobile, 'email' => $email, 'is_primary' => true]],
                'bank' => ['bank_name' => $bank, 'branch' => $branch, 'account_holder' => $name, 'account_type' => 'current', 'account_number' => $number, 'ifsc' => $ifsc],
            ]);
            $this->approveLedger($ledger, $this->people['accounts'], $this->people['admin']);
            $this->ledgers[$key] = $ledger->fresh();
            $this->supplierState[$key] = $state;
        }
    }

    private function customers(): void
    {
        foreach ($this->customerRows() as [$key, $name, $kind, $state, $city, $pin, $pan, $person, $role, $mobile, $email, $credit]) {
            $ledger = $this->ledger(LedgerType::Customer, $this->people['accounts'], [
                'group' => '1160', 'name' => $name, 'legal_name' => $name, 'customer_kind' => $kind, 'gstin' => $pan === '' ? '' : $this->gstin($state, $pan), 'pan' => $pan,
                'email' => $email, 'credit_days' => $credit, 'payment_preferences' => ['NEFT', 'RTGS'],
            ], [
                'addresses' => $this->address($state, $kind === 'b2c' ? 'Hospital Campus, Near Parimal Garden' : 'Plot '.(20 + (int) substr($mobile, -2)).', Business Park', $city, $pin),
                'contacts' => [['id' => '', 'name' => $person, 'designation' => $role, 'phone' => '', 'mobile' => $mobile, 'email' => $email, 'is_primary' => true]],
            ]);
            $this->approveLedger($ledger, $this->people['accounts'], $this->people['admin']);
            $this->ledgers[$key] = $ledger->fresh();
            $this->contacts[$key] = ['person' => $person, 'mobile' => $mobile, 'city' => $city, 'pin' => $pin, 'state' => $state];
        }
    }

    /**
     * [key, name, kind, state, city, PIN, PAN (b2b), contact, designation, mobile, e-mail, credit days]
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: string, 8: string, 9: string, 10: string, 11: string}>
     */
    private function customerRows(): array
    {
        return [
            ['powerzone', 'Power Zone Distributors', 'b2b', '24', 'Ahmedabad', '380009', 'AAPFP3401K', 'Hardik Shah', 'Partner', '9824066101', 'purchase@powerzone.test', '30'],
            ['suryodaya', 'Suryodaya Solar EPC Pvt Ltd', 'b2b', '24', 'Rajkot', '360004', 'AAKCS3402L', 'Chirag Bhalodia', 'Head – Projects', '9824066102', 'projects@suryodayasolar.test', '30'],
            ['sabarmati', 'Sabarmati Urban Power Distribution Ltd', 'b2b', '24', 'Gandhinagar', '382010', 'AADCS3403M', 'R. V. Joshi', 'Superintending Engineer (Metering)', '9824066103', 'metering@sabarmatipower.test', '45'],
            ['marudhar', 'Marudhar Solar Solutions', 'b2b', '08', 'Jaipur', '302020', 'ABEFM3404N', 'Vikram Rathore', 'Partner', '9829066104', 'marudharsolar@mail.test', '30'],
            ['navjeevan', 'Navjeevan Hospital Trust', 'b2c', '24', 'Ahmedabad', '380015', '', 'Dr. Sanjay Bhatt', 'Medical Superintendent', '9824066105', 'admin@navjeevanhospital.test', '30'],
            ['konkan', 'Konkan Power Systems', 'b2b', '27', 'Pune', '411018', 'AAJFK3406P', 'Sachin Gokhale', 'Proprietor', '9822066106', 'konkanpower@mail.test', '30'],
            ['skyline', 'Skyline IT Parks Pvt Ltd', 'b2b', '27', 'Mumbai', '400093', 'AAKCS3407Q', 'Farhan Khan', 'Facility Head', '9820066107', 'facilities@skylineitparks.test', '30'],
            ['chargegrid', 'ChargeGrid Mobility Pvt Ltd', 'b2b', '27', 'Mumbai', '400076', 'AAICC3408R', 'Aditi Deshpande', 'Head – Network Rollout', '9820066108', 'rollout@chargegrid.test', '30'],
            ['capital', 'Capital Electricals & Traders', 'b2b', '07', 'New Delhi', '110020', 'AAFFC3409S', 'Manish Goel', 'Partner', '9811066109', 'capitalelectricals@mail.test', '30'],
            ['ncrinfra', 'NCR Smart Infra Pvt Ltd', 'b2b', '06', 'Gurugram', '122002', 'AAHCN3410T', 'Vivek Yadav', 'Project Manager', '9810066110', 'projects@ncrsmartinfra.test', '45'],
            ['ganga', 'Ganga Solar Energy', 'b2b', '09', 'Lucknow', '226010', 'ABGFG3411U', 'Alok Srivastava', 'Proprietor', '9839066111', 'gangasolar@mail.test', '30'],
            ['deccan', 'Deccan Power Solutions', 'b2b', '29', 'Bengaluru', '560058', 'AAMFD3412V', 'Suresh Gowda', 'Partner', '9845066112', 'deccanpower@mail.test', '30'],
            ['svtech', 'Silicon Valley Tech Park Pvt Ltd', 'b2b', '29', 'Bengaluru', '560103', 'AAKCS3413W', 'Ramesh Hegde', 'Head – Facilities', '9845066113', 'facilities@svtechpark.test', '30'],
            ['coromandel', 'Coromandel Renewables Pvt Ltd', 'b2b', '33', 'Chennai', '600032', 'AAJCC3414X', 'Lakshmi Narayanan', 'Procurement Manager', '9840066114', 'procurement@coromandelre.test', '30'],
            ['aryan', 'Aryan Electric Vehicles Pvt Ltd', 'b2b', '24', 'Sanand', '382110', 'AAQCA3415Y', 'Rohan Malhotra', 'Head – Supply Chain', '9824066115', 'scm@aryanev.test', '45'],
            ['towerinfra', 'Pinnacle Tower Infra Pvt Ltd', 'b2b', '24', 'Ahmedabad', '380054', 'AAPCP3416Z', 'Nitin Agrawal', 'Head – Energy', '9824066116', 'energy@pinnacletower.test', '45'],
        ];
    }

    private function banksAndAccounts(): void
    {
        $accounts = $this->people['accounts'];
        $admin = $this->people['admin'];

        foreach ([
            ['hdfc', 'HDFC Bank – Current A/c 4471', 'HDFC Bank', 'Navrangpura, Ahmedabad', '50200044710001', 'HDFC0000447'],
            ['icici', 'ICICI Bank – Cash Credit A/c 8820', 'ICICI Bank', 'C G Road, Ahmedabad', '000805088200', 'ICIC0000008'],
        ] as [$key, $name, $bank, $branch, $number, $ifsc]) {
            $ledger = $this->ledger(LedgerType::Bank, $accounts, ['group' => '1110', 'name' => $name], ['bank' => [
                'bank_name' => $bank, 'branch' => $branch, 'account_holder' => 'Navtej Electronics Pvt Ltd', 'account_type' => 'current', 'account_number' => $number, 'ifsc' => $ifsc,
            ]]);
            $this->approveLedger($ledger, $accounts, $admin);
            $this->ledgers[$key] = $ledger->fresh();
        }

        // [key, type, group, name]
        foreach ([
            ['cash', LedgerType::Cash, '1120', 'Cash in Hand – Head Office'], ['petty_snd', LedgerType::Cash, '1120', 'Petty Cash – Sanand Factory'],
            ['share_capital', LedgerType::General, '2100', 'Share Capital'], ['reserve', LedgerType::General, '2110', 'General Reserve'], ['loan', LedgerType::General, '2320', 'Term Loan – SIDBI (factory expansion)'],
            ['plant_machinery', LedgerType::General, '1200', 'Plant & Machinery – SMT line and test equipment'], ['deposits', LedgerType::General, '1130', 'Security Deposits (GIDC, electricity)'],
            ['sales', LedgerType::General, '3300', 'Sales – Manufactured Goods'], ['sales_traded', LedgerType::General, '3300', 'Sales – Traded Goods'],
            ['out_cgst', LedgerType::General, '2210', 'Output CGST'], ['out_sgst', LedgerType::General, '2210', 'Output SGST'], ['out_igst', LedgerType::General, '2210', 'Output IGST'],
            ['in_cgst', LedgerType::General, '2210', 'Input CGST'], ['in_sgst', LedgerType::General, '2210', 'Input SGST'], ['in_igst', LedgerType::General, '2210', 'Input IGST'],
            ['tds_payable', LedgerType::General, '2210', 'TDS Payable (194C / 194J)'], ['round_off', LedgerType::General, '4200', 'Round Off'],
            ['purchase', LedgerType::Expense, '4300', 'Purchase – Components & Raw Material'], ['purchase_traded', LedgerType::Expense, '4300', 'Purchase – Traded Goods'],
            ['job_work', LedgerType::Expense, '4100', 'Job Work Charges (powder coating)'], ['wages', LedgerType::Expense, '4100', 'Factory Wages'],
            ['power', LedgerType::Expense, '4100', 'Factory Power & Fuel'], ['freight_in', LedgerType::Expense, '4100', 'Freight Inward'],
            ['freight_out', LedgerType::Expense, '4200', 'Freight & Courier Outward'], ['salaries', LedgerType::Expense, '4200', 'Staff Salaries'],
            ['rent', LedgerType::Expense, '4200', 'Office & Warehouse Rent'], ['promotion', LedgerType::Expense, '4200', 'Sales Promotion & Dealer Meets'],
            ['warranty', LedgerType::Expense, '4200', 'Warranty & Service Expenses'], ['repairs', LedgerType::Expense, '4200', 'Repairs & Maintenance – Machinery'],
        ] as [$key, $type, $group, $name]) {
            $ledger = $this->ledger($type, $accounts, ['group' => $group, 'name' => $name]);
            $this->approveLedger($ledger, $accounts, $admin);
            $this->ledgers[$key] = $ledger->fresh();
        }
    }

    // ---- items --------------------------------------------------------------------------------------------------------------

    /**
     * [code, name, group, base unit, HSN, GST %, standard cost per base unit, [[alternative unit, factor]], tracking (none | lot | expiry), shelf life in days,
     * PO tolerance %, list price at Ahmedabad ('' = not sold)].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: list<array{0: string, 1: string}>, 8: string, 9: int, 10: string, 11: string}>
     */
    public static function catalogue(): array
    {
        return [
            // finished goods: lot-tracked (the production lot / the supplier's date code)
            ['UPS-1K', 'Online UPS 1 kVA (internal 3 × 12 V 9 Ah batteries)', 'EL-UPS', 'NOS', '8504', '18', '9800', [], 'lot', 0, '0', '15500'],
            ['UPS-3K', 'Online UPS 3 kVA tower (external battery bank)', 'EL-UPS', 'NOS', '8504', '18', '24500', [], 'lot', 0, '0', '38900'],
            ['UPS-10K', 'Online UPS 10 kVA, three-phase in / single-phase out', 'EL-UPS', 'NOS', '8504', '18', '92000', [], 'lot', 0, '0', '148000'],
            ['SMPS-24V', 'SMPS 24 V 10 A, DIN-rail mount', 'EL-UPS', 'NOS', '8504', '18', '1100', [], 'lot', 0, '0', '1850'],
            ['INV-H3K', 'Hybrid Solar Inverter 3 kW (MPPT 80 A)', 'EL-SOL', 'NOS', '8504', '5', '21500', [], 'lot', 0, '0', '32500'],
            ['INV-H5K', 'Hybrid Solar Inverter 5 kW (dual MPPT)', 'EL-SOL', 'NOS', '8504', '5', '33500', [], 'lot', 0, '0', '52500'],
            ['BAT-LFP48', 'LiFePO4 Battery Pack 48 V 100 Ah, rack-mount with BMS', 'EL-BAT', 'NOS', '8507', '18', '78000', [], 'lot', 0, '0', '112000'],
            ['BAT-LFP12', 'LiFePO4 Battery 12.8 V 100 Ah', 'EL-BAT', 'NOS', '8507', '18', '17000', [], 'lot', 0, '0', '26500'],
            ['LED-SL90', 'LED Street Light 90 W, IP66, 130 lm/W', 'EL-LED', 'NOS', '9405', '18', '2650', [], 'lot', 0, '0', '4200'],
            ['LED-FL150', 'LED Flood Light 150 W, IP66', 'EL-LED', 'NOS', '9405', '18', '3900', [], 'lot', 0, '0', '6100'],
            ['LED-DRV100', 'LED Driver 100 W constant current, IP67', 'EL-LED', 'NOS', '8504', '18', '520', [], 'lot', 0, '0', '820'],
            ['MTR-1P', 'Smart Energy Meter, single phase, NB-IoT', 'EL-MTR', 'NOS', '9028', '18', '1350', [], 'lot', 0, '0', '2150'],
            ['MTR-3P', 'Smart Energy Meter, three phase, CT-operated', 'EL-MTR', 'NOS', '9028', '18', '3150', [], 'lot', 0, '0', '4900'],
            ['EVC-7K', 'AC EV Charger 7.4 kW, Type 2, OCPP 1.6J', 'EL-EVC', 'NOS', '8504', '18', '24000', [], 'lot', 0, '0', '39000'],
            // sub-assemblies made on the SMT line
            ['PCBA-UPS1K', 'Control PCBA – UPS 1 kVA', 'EL-SUB', 'NOS', '8504', '18', '', [], 'none', 0, '0', ''],
            ['PCBA-UPS3K', 'Control & power PCBA – UPS 3 kVA', 'EL-SUB', 'NOS', '8504', '18', '', [], 'none', 0, '0', ''],
            ['PCBA-INV', 'Control card – hybrid inverter', 'EL-SUB', 'NOS', '8504', '18', '', [], 'none', 0, '0', ''],
            ['PCBA-BMS16', 'BMS board 16S 100 A', 'EL-SUB', 'NOS', '8507', '18', '', [], 'none', 0, '0', ''],
            ['PCBA-MTR1P', 'Main board – single-phase smart meter', 'EL-SUB', 'NOS', '9028', '18', '', [], 'none', 0, '0', ''],
            // semiconductors and modules
            ['IC-STM32G0', 'Microcontroller STM32G0, LQFP48', 'EL-SEM', 'NOS', '8542', '18', '95', [], 'none', 0, '0', ''],
            ['IC-STM32F4', 'Microcontroller STM32F4, LQFP100', 'EL-SEM', 'NOS', '8542', '18', '640', [], 'none', 0, '0', ''],
            ['IC-ADE7953', 'Energy metering IC, single phase', 'EL-SEM', 'NOS', '8542', '18', '210', [], 'none', 0, '0', ''],
            ['SEM-MOS100', 'MOSFET 100 V 120 A, TO-220', 'EL-SEM', 'NOS', '8541', '18', '48', [], 'none', 0, '0', ''],
            ['SEM-IGBT40', 'IGBT 650 V 40 A, TO-247', 'EL-SEM', 'NOS', '8541', '18', '165', [], 'none', 0, '0', ''],
            ['SEM-GDRV', 'Isolated gate driver IC', 'EL-SEM', 'NOS', '8542', '18', '38', [], 'none', 0, '0', ''],
            ['SEM-BRG', 'Bridge rectifier 35 A 1000 V', 'EL-SEM', 'NOS', '8541', '18', '62', [], 'none', 0, '0', ''],
            ['SEM-LED90', 'LED module 90 W (SMD 5050 on MCPCB)', 'EL-SEM', 'NOS', '8541', '18', '620', [], 'none', 0, '0', ''],
            ['MOD-NBIOT', 'NB-IoT communication module', 'EL-SEM', 'NOS', '8517', '18', '520', [], 'none', 0, '0', ''],
            // passive components
            ['PAS-RES0603', 'Chip resistor 0603, assorted values (reel of 5,000)', 'EL-PAS', 'NOS', '8533', '18', '0.12', [['ROLL', '5000']], 'none', 0, '0', ''],
            ['PAS-CAP0603', 'MLCC 0603, assorted values (reel of 4,000)', 'EL-PAS', 'NOS', '8532', '18', '0.35', [['ROLL', '4000']], 'none', 0, '0', ''],
            ['PAS-ELC470', 'Electrolytic capacitor 470 µF 450 V', 'EL-PAS', 'NOS', '8532', '18', '68', [], 'none', 0, '0', ''],
            ['PAS-ELC1000', 'Electrolytic capacitor 1000 µF 63 V', 'EL-PAS', 'NOS', '8532', '18', '14', [], 'none', 0, '0', ''],
            ['PAS-FILM', 'Film capacitor 2.2 µF 450 V', 'EL-PAS', 'NOS', '8532', '18', '22', [], 'none', 0, '0', ''],
            // bare boards
            ['PCB-UPS1K', 'Bare PCB – UPS 1 kVA control (FR4, 2 layers)', 'EL-PCB', 'NOS', '8534', '18', '85', [], 'none', 0, '2', ''],
            ['PCB-UPS3K', 'Bare PCB – UPS 3 kVA (FR4, 4 layers)', 'EL-PCB', 'NOS', '8534', '18', '240', [], 'none', 0, '2', ''],
            ['PCB-INV', 'Bare PCB – inverter control (FR4, 4 layers)', 'EL-PCB', 'NOS', '8534', '18', '210', [], 'none', 0, '2', ''],
            ['PCB-MTR', 'Bare PCB – meter main board (FR4, 2 layers)', 'EL-PCB', 'NOS', '8534', '18', '32', [], 'none', 0, '2', ''],
            ['PCB-DRV', 'Bare PCB – LED driver (aluminium core)', 'EL-PCB', 'NOS', '8534', '18', '18', [], 'none', 0, '2', ''],
            ['PCB-BMS', 'Bare PCB – BMS 16S (4 layers, 2 oz copper)', 'EL-PCB', 'NOS', '8534', '18', '280', [], 'none', 0, '2', ''],
            // magnetics
            ['MAG-TRF1K', 'Power transformer 1 kVA', 'EL-MAG', 'NOS', '8504', '18', '1650', [], 'none', 0, '0', ''],
            ['MAG-TRF3K', 'Power transformer 3 kVA', 'EL-MAG', 'NOS', '8504', '18', '4200', [], 'none', 0, '0', ''],
            ['MAG-IND', 'Toroidal inductor 2 mH 20 A', 'EL-MAG', 'NOS', '8504', '18', '145', [], 'none', 0, '0', ''],
            ['MAG-CT', 'Current transformer 100 A', 'EL-MAG', 'NOS', '8504', '18', '85', [], 'none', 0, '0', ''],
            // cells and batteries: they have a shelf life
            ['CEL-LFP100', 'LiFePO4 prismatic cell 3.2 V 100 Ah', 'EL-CEL', 'NOS', '8507', '18', '3600', [], 'expiry', 365, '1', ''],
            ['BAT-VRLA9', 'VRLA battery 12 V 9 Ah', 'EL-CEL', 'NOS', '8507', '18', '820', [], 'expiry', 180, '2', ''],
            // enclosures and mechanical parts
            ['MEC-ENC1K', 'Enclosure – UPS 1 kVA, powder coated', 'EL-MEC', 'NOS', '7326', '18', '480', [], 'none', 0, '0', ''],
            ['MEC-ENC3K-RAW', 'Enclosure – UPS 3 kVA tower, MS fabricated (uncoated)', 'EL-MEC', 'NOS', '7326', '18', '820', [], 'none', 0, '0', ''],
            ['MEC-ENC3K', 'Enclosure – UPS 3 kVA tower, powder coated (from the coater)', 'EL-MEC', 'NOS', '7326', '18', '', [], 'none', 0, '0', ''],
            ['MEC-ENCINV', 'Enclosure – hybrid inverter, wall mount', 'EL-MEC', 'NOS', '7326', '18', '980', [], 'none', 0, '0', ''],
            ['MEC-ENCMTR', 'Meter casing, polycarbonate with sealable cover', 'EL-MEC', 'NOS', '3926', '18', '95', [], 'none', 0, '0', ''],
            ['MEC-HSK', 'Aluminium heat sink 200 mm', 'EL-MEC', 'NOS', '7616', '18', '160', [], 'none', 0, '0', ''],
            ['MEC-FAN', 'DC fan 80 mm 12 V, ball bearing', 'EL-MEC', 'NOS', '8414', '18', '75', [], 'none', 0, '0', ''],
            ['MEC-LEDHSG', 'Street light housing, die-cast aluminium, with lens', 'EL-MEC', 'NOS', '9405', '18', '980', [], 'none', 0, '0', ''],
            ['MEC-BATBOX', 'Battery cabinet 48 V, 19-inch rack', 'EL-MEC', 'NOS', '7326', '18', '6200', [], 'none', 0, '0', ''],
            // connectors, wire and busbar
            ['CON-TB', 'Terminal block 4-way 30 A', 'EL-CON', 'NOS', '8536', '18', '28', [], 'none', 0, '0', ''],
            ['CON-IEC', 'IEC C14 inlet with fuse holder', 'EL-CON', 'NOS', '8536', '18', '42', [], 'none', 0, '0', ''],
            ['WIR-CU25', 'FR copper wire 2.5 sq mm (90 m coil)', 'EL-CON', 'MTR', '8544', '18', '28', [['ROLL', '90']], 'none', 0, '0', ''],
            ['WIR-BUS', 'Copper busbar 25 × 3 mm', 'EL-CON', 'KG', '7407', '18', '920', [], 'none', 0, '0', ''],
            // solder and chemicals
            ['CHM-SPASTE', 'Solder paste SAC305, type 4 (500 g jar)', 'EL-CHM', 'GM', '3810', '18', '3.40', [['KG', '1000']], 'expiry', 180, '0', ''],
            ['CHM-SPASTE-LT', 'Low-temperature solder paste Sn42Bi58 (trial lot)', 'EL-CHM', 'GM', '3810', '18', '4.20', [['KG', '1000']], 'expiry', 180, '0', ''],
            ['CHM-WIRE', 'Solder wire SAC0307, 0.8 mm', 'EL-CHM', 'KG', '8003', '18', '2450', [], 'none', 0, '0', ''],
            ['CHM-COAT', 'Conformal coating, acrylic', 'EL-CHM', 'LTR', '3208', '18', '2900', [], 'expiry', 365, '0', ''],
            // packing
            ['PKG-CTN1K', 'Carton 5-ply – UPS 1 kVA', 'EL-PKG', 'NOS', '4819', '18', '68', [], 'none', 0, '0', ''],
            ['PKG-CTNINV', 'Carton 7-ply – inverter / UPS 3 kVA', 'EL-PKG', 'NOS', '4819', '18', '110', [], 'none', 0, '0', ''],
            ['PKG-EPE', 'EPE foam corner set', 'EL-PKG', 'NOS', '3921', '18', '35', [], 'none', 0, '0', ''],
            // machine spares
            ['SPR-NOZZLE', 'Pick-and-place nozzle, type 504', 'EL-SPR', 'NOS', '8486', '18', '1450', [], 'none', 0, '0', ''],
            ['SPR-FEEDER', 'Tape feeder 8 mm', 'EL-SPR', 'NOS', '8486', '18', '9800', [], 'none', 0, '0', ''],
            ['SPR-HEATER', 'Reflow oven heater element 3 kW', 'EL-SPR', 'NOS', '8516', '18', '6400', [], 'none', 0, '0', ''],
            ['SPR-FILTER', 'Compressor air filter element', 'EL-SPR', 'NOS', '8421', '18', '850', [], 'none', 0, '0', ''],
        ];
    }

    private function items(): void
    {
        $items = app(ItemService::class);
        $workflow = app(ItemWorkflow::class);
        $purchase = $this->people['purchase'];
        $store = $this->people['store'];
        $accounts = $this->people['accounts'];

        // reorder levels per branch, in base units: [code => [[branch, minimum, reorder level, maximum]]]
        $levels = [
            'CEL-LFP100' => [['SND', '160', '640', '2400']], 'BAT-VRLA9' => [['SND', '300', '900', '3000']], 'SEM-IGBT40' => [['SND', '200', '600', '2400']],
            'PCB-MTR' => [['SND', '300', '1200', '3000']], 'PCB-UPS1K' => [['SND', '100', '300', '900']], 'MOD-NBIOT' => [['SND', '200', '600', '2500']],
            'IC-STM32G0' => [['SND', '300', '800', '3000']], 'CHM-SPASTE' => [['SND', '3000', '8000', '30000']], 'PKG-CTN1K' => [['SND', '100', '300', '900']],
            'MAG-TRF1K' => [['SND', '60', '300', '900']], 'SPR-NOZZLE' => [['SND', '10', '20', '60']], 'SPR-HEATER' => [['SND', '1', '2', '6']],
            'UPS-1K' => [['AHD', '20', '40', '150'], ['MUM', '20', '40', '150'], ['DEL', '15', '30', '100'], ['BLR', '15', '30', '100']],
            'INV-H5K' => [['AHD', '10', '20', '60'], ['DEL', '5', '10', '40']], 'BAT-LFP48' => [['SND', '10', '20', '80']], 'UPS-3K' => [['BLR', '10', '20', '60']],
        ];

        foreach (self::catalogue() as [$code, $name, $group, $unit, $hsn, $gst, $cost, $alt, $tracking, $shelfLife, $tolerance]) {
            $item = $items->savePurchaseStage(null, [
                'item' => [
                    'name' => $name, 'description' => '', 'item_group_id' => (string) ItemGroup::query()->where('code', $group)->value('id'),
                    'base_unit_id' => $this->unit($unit), 'po_tolerance_percent' => $tolerance, 'hsn_code' => $hsn, 'gst_rate' => $gst, 'brand_id' => '', 'standard_cost' => $cost,
                ],
                'uoms' => array_map(fn (array $u) => ['id' => '', 'unit_id' => $this->unit($u[0]), 'factor' => $u[1]], $alt),
            ], $purchase);
            $workflow->sendToInventory($item, $purchase);
            $items->saveInventoryStage($item->fresh(), [
                'inventory' => ['code' => $code, 'tracking' => $tracking === 'none' ? 'none' : 'batch', 'has_expiry' => $tracking === 'expiry', 'shelf_life_days' => $shelfLife > 0 ? (string) $shelfLife : ''],
                'aliases' => [],
                'locations' => array_map(fn (array $l) => ['id' => '', 'location_id' => (string) $this->sites[$l[0]]->id, 'minimum_stock' => $l[1], 'reorder_level' => $l[2], 'maximum_stock' => $l[3]], $levels[$code] ?? []),
            ], $store);
            $workflow->submit($item->fresh(), $store);
            $workflow->approve($item->fresh(), $accounts, 'HSN, GST rate and units checked against the supplier’s invoice and the drawing');
        }
    }

    /** A price list per branch for everything sold, from four months back: entered by Accounts, approved by the administrator. */
    private function rates(): void
    {
        $maintenance = app(RateMaintenance::class);
        $approvals = app(ApprovalService::class);
        $from = $this->today->subDays(120)->startOfMonth()->toDateString();

        foreach (self::catalogue() as $row) {
            if ($row[11] === '') {
                continue;
            }

            $item = $this->item($row[0]);

            foreach ($this->sites as $branch => $location) {
                $rate = $maintenance->save(null, ['rate' => [
                    'item_id' => (string) $item->id, 'location_id' => (string) $location->id, 'unit_id' => (string) $item->base_unit_id, 'price_list_id' => '',
                    'rate' => $this->price($row[0], $branch), 'effective_from' => $from, 'effective_to' => '', 'remarks' => 'Dealer price list 2026-27',
                ]], $this->people['accounts']);
                $approvals->submit($rate, $this->people['accounts']);
                $approvals->approve($rate->fresh(), $this->people['admin'], 'As per the price circular signed by the MD');
            }
        }
    }

    private function costCentres(): void
    {
        Auth::setUser($this->people['accounts']);

        foreach ([
            ['HO-OVH', 'Head office overheads', 'AHD'], ['SAL-GUJ', 'Sales – Gujarat', 'AHD'], ['SAL-OEM', 'Sales – OEM (factory)', 'SND'], ['SERVICE', 'Service & warranty', 'AHD'],
            ['BR-MUM', 'Mumbai branch', 'MUM'], ['BR-DEL', 'Delhi branch', 'DEL'], ['BR-BLR', 'Bengaluru branch', 'BLR'],
            ['FAC-SMT', 'Factory – SMT line', 'SND'], ['FAC-ASSY', 'Factory – assembly & test', 'SND'], ['FAC-STR', 'Factory – stores', 'SND'],
        ] as [$code, $name, $site]) {
            $this->centres[$code] = CostCenter::query()->create(['code' => $code, 'name' => $name, 'location_id' => $this->sites[$site]->id]);
        }

        Auth::forgetUser();
    }

    /** The field team (four BDEs) and the inside-sales desk, both under the Head of Sales, from six months back. */
    private function salesTeams(): void
    {
        $teams = app(SalesTeamService::class);
        $head = $this->people['sales'];
        $since = $this->today->subMonths(6)->startOfMonth()->toDateString();

        foreach ([['FIELD', 'Field sales – all branches', ['bde_ahd', 'bde_mum', 'bde_del', 'bde_blr']], ['INSIDE', 'Inside sales (calls)', ['tele']]] as [$code, $name, $members]) {
            $team = $teams->saveTeam(null, ['team' => ['code' => $code, 'name' => $name, 'manager_user_id' => (string) $head->id, 'status' => 'active']], $head);

            foreach ($members as $member) {
                $teams->addMember($team, $this->people[$member]->id, $since, $head);
            }
        }
    }

    /**
     * Multi-level bills: each control board (PCBA) from its components on the SMT line, and each product from its board, magnetics, cells, enclosure and
     * packing. Made by Production, approved by the administrator.
     */
    private function billsOfMaterials(): void
    {
        // [code, item, output quantity, [[component, quantity per output (base units), scrap %]], remarks]
        $bills = [
            ['BOM-PCBA-UPS1K', 'PCBA-UPS1K', '1', [['IC-STM32G0', '1', '0'], ['SEM-MOS100', '8', '0'], ['SEM-GDRV', '2', '0'], ['SEM-BRG', '1', '0'], ['PAS-RES0603', '90', '2'], ['PAS-CAP0603', '60', '2'],
                ['PAS-ELC1000', '3', '0'], ['PAS-ELC470', '1', '0'], ['PCB-UPS1K', '1', '0'], ['CHM-SPASTE', '12', '3'], ['CON-TB', '2', '0']], 'SMT top + bottom, wave for the through-hole parts; rev. C'],
            ['BOM-UPS1K', 'UPS-1K', '1', [['PCBA-UPS1K', '1', '0'], ['MAG-TRF1K', '1', '0'], ['BAT-VRLA9', '3', '0'], ['MEC-ENC1K', '1', '0'], ['MEC-FAN', '1', '0'], ['CON-IEC', '1', '0'],
                ['WIR-CU25', '2', '0'], ['PKG-CTN1K', '1', '0'], ['PKG-EPE', '1', '0']], 'Final assembly, 4 h burn-in at 80 % load'],
            ['BOM-PCBA-UPS3K', 'PCBA-UPS3K', '1', [['IC-STM32F4', '1', '0'], ['SEM-IGBT40', '6', '0'], ['SEM-GDRV', '3', '0'], ['SEM-BRG', '2', '0'], ['PAS-RES0603', '140', '2'], ['PAS-CAP0603', '95', '2'],
                ['PAS-ELC470', '4', '0'], ['PAS-FILM', '4', '0'], ['PCB-UPS3K', '1', '0'], ['MAG-IND', '2', '0'], ['CHM-SPASTE', '18', '3'], ['CON-TB', '3', '0']], 'Rev. B; IGBTs on the heat sink at final assembly'],
            ['BOM-UPS3K', 'UPS-3K', '1', [['PCBA-UPS3K', '1', '0'], ['MAG-TRF3K', '1', '0'], ['MEC-ENC3K', '1', '0'], ['MEC-FAN', '2', '0'], ['MEC-HSK', '2', '0'], ['CON-IEC', '1', '0'],
                ['CON-TB', '2', '0'], ['WIR-CU25', '3', '0'], ['PKG-CTNINV', '1', '0'], ['PKG-EPE', '2', '0']], 'Final assembly; battery bank supplied by the customer'],
            ['BOM-PCBA-INV', 'PCBA-INV', '1', [['IC-STM32F4', '1', '0'], ['SEM-IGBT40', '4', '0'], ['SEM-MOS100', '8', '0'], ['SEM-GDRV', '4', '0'], ['PAS-RES0603', '160', '2'], ['PAS-CAP0603', '110', '2'],
                ['PAS-ELC470', '3', '0'], ['PAS-FILM', '2', '0'], ['PCB-INV', '1', '0'], ['MAG-IND', '3', '0'], ['CHM-SPASTE', '20', '3']], 'Common to the 3 kW and 5 kW inverters; firmware v2.4'],
            ['BOM-INVH5K', 'INV-H5K', '1', [['PCBA-INV', '1', '0'], ['MEC-ENCINV', '1', '0'], ['MEC-HSK', '2', '0'], ['MEC-FAN', '2', '0'], ['CON-TB', '3', '0'], ['WIR-CU25', '2', '0'],
                ['PKG-CTNINV', '1', '0'], ['PKG-EPE', '2', '0']], '5 kW build: two heat sinks, two fans'],
            ['BOM-INVH3K', 'INV-H3K', '1', [['PCBA-INV', '1', '0'], ['MEC-ENCINV', '1', '0'], ['MEC-HSK', '1', '0'], ['MEC-FAN', '1', '0'], ['CON-TB', '3', '0'], ['WIR-CU25', '2', '0'],
                ['PKG-CTNINV', '1', '0'], ['PKG-EPE', '2', '0']], '3 kW build'],
            ['BOM-PCBA-BMS16', 'PCBA-BMS16', '1', [['IC-STM32G0', '1', '0'], ['SEM-MOS100', '12', '0'], ['SEM-GDRV', '2', '0'], ['PAS-RES0603', '120', '2'], ['PAS-CAP0603', '70', '2'], ['PAS-ELC1000', '2', '0'],
                ['PCB-BMS', '1', '0'], ['CHM-SPASTE', '15', '3'], ['CON-TB', '2', '0']], '16S, 100 A continuous; CAN and RS485'],
            ['BOM-BATLFP48', 'BAT-LFP48', '1', [['CEL-LFP100', '16', '0'], ['PCBA-BMS16', '1', '0'], ['MEC-BATBOX', '1', '0'], ['WIR-BUS', '2.5', '0'], ['CON-TB', '2', '0']], '16 cells in series, matched within 5 mV'],
            ['BOM-PCBA-MTR1P', 'PCBA-MTR1P', '1', [['IC-STM32G0', '1', '0'], ['IC-ADE7953', '1', '0'], ['PAS-RES0603', '45', '2'], ['PAS-CAP0603', '35', '2'], ['PAS-ELC1000', '1', '0'], ['PCB-MTR', '1', '0'],
                ['CHM-SPASTE', '5', '3']], 'Class 1.0 meter board'],
            ['BOM-MTR1P', 'MTR-1P', '1', [['PCBA-MTR1P', '1', '0'], ['MEC-ENCMTR', '1', '0'], ['MAG-CT', '1', '0'], ['MOD-NBIOT', '1', '0'], ['CON-TB', '1', '0']], 'Calibrated on the meter test bench before sealing'],
            ['BOM-LEDDRV100', 'LED-DRV100', '1', [['PCB-DRV', '1', '0'], ['SEM-MOS100', '2', '0'], ['SEM-BRG', '1', '0'], ['PAS-ELC470', '1', '0'], ['PAS-CAP0603', '20', '2'], ['PAS-RES0603', '30', '2'],
                ['MAG-IND', '1', '0'], ['CHM-COAT', '0.02', '0'], ['CHM-WIRE', '0.004', '0']], 'Potted, IP67; conformal coat before potting'],
            ['BOM-LEDSL90', 'LED-SL90', '1', [['SEM-LED90', '1', '0'], ['MEC-LEDHSG', '1', '0'], ['LED-DRV100', '1', '0'], ['CON-TB', '1', '0'], ['WIR-CU25', '1.5', '0']], 'Street light assembly with our own 100 W driver'],
        ];

        $this->at($this->today->subDays(105)->setTime(11, 0), function () use ($bills) {
            foreach ($bills as [$code, $item, $output, $components, $remarks]) {
                $bom = app(BomService::class)->create([
                    'code' => $code, 'item_id' => (string) $this->item($item)->id, 'output_quantity' => $output, 'remarks' => $remarks,
                    'items' => array_map(fn (array $c) => ['item_id' => (string) $this->item($c[0])->id, 'quantity' => $c[1], 'scrap_percent' => $c[2]], $components),
                ], $this->people['production']);
                app(ApprovalService::class)->submit($bom, $this->people['production']);
                app(ApprovalService::class)->approve($bom->fresh(), $this->people['admin'], 'Checked against the engineering BOM and the drawings');
                $this->boms[$code] = $bom->fresh();
            }
        });
    }

    private function inspectionPlans(): void
    {
        $qa = $this->people['qa'];
        $check = fn (string $name, bool $critical, string $method) => ['name' => $name, 'kind' => 'check', 'unit_text' => '', 'min_value' => '', 'max_value' => '', 'is_critical' => $critical, 'method' => $method];
        $measure = fn (string $name, string $unit, string $min, string $max, bool $critical, string $method) => ['name' => $name, 'kind' => 'measure', 'unit_text' => $unit, 'min_value' => $min, 'max_value' => $max, 'is_critical' => $critical, 'method' => $method];

        // [key, code, name, item, stage, remarks, checks]
        $plans = [
            ['cells', 'QP-CEL-IN', 'LiFePO4 cells – incoming inspection', 'CEL-LFP100', 'incoming', 'Sample of 32 cells per lot; capacity test on 4 cells at 0.5C', [
                $measure('Open-circuit voltage', 'V', '3.25', '3.35', true, 'DMM, every sampled cell'), $measure('AC internal resistance', 'mΩ', '', '0.35', true, '1 kHz IR meter'),
                $measure('Capacity at 0.5C (4 cells)', 'Ah', '100', '', true, 'Cell cycler'), $check('No swelling, leakage or terminal damage', false, 'Visual'),
            ]],
            ['vrla', 'QP-VRLA-IN', 'VRLA batteries 12 V 9 Ah – incoming inspection', 'BAT-VRLA9', 'incoming', 'Sample of 20 per lot; reject a lot older than 3 months', [
                $measure('Open-circuit voltage', 'V', '12.6', '13.2', true, 'DMM'), $check('Date code within 3 months', true, 'Label'), $check('Case and terminals undamaged', false, 'Visual'),
            ]],
            ['aoi', 'QP-PCBA-AOI', 'UPS 1 kVA control PCBA – AOI and visual', 'PCBA-UPS1K', 'in_process', 'Every board through AOI; 10 boards a lot to IPC-A-610 class 2 visual', [
                $measure('AOI defects per 100 boards (after touch-up)', 'nos', '', '2', true, 'AOI report'), $check('Solder joints to IPC-A-610 class 2 (sample)', true, 'Microscope'),
            ]],
            ['ups', 'QP-UPS1K-FQC', 'Online UPS 1 kVA – final quality check', 'UPS-1K', 'final', 'Every unit on the ATE bench; 5 units a lot for backup time', [
                $measure('Output voltage on battery', 'V', '225', '235', true, 'ATE'), $measure('Backup time at full load (sample)', 'min', '12', '', true, 'Load bank'),
                $measure('Efficiency AC–AC', '%', '88', '', false, 'Power analyser'), $check('Hi-pot 1.5 kV for 1 minute', true, 'Hi-pot tester'), $check('Burn-in 4 h at 80 % load', true, 'Burn-in room'),
            ]],
            ['meter', 'QP-MTR1P-FQC', 'Smart meter single phase – final quality check', 'MTR-1P', 'final', 'Every meter on the test bench (accuracy class 1.0)', [
                $measure('Error at Ib, unity power factor', '%', '-1.0', '1.0', true, 'Meter test bench'), $measure('Error at 5 % Ib', '%', '-1.5', '1.5', false, 'Meter test bench'),
                $check('NB-IoT registration and data push', true, 'Head-end test server'), $check('Magnet tamper detected and logged', false, 'Tamper jig'),
            ]],
        ];

        $this->at($this->today->subDays(104)->setTime(12, 0), function () use ($plans, $qa) {
            Auth::setUser($qa);

            foreach ($plans as [$key, $code, $name, $item, $stage, $remarks, $checks]) {
                $plan = app(InspectionPlanService::class)->create(['code' => $code, 'name' => $name, 'item_id' => (string) $this->item($item)->id, 'stage' => $stage, 'remarks' => $remarks, 'items' => $checks], $qa);
                app(ApprovalService::class)->submit($plan, $qa);
                app(ApprovalService::class)->approve($plan->fresh(), $this->people['admin'], 'Acceptance criteria agreed with R&D');
                $this->plans[$key] = $plan->fresh();
            }

            Auth::forgetUser();
        });
    }

    private function factoryAssets(): void
    {
        $maintenance = $this->people['maintenance'];

        $this->at($this->today->subDays(106)->setTime(10, 0), function () use ($maintenance) {
            $assets = app(AssetService::class);

            // [code, name, category, make / model, criticality, installed, cost centre]
            foreach ([
                ['SMT-PNP-01', 'SMT pick-and-place machine (12 heads)', 'machine', '12-head chip shooter, 40,000 cph', 'high', '2024-06-15', 'FAC-SMT'],
                ['SMT-PRN-01', 'Automatic stencil printer', 'machine', 'Vision-aligned, 510 × 460 mm', 'medium', '2024-06-15', 'FAC-SMT'],
                ['SMT-RFL-01', 'Reflow oven, 8 zones', 'machine', '8 heating + 2 cooling zones, nitrogen ready', 'high', '2024-06-20', 'FAC-SMT'],
                ['SMT-AOI-01', 'Automated optical inspection (AOI)', 'machine', '3D AOI, inline', 'medium', '2025-02-10', 'FAC-SMT'],
                ['WAVE-01', 'Wave soldering machine, lead-free', 'machine', 'Dual wave, 350 mm', 'medium', '2023-11-05', 'FAC-SMT'],
                ['BURN-01', 'Burn-in room with 40 kW load bank', 'building', '60 positions, resistive load bank', 'medium', '2023-11-20', 'FAC-ASSY'],
                ['ATE-01', 'UPS / inverter automatic test bench', 'instrument', 'Programmable AC source + electronic load', 'high', '2024-01-08', 'FAC-ASSY'],
                ['CMP-01', 'Screw air compressor 15 HP with dryer', 'machine', '15 HP, 7.5 bar, refrigerated dryer', 'medium', '2023-10-01', 'FAC-ASSY'],
                ['DG-01', 'DG set 160 kVA (silent)', 'machine', '160 kVA, acoustic enclosure', 'medium', '2023-10-01', 'FAC-ASSY'],
            ] as [$code, $name, $category, $model, $criticality, $installed, $centre]) {
                $assets->create([
                    'code' => $code, 'name' => $name, 'location_id' => (string) $this->sites['SND']->id, 'category' => $category, 'make_model' => $model, 'serial_no' => 'NEL-'.$code,
                    'installed_on' => $installed, 'criticality' => $criticality, 'cost_center_id' => (string) $this->centres[$centre]->id, 'remarks' => '',
                ], $maintenance);
            }

            $plans = app(MaintenancePlanService::class);
            $asset = fn (string $code) => (string) Asset::query()->where('code', $code)->value('id');

            // [code, asset, name, checklist, every, unit, lead days, hours, next due in days]
            foreach ([
                ['PM-PNP-01', 'SMT-PNP-01', 'Weekly nozzle cleaning and head calibration', "Clean and inspect all nozzles\nCheck vacuum levels on each head\nRun the head calibration\nClean the feeder bank", 1, 'weeks', 2, '2', 1],
                ['PM-RFL-01', 'SMT-RFL-01', 'Monthly reflow profile check', "Run the profiler board through the oven\nCompare the profile with the paste maker's window\nClean the flux trap\nCheck the conveyor chain tension", 1, 'months', 5, '3', 6],
                ['PM-CMP-01', 'CMP-01', 'Compressor service (every 500 hours)', "Change the air filter and the oil filter\nCheck the belt tension\nDrain and test the auto drain\nCheck the dryer dew point", 1, 'months', 5, '2', 11],
                ['PM-DG-01', 'DG-01', 'Monthly DG set check and load test', "Check oil, coolant and the battery\nRun on load for 30 minutes\nRecord the hour meter", 1, 'months', 3, '1.5', 2],
                ['PM-ATE-01', 'ATE-01', 'Quarterly calibration check of the test bench meters', "Check voltage and current readings against the reference meter\nRecord deviations\nAttach the calibration certificate", 3, 'months', 7, '4', 20],
            ] as [$code, $assetCode, $name, $checklist, $every, $unitName, $lead, $hours, $dueIn]) {
                $plans->create([
                    'code' => $code, 'asset_id' => $asset($assetCode), 'name' => $name, 'checklist' => $checklist, 'every_n' => (string) $every, 'unit' => $unitName,
                    'lead_days' => (string) $lead, 'estimated_hours' => $hours, 'next_due_on' => $this->today->addDays($dueIn)->toDateString(),
                ], $maintenance);
            }
        });
    }

    // ---- procurement and stock ---------------------------------------------------------------------------------------------

    private function procurement(): void
    {
        // A trial lot of low-temperature solder paste for the LED boards was never used: it expired in the fridge; part of it was scrapped, the rest waits
        $this->order('P0', 216, 'chem', [['CHM-SPASTE-LT', 'KG', '2.5', '4200']], 5, 'approved');
        $this->receive('P0', 210, '11:00', 'SCI/26-27/0118', [0 => ['accepted' => '2.5', 'batch' => 'SPLT-2604', 'mfg' => 10]]);
        $this->on(30, '15:00', function () {
            $batch = Batch::query()->where('batch_no', 'SPLT-2604')->firstOrFail();
            app(StockService::class)->scrap($this->item('CHM-SPASTE-LT'), $this->sites['SND']->id, '1000', $batch, 'Expired trial lot of Sn42Bi58 paste – two jars opened and dried out', $this->people['store']);
        });

        // The components for the quarter's builds
        $this->order('P1', 100, 'semi', [['IC-STM32G0', 'NOS', '3500', '95'], ['IC-STM32F4', 'NOS', '400', '640'], ['IC-ADE7953', 'NOS', '2600', '210'], ['SEM-MOS100', 'NOS', '12000', '48'],
            ['SEM-GDRV', 'NOS', '3000', '38'], ['SEM-BRG', 'NOS', '2000', '62'], ['MOD-NBIOT', 'NOS', '2500', '520'], ['SEM-LED90', 'NOS', '600', '620']], 7, 'approved');
        $this->receive('P1', 94, '11:00', 'AEC/MH/26-27/2231', [0 => ['accepted' => '3500'], 1 => ['accepted' => '400'], 2 => ['accepted' => '2600'], 3 => ['accepted' => '12000'], 4 => ['accepted' => '3000'],
            5 => ['accepted' => '2000'], 6 => ['accepted' => '2500'], 7 => ['accepted' => '600']]);
        $this->order('P2', 99, 'passive', [['PAS-RES0603', 'ROLL', '40', '600'], ['PAS-CAP0603', 'ROLL', '40', '1400'], ['PAS-ELC1000', 'NOS', '4000', '14'], ['PAS-ELC470', 'NOS', '3000', '68'], ['PAS-FILM', 'NOS', '1000', '22']], 10, 'approved');
        $this->receive('P2', 93, '12:00', 'KCS/2627/0871', [0 => ['accepted' => '40'], 1 => ['accepted' => '40'], 2 => ['accepted' => '4000'], 3 => ['accepted' => '3000'], 4 => ['accepted' => '1000']]);
        $this->order('P3', 98, 'pcb', [['PCB-UPS1K', 'NOS', '600', '85'], ['PCB-UPS3K', 'NOS', '200', '240'], ['PCB-INV', 'NOS', '250', '210'], ['PCB-MTR', 'NOS', '2500', '32'], ['PCB-DRV', 'NOS', '1200', '18'], ['PCB-BMS', 'NOS', '120', '280']], 8, 'approved');
        $this->receive('P3', 92, '10:30', 'SCPL/26-27/1408', [0 => ['accepted' => '600'], 1 => ['accepted' => '200'], 2 => ['accepted' => '250'],
            3 => ['accepted' => '2400', 'rejected' => '100', 'reason' => 'Bow and twist above 0.75 % – boards do not sit flat on the stencil printer'], 4 => ['accepted' => '1200'], 5 => ['accepted' => '120']]);
        $this->purchaseReturn('P3#92', 90, 3, 'Meter PCBs rejected at incoming: bow and twist above 0.75 % (IPC-6012)', 'GJ01DX2288', '100');
        $this->order('P4', 97, 'magnetics', [['MAG-TRF1K', 'NOS', '600', '1650'], ['MAG-TRF3K', 'NOS', '150', '4200'], ['MAG-IND', 'NOS', '2000', '145'], ['MAG-CT', 'NOS', '2500', '85']], 12, 'approved');
        $this->receive('P4', 90, '11:00', 'ATC/2627/0612', [0 => ['accepted' => '300'], 1 => ['accepted' => '100'], 2 => ['accepted' => '2000'], 3 => ['accepted' => '2500']]);
        $this->receive('P4', 60, '11:00', 'ATC/2627/0744', [0 => ['accepted' => '300'], 1 => ['accepted' => '50']]);
        $this->order('P5', 96, 'cells', [['CEL-LFP100', 'NOS', '1600', '3600']], 30, 'approved', "Delivery to the Sanand factory; cells at 30–50 % state of charge.\nGrading report (capacity, IR, OCV) for every cell; UN 38.3 and MSDS with the lot.\nPayment 30 days from receipt.\nRates are before GST.");
        $this->receive('P5', 85, '10:00', 'VEI/TN/26-27/0457', [0 => ['accepted' => '1584', 'rejected' => '16', 'reason' => 'Internal resistance above 0.35 mΩ', 'batch' => 'LFP-C2607', 'mfg' => 40]]);
        $this->purchaseReturn('P5#85', 83, 0, 'Sixteen cells above the internal-resistance limit, sent back for replacement', 'GJ18AV7712', '16');
        $this->order('P6', 95, 'battery', [['BAT-VRLA9', 'NOS', '1500', '820']], 6, 'approved');
        $this->receive('P6', 88, '10:30', 'PVB/26-27/3318', [0 => ['accepted' => '1480', 'rejected' => '20', 'reason' => 'Open-circuit voltage below 12.6 V', 'batch' => 'VR9-2608', 'mfg' => 12]]);
        $this->purchaseReturn('P6#88', 86, 0, 'Twenty batteries with low open-circuit voltage returned', 'GJ17BT4410', '20');
        $this->order('P7', 95, 'enclosure', [['MEC-ENC1K', 'NOS', '600', '480'], ['MEC-ENCINV', 'NOS', '250', '980'], ['MEC-BATBOX', 'NOS', '120', '6200'], ['MEC-ENC3K-RAW', 'NOS', '200', '820']], 8, 'approved');
        $this->receive('P7', 87, '15:00', 'PSMW/0933', [0 => ['accepted' => '600'], 1 => ['accepted' => '250'], 2 => ['accepted' => '120'], 3 => ['accepted' => '200']]);
        $this->order('P8', 94, 'mech', [['MEC-ENCMTR', 'NOS', '2500', '95'], ['MEC-HSK', 'NOS', '600', '160'], ['MEC-FAN', 'NOS', '1500', '75'], ['MEC-LEDHSG', 'NOS', '600', '980']], 10, 'approved');
        $this->receive('P8', 86, '12:00', 'UPDC/26-27/0688', [0 => ['accepted' => '2500'], 1 => ['accepted' => '600'], 2 => ['accepted' => '1500'], 3 => ['accepted' => '600']]);
        $this->order('P9', 94, 'wire', [['WIR-CU25', 'ROLL', '56', '2520'], ['WIR-BUS', 'KG', '400', '920'], ['CON-TB', 'NOS', '6000', '28'], ['CON-IEC', 'NOS', '800', '42']], 4, 'approved');
        $this->receive('P9', 90, '15:30', 'GCC/2627/2190', [0 => ['accepted' => '56'], 1 => ['accepted' => '400'], 2 => ['accepted' => '6000'], 3 => ['accepted' => '800']]);
        $this->order('P10', 93, 'chem', [['CHM-SPASTE', 'KG', '30', '3400'], ['CHM-COAT', 'LTR', '40', '2900'], ['CHM-WIRE', 'KG', '25', '2450']], 5, 'approved');
        $this->receive('P10', 89, '11:30', 'SCI/26-27/0402', [0 => ['accepted' => '30', 'batch' => 'SP305-2608', 'mfg' => 15], 1 => ['accepted' => '40', 'batch' => 'CC-2607', 'mfg' => 30], 2 => ['accepted' => '25']]);
        $this->order('P11', 92, 'pack', [['PKG-CTN1K', 'NOS', '600', '68'], ['PKG-CTNINV', 'NOS', '400', '110'], ['PKG-EPE', 'NOS', '1500', '35']], 3, 'approved');
        $this->receive('P11', 88, '16:00', 'OPI/1127', [0 => ['accepted' => '600'], 1 => ['accepted' => '400'], 2 => ['accepted' => '1500']]);

        // Products bought in to sell alongside our own
        $this->order('P12', 80, 'oem', [['UPS-10K', 'NOS', '12', '92000'], ['EVC-7K', 'NOS', '30', '24000'], ['SMPS-24V', 'NOS', '200', '1100']], 10, 'approved');
        $this->receive('P12', 70, '11:00', 'LPT/UP/26-27/0934', [0 => ['accepted' => '12', 'batch' => 'L10K-2609', 'mfg' => 20], 1 => ['accepted' => '30', 'batch' => 'EVC-2609', 'mfg' => 25], 2 => ['accepted' => '200', 'batch' => 'SMPS-2609', 'mfg' => 30]]);
        $this->order('P13', 78, 'oem2', [['LED-FL150', 'NOS', '150', '3900']], 7, 'approved');
        $this->receive('P13', 72, '12:00', 'BWL/DL/0815', [0 => ['accepted' => '150', 'batch' => 'FL150-2609', 'mfg' => 14]]);
        $this->order('P14', 76, 'meter', [['MTR-3P', 'NOS', '300', '3150']], 7, 'approved');
        $this->receive('P14', 68, '15:00', 'AIPL/26-27/0377', [0 => ['accepted' => '280', 'batch' => 'M3P-2609', 'mfg' => 10]]);   // 20 still due: a late line
        $this->order('P15', 58, 'cells', [['BAT-LFP12', 'NOS', '60', '17000']], 10, 'approved');
        $this->receive('P15', 50, '11:00', 'VEI/TN/26-27/0612', [0 => ['accepted' => '60', 'batch' => 'L12-2610', 'mfg' => 35]]);
        $this->order('PS', 62, 'spares', [['SPR-NOZZLE', 'NOS', '40', '1450'], ['SPR-FEEDER', 'NOS', '4', '9800'], ['SPR-HEATER', 'NOS', '4', '6400'], ['SPR-FILTER', 'NOS', '10', '850']], 6, 'approved');
        $this->receive('PS', 52, '12:00', 'TSS/TN/26-27/0290', [0 => ['accepted' => '40'], 1 => ['accepted' => '4'], 2 => ['accepted' => '4'], 3 => ['accepted' => '10']]);

        // A second VRLA lot: the cheaper supplier could not deliver in time, so its order was cancelled and Powerline supplied
        $this->order('PX', 44, 'battery2', [['BAT-VRLA9', 'NOS', '1000', '790']], 5, 'approved');
        $this->on(43, '12:00', fn () => app(PurchaseOrderService::class)->cancel($this->orders['PX']->fresh(), 'The supplier cannot deliver before the UPS lot 2 build; ordered from Powerline VRLA instead', $this->people['purchase']));
        $this->order('PV', 42, 'battery', [['BAT-VRLA9', 'NOS', '1000', '815']], 6, 'approved');
        $this->receive('PV', 34, '10:00', 'PVB/26-27/3702', [0 => ['accepted' => '1000', 'batch' => 'VR9-2610', 'mfg' => 16]]);

        // Indent → two distributors quoted → the dearer one ordered (it could deliver in a week; the cheaper one needed three) → the IGBTs arrived 10 days late for the inverter build
        $this->requisition('R1', 46, 'PRD', 7, 'IGBTs for the inverter and UPS 3 kVA builds (none in stock)', [['SEM-IGBT40', 'NOS', '1600']], 'approved', 'urgent');
        $this->on(45, '11:00', function () {
            $rfqs = app(RfqService::class);
            $start = $rfqs->fromRequisition((int) $this->requisitions['R1']->id, $this->people['purchase']) ?? throw new \RuntimeException('Nothing open on R1.');
            $rfq = $rfqs->create([
                'location_id' => (string) $this->sites['SND']->id, 'reply_by' => now()->copy()->addDays(2)->toDateString(), 'needed_by' => $start['needed_by'],
                'purchase_requisition_id' => (string) $this->requisitions['R1']->id, 'terms' => 'Original-manufacturer parts only, with the distributor’s certificate of conformance. Date code not older than 12 months. Prices before GST.',
                'items' => $start['rows'], 'suppliers' => [(string) $this->ledgers['semi']->id, (string) $this->ledgers['passive']->id],
            ], $this->people['purchase']);
            $rfqs->send($rfq, $this->people['purchase']);
            $this->rfqs['IGBT'] = $rfq;
        });
        $this->on(43, '12:00', function () {
            $rfq = $this->rfqs['IGBT'];
            $asked = $rfq->suppliers()->get()->keyBy('supplier_ledger_id');
            $line = $rfq->items()->firstOrFail()->id;
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['semi']->id]->id, ['quote_reference' => 'AEC/Q/26-27/1187', 'valid_until' => now()->copy()->addDays(10)->toDateString(), 'payment_terms' => '45 days', 'lines' => [$line => ['rate' => '168', 'lead_time_days' => '7']]], $this->people['purchase']);
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['passive']->id]->id, ['quote_reference' => 'KCS/Q/0442', 'valid_until' => now()->copy()->addDays(15)->toDateString(), 'payment_terms' => '30 days', 'lines' => [$line => ['rate' => '159', 'lead_time_days' => '21', 'remarks' => 'Factory lead time; not in their stock']]], $this->people['purchase']);
        });
        $this->awarded('IGBT', 'PI', 42, fn (Rfq $rfq) => [$rfq->items()->firstOrFail()->id => (string) $rfq->suppliers()->where('supplier_ledger_id', $this->ledgers['semi']->id)->value('id')],
            fn (Rfq $rfq) => [$rfq->items()->firstOrFail()->id => 'Kaveri is ₹9 cheaper but needs 21 days: the inverter line would stand for three weeks']);
        $this->receive('PI', 36, '10:00', 'AEC/MH/26-27/2610', [0 => ['accepted' => '1600']]);

        $this->order('P16', 30, 'passive', [['PAS-RES0603', 'ROLL', '20', '590'], ['PAS-CAP0603', 'ROLL', '30', '1380'], ['PAS-ELC1000', 'NOS', '3000', '13.80']], 10, 'approved');
        $this->receive('P16', 24, '12:00', 'KCS/2627/1102', [0 => ['accepted' => '20'], 1 => ['accepted' => '30'], 2 => ['accepted' => '3000']]);

        // Cells for the next battery builds: indent approved, two importers have quoted, the choice is waiting
        $this->requisition('R2', 20, 'PRD', 30, 'LiFePO4 cells for the next 100 battery packs (Aryan EV and the tower order)', [['CEL-LFP100', 'NOS', '1600']], 'approved');
        $this->on(19, '11:00', function () {
            $rfqs = app(RfqService::class);
            $start = $rfqs->fromRequisition((int) $this->requisitions['R2']->id, $this->people['purchase']) ?? throw new \RuntimeException('Nothing open on R2.');
            $rfq = $rfqs->create([
                'location_id' => (string) $this->sites['SND']->id, 'reply_by' => now()->copy()->addDays(5)->toDateString(), 'needed_by' => $start['needed_by'],
                'purchase_requisition_id' => (string) $this->requisitions['R2']->id, 'terms' => 'Grade A cells with a grading report per cell; UN 38.3; 30–50 % state of charge. Prices per cell before GST, delivered Sanand.',
                'items' => $start['rows'], 'suppliers' => [(string) $this->ledgers['cells']->id, (string) $this->ledgers['cells2']->id],
            ], $this->people['purchase']);
            $rfqs->send($rfq, $this->people['purchase']);
            $this->rfqs['CELLS'] = $rfq;
        });
        $this->on(12, '15:00', function () {
            $rfq = $this->rfqs['CELLS'];
            $asked = $rfq->suppliers()->get()->keyBy('supplier_ledger_id');
            $line = $rfq->items()->firstOrFail()->id;
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['cells']->id]->id, ['quote_reference' => 'VEI/Q/26-27/0912', 'valid_until' => now()->copy()->addDays(20)->toDateString(), 'payment_terms' => '30 days', 'lines' => [$line => ['rate' => '3550', 'lead_time_days' => '30']]], $this->people['purchase']);
            app(RfqService::class)->recordQuote($rfq->fresh(), (int) $asked[$this->ledgers['cells2']->id]->id, ['quote_reference' => 'SCT/Q/1144', 'valid_until' => now()->copy()->addDays(15)->toDateString(), 'payment_terms' => '15 days', 'lines' => [$line => ['rate' => '3420', 'lead_time_days' => '45', 'remarks' => 'New supplier: sample cells to be tested first']]], $this->people['purchase']);
        });

        // Orders still moving: approved and late, waiting for the MD, waiting for Accounts, a draft; a receipt waiting for Accounts
        $this->order('P21', 8, 'semi', [['IC-STM32G0', 'NOS', '2000', '93'], ['SEM-MOS100', 'NOS', '6000', '47']], 7, 'approved');
        $this->order('P17', 10, 'pcb', [['PCB-UPS1K', 'NOS', '600', '84'], ['PCB-BMS', 'NOS', '120', '275'], ['PCB-MTR', 'NOS', '2500', '31.50']], 8, 'approved');
        $this->receive('P17', 1, '15:00', 'SCPL/26-27/1777', [0 => ['accepted' => '600'], 1 => ['accepted' => '120']], false);
        $this->order('P18', 5, 'magnetics', [['MAG-TRF1K', 'NOS', '400', '1640']], 12, 'pending_l2');
        $this->order('P19', 3, 'enclosure', [['MEC-ENC1K', 'NOS', '500', '485']], 8, 'pending_l1');
        $this->order('P20', 1, 'pack', [['PKG-CTN1K', 'NOS', '800', '69']], 3, 'draft');
        $this->requisition('R3', 6, 'MNT', 10, 'Spare nozzles and a heater element for the SMT line', [['SPR-NOZZLE', 'NOS', '20'], ['SPR-HEATER', 'NOS', '2']], 'pending', 'normal', 'maintenance');
        $this->requisition('R4', 1, 'STR', 12, 'Cartons for UPS 1 kVA lot 3', [['PKG-CTN1K', 'NOS', '300'], ['PKG-EPE', 'NOS', '300']], 'draft', 'normal', 'store');
    }

    // ---- production ---------------------------------------------------------------------------------------------------------

    private function production(): void
    {
        // [key, bill, planned, created days ago, release, [[issue days ago, codes ('*' = all, '-CODE' = all but)]], [output days ago, good, rejected, reason, lot], complete days ago]
        $this->build('O1', 'BOM-PCBA-UPS1K', '300', 89, 'UPS 1 kVA control boards – lot 1');
        $this->issueAll('O1', 88, '10:00');
        $this->output('O1', 86, '17:00', '294', '6', 'Solder bridges on the gate-driver IC – could not be reworked');
        $this->finish('O1', 85, 'Lot closed; 6 boards scrapped');

        $this->build('O2', 'BOM-PCBA-MTR1P', '1200', 88, 'Single-phase meter boards – lot 1');
        $this->issueAll('O2', 87, '10:00');
        $this->output('O2', 85, '17:00', '1188', '12', 'Metering IC misaligned (tombstoning of the shunt resistor)');
        $this->finish('O2', 84, 'Lot closed');

        $this->build('O3', 'BOM-PCBA-BMS16', '60', 87, 'BMS boards for the Aryan EV battery packs');
        $this->issueAll('O3', 86, '10:00');
        $this->output('O3', 84, '17:00', '60');
        $this->finish('O3', 83, 'Lot closed');

        $this->build('O4', 'BOM-UPS1K', '290', 85, 'Online UPS 1 kVA – lot 1');
        $this->issueAll('O4', 84, '10:00');
        $this->output('O4', 81, '18:00', '286', '4', 'Failed burn-in: inverter stage tripping on overload', 'UPS1K-L01');
        $this->finish('O4', 80, 'Lot 1 released by QA');

        $this->build('O5', 'BOM-MTR1P', '1150', 84, 'Smart meter single phase – lot 1 (Sabarmati Urban Power)');
        $this->issueAll('O5', 83, '10:00');
        $this->output('O5', 80, '18:00', '1140', '10', 'Calibration error above class 1.0 after two attempts', 'MTR1P-L01');
        $this->finish('O5', 79, 'Lot 1 released by QA');

        $this->build('O6', 'BOM-BATLFP48', '60', 83, 'Battery pack 48 V 100 Ah – lot 1 (Aryan EV)');
        $this->issueAll('O6', 82, '10:00');
        $this->output('O6', 78, '18:00', '60', '0', '', 'LFP48-L01');
        $this->finish('O6', 77, 'All packs cycled once and shipped at 50 % charge');

        $this->build('O7', 'BOM-LEDDRV100', '1000', 64, 'LED drivers 100 W – for the street lights and for sale');
        $this->issueAll('O7', 63, '10:00');
        $this->output('O7', 60, '18:00', '985', '15', 'Hi-pot failure after potting', 'DRV100-L01');
        $this->finish('O7', 59, 'Lot closed');

        $this->build('O8', 'BOM-LEDSL90', '500', 59, 'LED street light 90 W – lot 1 (Capital Electricals and stock)');
        $this->issueAll('O8', 58, '10:00');
        $this->output('O8', 55, '18:00', '495', '5', 'Lens cracked during assembly', 'SL90-L01');
        $this->finish('O8', 54, 'Lot closed');

        // the inverter boards waited for the IGBTs: everything else was issued, the IGBTs only when they arrived
        $this->build('O9', 'BOM-PCBA-INV', '200', 42, 'Inverter control cards – lot 1');
        $this->issueAll('O9', 41, '10:00', except: ['SEM-IGBT40']);
        $this->issueAll('O9', 36, '15:00', only: ['SEM-IGBT40']);
        $this->output('O9', 33, '17:00', '196', '4', 'IGBT gate resistor open – found at the functional test');
        $this->finish('O9', 32, 'Lot closed 8 days late (IGBT shortage)');

        $this->build('O10', 'BOM-PCBA-UPS3K', '120', 36, 'UPS 3 kVA control & power boards – lot 1');
        $this->issueAll('O10', 35, '10:00');
        $this->output('O10', 33, '18:00', '118', '2', 'Cracked film capacitor');
        $this->finish('O10', 32, 'Lot closed');

        $this->build('O11', 'BOM-INVH5K', '120', 32, 'Hybrid inverter 5 kW – lot 1');
        $this->issueAll('O11', 31, '10:00');
        $this->output('O11', 28, '18:00', '118', '2', 'MPPT not tracking on the test bench', 'INV5K-L01');
        $this->finish('O11', 27, 'Lot 1 released');

        $this->build('O12', 'BOM-INVH3K', '70', 31, 'Hybrid inverter 3 kW – lot 1');
        $this->issueAll('O12', 30, '10:00');
        $this->output('O12', 27, '18:00', '70', '0', '', 'INV3K-L01');
        $this->finish('O12', 26, 'Lot 1 released');

        $this->build('O13', 'BOM-UPS3K', '115', 30, 'Online UPS 3 kVA – lot 1');
        $this->issueAll('O13', 29, '11:00');
        $this->output('O13', 26, '18:00', '113', '2', 'Fan noise above limit', 'UPS3K-L01');
        $this->finish('O13', 25, 'Lot 1 released');

        $this->build('O14', 'BOM-PCBA-UPS1K', '300', 31, 'UPS 1 kVA control boards – lot 2');
        $this->issueAll('O14', 30, '10:30');
        $this->output('O14', 27, '17:00', '280', '20', 'Solder bridging on U3 and U7 after the stencil was changed');
        $this->finish('O14', 26, 'Lot closed; stencil re-cut');

        $this->build('O15', 'BOM-UPS1K', '280', 27, 'Online UPS 1 kVA – lot 2');
        $this->issueAll('O15', 26, '11:00');
        $this->output('O15', 23, '18:00', '270', '10', 'Backup time below 12 minutes – weak VRLA sets', 'UPS1K-L02');
        $this->finish('O15', 22, 'Lot 2 released after the 10 units were set aside');

        $this->build('O16', 'BOM-PCBA-BMS16', '40', 23, 'BMS boards – lot 2');
        $this->issueAll('O16', 22, '10:00');
        $this->output('O16', 20, '17:00', '40');
        $this->finish('O16', 19, 'Lot closed');

        $this->build('O17', 'BOM-BATLFP48', '38', 19, 'Battery pack 48 V 100 Ah – lot 2 (stock for the tower order)');
        $this->issueAll('O17', 18, '10:00');
        $this->output('O17', 15, '18:00', '38', '0', '', 'LFP48-L02');
        $this->finish('O17', 14, 'Lot 2 released');

        // in progress on the line
        $this->build('O18', 'BOM-PCBA-MTR1P', '1200', 21, 'Single-phase meter boards – lot 2', endInDays: 3);
        $this->issueAll('O18', 20, '10:00');
        $this->output('O18', 16, '17:00', '1000');
        $this->build('O19', 'BOM-MTR1P', '1000', 15, 'Smart meter single phase – lot 2 (Sabarmati balance and stock)', endInDays: 4);
        $this->issueAll('O19', 14, '10:00');
        $this->output('O19', 10, '18:00', '600', '0', '', 'MTR1P-L02');

        // planned: lot 3 of the 1 kVA UPS waits for its transformers; the next 5 kW lot has been released but its boards are not made yet
        $this->build('O20', 'BOM-UPS1K', '300', 2, 'Online UPS 1 kVA – lot 3 (after the transformer order arrives)', release: false, startInDays: 6, endInDays: 14);
        $this->build('O21', 'BOM-INVH5K', '100', 1, 'Hybrid inverter 5 kW – lot 2', startInDays: 2, endInDays: 10);
    }

    /** Finished goods from the factory to the branch warehouses, as they were made or bought. */
    private function transfers(): void
    {
        $this->move(78, '11:00', 'SND', 'AHD', ['UPS-1K' => '80'], 'Stock for Gujarat dealers');
        $this->move(78, '11:10', 'SND', 'MUM', ['UPS-1K' => '80'], 'Stock transfer to Bhiwandi');
        $this->move(78, '11:20', 'SND', 'DEL', ['UPS-1K' => '50'], 'Stock transfer to Okhla');
        $this->move(78, '11:30', 'SND', 'BLR', ['UPS-1K' => '60'], 'Stock transfer to Peenya');
        $this->move(77, '11:00', 'SND', 'AHD', ['MTR-1P' => '900'], 'Meters for the Sabarmati Urban Power order');
        $this->move(74, '11:00', 'SND', 'AHD', ['BAT-LFP48' => '12'], 'Packs for the Gujarat solar EPC customers');
        $this->move(66, '11:00', 'SND', 'MUM', ['UPS-10K' => '4', 'EVC-7K' => '25'], 'Traded goods to Bhiwandi');
        $this->move(66, '11:20', 'SND', 'BLR', ['UPS-10K' => '4', 'SMPS-24V' => '150'], 'Traded goods to Peenya');
        $this->move(66, '11:40', 'SND', 'AHD', ['UPS-10K' => '2'], 'Traded goods to Ahmedabad');
        $this->move(66, '12:00', 'SND', 'DEL', ['LED-FL150' => '100'], 'Flood lights to Okhla');
        $this->move(64, '11:00', 'SND', 'AHD', ['MTR-3P' => '200'], 'Three-phase meters to Ahmedabad');
        $this->move(52, '11:00', 'SND', 'DEL', ['LED-SL90' => '400', 'LED-DRV100' => '300'], 'Street lights and drivers for the Delhi orders');
        $this->move(52, '11:30', 'SND', 'AHD', ['LED-SL90' => '60'], 'Street lights to Ahmedabad');
        $this->move(48, '11:00', 'SND', 'MUM', ['BAT-LFP12' => '30'], 'Lithium batteries to Bhiwandi');
        $this->move(24, '11:00', 'SND', 'AHD', ['INV-H5K' => '40', 'INV-H3K' => '30', 'UPS-3K' => '30'], 'Inverters and UPS 3 kVA to Ahmedabad');
        $this->move(24, '11:20', 'SND', 'DEL', ['INV-H5K' => '20'], 'Inverters to Okhla');
        $this->move(24, '11:40', 'SND', 'BLR', ['INV-H5K' => '20', 'INV-H3K' => '30', 'UPS-3K' => '40'], 'Inverters and UPS 3 kVA to Peenya');
        $this->move(24, '12:00', 'SND', 'MUM', ['UPS-3K' => '30'], 'UPS 3 kVA to Bhiwandi');
        $this->move(20, '11:00', 'SND', 'AHD', ['UPS-1K' => '100'], 'UPS 1 kVA lot 2 to Ahmedabad');
        $this->move(20, '11:20', 'SND', 'MUM', ['UPS-1K' => '80'], 'UPS 1 kVA lot 2 to Bhiwandi');
        $this->move(20, '11:40', 'SND', 'DEL', ['UPS-1K' => '50'], 'UPS 1 kVA lot 2 to Okhla');
    }

    /** UPS 3 kVA enclosures to the powder coater on a delivery challan, coated ones back in two lots; five are still with the coater. */
    private function jobWorkStory(): void
    {
        $this->on(51, '10:00', function () {
            $this->jobWork = app(JobWorkService::class)->create([
                'location_id' => (string) $this->sites['SND']->id, 'supplier_ledger_id' => (string) $this->ledgers['coater']->id,
                'process' => 'Powder coating RAL 7035, 60–80 micron, of UPS 3 kVA tower enclosures', 'output_item_id' => (string) $this->item('MEC-ENC3K')->id,
                'expected_quantity' => '200', 'rate' => '145', 'order_date' => now()->toDateString(), 'expected_date' => now()->copy()->addDays(14)->toDateString(),
                'remarks' => 'Pre-treatment: 7-tank phosphating; mask the earthing studs', 'lines' => [['item_id' => (string) $this->item('MEC-ENC3K-RAW')->id, 'planned_quantity' => '200']],
            ], $this->people['purchase']);
        });
        $this->on(50, '15:00', function () {
            $order = $this->jobWork?->fresh() ?? throw new \RuntimeException('No job work order.');
            app(JobWorkService::class)->dispatch($order, [$order->lines()->firstOrFail()->id => ['quantity' => '200']], 'nel-jw-1', $this->people['store']);
        });
        $this->on(40, '16:00', function () {
            $order = $this->jobWork?->fresh() ?? throw new \RuntimeException('No job work order.');
            app(JobWorkService::class)->receive($order, ['good_quantity' => '120', 'document_no' => 'NPC/DC/0614'], 'nel-jw-recv-1', $this->people['store']);
        });
        $this->on(34, '16:00', function () {
            $order = $this->jobWork?->fresh() ?? throw new \RuntimeException('No job work order.');
            $line = $order->lines()->firstOrFail()->id;
            app(JobWorkService::class)->receive($order, ['good_quantity' => '72', 'document_no' => 'NPC/DC/0631', 'wasted' => [$line => '3']], 'nel-jw-recv-2', $this->people['store']);
        });
    }

    private function maintenanceStory(): void
    {
        // the reflow oven lost zone 5: heater element replaced from the spares store
        $this->on(45, '08:30', function () {
            $orders = app(MaintenanceOrderService::class);
            $maintenance = $this->people['maintenance'];
            Auth::setUser($maintenance);
            $order = $orders->create(['asset_id' => (string) Asset::query()->where('code', 'SMT-RFL-01')->value('id'), 'type' => 'breakdown', 'priority' => 'high',
                'title' => 'Zone 5 not reaching set point – reflow profile out of window', 'stopped_at' => now()->copy()->subMinutes(50)->format('Y-m-d\TH:i'), 'assigned_to' => (string) $maintenance->id,
                'checklist' => "Isolate the oven and let it cool\nReplace the zone 5 heater element\nCheck the thermocouple and the SSR\nRun the profiler board and compare"], $maintenance);

            foreach ($order->tasks as $task) {
                $orders->tick($order->fresh(), $task->id, $maintenance);
            }

            $orders->issuePart($order->fresh(), $this->item('SPR-HEATER')->id, null, '1', 'nel-rfl-heater', $maintenance);
            $orders->logHours($order->fresh(), '4.5', now()->toDateString(), 'Heater element replaced, profile checked', 'nel-rfl-hours', $maintenance);
            $this->workOrders['reflow'] = $order;
            Auth::forgetUser();
        });
        $this->on(45, '14:30', function () {
            Auth::setUser($this->people['maintenance']);
            app(MaintenanceOrderService::class)->complete($this->workOrders['reflow']->fresh(), 'Zone 5 element (3 kW) replaced; profile within the paste window on all zones',
                now()->copy()->subMinutes(30)->format('Y-m-d\TH:i'), $this->people['maintenance']);
            Auth::forgetUser();
        });

        // the compressor's dryer was choking: filter replaced
        $this->on(15, '09:00', function () {
            $orders = app(MaintenanceOrderService::class);
            $maintenance = $this->people['maintenance'];
            Auth::setUser($maintenance);
            $order = $orders->create(['asset_id' => (string) Asset::query()->where('code', 'CMP-01')->value('id'), 'type' => 'corrective', 'priority' => 'normal',
                'title' => 'Pressure drop across the air filter – moisture at the pick-and-place', 'assigned_to' => (string) $maintenance->id,
                'checklist' => "Replace the air filter element\nCheck the auto drain\nCheck the dryer dew point"], $maintenance);

            foreach ($order->tasks as $task) {
                $orders->tick($order->fresh(), $task->id, $maintenance);
            }

            $orders->issuePart($order->fresh(), $this->item('SPR-FILTER')->id, null, '1', 'nel-cmp-filter', $maintenance);
            $orders->logHours($order->fresh(), '1.5', now()->toDateString(), 'Filter element replaced', 'nel-cmp-hours', $maintenance);
            $orders->complete($order->fresh(), 'Filter replaced; dew point back to 3 °C', null, $maintenance);
            Auth::forgetUser();
        });

        // this morning: pick-and-place head 3 losing vacuum – the SMT line is down
        $this->on(0, '09:15', function () {
            $orders = app(MaintenanceOrderService::class);
            Auth::setUser($this->people['production']);
            $order = $orders->create(['asset_id' => (string) Asset::query()->where('code', 'SMT-PNP-01')->value('id'), 'type' => 'breakdown', 'priority' => 'high',
                'title' => 'Head 3 vacuum error – mis-picks on 0603 parts, line stopped', 'stopped_at' => now()->copy()->subMinutes(35)->format('Y-m-d\TH:i'),
                'description' => 'Vacuum alarm on head 3 since the start of the shift; meter board lot 2 on hold', 'checklist' => "Check nozzles on head 3\nCheck the vacuum ejector and the filter\nRun the head calibration"], $this->people['production']);
            Auth::setUser($this->people['maintenance']);
            $orders->assign($order, $this->people['maintenance']->id, $this->people['maintenance']);
            Auth::forgetUser();
        });
    }

    private function inspections(): void
    {
        foreach ($this->inspectionRuns() as [$days, $time, $plan, $label, $lot, $batchNo, $values, $finished, $decision]) {
            $this->on($days, $time, function () use ($plan, $label, $lot, $batchNo, $values, $finished, $decision) {
                $qa = $this->people['qa'];
                $service = app(InspectionService::class);
                Auth::setUser($qa);
                $inspection = $service->start(['inspection_plan_id' => (string) $this->plans[$plan]->id, 'location_id' => (string) $this->sites['SND']->id, 'lot_quantity' => $lot, 'source_label' => mb_substr($label, 0, 60),
                    'batch_id' => $batchNo === '' ? '' : (string) Batch::query()->where('batch_no', $batchNo)->value('id')], $qa);
                $results = $inspection->results()->get()->filter(fn ($r) => array_key_exists($r->name, $values));
                $service->record($inspection->fresh(), $results->mapWithKeys(fn ($r) => [$r->id => in_array($values[$r->name], ['pass', 'fail'], true) ? ['check' => $values[$r->name]] : ['value' => $values[$r->name]]])->all(), $qa);

                if ($finished) {
                    $service->complete($inspection->fresh(), $qa);
                }

                if ($decision !== null) {
                    $service->decide($inspection->fresh(), 'reject', $decision[0], $qa);
                    $ncr = NonConformance::query()->where('inspection_id', $inspection->id)->firstOrFail();
                    app(NonConformanceService::class)->disposition($ncr, $decision[1], $decision[2], $qa);
                }

                Auth::forgetUser();
            });
        }
    }

    /**
     * The inspections: [days ago, time, plan, label, lot, batch ('' = not batch-tracked), values, finished?, decision [reason, disposition, note] | null].
     * A batch is held while it is inspected; a re-inspection that passes releases a lot a failed one left on hold.
     *
     * @return list<array{0: int, 1: string, 2: string, 3: string, 4: string, 5: string, 6: array<string, string>, 7: bool, 8: array{0: string, 1: string, 2: string}|null}>
     */
    private function inspectionRuns(): array
    {
        $ups = ['Output voltage on battery' => '230.4', 'Backup time at full load (sample)' => '13.5', 'Efficiency AC–AC' => '89.2', 'Hi-pot 1.5 kV for 1 minute' => 'pass', 'Burn-in 4 h at 80 % load' => 'pass'];

        return [
            [86, '18:00', 'aoi', 'PCBA lot 1 – O1', '300', '', ['AOI defects per 100 boards (after touch-up)' => '1', 'Solder joints to IPC-A-610 class 2 (sample)' => 'pass'], true, null],
            [88, '14:00', 'vrla', 'GRN – Powerline, PVB/26-27/3318', '1480', 'VR9-2608', ['Open-circuit voltage' => '12.84', 'Date code within 3 months' => 'pass', 'Case and terminals undamaged' => 'pass'], true, null],
            [85, '14:00', 'cells', 'GRN – Voltcell, VEI/TN/26-27/0457', '1584', 'LFP-C2607', ['Open-circuit voltage' => '3.29', 'AC internal resistance' => '0.28', 'Capacity at 0.5C (4 cells)' => '102.4', 'No swelling, leakage or terminal damage' => 'pass'], true, null],
            [80, '11:00', 'ups', 'UPS 1 kVA lot 1 – O4', '286', 'UPS1K-L01', $ups, true, null],
            [79, '11:00', 'meter', 'Meter lot 1 – O5', '1140', 'MTR1P-L01', ['Error at Ib, unity power factor' => '0.32', 'Error at 5 % Ib' => '0.85', 'NB-IoT registration and data push' => 'pass', 'Magnet tamper detected and logged' => 'pass'], true, null],
            [34, '14:00', 'vrla', 'GRN – Powerline, PVB/26-27/3702', '1000', 'VR9-2610', ['Open-circuit voltage' => '12.71', 'Date code within 3 months' => 'pass', 'Case and terminals undamaged' => 'pass'], true, null],
            [27, '18:00', 'aoi', 'PCBA lot 2 – O14 (new stencil)', '300', '', ['AOI defects per 100 boards (after touch-up)' => '6.7', 'Solder joints to IPC-A-610 class 2 (sample)' => 'fail'], true,
                ['20 boards with bridging on U3 and U7 after the stencil change; aperture reduction needed', 'rework', 'Touch-up and re-inspection of the 20 boards; stencil re-cut with 10 % aperture reduction on the fine-pitch ICs']],
            [22, '11:00', 'ups', 'UPS 1 kVA lot 2 – O15', '270', 'UPS1K-L02', ['Backup time at full load (sample)' => '9.5'] + $ups, true,
                ['Backup time 9.5 min on the sample against 12 min required; batteries of lot VR9-2610 under-charged at the supplier', 'rework', 'Replace the battery sets of the 10 units that failed, recharge the lot for 24 h and re-test the backup time on 10 more units']],
            [21, '15:00', 'ups', 'UPS 1 kVA lot 2 – retest after battery replacement', '270', 'UPS1K-L02', ['Backup time at full load (sample)' => '12.8'] + $ups, true, null],
            [9, '11:00', 'meter', 'Meter lot 2 – O19 (first 600)', '600', 'MTR1P-L02', ['Error at Ib, unity power factor' => '0.41', 'Error at 5 % Ib' => '1.32'], false, null],
        ];
    }

    /** A count of the packing store (two cartons short, approved and posted) and a blind cycle count at Bengaluru still being counted. */
    private function stockCounts(): void
    {
        $this->on(5, '16:00', function () {
            $counts = app(StockCountService::class);
            $store = $this->people['store'];
            Auth::setUser($store);
            $count = $counts->create(['location_id' => (string) $this->sites['SND']->id, 'count_date' => now()->toDateString(), 'scope' => 'group',
                'item_group_id' => (string) ItemGroup::query()->where('code', 'EL-PKG')->value('id'), 'blind' => true, 'remarks' => 'Monthly count of the packing store'], $store)['count'];
            $carton = $this->item('PKG-CTN1K')->id;

            foreach (StockCountLine::query()->where('stock_count_id', $count->id)->orderBy('id')->get() as $line) {
                $counts->record($count->fresh(), $line->id, (int) $line->item_id === (int) $carton ? bcsub((string) $line->book_quantity, '2', 3) : (string) $line->book_quantity, $store);
            }

            $counts->finishCounting($count->fresh(), $store);
            app(ApprovalService::class)->submit($count->fresh(), $store);
            Auth::setUser($this->people['accounts']);
            app(ApprovalService::class)->approve($count->fresh(), $this->people['accounts'], 'Two cartons crushed under the stack; written off');
            Auth::forgetUser();
        });

        $this->on(0, '10:00', function () {
            $counts = app(StockCountService::class);
            $store = $this->people['store'];
            Auth::setUser($store);
            $count = $counts->create(['location_id' => (string) $this->sites['BLR']->id, 'count_date' => now()->toDateString(), 'scope' => 'cycle', 'cycle_days' => '90', 'max_items' => '10',
                'blind' => true, 'remarks' => 'Weekly cycle count – Peenya warehouse'], $store)['count'];
            $first = StockCountLine::query()->where('stock_count_id', $count->id)->orderBy('id')->first();
            $first === null || $counts->record($count->fresh(), $first->id, (string) $first->book_quantity, $store);
            Auth::forgetUser();
        });
    }

    // ---- sales ---------------------------------------------------------------------------------------------------------------

    private function salesStories(): void
    {
        // 1. Power Zone (Ahmedabad distributor): quarterly stock order, two levels of approval, our van, and two UPS returned dead on arrival
        $this->saleLead('S1', 72, 'AHD', 'bde_ahd', 'REFERENCE', 'powerzone', [['UPS-1K', '40'], ['UPS-3K', '10']], 'Quarterly stock order for their dealer network; wants the dealer price and the 2-year warranty terms in writing');
        $this->saleDeal('S1', 70, 20);
        $this->saleQuote('S1', 69);
        $this->saleAccept('S1', 66, 'PO to follow; delivery to the Ashram Road godown');
        $this->saleOrder('S1', 65, 'quotation', 'PZD/PO/26-27/0412', 'approved');
        $this->ship('S1', 63, '10:00', 'OWN', ['vehicle_number' => 'GJ01DV7781', 'driver' => true, 'packages' => '50', 'weight_kg' => '640'], [['dispatched', 63, '11:00', 'Ahmedabad warehouse'], ['delivered', 63, '15:30', 'Power Zone godown, Ashram Road', 'Hardik Shah']]);
        $this->saleReturn('S1', 45, 'return', 'Two UPS 1 kVA dead on arrival at the dealer (no output on battery) – taken back for repair', ['UPS-1K' => '2']);

        // 2. Suryodaya Solar (Rajkot EPC): inverters and battery packs, a revised quotation, a transporter
        $this->saleLead('S2', 42, 'AHD', 'bde_ahd', 'INDIAMART', 'suryodaya', [['INV-H5K', '20'], ['BAT-LFP48', '10']], 'Rooftop projects for 20 villas: 5 kW hybrid inverters with one 48 V pack per two homes');
        $this->saleDeal('S2', 40, 21);
        $this->saleQuote('S2', 39, ['BAT-LFP48' => '3']);
        $this->saleRevise('S2', 35, 'The customer asked for delivery in two lots and a 3 % discount on the packs only');
        $this->saleAccept('S2', 31, 'Accepted on the call; PO by e-mail');
        $this->saleOrder('S2', 30, 'quotation', 'SSE/PO/2026/0981', 'approved');
        $this->ship('S2', 22, '10:00', 'TRANSINDIA', ['tracking_number' => 'TIR/AHD/77120', 'packages' => '30', 'weight_kg' => '1380', 'freight_amount' => '18500'], [['dispatched', 22, '18:00', 'Ahmedabad'], ['in_transit', 21, '09:00', 'Rajkot hub'], ['delivered', 20, '13:00', 'Suryodaya stores, Rajkot', 'Store in-charge']]);

        // 3. Sabarmati Urban Power: 2,000 smart meters, delivered in two lots by our van
        $this->saleLead('S3', 82, 'AHD', 'bde_ahd', 'FIELD', 'sabarmati', [['MTR-1P', '2000']], 'Pilot of 2,000 NB-IoT smart meters in two sub-divisions; type-test reports and head-end integration needed');
        $this->saleDeal('S3', 80, 30);
        $this->saleQuote('S3', 79);
        $this->saleAccept('S3', 75, 'LoA issued by the SE (Metering)');
        $this->saleOrder('S3', 74, 'quotation', 'SUPDL/MTR/LoA/2026-27/018', 'approved');
        $this->ship('S3', 72, '09:30', 'OWN', ['vehicle_number' => 'GJ01DV7781', 'driver' => true, 'packages' => '40', 'weight_kg' => '820', 'remarks' => 'Lot 1 of 2: 900 meters'], [['dispatched', 72, '10:30', 'Ahmedabad warehouse'], ['delivered', 72, '14:30', 'Sub-division stores, Gandhinagar', 'Junior Engineer (Stores)']]);
        $this->ship('S3', 9, '09:30', 'OWN', ['vehicle_number' => 'GJ01DV7781', 'driver' => true, 'packages' => '45', 'weight_kg' => '900', 'remarks' => 'Lot 2 of 2: balance meters'], [['dispatched', 9, '10:30', 'Ahmedabad warehouse'], ['delivered', 9, '15:00', 'Sub-division stores, Kalol', 'Junior Engineer (Stores)']]);

        // 4. Marudhar Solar (Jaipur): an order straight from the approved deal, IGST, by courier, on the way
        $this->saleLead('S4', 25, 'AHD', 'bde_ahd', 'WEBSITE', 'marudhar', [['INV-H3K', '15']], 'Enquiry from the website: 3 kW hybrid inverters for farmhouses');
        $this->saleDeal('S4', 23, 10);
        $this->saleOrder('S4', 20, 'deal', 'MSS/2026/144', 'approved');
        $this->ship('S4', 2, '10:00', 'SPEEDLINE', ['tracking_number' => 'SPX40217781', 'packages' => '15', 'weight_kg' => '345', 'freight_amount' => '9800'], [['dispatched', 2, '17:30', 'Ahmedabad'], ['in_transit', 1, '11:00', 'Jaipur hub']]);

        // 5. Navjeevan Hospital: two 10 kVA UPS for the ICU and OT, quotation waiting for the Head of Sales
        $this->saleLead('S5', 12, 'AHD', 'bde_ahd', 'REFERENCE', 'navjeevan', [['UPS-10K', '2']], 'Replacing two old UPS in the ICU and OT; wants 30 minutes backup and an AMC');
        $this->saleDeal('S5', 10, 15);
        $this->saleQuote('S5', 2, [], 'pending');

        // 6. Konkan Power (Pune distributor): UPS and lithium batteries by courier; their repeat order waits for approval
        $this->saleLead('S6', 56, 'MUM', 'bde_mum', 'JUSTDIAL', 'konkan', [['UPS-1K', '60'], ['BAT-LFP12', '20']], 'Distributor for Pune and Satara; first stocking order');
        $this->saleDeal('S6', 54, 14);
        $this->saleQuote('S6', 53);
        $this->saleAccept('S6', 49, 'PO received');
        $this->saleOrder('S6', 48, 'quotation', 'KPS/PO/112', 'approved');
        $this->ship('S6', 46, '10:00', 'SPEEDLINE', ['tracking_number' => 'SPX40213378', 'packages' => '80', 'weight_kg' => '1260', 'freight_amount' => '7400'],
            [['dispatched', 46, '17:00', 'Bhiwandi'], ['in_transit', 45, '08:00', 'Pune hub'], ['out_for_delivery', 44, '09:30', 'Pune – Pimpri'], ['delivered', 44, '13:10', 'Konkan Power godown, Pimpri', 'Sachin Gokhale']]);
        $this->saleDirect('S6R', 6, 'MUM', 'bde_mum', 'konkan', [['UPS-1K', '30'], ['UPS-3K', '10']], 'KPS/PO/131', 'submitted');

        // 7. Skyline IT Parks: quotation declined on price, deal lost
        $this->saleLead('S7', 26, 'MUM', 'bde_mum', 'REFERENCE', 'skyline', [['UPS-10K', '4']], 'UPS for the new data room on the 3rd floor');
        $this->saleDeal('S7', 24, 20);
        $this->saleQuote('S7', 22);
        $this->saleDecline('S7', 15, 'They went with the incumbent’s 12 % lower price and a 5-year AMC');

        // 8. ChargeGrid: 25 EV chargers, approved by the Head of Sales, waiting for the MD
        $this->saleLead('S8', 14, 'MUM', 'bde_mum', 'WEBSITE', 'chargegrid', [['EVC-7K', '25']], '25 chargers for housing societies in Powai and Chembur; OCPP to their platform');
        $this->saleDeal('S8', 12, 10);
        $this->saleOrder('S8', 3, 'deal', 'CGM/PO/26-27/0071', 'l1');

        // 9. Capital Electricals (Delhi distributor): street lights and drivers by transporter
        $this->saleLead('S9', 52, 'DEL', 'bde_del', 'REFERENCE', 'capital', [['LED-SL90', '300'], ['LED-DRV100', '500']], 'Municipal street-light contractor’s requirement through the distributor');
        $this->saleDeal('S9', 50, 14);
        $this->saleQuote('S9', 49);
        $this->saleAccept('S9', 46, 'Confirmed; PO attached');
        $this->saleOrder('S9', 45, 'quotation', 'CET/PO/2026/556', 'approved');
        $this->ship('S9', 43, '10:00', 'TRANSINDIA', ['tracking_number' => 'TIR/DEL/88412', 'packages' => '62', 'weight_kg' => '2150', 'freight_amount' => '6200'], [['dispatched', 43, '17:00', 'Okhla'], ['delivered', 41, '12:00', 'Capital Electricals, Okhla Phase 2', 'Manish Goel']]);
        $this->saleDirect('S9R', 12, 'DEL', 'bde_del', 'capital', [['LED-DRV100', '300']], 'CET/PO/2026/611', 'approved');
        $this->ship('S9R', 10, '10:00', 'TRANSINDIA', ['tracking_number' => 'TIR/DEL/90037', 'packages' => '10', 'weight_kg' => '210', 'freight_amount' => '1800', 'promised' => 7], [['dispatched', 10, '16:00', 'Okhla'], ['in_transit', 9, '10:00', 'Delhi transhipment yard']]);

        // 10. NCR Smart Infra (Gurugram, IGST): quotation for 800 street lights sent, a visit planned
        $this->saleLead('S10', 9, 'DEL', 'bde_del', 'FIELD', 'ncrinfra', [['LED-SL90', '800']], 'Smart-city street-light package for sector roads; IP66 and 5-year warranty asked');
        $this->saleDeal('S10', 8, 25);
        $this->saleQuote('S10', 6);

        // 11. Ganga Solar (Lucknow): in negotiation, a draft quotation
        $this->saleLead('S11', 8, 'DEL', 'bde_del', 'INDIAMART', 'ganga', [['INV-H5K', '10'], ['BAT-LFP48', '5']], 'Dealer for solar rooftop in Lucknow; wants inverter + battery combos');
        $this->saleDeal('S11', 5, 30, 'negotiation');
        $this->saleQuote('S11', 1, [], 'draft');

        // 12. Deccan Power (Bengaluru distributor): UPS 3 kVA and SMPS by courier; three SMPS damaged in transit, credited
        $this->saleLead('S12', 30, 'BLR', 'bde_blr', 'REFERENCE', 'deccan', [['UPS-3K', '15'], ['SMPS-24V', '100']], 'Distributor for Bengaluru; UPS 3 kVA for small offices and SMPS for panel builders');
        $this->saleDeal('S12', 28, 10);
        $this->saleQuote('S12', 27);
        $this->saleAccept('S12', 24, 'PO received');
        $this->saleOrder('S12', 23, 'quotation', 'DPS/PO/0388', 'approved');
        $this->ship('S12', 21, '10:00', 'SPEEDLINE', ['tracking_number' => 'SPX40215520', 'packages' => '25', 'weight_kg' => '520', 'freight_amount' => '1900'], [['dispatched', 21, '16:00', 'Peenya'], ['delivered', 19, '12:30', 'Deccan Power, Peenya 2nd Stage', 'Suresh Gowda']]);
        $this->saleReturn('S12', 10, 'credit_note', 'Three SMPS with cracked DIN clips in transit; customer keeps them, credit agreed', ['SMPS-24V' => '3']);

        // 13. Silicon Valley Tech Park: three 10 kVA UPS, our van booked with the driver for tomorrow
        $this->saleLead('S13', 18, 'BLR', 'bde_blr', 'REFERENCE', 'svtech', [['UPS-10K', '3']], 'UPS for three tower lobbies and the BMS room');
        $this->saleDeal('S13', 16, 10);
        $this->saleOrder('S13', 14, 'deal', 'SVTP/PO/26-27/0219', 'approved');
        $this->ship('S13', 1, '17:00', 'OWN', ['vehicle_number' => 'KA04MN2207', 'driver' => true, 'packages' => '3', 'weight_kg' => '420', 'promised' => 1, 'remarks' => 'Needs the forklift at the tech park; installation the same day']);

        // 14. Coromandel Renewables (Chennai): lost to a competitor
        $this->saleLead('S14', 35, 'BLR', 'bde_blr', 'INDIAMART', 'coromandel', [['INV-H3K', '30']], '3 kW hybrid inverters for a rural solar programme');
        $this->saleLost('S14', 20, 'COMPETITOR', 'Ordered from a Chennai maker with local service');

        // 15. Aryan EV (Sanand OEM): 40 battery packs collected by the customer's truck
        $this->saleLead('S15', 92, 'SND', 'bde_ahd', 'REFERENCE', 'aryan', [['BAT-LFP48', '40']], 'Battery packs for the e-loader pilot fleet; BMS with CAN to their VCU');
        $this->saleDeal('S15', 90, 20);
        $this->saleQuote('S15', 89);
        $this->saleAccept('S15', 86, 'Accepted after the sample pack passed their tests');
        $this->saleOrder('S15', 85, 'quotation', 'AEV/SCM/PO/26-0044', 'approved');
        $this->ship('S15', 76, '10:00', 'PICKUP', ['vehicle_number' => 'GJ18AZ3390', 'packages' => '40', 'weight_kg' => '1960'], [['delivered', 76, '14:00', 'Factory gate, Sanand', 'Rohan Malhotra (Aryan EV)']]);

        // 16. Pinnacle Tower Infra: 25 packs for telecom towers, quotation sent, a call planned
        $this->saleLead('S16', 11, 'SND', 'bde_ahd', 'TELECALLER', 'towerinfra', [['BAT-LFP48', '25']], 'Replacing VRLA banks at 25 tower sites with lithium packs');
        $this->saleDeal('S16', 10, 30);
        $this->saleQuote('S16', 9);
        $this->on(9, '16:00', fn () => app(FollowupService::class)->schedule($this->sale['S16']['lead']->fresh(), ['plan' => [
            'scheduled_at' => $this->today->addDays(2)->setTime(11, 30)->format('Y-m-d\TH:i'), 'type' => 'call', 'assigned_to' => '', 'notes' => 'Ask whether the technical committee has cleared the quotation',
        ]], $this->people['bde_ahd']));

        // a repeat order from Power Zone straight from the rate master, delivered by our van last month
        $this->saleDirect('S1R', 15, 'AHD', 'bde_ahd', 'powerzone', [['UPS-1K', '50']], 'PZD/PO/26-27/0488', 'approved');
        $this->ship('S1R', 14, '10:00', 'OWN', ['vehicle_number' => 'GJ01DV7781', 'driver' => true, 'packages' => '50', 'weight_kg' => '650'], [['dispatched', 14, '11:00', 'Ahmedabad warehouse'], ['delivered', 14, '14:00', 'Power Zone godown, Ashram Road', 'Hardik Shah']]);
    }

    /** Enquiries in every stage from every source, so the pipeline, the follow-up agenda and the source reports have something to show. */
    private function pipelineLeads(): void
    {
        // [branch, owner, source, name, contact, city, PIN, [[item, qty]], days ago, story: new | contacted | overdue | qualified | lost | planned, requirement]
        $leads = [
            ['AHD', 'bde_ahd', 'INDIAMART', 'Shivam Solar Installers', 'Bhavesh Rana', 'Vadodara', '390007', [['INV-H5K', '4'], ['BAT-LFP48', '2']], 3, 'new', 'Two 5 kW systems with batteries for bungalows'],
            ['AHD', 'bde_ahd', 'JUSTDIAL', 'Gopal Computers & UPS Services', 'Gopal Prajapati', 'Ahmedabad', '380013', [['UPS-1K', '15']], 6, 'contacted', 'Wants to become a sub-dealer for Naranpura'],
            ['AHD', 'bde_ahd', 'REFERENCE', 'Kalyan Textile Mills', 'Paresh Kalyani', 'Surat', '394221', [['UPS-10K', '2']], 14, 'qualified', 'UPS for the jacquard loom controllers'],
            ['AHD', 'bde_ahd', 'WEBSITE', 'Prime Dental Clinic', 'Dr. Mitali Shah', 'Ahmedabad', '380006', [['UPS-1K', '2']], 21, 'lost', 'UPS for two dental chairs'],
            ['AHD', 'tele', 'TELECALLER', 'Om Sai Cold Storage', 'Rakesh Chaudhary', 'Mehsana', '384002', [['INV-H5K', '6']], 2, 'planned', 'Solar backup for the cold room compressors'],
            ['AHD', 'bde_ahd', 'INDIAMART', 'Greenfield Agro Exports', 'Jayesh Bhalala', 'Rajkot', '360003', [['BAT-LFP12', '10'], ['INV-H3K', '5']], 9, 'overdue', 'Backup for the grading line and office'],
            ['AHD', 'tele', 'TELECALLER', 'Sardar Patel Engineering College', 'Prof. N. K. Desai', 'Anand', '388120', [['UPS-3K', '8']], 4, 'contacted', 'UPS for the new computer labs'],
            ['MUM', 'bde_mum', 'FIELD', 'Shree Datta Electricals', 'Dattatray Pawar', 'Nashik', '422007', [['UPS-1K', '25'], ['SMPS-24V', '50']], 4, 'contacted', 'Electrical retailer in Nashik; small first order'],
            ['MUM', 'bde_mum', 'REFERENCE', 'Horizon Data Centre Services', 'Abhishek Menon', 'Navi Mumbai', '400710', [['UPS-10K', '6']], 11, 'qualified', 'Edge data centre for a bank; N+1 UPS'],
            ['MUM', 'bde_mum', 'JUSTDIAL', 'Mahalakshmi Hospital', 'Dr. Prakash Sawant', 'Thane', '400601', [['UPS-3K', '4']], 17, 'lost', 'UPS for the X-ray and the lab'],
            ['MUM', 'bde_mum', 'INDIAMART', 'EcoRide E-Rickshaw Dealers', 'Imtiaz Ansari', 'Nagpur', '440008', [['BAT-LFP48', '15']], 1, 'new', 'Lithium packs to replace lead-acid in e-rickshaws'],
            ['DEL', 'bde_del', 'FIELD', 'Ajay Builders & Electrical Contractors', 'Ajay Chauhan', 'Faridabad', '121003', [['LED-SL90', '200']], 8, 'overdue', 'Street lights for a residential township'],
            ['DEL', 'bde_del', 'WEBSITE', 'Noida Tech Residency RWA', 'Col. R. S. Bisht (retd.)', 'Noida', '201301', [['EVC-7K', '8']], 5, 'qualified', 'Chargers for the basement parking'],
            ['DEL', 'bde_del', 'INDIAMART', 'Punjab Agro Solar', 'Gurpreet Sandhu', 'Ludhiana', '141003', [['INV-H5K', '12']], 19, 'lost', 'Solar pump backup for farms'],
            ['DEL', 'bde_del', 'REFERENCE', 'Sunlight Lighting Traders', 'Rakesh Jain', 'New Delhi', '110006', [['LED-FL150', '60'], ['LED-DRV100', '200']], 2, 'new', 'Bhagirath Place trader; flood lights and drivers'],
            ['BLR', 'bde_blr', 'FIELD', 'Mysore Silk Weavers Co-operative', 'H. S. Manjunath', 'Mysuru', '570001', [['UPS-3K', '6']], 7, 'contacted', 'UPS for the design studio and billing'],
            ['BLR', 'bde_blr', 'WEBSITE', 'Whitefield Co-working Spaces', 'Ananya Rao', 'Bengaluru', '560066', [['UPS-10K', '2'], ['EVC-7K', '4']], 12, 'qualified', 'Two floors of co-working: UPS and EV charging'],
            ['BLR', 'bde_blr', 'REFERENCE', 'Hosur Auto Components', 'S. Senthil Kumar', 'Hosur', '635109', [['SMPS-24V', '300']], 24, 'lost', 'SMPS for their test fixtures'],
            ['BLR', 'bde_blr', 'SOCIAL', 'Coastal Fisheries Cold Chain', 'Mohammed Rafiq', 'Mangaluru', '575001', [['BAT-LFP48', '4'], ['INV-H5K', '2']], 1, 'new', 'Solar backup for a cold store at the harbour'],
            ['SND', 'bde_ahd', 'REFERENCE', 'Volta Two-Wheelers Pvt Ltd', 'Karan Bhatia', 'Ahmedabad', '382210', [['BAT-LFP48', '100']], 16, 'qualified', 'Battery packs for an electric three-wheeler cargo model'],
            ['SND', 'bde_ahd', 'WEBSITE', 'Smartgrid Metering Solutions', 'Ashwin Kulkarni', 'Pune', '411057', [['MTR-1P', '5000']], 28, 'planned', 'Meters for a utility AMI tender they are bidding'],
        ];

        $lostReasons = ['Prime Dental Clinic' => ['NO_REQUIREMENT', 'Postponed the purchase to next year'], 'Mahalakshmi Hospital' => ['PRICE', 'A local assembler quoted 18 % lower'],
            'Punjab Agro Solar' => ['COMPETITOR', 'Bought from a Punjab maker with a dealer next door'], 'Hosur Auto Components' => ['NO_RESPONSE', 'No reply after three calls and two e-mails']];

        foreach ($leads as $n => [$branch, $owner, $source, $name, $contact, $city, $pin, $lines, $daysAgo, $story, $requirement]) {
            $key = 'L'.($n + 1);
            $mobile = '9'.sprintf('%09d', 712400000 + $n * 7919);

            $this->on($daysAgo, '10:'.str_pad((string) (10 + $n), 2, '0', STR_PAD_LEFT), function () use ($key, $branch, $owner, $source, $name, $contact, $city, $pin, $lines, $requirement, $mobile) {
                $this->pipeline[$key] = $this->people[$owner];
                $this->sale[$key] = ['lead' => app(LeadService::class)->create([
                    'lead' => [
                        'location_id' => (string) $this->sites[$branch]->id, 'lead_source_id' => $this->source($source), 'name' => $name, 'mobile' => $mobile, 'contact_person' => $contact,
                        'email' => strtolower((string) preg_replace('/[^A-Za-z]/', '', explode(' ', $name)[0])).'@enquiry.test', 'city' => $city, 'pin_code' => $pin, 'requirement' => $requirement,
                        'expected_value' => $this->value($lines, $branch),
                    ],
                    'interests' => $this->interests($lines, $branch),
                ], $this->people[$owner])];
            });

            $contactDay = max(0, $daysAgo - 1);

            match ($story) {
                'contacted' => $this->on($contactDay, '12:30', fn () => app(FollowupService::class)->log($this->sale[$key]['lead']->fresh(), ['log' => [
                    'type' => 'call', 'outcome_id' => $this->outcome('MEETING_FIXED'), 'notes' => 'Spoke to '.$contact.'; sending the catalogue, visit fixed',
                    'next_at' => $this->today->addDays(1 + $n % 4)->setTime(11, 0)->format('Y-m-d\TH:i'), 'next_type' => 'visit',
                ]], $this->pipeline[$key])),
                'overdue' => $this->on($contactDay, '12:30', fn () => app(FollowupService::class)->log($this->sale[$key]['lead']->fresh(), ['log' => [
                    'type' => 'call', 'outcome_id' => $this->outcome('CALL_BACK_LATER'), 'notes' => 'Busy this week; asked to call back',
                    'next_at' => now()->copy()->addDays(3)->setTime(11, 0)->format('Y-m-d\TH:i'), 'next_type' => 'call',
                ]], $this->pipeline[$key])),
                'qualified' => $this->on($contactDay, '12:30', function () use ($key) {
                    $lead = $this->sale[$key]['lead'];
                    app(FollowupService::class)->log($lead->fresh(), ['log' => ['type' => 'visit', 'outcome_id' => $this->outcome('INTERESTED'), 'notes' => 'Site visited; quantities and budget confirmed', 'next_at' => '', 'next_type' => 'call']], $this->pipeline[$key]);
                    app(LeadService::class)->changeStage($lead->fresh(), LeadStage::Qualified, $this->pipeline[$key], 'Budget approved; decision this quarter');
                }),
                'lost' => $this->on($contactDay, '12:30', fn () => app(LeadService::class)->changeStage($this->sale[$key]['lead']->fresh(), LeadStage::Lost, $this->pipeline[$key],
                    $lostReasons[$name][1], (int) LostReason::query()->where('code', $lostReasons[$name][0])->value('id'))),
                'planned' => $this->on($contactDay, '12:30', fn () => app(FollowupService::class)->schedule($this->sale[$key]['lead']->fresh(), ['plan' => [
                    'scheduled_at' => $this->today->addDays(1)->setTime(16, 0)->format('Y-m-d\TH:i'), 'type' => 'call', 'assigned_to' => '', 'notes' => 'Call to fix a site survey',
                ]], $this->pipeline[$key])),
                default => null,
            };
        }
    }

    // ---- the sales story helpers -------------------------------------------------------------------------------------------------

    /** @param  list<array{0: string, 1: string}>  $lines  [item, quantity] */
    private function saleLead(string $key, int $daysAgo, string $branch, string $owner, string $source, string $customer, array $lines, string $requirement): void
    {
        $this->sale[$key] = ['branch' => $branch, 'owner' => $owner, 'customer' => $customer, 'shipments' => []];

        $this->on($daysAgo, '10:30', function () use ($key, $branch, $owner, $source, $customer, $lines, $requirement) {
            $c = $this->contacts[$customer];
            $this->sale[$key]['lead'] = app(LeadService::class)->create([
                'lead' => [
                    'location_id' => (string) $this->sites[$branch]->id, 'lead_source_id' => $this->source($source), 'name' => $this->ledgers[$customer]->name, 'mobile' => $c['mobile'],
                    'contact_person' => $c['person'], 'email' => (string) $this->ledgers[$customer]->email, 'city' => $c['city'], 'pin_code' => $c['pin'], 'requirement' => $requirement,
                    'expected_value' => $this->value($lines, $branch),
                ],
                'interests' => $this->interests($lines, $branch),
            ], $this->people[$owner]);
        });
    }

    /** Visited and qualified, converted to a deal for the customer's ledger, sent for approval and approved by the Head of Sales. */
    private function saleDeal(string $key, int $daysAgo, int $closeInDays, ?string $stage = null): void
    {
        $this->on($daysAgo, '10:00', function () use ($key) {
            $s = $this->sale[$key];
            $owner = $this->people[$s['owner']];
            app(FollowupService::class)->log($s['lead']->fresh(), ['log' => ['type' => 'visit', 'outcome_id' => $this->outcome('INTERESTED'),
                'notes' => 'Met '.$this->contacts[$s['customer']]['person'].'; quantities, delivery and budget confirmed', 'next_at' => '', 'next_type' => 'call']], $owner);
            app(LeadService::class)->changeStage($s['lead']->fresh(), LeadStage::Qualified, $owner, 'Requirement and budget confirmed');
        });
        $this->on($daysAgo, '11:00', function () use ($key, $closeInDays) {
            $s = $this->sale[$key];
            $owner = $this->people[$s['owner']];
            $deals = app(DealService::class);
            $lead = $s['lead']->fresh();
            $rows = array_map(fn (array $row) => [
                'id' => '', 'lead_interest_id' => (string) $row['lead_interest_id'], 'item_id' => (string) $row['item_id'], 'unit_id' => (string) $row['unit_id'],
                'quantity' => (string) $row['quantity'], 'expected_rate' => $this->price((string) Item::query()->whereKey($row['item_id'])->value('code'), $s['branch']),
            ], $deals->linesFromLead($lead));
            $deal = $deals->convert($lead, ['deal' => ['customer_ledger_id' => (string) $this->ledgers[$s['customer']]->id, 'expected_close_date' => now()->copy()->addDays($closeInDays)->toDateString(), 'probability' => '', 'remarks' => ''], 'items' => $rows], $owner);
            app(ApprovalService::class)->submit($deal, $owner);
            $this->sale[$key]['deal'] = $deal;
        });
        $this->on($daysAgo, '15:00', fn () => app(ApprovalService::class)->approve($this->sale[$key]['deal']->fresh(), $this->people['sales'], 'Customer, quantities and expected price checked'));

        if ($stage === 'negotiation') {
            $this->on($daysAgo, '16:00', fn () => app(DealService::class)->changeStage($this->sale[$key]['deal']->fresh(), DealStage::Negotiation, $this->people[$this->sale[$key]['owner']], 'Asking for 5 % more discount on combos'));
        }
    }

    /**
     * A quotation from the approved deal, priced from the branch's rate list: approved by the Head of Sales and handed over (sent), or left waiting / a draft.
     *
     * @param  array<string, string>  $discounts  item => discount %
     */
    private function saleQuote(string $key, int $daysAgo, array $discounts = [], string $outcome = 'sent'): void
    {
        $this->on($daysAgo, '11:30', function () use ($key, $discounts, $outcome) {
            $s = $this->sale[$key];
            $owner = $this->people[$s['owner']];
            $quotations = app(QuotationService::class);
            $deal = $s['deal']->fresh();
            $lead = $deal->lead()->firstOrFail();
            $quotation = $quotations->create($deal, [
                'quotation' => [...app(QuotationPricer::class)->defaults($lead, $deal), 'reprice' => ''],
                'items' => array_map(fn (array $row) => [
                    'id' => '', 'deal_item_id' => (string) ($row['deal_item_id'] ?? ''), 'lead_interest_id' => (string) ($row['lead_interest_id'] ?? ''), 'item_id' => (string) $row['item_id'],
                    'unit_id' => (string) $row['unit_id'], 'quantity' => (string) ($row['quantity'] ?? '1'),
                    'discount_percent' => $discounts[(string) Item::query()->whereKey($row['item_id'])->value('code')] ?? '0', 'rate_override' => '', 'override_reason' => '',
                ], $quotations->startingLines($lead, $deal)),
            ], $owner);

            if ($outcome !== 'draft') {
                app(ApprovalService::class)->submit($quotation, $owner);
            }

            $this->sale[$key]['quotation'] = $quotation;
        });

        if ($outcome === 'sent') {
            $this->on($daysAgo, '14:00', fn () => app(ApprovalService::class)->approve($this->sale[$key]['quotation']->fresh(), $this->people['sales'], 'Prices as per the rate list; discount within limits'));
            $this->on($daysAgo, '14:30', fn () => $this->sale[$key]['quotation'] = app(QuotationService::class)->send($this->sale[$key]['quotation']->fresh(), ['channel' => 'manual'], $this->people[$this->sale[$key]['owner']]));
        }
    }

    private function saleRevise(string $key, int $daysAgo, string $reason): void
    {
        $this->on($daysAgo, '11:00', function () use ($key, $reason) {
            $owner = $this->people[$this->sale[$key]['owner']];
            $revision = app(QuotationService::class)->revise($this->sale[$key]['quotation']->fresh(), $owner, $reason);
            app(ApprovalService::class)->submit($revision, $owner);
            $this->sale[$key]['quotation'] = $revision;
        });
        $this->on($daysAgo, '13:00', fn () => app(ApprovalService::class)->approve($this->sale[$key]['quotation']->fresh(), $this->people['sales'], 'Revision checked'));
        $this->on($daysAgo, '13:30', fn () => $this->sale[$key]['quotation'] = app(QuotationService::class)->send($this->sale[$key]['quotation']->fresh(), ['channel' => 'manual'], $this->people[$this->sale[$key]['owner']]));
    }

    private function saleAccept(string $key, int $daysAgo, string $note): void
    {
        $this->on($daysAgo, '12:00', fn () => $this->sale[$key]['quotation'] = app(QuotationService::class)->accept($this->sale[$key]['quotation']->fresh(), $note, $this->people[$this->sale[$key]['owner']]));
    }

    private function saleDecline(string $key, int $daysAgo, string $reason): void
    {
        $this->on($daysAgo, '12:00', function () use ($key, $reason) {
            $owner = $this->people[$this->sale[$key]['owner']];
            app(QuotationService::class)->decline($this->sale[$key]['quotation']->fresh(), $reason, $owner);
            app(DealService::class)->changeStage($this->sale[$key]['deal']->fresh(), DealStage::Lost, $owner, $reason, (int) LostReason::query()->where('code', 'PRICE')->value('id'));
        });
    }

    private function saleLost(string $key, int $daysAgo, string $reasonCode, string $comment): void
    {
        $this->on($daysAgo, '12:00', fn () => app(LeadService::class)->changeStage($this->sale[$key]['lead']->fresh(), LeadStage::Lost, $this->people[$this->sale[$key]['owner']], $comment,
            (int) LostReason::query()->where('code', $reasonCode)->value('id')));
    }

    /**
     * The sales order, from the accepted quotation or straight from the approved deal: submitted by the salesperson; approved by the Head of Sales (and the MD
     * from ₹10 lakh) — which makes its invoice — or left waiting.
     */
    private function saleOrder(string $key, int $daysAgo, string $from, string $po, string $outcome): void
    {
        $this->on($daysAgo, '15:00', function () use ($key, $from, $po) {
            $s = $this->sale[$key];
            $owner = $this->people[$s['owner']];
            $orders = app(SalesOrderService::class);
            $customer = $this->ledgers[$s['customer']]->fresh();
            $quotation = $from === 'quotation' ? $s['quotation']->fresh() : null;
            $deal = $s['deal']->fresh();
            $input = [
                'order' => [...app(OrderPricer::class)->defaults($customer, $quotation, $deal), 'customer_po_number' => $po, 'customer_po_date' => now()->copy()->subDay()->toDateString(), 'reprice' => ''],
                'items' => array_map(fn (array $row) => [
                    'id' => '', 'quotation_item_id' => (string) ($row['quotation_item_id'] ?? ''), 'deal_item_id' => (string) ($row['deal_item_id'] ?? ''), 'item_id' => (string) $row['item_id'],
                    'unit_id' => (string) $row['unit_id'], 'quantity' => (string) $row['quantity'], 'discount_percent' => (string) $row['discount_percent'], 'rate_override' => (string) $row['rate_override'],
                    'override_reason' => (string) $row['override_reason'],
                ], $orders->startingLines($quotation, $quotation === null ? $deal : null)),
                'customer_ledger_id' => (string) $customer->id,
            ];
            $order = $quotation !== null ? $orders->createFromQuotation($quotation, $input, $owner) : $orders->createFromDeal($deal, $input, $owner);
            app(ApprovalService::class)->submit($order, $owner);
            $this->sale[$key]['order'] = $order;
        });
        $this->approveOrder($key, $daysAgo, $outcome);
    }

    /**
     * A direct order for a regular customer, priced from the rate master.
     *
     * @param  list<array{0: string, 1: string}>  $lines
     */
    private function saleDirect(string $key, int $daysAgo, string $branch, string $owner, string $customer, array $lines, string $po, string $outcome): void
    {
        $this->sale[$key] = ['branch' => $branch, 'owner' => $owner, 'customer' => $customer, 'shipments' => []];

        $this->on($daysAgo, '15:00', function () use ($key, $branch, $owner, $customer, $lines, $po) {
            $ledger = $this->ledgers[$customer]->fresh();
            $order = app(SalesOrderService::class)->createDirect((int) $ledger->id, (int) $this->sites[$branch]->id, [
                'order' => [...app(OrderPricer::class)->defaults($ledger, null, null), 'customer_po_number' => $po, 'customer_po_date' => now()->copy()->subDay()->toDateString(), 'reprice' => ''],
                'items' => array_map(fn (array $l) => [
                    'id' => '', 'quotation_item_id' => '', 'deal_item_id' => '', 'item_id' => (string) $this->item($l[0])->id, 'unit_id' => (string) $this->item($l[0])->base_unit_id,
                    'quantity' => $l[1], 'discount_percent' => '0', 'rate_override' => '', 'override_reason' => '',
                ], $lines),
                'customer_ledger_id' => (string) $ledger->id,
            ], $this->people[$owner]);
            app(ApprovalService::class)->submit($order, $this->people[$owner]);
            $this->sale[$key]['order'] = $order;
        });
        $this->approveOrder($key, $daysAgo, $outcome);
    }

    private function approveOrder(string $key, int $daysAgo, string $outcome): void
    {
        if (! in_array($outcome, ['approved', 'l1'], true)) {
            return;
        }

        $this->on($daysAgo, '17:00', fn () => app(ApprovalService::class)->approve($this->sale[$key]['order']->fresh(), $this->people['sales'], 'Price, discount and delivery date checked'));

        if ($outcome === 'approved') {
            $this->on($daysAgo, '18:30', function () use ($key) {
                if ($this->sale[$key]['order']->fresh()->isPendingApproval()) {
                    app(ApprovalService::class)->approve($this->sale[$key]['order']->fresh(), $this->people['md'], 'Approved');
                }
            });
        }
    }

    /**
     * A shipment of the order's invoice, booked by the stores, and the steps of its journey.
     *
     * @param  array<string, mixed>  $details
     * @param  list<array{0: string, 1: int, 2: string, 3: string, 4?: string}>  $steps  [status, days ago, time, place, received by]
     */
    private function ship(string $key, int $daysAgo, string $time, string $carrier, array $details, array $steps = []): void
    {
        $n = count($this->sale[$key]['shipments'] ?? []);
        $this->sale[$key]['shipments'][$n] = null;

        $this->on($daysAgo, $time, function () use ($key, $n, $carrier, $details) {
            $shipments = app(ShipmentService::class);
            $invoice = SalesInvoice::query()->where('sales_order_id', $this->sale[$key]['order']->id)->firstOrFail();
            $promised = (int) ($details['promised'] ?? 2);
            $driver = (bool) ($details['driver'] ?? false);
            unset($details['promised'], $details['driver']);
            $input = [...$shipments->defaultsFor($invoice), 'carrier_id' => (string) Carrier::query()->where('code', $carrier)->value('id'), 'promised_by' => now()->copy()->addDays($promised)->toDateString(), ...$details];

            if ($driver) {
                $input += ['driver_user_id' => (string) $this->people['driver']->id, 'driver_phone' => '9824077100'];
            }

            $this->sale[$key]['shipments'][$n] = $shipments->create($invoice, $input, $this->people['store']);
        });

        foreach ($steps as $step) {
            [$status, $stepDays, $stepTime, $place] = $step;
            $receivedBy = $step[4] ?? '';
            $this->on($stepDays, $stepTime, function () use ($key, $n, $status, $stepDays, $stepTime, $place, $receivedBy, $carrier) {
                $by = $carrier === 'OWN' && $status === 'delivered' ? $this->people['driver'] : $this->people['store'];
                app(ShipmentService::class)->track($this->sale[$key]['shipments'][$n]->fresh(), array_filter([
                    'status' => $status, 'occurred_at' => $this->moment($stepDays, $stepTime)->subMinutes(5)->format('Y-m-d H:i'), 'location' => $place, 'received_by' => $receivedBy,
                ], fn ($v) => $v !== ''), $by);
            });
        }
    }

    /** @param  array<string, string>  $quantities  item => quantity */
    private function saleReturn(string $key, int $daysAgo, string $type, string $reason, array $quantities): void
    {
        $this->on($daysAgo, '11:00', function () use ($key, $type, $reason, $quantities) {
            $invoice = SalesInvoice::query()->where('sales_order_id', $this->sale[$key]['order']->id)->firstOrFail();
            $lines = [];

            foreach ($invoice->items()->get() as $line) {
                $code = (string) Item::query()->whereKey($line->item_id)->value('code');
                isset($quantities[$code]) && $lines[$line->id] = $quantities[$code];
            }

            $return = app(SalesReturnService::class)->create($invoice, ['return_type' => $type, 'return_date' => now()->toDateString(), 'reason' => $reason, 'lines' => $lines], $this->people['sales']);
            app(ApprovalService::class)->submit($return, $this->people['sales']);
            $this->sale[$key]['return'] = $return;
        });
        $this->on($daysAgo, '15:00', fn () => app(ApprovalService::class)->approve($this->sale[$key]['return']->fresh(), $this->people['accounts'], 'Checked against the service report and the invoice'));
    }

    // ---- losses, budgets ------------------------------------------------------------------------------------------------------

    private function losses(): void
    {
        $template = IndustryTemplate::query()->where('code', 'electronics')->firstOrFail();
        $category = fn (string $code) => (string) LossCategory::query()->where('industry_template_id', $template->id)->where('code', $code)->value('id');
        $incidents = app(LossIncidentService::class);
        $workflow = app(LossWorkflowService::class);
        $calc = app(LossCalculationService::class);
        $production = $this->people['production'];
        $qa = $this->people['qa'];
        $as = function (User $who, \Closure $step) {
            Auth::setUser($who);

            return $step();
        };
        $number = fn (string $build) => (string) $this->builds[$build]->fresh()->order_number;

        $as($this->people['admin'], fn () => app(IndustryTemplateService::class)->enable($template, $this->people['admin']));

        // 1. the inverter line stood two days waiting for IGBTs
        $one = $this->at($this->today->subDays(38)->setTime(17, 0), fn () => $as($production, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('component_shortage'), 'location_id' => (string) $this->sites['SND']->id,
            'cost_center_id' => (string) $this->centres['FAC-SMT']->id, 'occurred_at' => $this->today->subDays(39)->setTime(9, 0)->format('Y-m-d H:i'), 'severity' => 'high',
            'title' => 'Inverter line idle for 2 days – IGBTs not in stock', 'description' => 'The IGBT indent was raised late; the quickest supplier needed 7 days. Operators moved to rework; overtime to catch up.',
            'item_id' => (string) $this->item('SEM-IGBT40')->id,
            'impact' => ['impact_type' => 'actual', 'formula_key' => 'manual', 'inputs' => ['amount' => '86000'], 'assumptions' => '12 operators × 2 days idle × ₹1,250 + overtime ₹56,000 to recover the plan'],
            'custom_fields' => ['work_order' => $number('O9'), 'station' => 'SMT line 1 – inverter control cards', 'rework_hours' => '', 'failed_test' => ''],
        ], $production)));
        $this->at($this->today->subDays(37)->setTime(11, 0), function () use ($as, $production, $qa, $workflow, $calc, $one) {
            $as($production, fn () => $workflow->transition($one->fresh(), 'submitted', null, $production));
            $as($qa, fn () => $calc->validateLine($one->impactLines()->firstOrFail(), $qa));
            $as($qa, fn () => $workflow->transition($one->fresh(), 'triage', null, $qa));
        });

        // 2. solder bridging on 20 boards after a stencil change
        $two = $this->at($this->today->subDays(27)->setTime(18, 0), fn () => $as($production, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('assembly_defect'), 'location_id' => (string) $this->sites['SND']->id,
            'cost_center_id' => (string) $this->centres['FAC-SMT']->id, 'occurred_at' => $this->today->subDays(27)->setTime(14, 0)->format('Y-m-d H:i'), 'severity' => 'medium',
            'title' => 'Solder bridging on 20 control boards – UPS 1 kVA lot 2', 'description' => 'New stencil cut without the aperture reduction on U3 and U7; AOI caught the bridges.',
            'item_id' => (string) $this->item('PCBA-UPS1K')->id, 'quantity' => '20', 'process' => 'SMT printing and reflow',
            'impact' => ['impact_type' => 'actual', 'formula_key' => 'rework', 'inputs' => ['hours' => '30', 'labour_rate' => '380', 'extra_material' => '4200']],
            'custom_fields' => ['work_order' => $number('O14'), 'station' => 'AOI after reflow', 'rework_hours' => '30', 'failed_test' => 'ICT'],
        ], $production)));
        $this->at($this->today->subDays(26)->setTime(10, 0), function () use ($as, $production, $qa, $workflow, $calc, $two) {
            $as($production, fn () => $workflow->transition($two->fresh(), 'submitted', null, $production));
            $as($qa, fn () => $calc->validateLine($two->impactLines()->firstOrFail(), $qa));
            $as($qa, fn () => $workflow->transition($two->fresh(), 'triage', null, $qa));
        });

        // 3. ten UPS failed the backup-time test: battery sets replaced
        $three = $this->at($this->today->subDays(22)->setTime(17, 0), fn () => $as($qa, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('test_failure'), 'location_id' => (string) $this->sites['SND']->id,
            'cost_center_id' => (string) $this->centres['FAC-ASSY']->id, 'occurred_at' => $this->today->subDays(23)->setTime(16, 0)->format('Y-m-d H:i'), 'severity' => 'high',
            'title' => '10 UPS 1 kVA failed the backup-time test – weak VRLA batteries', 'description' => 'Backup 9.5 min against 12 required; the battery lot was under-charged at the supplier. 30 batteries replaced, lot recharged.',
            'item_id' => (string) $this->item('UPS-1K')->id, 'quantity' => '10', 'process' => 'Final test',
            'impact' => ['impact_type' => 'actual', 'formula_key' => 'rework', 'inputs' => ['hours' => '15', 'labour_rate' => '380', 'extra_material' => '24600']],
            'custom_fields' => ['work_order' => $number('O15'), 'station' => 'Burn-in and backup test', 'rework_hours' => '15', 'failed_test' => 'Burn-in'],
        ], $qa)));
        $this->at($this->today->subDays(21)->setTime(11, 0), fn () => $as($qa, fn () => $workflow->transition($three->fresh(), 'submitted', null, $qa)));

        // 4. an exposure still being looked into: meter accuracy drift at low load on lot 2
        $this->at($this->today->subDays(9)->setTime(12, 0), fn () => $as($qa, fn () => $incidents->create([
            'industry_template_id' => (string) $template->id, 'loss_category_id' => $category('test_failure'), 'location_id' => (string) $this->sites['SND']->id,
            'cost_center_id' => (string) $this->centres['FAC-ASSY']->id, 'occurred_at' => $this->today->subDays(10)->setTime(15, 0)->format('Y-m-d H:i'), 'severity' => 'medium',
            'title' => 'Meter lot 2 – error at 5 % load drifting towards the limit', 'description' => 'Errors of +1.2 to +1.4 % at 5 % Ib on 30 meters; shunt resistor batch suspected. If recalibration fails, 600 meters need rework.',
            'item_id' => (string) $this->item('MTR-1P')->id,
            'impact' => ['impact_type' => 'exposure', 'formula_key' => 'manual', 'inputs' => ['amount' => '120000'], 'assumptions' => '600 meters × ₹200 recalibration and resealing if the lot fails'],
            'custom_fields' => ['work_order' => $number('O19'), 'station' => 'Meter test bench', 'rework_hours' => '', 'failed_test' => 'Final QC'],
        ], $qa)));

        Auth::forgetUser();
    }

    private function budgets(): void
    {
        $accounts = $this->people['accounts'];
        $md = $this->people['md'];
        $template = IndustryTemplate::query()->where('code', 'electronics')->firstOrFail();
        $category = fn (string $code) => LossCategory::query()->where('industry_template_id', $template->id)->where('code', $code)->value('id');
        $seen = [];

        // [cost centre, loss category ('' = all), month (days ago within it), amount]
        foreach ([
            ['FAC-SMT', 'component_shortage', 38, '50000'], ['FAC-SMT', 'assembly_defect', 27, '25000'], ['FAC-ASSY', 'test_failure', 22, '40000'], ['FAC-SMT', '', 27, '90000'],
            ['FAC-ASSY', '', 22, '80000'], ['FAC-SMT', '', 0, '75000'], ['FAC-ASSY', '', 0, '75000'], ['FAC-STR', '', 0, '20000'],
        ] as [$centre, $code, $daysAgo, $amount]) {
            $month = $this->today->subDays($daysAgo)->format('Y-m');

            if (isset($seen["{$centre}|{$code}|{$month}"])) {
                continue;   // one budget a month for a centre and category
            }

            $seen["{$centre}|{$code}|{$month}"] = true;

            Auth::setUser($accounts);
            $budget = app(BudgetService::class)->save(['cost_center_id' => (string) $this->centres[$centre]->id, 'loss_category_id' => $code === '' ? '' : (string) $category($code), 'month' => $month, 'amount' => $amount], $accounts);
            app(ApprovalService::class)->submit($budget, $accounts);
            Auth::setUser($md);
            app(ApprovalService::class)->approve($budget->fresh(), $md, 'Within the quality cost plan');
        }

        Auth::forgetUser();
    }

    // ---- service: tickets and the installed base ----------------------------------------------------------------------------------

    private function service(): void
    {
        $service = $this->people['service'];
        $tickets = app(TicketService::class);
        $category = fn (string $code) => (string) TicketCategory::query()->where('code', $code)->value('id');

        foreach ([['Support ticket: first reply within 4 working hours', 'ticket_response', 240, true, null], ['Urgent or high ticket: resolved within two days', 'ticket_resolution', 2880, false, 'high']] as [$name, $kind, $minutes, $hours, $priority]) {
            $policy = new SlaPolicy;
            $policy->fill(['name' => $name, 'kind' => $kind, 'target_minutes' => $minutes, 'business_hours' => $hours, 'priority' => $priority, 'escalate_to_manager' => true])->save();
            $policy->forceFill(['created_at' => $this->today->subDays(60)])->saveQuietly();
        }

        $raise = function (User $by, string $branch, string $customer, array $input) use ($tickets) {
            Auth::setUser($by);

            return $tickets->create(['location_id' => (string) $this->sites[$branch]->id, 'customer_ledger_id' => (string) $this->ledgers[$customer]->id, 'priority' => '', ...$input], $by);
        };

        // a dealer's warranty claim: taken, answered, resolved and closed
        $one = $this->at($this->today->subDays(44)->setTime(10, 20), fn () => $raise($this->people['tele'], 'AHD', 'powerzone', ['category_id' => $category('WARRANTY'),
            'subject' => 'UPS 1 kVA (lot UPS1K-L01) beeping, not charging the battery', 'description' => 'Dealer reports a unit sold to a clinic beeps every 4 seconds on mains and the battery does not charge.', 'contact_name' => 'Hardik Shah']));
        $this->at($this->today->subDays(44)->setTime(11, 0), function () use ($tickets, $one, $service) {
            Auth::setUser($service);
            $taken = $tickets->take($one, $service);
            $tickets->move($taken, 'in_progress', null, $service);
            $tickets->reply($taken->fresh(), 'Our engineer will collect the unit today and give a stand-by UPS to the clinic.', 'customer', $service);
            $tickets->reply($taken->fresh(), 'Probably the charger fuse F2 – seen on two units of lot 1.', 'internal', $service);
        });
        $this->at($this->today->subDays(41)->setTime(16, 0), function () use ($tickets, $one, $service) {
            Auth::setUser($service);
            $tickets->resolve($one->fresh(), 'Charger fuse and the control board replaced under warranty; unit back at the clinic.', $service);
        });
        $this->at($this->today->subDays(38)->setTime(12, 0), fn () => $tickets->close($one->fresh(), 'Dealer confirmed the unit works', $service));

        // a carton short on delivery to Konkan: resolved
        $two = $this->at($this->today->subDays(43)->setTime(15, 0), fn () => $raise($this->people['bde_mum'], 'MUM', 'konkan', ['category_id' => $category('DELIVERY'),
            'subject' => 'One carton of UPS 1 kVA short in the courier delivery', 'description' => '79 cartons received against 80 on the challan.', 'contact_name' => 'Sachin Gokhale']));
        $this->at($this->today->subDays(42)->setTime(12, 0), function () use ($tickets, $two, $service) {
            Auth::setUser($service);
            $taken = $tickets->take($two, $service);
            $tickets->reply($taken->fresh(), 'The courier found the carton at the Pune hub; delivery tomorrow morning.', 'customer', $service);
            $tickets->resolve($taken->fresh(), 'Missing carton delivered by the courier.', $service);
        });

        // installation of the inverters at Suryodaya's sites: being worked on
        $three = $this->at($this->today->subDays(19)->setTime(11, 0), fn () => $raise($this->people['bde_ahd'], 'AHD', 'suryodaya', ['category_id' => $category('INSTALL'),
            'subject' => 'Commissioning of 20 hybrid inverters at the villa sites, Rajkot', 'description' => 'Customer wants our engineer at the first 4 sites for commissioning and app set-up.', 'contact_name' => 'Chirag Bhalodia']));
        $this->at($this->today->subDays(18)->setTime(10, 0), function () use ($tickets, $three, $service) {
            Auth::setUser($service);
            $taken = $tickets->take($three, $service);
            $tickets->move($taken, 'in_progress', null, $service);
            $tickets->reply($taken->fresh(), 'Four sites commissioned; the remaining 16 next week as the panels are mounted.', 'customer', $service);
        });

        // street lights flickering: open, waiting in the queue
        $raise($this->people['bde_del'], 'DEL', 'capital', ['category_id' => $category('COMPLAINT'), 'subject' => '14 street lights flickering at night (lot SL90-L01)',
            'description' => 'Contractor reports flicker after 2 a.m. on one feeder; suspects voltage swell. Wants an engineer visit.', 'contact_name' => 'Manish Goel']);

        // a BMS cut-off at Aryan EV: waiting for the customer's logs
        $five = $this->at($this->today->subDays(8)->setTime(16, 30), fn () => $raise($this->people['bde_ahd'], 'SND', 'aryan', ['category_id' => $category('WARRANTY'),
            'subject' => 'Two packs cut off under hill-start current', 'description' => 'BMS over-current cut-off at 180 A for 2 s on the gradient test.', 'contact_name' => 'Rohan Malhotra']));
        $this->at($this->today->subDays(7)->setTime(11, 0), function () use ($tickets, $five, $service) {
            Auth::setUser($service);
            $taken = $tickets->take($five, $service);
            $tickets->reply($taken->fresh(), 'Please share the CAN logs of the two vehicles; we will check the peak-current setting (default 150 A for 1 s).', 'customer', $service);
            $tickets->move($taken->fresh(), 'waiting_customer', null, $service);
        });

        // an AMC visit due at the hospital and a billing query
        $raise($this->people['tele'], 'AHD', 'navjeevan', ['category_id' => $category('SERVICE'), 'subject' => 'Half-yearly AMC visit – two UPS 10 kVA (ICU, OT)',
            'description' => 'Preventive maintenance due this month as per the AMC.', 'contact_name' => 'Dr. Sanjay Bhatt']);
        $raise($this->people['bde_blr'], 'BLR', 'deccan', ['category_id' => $category('BILLING'), 'subject' => 'Credit note for the three damaged SMPS',
            'description' => 'Customer asks when the credit note will be adjusted against the next invoice.', 'contact_name' => 'Suresh Gowda']);

        app(SlaSweep::class)->run();
        $this->installedBase();
        Auth::forgetUser();
    }

    /**
     * The machines at customers' sites for a company seeded while its roles lacked the installed-base rights (HC2): run again once the rights are granted.
     * Nothing happens when the company already has machines.
     */
    private function addMissingInstalledBase(Company $company): void
    {
        if (InstalledMachine::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $company->id)->exists()) {
            return;
        }

        app(TenantContext::class)->withCompany($company->id, function () {
            $this->people['service'] = User::query()->where('email', 'elx.service@zenvanta.test')->firstOrFail();

            foreach (self::BRANCHES as [$code]) {
                $this->sites[$code] = Location::query()->where('code', $code)->firstOrFail();
            }

            foreach ($this->customerRows() as [$key, $name]) {
                $this->ledgers[$key] = Ledger::query()->where('name', $name)->where('ledger_type', LedgerType::Customer->value)->firstOrFail();
            }

            $this->installedBase();
        });

        Auth::forgetGuards();
    }

    /** What stands at customers' sites: our UPS, inverters, chargers and packs (some with an AMC), and another make's UPS at an IT park. */
    private function installedBase(): void
    {
        $machines = app(InstalledBaseService::class);
        $service = $this->people['service'];
        $n = 0;

        if (! $service->can('installed_machine.create')) {
            // a database whose roles were made before HC2 has no installed-base rights until they are granted on the Roles screen
            $this->command->warn('Installed base skipped: the Operations User role does not hold installed_machine.create on this database (grant it on the Roles screen, then re-run installedBase()).');

            return;
        }

        foreach ($this->machinesAtSites() as [$customer, $branch, $item, $description, $make, $model, $department, $monthsAgo, $warrantyMonths, $cover, $coverAfter, $value, $state]) {
            $n++;
            $installed = $monthsAgo === 0 ? $this->today->subDays(18) : $this->today->subMonths($monthsAgo)->startOfMonth()->addDays(9);
            $warranty = $installed->addMonths($warrantyMonths)->subDay();
            $coverUntil = $cover === 'none' ? '' : $warranty->addMonths($coverAfter)->toDateString();
            $coverUntil = $cover !== 'none' && $warranty->lessThan($this->today) ? $this->today->addDays(20 + $n * 3)->toDateString() : $coverUntil;

            $machine = $this->at($installed->setTime(12, 0)->lessThan($this->now) ? $installed->setTime(12, 0) : $this->now->subMinutes(5), fn () => $machines->save(null, [
                'item_id' => $item === '' ? '' : (string) $this->item($item)->id, 'description' => $description, 'make' => $make, 'model' => $model, 'supplied_by_us' => $item !== '',
                'purchase_value' => $value, 'location_id' => (string) $this->sites[$branch]->id, 'customer_ledger_id' => (string) $this->ledgers[$customer]->id,
                'serial_no' => sprintf('%s-%05d', $item === '' ? strtoupper(substr($make, 0, 2)) : 'NE', 24000 + $n * 37), 'department' => $department,
                'installed_on' => $installed->toDateString(), 'warranty_until' => $warranty->toDateString(), 'cover_kind' => $cover, 'cover_until' => $coverUntil, 'remarks' => '',
            ], $service));

            if ($state !== '') {
                $machines->setState($machine, $state, $item === '' ? 'Batteries dead; customer asked us to quote for a replacement' : 'Contactor failure reported by the operator', null, $service);
            }
        }
    }

    /**
     * [customer, branch, item ('' = another make), description, make, model, department, installed months ago (0 = this month), warranty months, cover (amc | none),
     * cover months after the warranty, value, state ('' = in use)].
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: int, 8: int, 9: string, 10: int, 11: string, 12: string}>
     */
    private function machinesAtSites(): array
    {
        return [
            ['navjeevan', 'AHD', 'UPS-10K', '', 'Navtej', 'UPS-10K', 'ICU', 30, 24, 'amc', 9, '139000', ''],
            ['navjeevan', 'AHD', 'UPS-10K', '', 'Navtej', 'UPS-10K', 'Operation theatre', 30, 24, 'amc', 7, '139000', ''],
            ['navjeevan', 'AHD', '', 'Online UPS 6 kVA', 'Volturex', 'VX-6000', 'Pathology lab', 62, 24, 'none', 0, '', ''],
            ['svtech', 'BLR', '', 'Modular UPS 40 kVA', 'Powercraft', 'PC-M40', 'BMS room', 48, 24, 'amc', 25, '780000', ''],
            ['skyline', 'MUM', '', 'Online UPS 20 kVA', 'Volturex', 'VX-20K', 'Data room', 70, 24, 'none', 0, '', 'not_working'],
            ['suryodaya', 'AHD', 'INV-H5K', '', 'Navtej', 'INV-H5K', 'Villa site 1', 0, 60, 'none', 0, '50900', ''],
            ['suryodaya', 'AHD', 'INV-H5K', '', 'Navtej', 'INV-H5K', 'Villa site 2', 0, 60, 'none', 0, '50900', ''],
            ['suryodaya', 'AHD', 'INV-H5K', '', 'Navtej', 'INV-H5K', 'Villa site 3', 0, 60, 'none', 0, '50900', ''],
            ['suryodaya', 'AHD', 'BAT-LFP48', '', 'Navtej', 'BAT-LFP48', 'Villa site 1', 0, 60, 'none', 0, '108600', ''],
            ['chargegrid', 'MUM', 'EVC-7K', '', 'Navtej', 'EVC-7K', 'Powai – Society A', 9, 24, 'amc', 15, '38000', ''],
            ['chargegrid', 'MUM', 'EVC-7K', '', 'Navtej', 'EVC-7K', 'Powai – Society B', 9, 24, 'amc', 15, '38000', 'not_working'],
            ['chargegrid', 'MUM', 'EVC-7K', '', 'Navtej', 'EVC-7K', 'Chembur – Society C', 8, 24, 'amc', 16, '38000', ''],
            ['aryan', 'SND', 'BAT-LFP48', '', 'Navtej', 'BAT-LFP48', 'Pilot e-loader 1', 2, 36, 'none', 0, '108640', ''],
            ['aryan', 'SND', 'BAT-LFP48', '', 'Navtej', 'BAT-LFP48', 'Pilot e-loader 2', 2, 36, 'none', 0, '108640', ''],
            ['powerzone', 'AHD', 'UPS-3K', '', 'Navtej', 'UPS-3K', 'Showroom demo unit', 14, 24, 'none', 0, '36500', ''],
        ];
    }

    // ---- calls, commission, people ----------------------------------------------------------------------------------------------

    private function calls(): void
    {
        $calls = app(CallService::class);
        $tele = $this->people['tele'];
        $head = $this->people['sales'];

        foreach ([['GREET', 'Greeted, said who is calling and why', 1], ['NEED', 'Found out the requirement (product, quantity, when, budget)', 3], ['PRODUCT', 'Suggested the right product and explained the price', 2],
            ['OBJECTION', 'Handled doubts without arguing', 2], ['NEXT', 'Agreed the next step and a date', 3]] as $i => [$code, $name, $weight]) {
            CallCheck::query()->create(['code' => $code, 'name' => $name, 'weight' => $weight, 'sort_order' => ($i + 1) * 10, 'status' => 'active']);
        }

        $at = fn (int $daysAgo, string $time) => $daysAgo === 0 ? $this->now->subMinutes((int) $time)->format('Y-m-d H:i:s') : $this->today->subDays($daysAgo)->setTimeFromTimeString($time)->format('Y-m-d H:i:s');
        $log = fn (User $who, int $daysAgo, string $time, string $direction, string $outcome, string $phone, int $seconds = 0, string $source = 'manual', string $notes = '') => $calls->log(['direction' => $direction, 'outcome' => $outcome, 'phone' => $phone, 'started_at' => $at($daysAgo, $time),
            'duration_seconds' => $seconds, 'notes' => $notes, 'device_call_id' => $source === 'device' ? 'nel-'.$who->id.'-'.$daysAgo.'-'.str_replace(':', '', $time) : ''], $who, $source)['call'];

        // a calling week on the inside-sales desk: outgoing rounds to dealers and installers (numbers that are not leads yet)
        $outcomes = [['connected', 210], ['not_answered', 0], ['connected', 120], ['busy', 0], ['connected', 330], ['connected', 65]];
        foreach ([4, 3, 2, 1] as $day) {
            foreach (['10:05', '10:40', '11:25', '12:50', '15:10', '16:35'] as $n => $time) {
                [$outcome, $seconds] = $outcomes[($n + $day) % count($outcomes)];
                $log($tele, $day, $time, 'outgoing', $outcome, '98790000'.str_pad((string) ($day * 10 + $n), 2, '0', STR_PAD_LEFT), $seconds, $day <= 2 ? 'device' : 'manual');
            }
        }

        $good = $log($tele, 2, '17:05', 'outgoing', 'connected', $this->contacts['towerinfra']['mobile'], 280, 'manual', 'Pinnacle: technical committee meets on Friday; asked for the cycle-life data sheet');
        $weak = $log($tele, 1, '11:50', 'outgoing', 'connected', '9879000099', 95, 'device', 'Installer asked for prices; sent the catalogue');
        $log($tele, 0, '75', 'incoming', 'missed', '9879000098', 0, 'device');
        $log($tele, 1, '18:10', 'incoming', 'rejected', '9879000097', 0, 'device');
        $log($this->people['bde_ahd'], 1, '12:15', 'outgoing', 'connected', $this->contacts['suryodaya']['mobile'], 410, 'device', 'Remaining 16 sites ready next week; asked for a second engineer');
        $log($this->people['bde_mum'], 1, '16:40', 'outgoing', 'connected', $this->contacts['chargegrid']['mobile'], 300, 'manual', 'PO approval pending at our end – promised by Monday');
        $log($this->people['bde_del'], 0, '40', 'outgoing', 'not_answered', $this->contacts['ncrinfra']['mobile'], 0, 'device');
        $log($this->people['bde_blr'], 2, '11:30', 'outgoing', 'connected', $this->contacts['svtech']['mobile'], 190, 'manual', 'Delivery and installation fixed for tomorrow');

        $rate = fn (array $ratings) => CallCheck::query()->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [$id => $ratings[$code] ?? 'yes'])->all();
        $calls->review($good, $rate([]), 'Good call: clear next step and a date.', $head);
        $calls->review($weak, $rate(['NEED' => 'partly', 'NEXT' => 'no']), 'Ask for quantities and the project date before sending prices.', $head);

        // Ahmedabad's new marketplace and website enquiries go to Kunal and Neha in turn
        $sources = LeadSource::query()->whereIn('code', ['INDIAMART', 'JUSTDIAL', 'WEBSITE'])->pluck('id')->map(fn ($id) => (string) $id)->all();
        app(LeadAssigner::class)->save(null, ['name' => 'Ahmedabad marketplace and website enquiries', 'location_id' => (string) $this->sites['AHD']->id, 'method' => 'round_robin',
            'member_ids' => [(string) $this->people['bde_ahd']->id, (string) $tele->id], 'source_ids' => $sources, 'priority' => '10', 'skip_on_leave' => true, 'status' => 'active'], $head);
    }

    /** A commission scheme (1 % of the taxable value, 1.5 % on LED lighting, returns taken back) and last month's run, approved by the MD. */
    private function commission(): void
    {
        $accounts = $this->people['accounts'];
        Auth::setUser($accounts);
        $plans = app(CommissionPlanService::class);
        $plan = $plans->create(['code' => 'SALES', 'name' => 'Sales commission 2026-27'], $accounts);
        $draft = CommissionPlanVersion::query()->where('commission_plan_id', $plan->id)->firstOrFail();
        $plans->save($draft, ['effective_from' => $this->today->subDays(120)->startOfMonth()->toDateString(), 'effective_to' => '', 'returns' => 'deduct',
            'notes' => '1 % of the taxable value of every sale; 1.5 % on LED lighting; returns and credit notes taken back.',
            'rules' => [['user_id' => '', 'sales_team_id' => '', 'item_group_id' => '', 'rate_percent' => '1'], ['user_id' => '', 'sales_team_id' => '', 'item_group_id' => (string) ItemGroup::query()->where('code', 'EL-LED')->value('id'), 'rate_percent' => '1.5']]], $accounts);
        $plans->publish($draft->fresh(), $accounts);

        $month = $this->today->subMonthNoOverflow();
        $runs = app(CommissionRunService::class);
        $run = $runs->calculate($plan->fresh(), $month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString(), $accounts);
        $runs->submit($run, $accounts);
        Auth::setUser($this->people['md']);
        app(ApprovalService::class)->approve($run->fresh(), $this->people['md'], 'Checked against the invoices and the returns of the month');
        Auth::forgetUser();
    }

    private function employees(): void
    {
        $hr = $this->people['hr'];
        Auth::setUser($hr);
        $service = app(EmployeeService::class);
        $dept = fn (string $code) => (string) Department::query()->where('code', $code)->value('id');
        $desig = fn (string $code) => (string) Designation::query()->where('code', $code)->value('id');

        // [login key or plain name, department, designation, branch, reports to, joined, date of birth, type]
        $people = [
            ['md', 'MGT', 'MD', 'AHD', null, '2011-04-01', '1971-08-14', 'permanent'],
            ['sales', 'SAL', 'SH', 'AHD', 'md', '2016-06-01', '1980-02-11', 'permanent'],
            ['bde_ahd', 'SAL', 'BDE', 'AHD', 'sales', '2021-07-12', '1994-05-23', 'permanent'],
            ['bde_mum', 'SAL', 'BDE', 'MUM', 'sales', '2022-01-10', '1993-11-02', 'permanent'],
            ['bde_del', 'SAL', 'BDE', 'DEL', 'sales', '2023-03-06', '1991-09-17', 'permanent'],
            ['bde_blr', 'SAL', 'BDE', 'BLR', 'sales', $this->today->subMonths(4)->startOfMonth()->toDateString(), '1997-01-29', 'probation'],
            ['tele', 'SAL', 'TC', 'AHD', 'sales', '2024-09-02', '1999-07-08', 'permanent'],
            ['plant', 'PRD', 'PH', 'SND', 'md', '2013-02-04', '1975-12-19', 'permanent'],
            ['production', 'PRD', 'PRM', 'SND', 'plant', '2017-05-15', '1984-03-27', 'permanent'],
            ['operator', 'PRD', 'OPR', 'SND', 'production', '2019-08-01', '1990-10-05', 'permanent'],
            ['qa', 'QAC', 'QM', 'SND', 'plant', '2018-10-08', '1986-06-30', 'permanent'],
            ['maintenance', 'MNT', 'ME', 'SND', 'plant', '2020-01-20', '1988-04-14', 'permanent'],
            ['store', 'STR', 'SK', 'SND', 'plant', '2019-03-11', '1989-08-21', 'permanent'],
            ['purchase', 'PUR', 'PO', 'SND', 'plant', '2018-07-02', '1987-02-06', 'permanent'],
            ['accounts', 'ACC', 'AC', 'AHD', 'md', '2017-11-06', '1988-12-12', 'permanent'],
            ['service', 'SVC', 'SM', 'AHD', 'md', '2019-06-17', '1985-09-09', 'permanent'],
            ['hr', 'HRA', 'HRM', 'AHD', 'md', '2015-09-01', '1983-01-25', 'permanent'],
            ['driver', 'STR', 'DRV', 'AHD', 'store', '2022-04-04', '1987-07-15', 'contract'],
            ['admin', 'ITS', 'ADM', 'AHD', 'md', '2020-08-10', '1992-03-03', 'permanent'],
            ['Sunil Rathod', 'PRD', 'OPR', 'SND', 'production', '2021-02-01', '1995-06-11', 'permanent'],
            ['Meena Chauhan', 'PRD', 'OPR', 'SND', 'production', '2024-01-08', '1998-09-02', 'contract'],
            ['Farhan Qureshi', 'PRD', 'TEC', 'SND', 'production', '2023-06-12', '1996-12-20', 'permanent'],
            ['Deepak Gupta', 'SVC', 'SE', 'DEL', 'service', '2021-12-06', '1992-04-18', 'permanent'],
            ['Rohit Kulkarni', 'SVC', 'SE', 'MUM', 'service', '2023-04-03', '1994-08-27', 'permanent'],
            ['Arjun Reddy', 'SVC', 'SE', 'BLR', 'service', '2022-09-19', '1993-02-14', 'permanent'],
        ];

        /** @var array<string, Employee> $made */
        $made = [];
        foreach ($people as $i => [$who, $d, $g, $branch, $boss, $joined, $dob, $type]) {
            $user = $this->people[$who] ?? null;
            $employee = $service->create([
                'code' => 'NEL-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'name' => $user === null ? $who : (string) preg_replace('/\s*\(.*\)$/', '', $user->name),
                'location_id' => (string) $this->sites[$branch]->id, 'department_id' => $dept($d), 'designation_id' => $desig($g), 'reports_to_id' => $boss === null ? '' : (string) $made[$boss]->id,
                'employment_type' => $type, 'joining_date' => $joined, 'probation_end_date' => $type === 'probation' ? CarbonImmutable::parse($joined)->addMonths(6)->toDateString() : '',
                'date_of_birth' => $dob, 'work_email' => $user === null ? '' : $user->email,
            ], $hr);

            if ($user !== null) {
                $service->linkUser($employee, $user, $hr);
            }

            $made[$who] = $employee;
        }

        $service->recordNotice($made['Rohit Kulkarni'], $this->today->addDays(25)->toDateString(), 'Moving to his home town', $hr);
        Auth::forgetUser();
    }

    // ---- the books ---------------------------------------------------------------------------------------------------------------

    private function books(Company $company): void
    {
        $accounts = $this->people['accounts'];
        $md = $this->people['md'];
        $vouchers = app(VoucherService::class);
        $approvals = app(ApprovalService::class);
        $id = fn (string $key) => (string) $this->ledgers[$key]->id;
        $cc = fn (string $code) => (string) $this->centres[$code]->id;

        Auth::setUser($accounts);
        $years = app(FinancialYears::class);
        $start = $years->firstChoices($company->id)[0]['starts_on'];

        if ($years->first($company->id) === null) {
            $years->open($company->id, $accounts, $start);
        }

        // the invoices were made before the books began: their bills now, so the customers' receipts below are set against them (oldest first)
        app(BillBook::class)->sync($company->id);

        $post = function (Voucher $voucher) use ($approvals, $accounts, $md): Voucher {
            $approvals->submit($voucher, $accounts);
            Auth::setUser($md);
            $approvals->approve($voucher->fresh(), $md, 'Checked against the bill and the bank statement');
            Auth::setUser($accounts);

            return $voucher->fresh();
        };

        // [days ago, what to do: post | submit | draft, input (+ 'site', + 'keep' to find the voucher again)]
        $entry = function (int $daysAgo, string $mode, array $input) use ($vouchers, $approvals, $accounts, $post, $start): void {
            $site = (string) ($input['site'] ?? 'AHD');
            $keep = (string) ($input['keep'] ?? '');
            unset($input['site'], $input['keep']);

            $this->on($daysAgo, '16:00', function () use ($vouchers, $approvals, $accounts, $post, $mode, $input, $start, $site, $keep) {
                Auth::setUser($accounts);
                $voucher = $vouchers->create($input + ['voucher_date' => max($start, now()->toDateString()), 'location_id' => (string) $this->sites[$site]->id], $accounts);
                $voucher = match ($mode) {
                    'post' => $post($voucher),
                    'submit' => tap($voucher, fn () => $approvals->submit($voucher, $accounts)),
                    default => $voucher,
                };
                $keep === '' || $this->kept[$keep] = $voucher;
            });
        };

        // opening balances where the books begin
        $opening = [['hdfc', '6850000', ''], ['cash', '85000', ''], ['petty_snd', '25000', ''], ['plant_machinery', '18500000', ''], ['deposits', '650000', ''],
            ['share_capital', '', '15000000'], ['loan', '', '6000000']];
        $debits = array_sum(array_map(fn (array $l) => (int) ($l[1] ?: 0), $opening));
        $credits = array_sum(array_map(fn (array $l) => (int) ($l[2] ?: 0), $opening));
        $opening[] = ['reserve', '', (string) ($debits - $credits)];
        $this->at(CarbonImmutable::parse($start)->setTime(10, 0), fn () => $post($vouchers->create([
            'voucher_type' => 'opening', 'location_id' => (string) $this->sites['AHD']->id, 'narration' => 'Balances brought forward from the audited balance sheet',
            'lines' => array_map(fn (array $l) => array_filter(['ledger_id' => $id($l[0]), 'debit' => $l[1], 'credit' => $l[2]], fn ($v) => $v !== ''), $opening),
        ], $accounts)));

        // A3a: every invoice and approved return posts itself (sales manufactured or traded, output GST, round-off) — the accounts, the start, then the sweep
        $rules = app(PostingRules::class);
        foreach (['sales' => 'sales', 'output_cgst' => 'out_cgst', 'output_sgst' => 'out_sgst', 'output_igst' => 'out_igst', 'round_off' => 'round_off'] as $rule => $key) {
            $rules->save($rule, null, null, (int) $this->ledgers[$key]->id, $md);
        }
        $traded = ['UPS-10K', 'EVC-7K', 'SMPS-24V', 'LED-FL150', 'MTR-3P', 'BAT-LFP12'];
        foreach (Item::query()->whereIn('code', $traded)->pluck('id') as $itemId) {
            $rules->save('sales', (int) $itemId, null, (int) $this->ledgers['sales_traded']->id, $md);
        }
        $rules->setStart($start, $md);
        app(SalesPosting::class)->sweep($company->id);

        $branchOf = fn (int $locationId) => (string) array_search($locationId, array_map(fn (Location $l) => (int) $l->id, $this->sites), true);
        $invoices = SalesInvoice::query()->where('status', SalesInvoice::ISSUED)->orderBy('invoice_date')->orderBy('id')->get();
        $daysAgo = fn (CarbonInterface $date) => (int) CarbonImmutable::parse($date->toDateString())->diffInDays($this->today);

        // customers paid the older invoices (Sabarmati half so far); the recent ones are still outstanding
        foreach ($invoices as $invoice) {
            $age = $daysAgo($invoice->invoice_date);

            if ($age < 12) {
                continue;
            }

            $sabarmati = (int) $invoice->customer_ledger_id === (int) $this->ledgers['sabarmati']->id;
            $amount = $sabarmati ? bcdiv((string) $invoice->grand_total, '2', 2) : (string) $invoice->grand_total;
            $when = max(1, $age - ($sabarmati ? 40 : 10));
            $entry($when, 'post', ['voucher_type' => 'receipt', 'site' => $branchOf((int) $invoice->location_id), 'head_ledger_id' => $id('hdfc'), 'reference_no' => 'UTR '.strtoupper(substr(md5((string) $invoice->invoice_number), 0, 12)),
                'narration' => ($sabarmati ? '50 % against ' : 'Against ').$invoice->invoice_number, 'lines' => [['ledger_id' => (string) $invoice->customer_ledger_id, 'amount' => $amount]]]);
        }

        // every supplier bill, for what was received (before GST, then GST by the supplier's state), charged to the factory stores
        $bill = function (string $receipt, int $daysAgo, string $mode = 'post') use ($entry, $id, $cc) {
            $grn = $this->receipts[$receipt]->fresh() ?? throw new \RuntimeException("No receipt {$receipt}.");
            $taxable = '0';
            $tax = '0';
            $traded = false;

            foreach ($grn->items()->get() as $line) {
                $item = Item::query()->whereKey($line->item_id)->firstOrFail();
                $traded = $traded || (int) ItemGroup::query()->whereKey($item->item_group_id)->value('parent_id') === (int) ItemGroup::query()->where('code', 'EL-FG')->value('id');
                $value = bcadd(bcmul((string) $line->base_accepted, (string) $line->unit_cost, 4), '0.005', 2);
                $taxable = bcadd($taxable, $value, 2);
                $tax = bcadd($tax, bcadd(bcdiv(bcmul($value, (string) $item->gst_rate, 4), '100', 4), '0.005', 2), 2);
            }

            $supplier = (string) array_search((int) $grn->supplier_ledger_id, array_map(fn (Ledger $l) => (int) $l->id, $this->ledgers), true);
            $interstate = ($this->supplierState[$supplier] ?? '24') !== '24';
            $half = bcdiv($tax, '2', 2);
            $taxLines = $interstate ? [['ledger_id' => $id('in_igst'), 'debit' => $tax]] : [['ledger_id' => $id('in_cgst'), 'debit' => $half], ['ledger_id' => $id('in_sgst'), 'debit' => bcsub($tax, $half, 2)]];
            $po = PurchaseOrder::query()->whereKey($grn->purchase_order_id)->value('po_number');

            $entry($daysAgo, $mode, ['voucher_type' => 'journal', 'site' => 'SND', 'reference_no' => (string) $grn->supplier_invoice_no, 'narration' => "Purchase bill {$grn->supplier_invoice_no} against {$po} / {$grn->grn_number}",
                'lines' => [['ledger_id' => $id($traded ? 'purchase_traded' : 'purchase'), 'debit' => $taxable, 'cost_center_id' => $cc('FAC-STR')], ...$taxLines,
                    ['ledger_id' => (string) $grn->supplier_ledger_id, 'credit' => bcadd($taxable, $tax, 2), 'bill_mode' => 'new', 'bill_reference' => (string) $grn->supplier_invoice_no]]]);
        };

        foreach ([['P1#94', 93], ['P2#93', 92], ['P3#92', 91], ['P4#90', 89], ['P5#85', 84], ['P6#88', 87], ['P7#87', 86], ['P8#86', 85], ['P9#90', 89], ['P10#89', 88], ['P11#88', 87],
            ['P12#70', 69], ['P13#72', 71], ['P14#68', 67], ['P4#60', 59], ['PS#52', 51], ['P15#50', 49], ['PI#36', 35], ['PV#34', 33], ['P16#24', 23]] as [$receipt, $days]) {
            $bill($receipt, $days);
        }

        $pay = fn (int $daysAgo, string $mode, string $head, array $lines, string $reference, string $narration, string $site = 'AHD', string $keep = '') => $entry($daysAgo, $mode, [
            'voucher_type' => 'payment', 'site' => $site, 'keep' => $keep, 'head_ledger_id' => $id($head), 'reference_no' => $reference, 'narration' => $narration,
            'lines' => array_map(fn (array $l) => array_filter(['ledger_id' => $id($l[0]), 'amount' => $l[1], 'cost_center_id' => isset($l[2]) ? $cc($l[2]) : ''], fn ($v) => $v !== ''), $lines),
        ]);

        // suppliers paid on their credit terms (part payments where the bill is large); the debit notes are adjusted by the suppliers on their next bill
        $pay(60, 'post', 'hdfc', [['pcb', '250000'], ['pack', '162014']], 'NEFT N2026100501', 'Shree Circuits (part) and Om Packaging – bills of last quarter');
        $pay(58, 'post', 'hdfc', [['magnetics', '1500000']], 'RTGS R2026100733', 'Ambica Transformers – part payment against ATC/2627/0612', 'SND');
        $pay(55, 'post', 'hdfc', [['cells', '3000000']], 'RTGS R2026101012', 'Voltcell – part payment against VEI/TN/26-27/0457', 'SND');
        $pay(50, 'post', 'hdfc', [['semi', '2500000'], ['passive', '300000']], 'RTGS R2026101521', 'Arihant (part) and Kaveri – component bills', 'SND');
        $pay(45, 'post', 'hdfc', [['battery', '1000000'], ['enclosure', '1000000']], 'RTGS R2026102011', 'Powerline VRLA and Precision Sheet Metal – part payments', 'SND');
        $pay(40, 'post', 'hdfc', [['mech', '800000'], ['wire', '600000'], ['chem', '250000']], 'RTGS R2026102508', 'Unique Polymers, Gujarat Cables, Solderite – bills of September', 'SND');
        $pay(30, 'post', 'hdfc', [['oem', '1500000']], 'RTGS R2026110402', 'Lumen Power – part payment for the 10 kVA UPS and chargers');

        // job work, freight, power, wages, salaries, rent; petty cash at the factory; a reversal of a wrongly booked bill
        $entry(33, 'post', ['voucher_type' => 'journal', 'site' => 'SND', 'reference_no' => 'NPC/INV/0631', 'narration' => 'Powder coating of 192 UPS 3 kVA enclosures @ ₹145 (job work, SAC 9988)',
            'lines' => [['ledger_id' => $id('job_work'), 'debit' => '27840', 'cost_center_id' => $cc('FAC-ASSY')], ['ledger_id' => $id('in_cgst'), 'debit' => '2505.60'], ['ledger_id' => $id('in_sgst'), 'debit' => '2505.60'],
                ['ledger_id' => $id('coater'), 'credit' => '32851.20', 'bill_mode' => 'new', 'bill_reference' => 'NPC/INV/0631']]]);
        $pay(28, 'post', 'hdfc', [['coater', '32851.20']], 'NEFT N2026110602', 'Navrang Powder Coaters – bill NPC/INV/0631', 'SND');
        $entry(26, 'post', ['voucher_type' => 'contra', 'head_ledger_id' => $id('hdfc'), 'reference_no' => 'CHQ 118845', 'narration' => 'Cash for the factory petty cash', 'lines' => [['ledger_id' => $id('petty_snd'), 'amount' => '60000']], 'site' => 'SND']);
        $pay(25, 'post', 'petty_snd', [['wages', '38400', 'FAC-ASSY'], ['freight_in', '6500', 'FAC-STR']], 'PCV/SND/214', 'Contract helpers for the burn-in shift; local cartage of enclosures', 'SND');
        $pay(21, 'post', 'hdfc', [['repairs', '86500', 'FAC-SMT']], 'NEFT N2026111402', 'Sanand Roadlines – freight for the quarter (booked to repairs by mistake)', 'SND', 'wrong');
        $this->on(20, '11:00', function () use ($vouchers, $post, $accounts) {
            Auth::setUser($accounts);
            $post($vouchers->reverse($this->kept['wrong'], now()->toDateString(), 'Freight booked to machinery repairs instead of freight outward', $accounts));
        });
        $pay(20, 'post', 'hdfc', [['freight_out', '86500', 'SAL-GUJ']], 'NEFT N2026111402', 'Sanand Roadlines – freight for the quarter', 'SND');
        $pay(15, 'post', 'hdfc', [['power', '412000', 'FAC-SMT'], ['power', '188000', 'FAC-ASSY']], 'UGVCL/NOV', 'Factory electricity bill for the month (SMT line and assembly)', 'SND');
        $pay(12, 'post', 'hdfc', [['promotion', '145000', 'BR-DEL']], 'NEFT N2026112206', 'Dealer meet at Delhi – venue and travel', 'DEL');
        $pay(8, 'post', 'hdfc', [['warranty', '24600', 'SERVICE']], 'NEFT N2026112609', 'Replacement VRLA sets for the UPS lot 2 failures (to be claimed from the supplier)', 'SND');
        $pay(5, 'post', 'hdfc', [['salaries', '640000', 'HO-OVH'], ['salaries', '520000', 'SAL-GUJ'], ['salaries', '260000', 'BR-MUM'], ['salaries', '240000', 'BR-DEL'], ['salaries', '230000', 'BR-BLR'],
            ['salaries', '1180000', 'FAC-SMT'], ['salaries', '940000', 'FAC-ASSY'], ['salaries', '210000', 'SERVICE']], 'SAL/2026-11', 'Staff salaries for November, charged to the departments');
        $pay(4, 'post', 'hdfc', [['rent', '95000', 'BR-MUM'], ['rent', '110000', 'BR-DEL'], ['rent', '85000', 'BR-BLR']], 'NEFT N2026120101', 'Warehouse rent for the month – Bhiwandi, Okhla, Peenya');

        // waiting for the MD, and a draft
        $pay(2, 'submit', 'hdfc', [['magnetics', '500000']], 'RTGS (to be issued)', 'Ambica Transformers – part payment against ATC/2627/0744', 'SND');
        $pay(1, 'submit', 'hdfc', [['semi', '1000000']], 'RTGS (to be issued)', 'Arihant Electronic Components – part payment', 'SND');
        $pay(0, 'draft', 'hdfc', [['cells', '1000000']], 'RTGS (to be issued)', 'Voltcell – part payment for the BAT-LFP12 lot', 'SND');

        $this->play();
        Auth::forgetGuards();
    }

    /** @var array<string, Voucher> vouchers the story comes back to (a reversal) */
    private array $kept = [];

    private function tasks(): void
    {
        $tasks = app(TaskService::class);

        // [who, title, description, priority, due in days]
        foreach ([
            ['accounts', 'Send the November sales register to the GST consultant', 'GSTR-1 working for the three registrations (Gujarat, Maharashtra, Delhi, Karnataka branches)', 'high', 2],
            ['accounts', 'Follow up Sabarmati Urban Power for the balance 50 %', 'Bill submitted with the delivery challans of both lots; ask the SE’s office for the status', 'high', 1],
            ['sales', 'Review the Q3 distributor scheme with the four BDEs', 'Targets, the LED driver push and the price list for January', 'normal', 3],
            ['bde_mum', 'Call ChargeGrid about the site survey dates', 'Their PO approval is with our MD; plan the survey for 25 sites', 'normal', 1],
            ['purchase', 'Decide the LiFePO4 cell quotation – Voltcell or Sunrise', 'Sunrise is ₹130 a cell cheaper but a new supplier with 45 days lead time; sample test first?', 'urgent', 1],
            ['production', 'Plan UPS 1 kVA lot 3 after the transformer order arrives', '300 units; transformers on order P18 waiting for the MD', 'normal', 2],
            ['qa', 'Close the NCR on UPS 1 kVA lot 2 after the battery replacement', 'Re-test backup time on 10 more units, then close the NCR and the loss record', 'high', 2],
            ['service', 'Schedule the AMC visit at Navjeevan Hospital', 'Two UPS 10 kVA; take a battery tester and the discharge kit', 'normal', 1],
        ] as [$who, $title, $description, $priority, $dueIn]) {
            $tasks->create([
                'title' => $title, 'description' => $description, 'priority' => $priority, 'due_at' => $this->today->addDays($dueIn)->setTime(17, 0)->format('Y-m-d\TH:i'),
                'remind_at' => '', 'recurrence' => 'none', 'assigned_to' => '',
            ], $this->people[$who]);
        }
    }

    // ---- the timeline ---------------------------------------------------------------------------------------------------------------

    /** Schedule a step at a moment `$daysAgo` days back (negative = ahead) at `$time`; the timeline is played in time order by play(). */
    private function on(int $daysAgo, string $time, \Closure $step): void
    {
        $this->timeline[] = [$this->moment($daysAgo, $time), count($this->timeline), $step];
    }

    /** `$daysAgo` days back at `$time`, but never later than a few minutes before the seeder runs (today's steps keep their order by the timeline index). */
    private function moment(int $daysAgo, string $time): CarbonImmutable
    {
        $moment = $this->today->subDays($daysAgo)->setTimeFromTimeString($time);

        return $moment->greaterThan($this->now->subMinutes(5)) ? $this->now->subMinutes(5) : $moment;
    }

    private function play(): void
    {
        usort($this->timeline, fn (array $a, array $b) => [$a[0]->getTimestamp(), $a[1]] <=> [$b[0]->getTimestamp(), $b[1]]);
        $steps = $this->timeline;
        $this->timeline = [];

        foreach ($steps as [$moment, , $step]) {
            $this->at($moment, $step);
        }
    }

    // ---- procurement helpers --------------------------------------------------------------------------------------------------

    /**
     * A purchase order made by Purchase, checked by Accounts that afternoon and — from ₹5 lakh — signed off by the MD the same evening.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string, 4?: string}>  $lines  [item, unit, quantity, rate, "<requisition>:<line index>"]
     */
    private function order(string $key, int $daysAgo, string $supplier, array $lines, int $leadDays, string $outcome, string $terms = self::PO_TERMS): void
    {
        $this->on($daysAgo, '11:00', function () use ($key, $supplier, $lines, $leadDays, $outcome, $terms) {
            $order = app(PurchaseOrderService::class)->create([
                'location_id' => (string) $this->sites['SND']->id, 'supplier_ledger_id' => (string) $this->ledgers[$supplier]->id, 'po_date' => now()->toDateString(),
                'expected_date' => now()->copy()->addDays($leadDays)->toDateString(), 'terms' => $terms,
                'items' => array_map(fn (array $l) => $this->poLine($l), $lines),
            ], $this->people['purchase']);
            $this->orders[$key] = $order;

            if ($outcome !== 'draft') {
                app(ApprovalService::class)->submit($order, $this->people['purchase']);
            }
        });

        if (in_array($outcome, ['draft', 'pending_l1'], true)) {
            return;
        }

        $this->on($daysAgo, '15:30', fn () => app(ApprovalService::class)->approve($this->orders[$key]->fresh(), $this->people['accounts'], 'Rates checked against the last order and the quotation'));

        if ($outcome === 'pending_l2') {
            return;
        }

        $this->on($daysAgo, '18:30', function () use ($key) {
            if ($this->orders[$key]->fresh()->isPendingApproval()) {
                app(ApprovalService::class)->approve($this->orders[$key]->fresh(), $this->people['md'], 'Approved');
            }
        });
    }

    /**
     * @param  array{0: string, 1: string, 2: string, 3: string, 4?: string}  $line
     * @return array<string, string>
     */
    private function poLine(array $line): array
    {
        $row = ['item_id' => (string) $this->item($line[0])->id, 'unit_id' => $this->unit($line[1]), 'quantity' => $line[2], 'rate' => $line[3]];

        if (isset($line[4])) {
            [$requisition, $index] = explode(':', $line[4]);
            $row['requisition_item_id'] = (string) $this->requisitions[$requisition]->items()->orderBy('id')->get()[(int) $index]->id;
        }

        return $row;
    }

    /**
     * Award a request for quotation and send the resulting order for approval.
     *
     * @param  \Closure(Rfq): array<int|string, string>  $choices
     * @param  \Closure(Rfq): array<int|string, string>  $reasons
     */
    private function awarded(string $rfqKey, string $orderKey, int $daysAgo, \Closure $choices, \Closure $reasons): void
    {
        $this->on($daysAgo, '11:00', function () use ($rfqKey, $orderKey, $choices, $reasons) {
            $rfq = $this->rfqs[$rfqKey]->fresh() ?? throw new \RuntimeException("No RFQ {$rfqKey}.");
            $orders = app(RfqService::class)->award($rfq, $choices($rfq), $reasons($rfq), $this->people['purchase']);
            $this->orders[$orderKey] = $orders[0];
            app(ApprovalService::class)->submit($orders[0], $this->people['purchase']);
        });
        $this->on($daysAgo, '15:30', fn () => app(ApprovalService::class)->approve($this->orders[$orderKey]->fresh(), $this->people['accounts'], 'Choice and reason recorded on the comparison; rates match'));
        $this->on($daysAgo, '18:30', function () use ($orderKey) {
            if ($this->orders[$orderKey]->fresh()->isPendingApproval()) {
                app(ApprovalService::class)->approve($this->orders[$orderKey]->fresh(), $this->people['md'], 'Approved');
            }
        });
    }

    /**
     * A goods receipt made by the stores, checked by Accounts against the order and the supplier's invoice (the stock is posted when it is approved).
     *
     * @param  array<int, array<string, string|int>>  $lines  order line index => accepted, rejected, reason, batch, mfg (days before the receipt)
     */
    private function receive(string $orderKey, int $daysAgo, string $time, string $invoice, array $lines, bool $approve = true): void
    {
        $this->on($daysAgo, $time, function () use ($orderKey, $daysAgo, $invoice, $lines, $approve) {
            $order = $this->orders[$orderKey]->fresh() ?? throw new \RuntimeException("No order {$orderKey}.");
            $orderLines = $order->items()->orderBy('line_no')->get()->values();
            $input = [];

            foreach ($lines as $index => $row) {
                $entry = ['accepted' => (string) $row['accepted'], 'rejected' => (string) ($row['rejected'] ?? '0'), 'reject_reason' => (string) ($row['reason'] ?? '')];

                if (isset($row['batch'])) {
                    $item = Item::query()->whereKey($orderLines[$index]->item_id)->firstOrFail();
                    $made = CarbonImmutable::parse(now()->toDateString())->subDays((int) $row['mfg']);
                    $entry += ['batch_no' => (string) $row['batch'], 'mfg_date' => $made->toDateString(),
                        'expiry_date' => $item->has_expiry && (int) $item->shelf_life_days > 0 ? $made->addDays((int) $item->shelf_life_days)->toDateString() : ''];
                }

                $input[$orderLines[$index]->id] = $entry;
            }

            $grn = app(GrnService::class)->create($order, ['grn_date' => now()->toDateString(), 'supplier_invoice_no' => $invoice, 'lines' => $input], $this->people['store']);
            app(ApprovalService::class)->submit($grn, $this->people['store']);
            $this->receipts[$orderKey.'#'.$daysAgo] = $grn;

            if ($approve) {
                app(ApprovalService::class)->approve($grn->fresh(), $this->people['accounts'], 'Quantities and rates match the order and the supplier’s invoice');
            }
        });
    }

    /** Send goods rejected at a receipt back to the supplier on a debit note (approved by Accounts). */
    private function purchaseReturn(string $receipt, int $daysAgo, int $lineIndex, string $reason, string $vehicle, string $quantity): void
    {
        $this->on($daysAgo, '11:00', function () use ($receipt, $lineIndex, $reason, $vehicle, $quantity) {
            $grn = $this->receipts[$receipt]->fresh() ?? throw new \RuntimeException("No receipt {$receipt}.");
            $line = $grn->items()->orderBy('line_no')->get()->values()[$lineIndex];
            $return = app(PurchaseReturnService::class)->create($grn, ['reason' => $reason, 'vehicle_no' => $vehicle, 'lines' => ['accepted' => [], 'rejected' => [$line->id => $quantity]]], $this->people['store']);
            app(ApprovalService::class)->submit($return, $this->people['store']);
            app(ApprovalService::class)->approve($return->fresh(), $this->people['accounts'], 'Debit note agreed with the supplier');
        });
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $lines  [item, unit, quantity] */
    private function requisition(string $key, int $daysAgo, string $department, int $neededIn, string $purpose, array $lines, string $outcome, string $priority = 'normal', string $by = 'production'): void
    {
        $this->on($daysAgo, '10:00', function () use ($key, $department, $neededIn, $purpose, $lines, $outcome, $priority, $by) {
            $requisition = app(PurchaseRequisitionService::class)->create([
                'location_id' => (string) $this->sites['SND']->id, 'needed_by' => now()->copy()->addDays($neededIn)->toDateString(), 'purpose' => $purpose, 'priority' => $priority,
                'department_id' => (string) Department::query()->where('code', $department)->value('id'),
                'items' => array_map(fn (array $l) => ['item_id' => (string) $this->item($l[0])->id, 'unit_id' => $this->unit($l[1]), 'quantity' => $l[2]], $lines),
            ], $this->people[$by]);
            $this->requisitions[$key] = $requisition;

            if ($outcome !== 'draft') {
                app(ApprovalService::class)->submit($requisition, $this->people[$by]);
            }
        });

        if ($outcome === 'approved') {
            $this->on($daysAgo, '10:45', fn () => app(ApprovalService::class)->approve($this->requisitions[$key]->fresh(), $this->people['plant'], 'Needed for the production plan'));
        }
    }

    /** @param  array<string, string>  $quantities  item => quantity in base units */
    private function move(int $daysAgo, string $time, string $from, string $to, array $quantities, string $reason): void
    {
        $this->on($daysAgo, $time, function () use ($from, $to, $quantities, $reason) {
            foreach ($quantities as $code => $quantity) {
                foreach ($this->portions($from, $code, $quantity) as [$batch, $part]) {
                    app(StockService::class)->transfer($this->item($code), $this->sites[$from]->id, $this->sites[$to]->id, $part, $batch, $reason, $this->people['store']);
                }
            }
        });
    }

    // ---- production helpers ----------------------------------------------------------------------------------------------------

    private function build(string $key, string $bom, string $planned, int $daysAgo, string $remarks, bool $release = true, int $startInDays = 0, int $endInDays = 0): void
    {
        $this->on($daysAgo, '09:00', function () use ($key, $bom, $planned, $daysAgo, $remarks, $release, $startInDays, $endInDays) {
            $orders = app(ProductionOrderService::class);
            $start = $startInDays > 0 ? $this->today->addDays($startInDays) : $this->today->subDays(max(0, $daysAgo - 1));
            $end = $endInDays > 0 ? $this->today->addDays($endInDays) : $this->today->subDays(max(0, $daysAgo - 4));
            $order = $orders->create([
                'location_id' => (string) $this->sites['SND']->id, 'bom_id' => (string) $this->boms[$bom]->id, 'planned_quantity' => $planned,
                'planned_start' => $start->toDateString(), 'planned_end' => ($end->lessThan($start) ? $start : $end)->toDateString(), 'remarks' => $remarks,
            ], $this->people['production']);
            $this->builds[$key] = $release ? $orders->release($order, $this->people['production']) : $order;
        });
    }

    /**
     * Issue each component's required quantity (all of them, only some, or all but some), split over the usable batches oldest first.
     *
     * @param  list<string>  $only
     * @param  list<string>  $except
     */
    private function issueAll(string $key, int $daysAgo, string $time, array $only = [], array $except = []): void
    {
        $this->on($daysAgo, $time, function () use ($key, $daysAgo, $only, $except) {
            $order = $this->builds[$key]->fresh();

            foreach ($order->components()->get() as $component) {
                $item = Item::query()->whereKey($component->item_id)->firstOrFail();

                if (($only !== [] && ! in_array($item->code, $only, true)) || in_array($item->code, $except, true)) {
                    continue;
                }

                $quantity = (string) $component->required_quantity;
                if (! Unit::query()->whereKey($item->base_unit_id)->value('decimal_allowed')) {
                    $quantity = (string) (int) ceil((float) $quantity);
                }

                foreach ($this->portions('SND', $item->code, $quantity) as $n => [$batch, $part]) {
                    app(ProductionOrderService::class)->issue($this->builds[$key]->fresh(), (int) $component->id, $batch?->id, $part, "nel-{$key}-{$daysAgo}-{$item->code}-{$n}", $this->people['operator']);
                }
            }
        });
    }

    private function output(string $key, int $daysAgo, string $time, string $good, string $rejected = '0', string $reason = '', string $lot = ''): void
    {
        $this->on($daysAgo, $time, fn () => app(ProductionOrderService::class)->recordOutput($this->builds[$key]->fresh(), array_filter([
            'good_quantity' => $good, 'rejected_quantity' => $rejected, 'reject_reason' => $reason, 'batch_no' => $lot, 'mfg_date' => $lot === '' ? '' : now()->toDateString(),
        ], fn ($v) => $v !== ''), "nel-{$key}-out-{$daysAgo}", $this->people['operator']));
    }

    private function finish(string $key, int $daysAgo, string $note): void
    {
        $this->on($daysAgo, '10:00', fn () => app(ProductionOrderService::class)->complete($this->builds[$key]->fresh(), $note, $this->people['production']));
    }

    /**
     * Split a quantity over the usable batches of an item at a branch, oldest first (an item without batches is one portion).
     *
     * @return list<array{0: Batch|null, 1: string}>
     */
    private function portions(string $site, string $code, string $quantity): array
    {
        $item = $this->item($code);

        if ($item->tracking !== 'batch') {
            return [[null, $quantity]];
        }

        $rows = DB::table('stock_balances')->where('company_id', $item->company_id)->where('location_id', $this->sites[$site]->id)->where('item_id', $item->id)
            ->where('batch_key', '>', 0)->where('quantity', '>', 0)->orderBy('batch_key')->get(['batch_key', 'quantity']);
        $left = bcadd($quantity, '0', 3);
        $out = [];

        foreach ($rows as $row) {
            $batch = Batch::query()->find($row->batch_key);

            if ($batch === null || $batch->status !== 'active' || ($batch->expiry_date !== null && $batch->expiry_date->toDateString() < now()->toDateString())) {
                continue;   // expired or held: it can be scrapped, not moved
            }

            $take = bccomp((string) $row->quantity, $left, 3) >= 0 ? $left : bcadd((string) $row->quantity, '0', 3);
            $out[] = [$batch, $take];
            $left = bcsub($left, $take, 3);

            if (bccomp($left, '0', 3) <= 0) {
                return $out;
            }
        }

        throw new \RuntimeException("The demo story asks for more {$code} at {$site} than is there.");
    }

    // ---- helpers --------------------------------------------------------------------------------------------------------------------

    private function item(string $code): Item
    {
        return Item::query()->where('code', $code)->firstOrFail();
    }

    private function unit(string $code): string
    {
        return (string) Unit::query()->where('code', $code)->value('id');
    }

    /** The branch's list price of an item (Ahmedabad's list ± the branch's factor, to the rupee). */
    private function price(string $code, string $branch): string
    {
        foreach (self::catalogue() as $row) {
            if ($row[0] === $code) {
                return $row[11] === '' ? '0' : bcdiv(bcmul($row[11], (string) (100 + self::PRICE_FACTOR[$branch]), 2), '100', 0);
            }
        }

        return '0';
    }

    /** @param  list<array{0: string, 1: string}>  $lines */
    private function value(array $lines, string $branch): string
    {
        return (string) array_sum(array_map(fn (array $l) => (int) $this->price($l[0], $branch) * (int) $l[1], $lines));
    }

    /**
     * @param  list<array{0: string, 1: string}>  $lines
     * @return list<array<string, string>>
     */
    private function interests(array $lines, string $branch): array
    {
        return array_map(fn (array $l) => ['id' => '', 'item_id' => (string) $this->item($l[0])->id, 'description' => '', 'quantity' => $l[1], 'unit_id' => '', 'expected_rate' => $this->price($l[0], $branch)], $lines);
    }

    private function source(string $code): string
    {
        return (string) LeadSource::query()->where('code', $code)->value('id');
    }

    private function outcome(string $code): string
    {
        return (string) FollowupOutcome::query()->where('code', $code)->value('id');
    }

    private function gstin(string $stateCode, string $pan): string
    {
        $first14 = $stateCode.$pan.'1Z';

        return $first14.Gstin::checkCharacter($first14);
    }

    /** @return list<array<string, mixed>> */
    private function address(string $stateCode, string $line, string $city, string $pin): array
    {
        return [[
            'id' => '', 'label' => 'Registered office', 'is_billing' => true, 'is_shipping' => true, 'is_default_billing' => true, 'is_default_shipping' => true,
            'line1' => $line, 'line2' => '', 'city' => $city, 'state_id' => (string) State::query()->where('gst_code', $stateCode)->value('id'), 'district_id' => '',
            'pin_code' => $pin, 'gstin' => '', 'phone' => '',
        ]];
    }

    /**
     * @param  array<string, mixed>  $ledger
     * @param  array<string, mixed>  $extra
     */
    private function ledger(LedgerType $type, User $by, array $ledger, array $extra = []): Ledger
    {
        $input = [
            'ledger' => [
                'code' => '', 'legal_name' => '', 'customer_kind' => '', 'gstin' => '', 'pan' => '', 'email' => '', 'phone' => '', 'credit_days' => '', 'credit_limit' => '',
                'lead_time_days' => '', 'payment_preferences' => [], 'status' => 'active', 'remarks' => '', ...$ledger,
                'account_group_id' => (string) AccountGroup::query()->where('code', $ledger['group'])->value('id'),
            ],
            'addresses' => [], 'contacts' => [], 'bank' => null, ...$extra,
        ];
        unset($input['ledger']['group']);

        return app(LedgerService::class)->save($type, $input, null, $by);
    }

    private function approveLedger(Ledger $ledger, User $submitter, User $decider): void
    {
        app(ApprovalService::class)->submit($ledger, $submitter);
        app(ApprovalService::class)->approve($ledger->fresh(), $decider, 'Verified against the GST certificate and a cancelled cheque');
    }

    private function location(Company $company, string $code, string $name, string $city, string $state, string $stateCode, string $pin, float $lat, float $lng): Location
    {
        $existing = Location::withoutGlobalScopes()->where('company_id', $company->id)->where('code', $code)->first();

        if ($existing) {
            return $existing;
        }

        $location = new Location([
            'code' => $code, 'name' => $name, 'city' => $city, 'state' => $state, 'state_code' => $stateCode, 'pin_code' => $pin, 'latitude' => $lat, 'longitude' => $lng, 'status' => 'active',
        ]);
        // GST is registered per state: each branch outside Gujarat has a registration of its own (same PAN, fictitious)
        if ($company->gstin && Gstin::stateCode((string) $company->gstin) !== $stateCode) {
            $first14 = $stateCode.Gstin::pan((string) $company->gstin).'1Z';
            $location->gstin = $first14.Gstin::checkCharacter($first14);
        }

        $location->forceFill(['company_id' => $company->id])->save();

        return $location;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $step
     * @return T
     */
    private function at(CarbonInterface $moment, \Closure $step): mixed
    {
        return Carbon::withTestNow($moment, $step);
    }
}
