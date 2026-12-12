# MASTER DEVELOPMENT PROMPT
## Industrial Loss Intelligence & Complete ERP — Advanced ERP Feature Integration

> Received from the owner on 2026-12-01 (pasted in a working session, saved here verbatim so every later session works from the same text).
> The two brochure images it mentions were not attached to that message; the module lists below transcribe their features.
> The audit it asks for first: [docs/erp-expansion-audit.md](docs/erp-expansion-audit.md).

### 1. ROLE

Act as a Principal ERP Software Architect, Senior Laravel Developer, Database Architect, Manufacturing ERP Specialist, Accounting & GST Specialist, UI/UX Engineer, API Integration Engineer, Security Engineer and QA Automation Lead.

Your responsibility is to extend my existing **Industrial Loss Intelligence & Complete ERP** into a complete, commercially viable, enterprise-grade ERP platform.

I have provided two ERP brochure images containing additional ERP functionality. Treat those images as the feature reference and implement their requirements in my existing software.

**This is an EXISTING PROJECT ENHANCEMENT, not a greenfield development project.**

### 2. CRITICAL EXISTING PROJECT PROTECTION

Before writing code:

1. Inspect the complete existing repository.
2. Identify the programming language, framework, versions and architecture.
3. Identify the database and existing database relationships.
4. Inspect existing modules, routes, controllers, models, services and APIs.
5. Understand the existing authentication and authorization system.
6. Inspect existing dashboards, frontend components and UI standards.
7. Identify existing accounting, inventory, purchase, sales and manufacturing functionality.
8. Identify existing Industrial Loss Intelligence and Profit Leakage Radar functionality.
9. Identify duplicate functionality and reusable components.
10. Prepare an implementation gap analysis.

Mandatory restrictions:

- Never replace the existing framework or technology stack.
- Never create a new database to replace the existing database.
- Never delete existing tables or records.
- Never overwrite working business logic without a documented requirement.
- Never duplicate existing modules.
- Never break existing APIs, routes or integrations.
- Never remove existing features to simplify development.
- Use backward-compatible database migrations.
- Maintain existing coding standards and naming conventions.
- Use existing UI components wherever practical.

If the existing project uses Laravel, follow its established architecture and use Laravel-native patterns. Do not introduce another backend framework.

### 3. IMPLEMENT ALL REQUIRED ERP MODULES

#### MODULE 1: ADVANCED ACCOUNTING & FINANCIAL MANAGEMENT

Implement or extend:

- Complete accounting system.
- Cash and bank management.
- Cash book and bank book.
- Day book.
- Quick voucher entry.
- Payment voucher.
- Receipt voucher.
- Contra voucher.
- Journal voucher.
- Sales voucher.
- Purchase voucher.
- Debit note and credit note.
- Interest calculation.
- Depreciation calculation.
- Order management.
- Delivery challan.
- Quotation management.
- TCS and TDS management.
- General ledger.
- Trial balance.
- Multiple trading accounts.
- Profit and loss account.
- Balance sheet.
- Financial analysis reports.
- Tax audit support including Clause 44 reporting.

Requirements:

- Double-entry accounting.
- Automatic ledger posting.
- Configurable financial years.
- Voucher numbering configuration.
- Opening balances.
- Cost centres and cost categories.
- Financial period closing.
- Reversal and adjustment entries.
- Approval-based voucher posting.
- Complete transaction history.

All accounting transactions must maintain debit-credit balance.

#### MODULE 2: ADVANCED INVENTORY & STOCK MANAGEMENT

Implement:

- Multiple UOM support, up to five configurable units per product.
- Unit conversion.
- Product group management.
- Product category management.
- Warehouse management.
- Location-wise stock.
- Rack and bin management.
- Serial number tracking.
- Batch-wise stock.
- Expiry tracking.
- Physical stock vouchers.
- Stock adjustment.
- Stock transfer.
- Non-moving product reports.
- Slow-moving stock reports.
- Goods expiry reports.
- Stock valuation.
- Reorder-level management.
- Minimum and maximum stock.
- Stock reservation.
- Inventory ageing.
- Barcode generation.
- QR code generation.
- Product identification.

Ensure inventory transactions automatically update the stock ledger and relevant financial accounts according to configured accounting policies.

#### MODULE 3: PRODUCTION & MANUFACTURING MANAGEMENT

Implement:

- Automatic production.
- Multi-stage production.
- Production planning.
- Production orders.
- Bill of Materials (BOM).
- Raw material management.
- Finished goods management.
- Semi-finished goods.
- Production consumption.
- Material requirement planning.
- Production scheduling.
- Work-centre management.
- Machine management.
- Labour costing.
- Manufacturing overhead.
- Actual production costing.
- Standard production costing.
- Production variance.
- Wastage and scrap tracking.
- Rework management.
- Quality inspection.
- Production completion.
- Production reports.
- Job work inward.
- Job work outward.
- Job work material tracking.
- Job work costing and reconciliation.

Integrate manufacturing with inventory, purchasing, sales, accounting and Profit Leakage Radar.

#### MODULE 4: PURCHASE, GRN & QUALITY CONTROL

Implement:

- Purchase requisition.
- Purchase order.
- Supplier management.
- Goods Receipt Note (GRN).
- Partial GRN.
- Purchase invoice matching.
- Supplier returns.
- Quality inspection.
- QC approval and rejection.
- Material acceptance.
- Rejected material tracking.
- Gate pass.
- Material inward and outward.
- Supplier outstanding.

Support a complete Purchase Order → GRN → Quality Check → Purchase Invoice workflow.

#### MODULE 5: SALES, POS & OUTSTANDING MANAGEMENT

Implement:

- Customer management.
- Sales quotation.
- Sales order.
- Sales invoice.
- Delivery challan.
- POS entry.
- Sales return.
- Credit note.
- Debit note.
- Multiple selling price lists.
- Customer-specific pricing.
- Discount management.
- Credit limits.
- Bill-to-bill outstanding.
- FIFO and age-wise outstanding.
- Due-date management.
- Collection letters.
- Salesperson-wise outstanding.
- Salesperson commission.
- City-wise outstanding.
- Area-wise outstanding.
- Customer payment history.

Support automated reminders for overdue payments.

#### MODULE 6: GST & TAX MANAGEMENT

Implement:

- GST summary reports.
- GSTR-1.
- GSTR-3B.
- GSTR-9.
- GSTR-7.
- ITC-04.
- ITC management.
- Input and output GST.
- Tax liability register.
- GST reconciliation.
- GSTR-2B data import and reconciliation.
- Tax credit mismatch identification.
- GST return data export.
- Excel and JSON export where supported.

Requirements:

- Configurable tax rates and tax categories.
- CGST, SGST and IGST calculations.
- HSN/SAC management.
- Place-of-supply management.
- Reverse charge support.
- Credit and debit note reporting.
- Tax-period locking.
- Reconciliation reports.
- Downloadable return files.

Implement GSTN/GSP connectivity only through authorized and currently supported interfaces. Validate return schemas against current official specifications. Never claim that a return has been filed unless the provider confirms successful filing.

#### MODULE 7: BRANCH & MULTI-LOCATION MANAGEMENT

Implement:

- Multiple branches.
- Branch-wise accounting.
- Branch-wise sales.
- Branch-wise purchases.
- Branch-wise inventory.
- Inter-branch stock transfer.
- Stock-in-transit.
- Branch-wise GST reports.
- Branch-wise financial reports.
- Branch-wise profitability.
- Branch-wise user permissions.
- Centralized management dashboard.
- Consolidated financial reporting.

Ensure every transaction is associated with the appropriate organization and branch.

#### MODULE 8: ADVANCED FACILITIES

Implement:

- Digital signature integration.
- Global M-Search facility.
- Document watermarking.
- Barcode and QR code generation.
- Multiple price lists.
- Amazon integration.
- Flipkart integration.
- Document management.
- Excel export.
- PDF export.
- Print management.
- Invoice sharing.

For marketplace integrations, use supported APIs and configurable credentials. Do not simulate marketplace order synchronization.

#### MODULE 9: BANKING & AUTOMATION UTILITIES

Implement:

- One-click e-invoice generation.
- E-way bill generation.
- Connected banking integration.
- ICICI Bank integration where authorized APIs are available.
- Automatic bank reconciliation.
- Bank statement import.
- Transaction matching.
- Unmatched transaction identification.
- Payment reconciliation.
- Pincode-to-pincode kilometre calculation.
- Invoice sharing through WhatsApp.
- Ledger sharing through WhatsApp.
- Outstanding sharing through WhatsApp.
- Email invoice delivery.
- Email reports.

Banking must support secure authorization, encrypted credentials, transaction verification and reconciliation logs.

E-invoice and e-way bill operations must use authorized provider APIs and current government specifications.

#### MODULE 10: MAKER-CHECKER & BUSINESS CONTROL

Implement a complete maker-checker workflow.

Features:

- Maker user.
- Checker user.
- Multi-level approval.
- Approval hierarchy.
- Configurable approval limits.
- Pending approval dashboard.
- Approval notifications.
- Rejection with reasons.
- Resubmission.
- Approval history.
- Document-level approval.
- Transaction-level approval.

Support configurable workflows for:

- Purchase orders.
- Sales orders.
- Payments.
- Receipts.
- Journal vouchers.
- Stock adjustments.
- Stock transfers.
- Production orders.
- Customer credit limits.
- Supplier payments.

No restricted transaction should bypass the configured approval policy.

#### MODULE 11: ADVANCED SECURITY & AUDIT

Implement:

- Multi-level user security.
- Role-based access control.
- Module-wise access rights.
- Action-wise permissions.
- Create, read, update and delete permissions.
- Branch-wise access restrictions.
- User activity logs.
- Login history.
- Device management.
- User-wise device lock.
- IP restriction where configured.
- Session management.
- Audit trail reports.
- Sensitive transaction monitoring.
- Account freeze.
- Date freeze.
- Financial period locking.
- Controlled account merging.
- Controlled product merging.

Maintain audit records for critical operations, including old values, new values, user, timestamp and transaction reference.

Merging accounts or products must preserve historical transaction references and financial integrity.

#### MODULE 12: THIRD-PARTY INTEGRATIONS

Prepare integration architecture for:

1. HRMS.
2. CRM.
3. Mobile application.
4. Production systems.
5. WhatsApp Business API.
6. ICICI Bank.
7. GST service providers.
8. E-invoice service providers.
9. E-way bill service providers.
10. Amazon marketplace.
11. Flipkart marketplace.
12. Email services.
13. Digital signature providers.

Requirements:

- API authentication.
- API key management.
- Webhooks.
- Retry mechanism.
- Failure logs.
- Integration health monitoring.
- Request and response logs.
- Rate limiting.
- Idempotency.
- Background jobs.
- Integration configuration dashboard.

All external integrations must be independently configurable and must not affect the functioning of the core ERP when unavailable.

### 4. INTEGRATION WITH INDUSTRIAL LOSS INTELLIGENCE

This is an important differentiating feature of our ERP.

All newly implemented modules should feed the existing Profit Leakage Radar and Industrial Intelligence Layer.

Identify and calculate potential financial losses from:

- Production downtime.
- Material wastage.
- Scrap.
- Rework.
- Excess inventory.
- Inventory discrepancies.
- Purchase price variance.
- Emergency procurement.
- Unprofitable orders.
- Manufacturing cost overruns.
- Delayed collections.
- Billing leakage.
- Freight cost variance.
- Energy consumption variance.
- Overtime expenses.
- Quality failures.
- Delivery delays.

Each identified loss should contain:

- Loss category.
- Source transaction.
- Supporting evidence.
- Financial calculation.
- Confidence level.
- Responsible department.
- Responsible user.
- Recommended corrective action.
- Approval status.
- Recovery status.
- Verified savings.

Connect financial, inventory, production and operational data to provide a unified management dashboard.

### 5. DATABASE ARCHITECTURE

Before creating new tables, inspect the existing database.

Reuse existing entities whenever possible.

Implement normalized relational structures for:

- Organization and branches.
- Users and permissions.
- Accounting and vouchers.
- Ledger and transactions.
- Products and categories.
- Units and conversions.
- Warehouses and locations.
- Stock ledger.
- Serial and batch tracking.
- Purchase and GRN.
- Sales and invoices.
- Manufacturing and BOM.
- Production stages.
- Job work.
- Quality control.
- GST and taxation.
- Outstanding and collections.
- Approval workflows.
- Audit history.
- Integrations.
- Reports and exports.

Database requirements:

- Foreign key constraints.
- Appropriate indexes.
- Unique constraints.
- Transaction safety.
- Decimal precision for financial calculations.
- Soft deletion where appropriate.
- Branch and organization data isolation.
- Historical transaction preservation.
- Safe migrations and rollback procedures.

Do not create duplicate product, customer, supplier or ledger master records when existing master entities can be extended.

### 6. USER INTERFACE & EXPERIENCE

Maintain the existing ERP design language.

Create a professional, consistent and responsive enterprise interface.

Requirements:

- Desktop, tablet and mobile responsive layouts.
- Consistent navigation.
- Standardized forms.
- Searchable dropdowns.
- Advanced filters.
- Server-side pagination for large datasets.
- Bulk actions with permission checks.
- Clear validation messages.
- Loading and empty states.
- Success and error notifications.
- Confirmation dialogs for sensitive actions.
- Dashboard widgets.
- Export and print functionality.
- Accessible form controls.

Create standardized interfaces for listing, creating, viewing, editing, approving and reporting on every module.

Do not redesign the complete existing ERP unnecessarily.

### 7. DEVELOPMENT QUALITY & SECURITY

Follow professional development practices:

- Reusable service classes.
- Form validation.
- Authorization policies.
- Database transactions.
- Event-driven workflows where appropriate.
- Queue processing.
- API versioning.
- Secure file uploads.
- Encrypted credentials.
- CSRF protection.
- SQL injection prevention.
- XSS prevention.
- Rate limiting.
- Secure logging.
- Error handling.
- Data validation.
- Financial transaction integrity.

Never expose bank credentials, API secrets or sensitive customer information in logs.

### 8. REPORTING & ANALYTICS

Create reports with:

- Date filters.
- Financial year filters.
- Branch filters.
- Product filters.
- Customer and supplier filters.
- Status filters.
- User filters.
- Search.
- Excel export.
- PDF export.
- Print functionality.

Provide management dashboards for:

- Financial position.
- Cash flow.
- Receivables and payables.
- Inventory valuation.
- Stock ageing.
- Production performance.
- Manufacturing costs.
- Sales performance.
- Purchase performance.
- Branch profitability.
- GST liabilities.
- Profit Leakage Radar.
- Verified savings.

Reports must be calculated from actual ERP transactions, not hardcoded sample values.

### 9. DEVELOPMENT EXECUTION PHASES

Do not attempt a risky all-at-once rewrite.

**Phase 1 – Existing System Audit**

- Repository inspection.
- Database inspection.
- Existing functionality mapping.
- Feature gap analysis.
- Dependency analysis.
- Technical risk report.

Deliverable: Existing ERP Architecture & Gap Analysis.

**Phase 2 – ERP Foundation**

- Common master data.
- Permissions.
- Branch architecture.
- Audit logs.
- Approval framework.
- Global search.
- Reporting framework.

Deliverable: Reusable ERP foundation.

**Phase 3 – Core Business Modules**

- Accounting.
- Inventory.
- Purchase.
- Sales.
- Outstanding.
- Branch management.

Deliverable: Integrated operational ERP modules.

**Phase 4 – Manufacturing**

- BOM.
- Production planning.
- Multi-stage production.
- Job work.
- GRN.
- Quality control.
- Costing.

Deliverable: Complete manufacturing workflow.

**Phase 5 – Taxation & Utilities**

- GST.
- E-invoice.
- E-way bill.
- Banking.
- Reconciliation.
- Digital signatures.
- Export and communication utilities.

Deliverable: Connected finance and compliance functionality.

**Phase 6 – Third-Party Integrations**

- HRMS.
- CRM.
- Mobile API.
- WhatsApp.
- E-commerce.
- External banking and tax providers.

Deliverable: Integration-ready ERP ecosystem.

**Phase 7 – Industrial Intelligence**

- Profit Leakage Radar integration.
- Automated loss detection.
- Financial analytics.
- Management recommendations.
- Verified savings.

Deliverable: Unified intelligent ERP.

**Phase 8 – Testing & Production Deployment**

- Functional testing.
- Regression testing.
- Security testing.
- Performance testing.
- Financial reconciliation testing.
- Migration verification.
- Deployment readiness.

Deliverable: Production-ready ERP expansion.

### 10. MANDATORY TESTING & ACCEPTANCE CRITERIA

Every feature must have working implementation and test coverage.

Verify the following:

1. Existing ERP modules continue working.
2. Existing database records remain intact.
3. Accounting entries balance.
4. Stock quantities update correctly.
5. Stock cannot become invalid through concurrent transactions.
6. Production consumes the correct raw materials.
7. Finished goods are recorded correctly.
8. Manufacturing costs reconcile.
9. GST calculations use configurable, validated rules.
10. Branch users cannot access unauthorized branch data.
11. Maker-checker approvals work correctly.
12. Audit trails record sensitive activities.
13. Outstanding balances match ledger transactions.
14. Bank reconciliation identifies matching and unmatched transactions.
15. PDF and Excel exports contain accurate data.
16. WhatsApp and email integrations report real delivery status where available.
17. External API failures do not corrupt ERP transactions.
18. Historical reports remain consistent.
19. All critical workflows pass automated tests.
20. Existing features pass regression testing.

### 11. FEATURE COMPLETION TRACKER

Maintain a development tracker with the following statuses:

- Not Started.
- Analyzing.
- In Development.
- Pending Integration.
- Testing.
- Completed.
- Blocked.

For every feature record:

- Module name.
- Feature name.
- Existing functionality.
- Development requirement.
- Database changes.
- API changes.
- UI changes.
- Permission requirements.
- Testing status.
- Completion status.
- Dependencies.
- Outstanding issues.

Never mark a feature as completed if it only has a UI, placeholder API, dummy data or incomplete business logic.

### 12. FINAL EXECUTION INSTRUCTIONS

Start by auditing my existing repository.

Do not immediately start creating files or modifying database tables.

First provide:

1. Existing ERP architecture summary.
2. Existing module inventory.
3. Brochure feature mapping.
4. Already available functionality.
5. Missing functionality.
6. Duplicate functionality.
7. Database modification requirements.
8. Integration dependencies.
9. Implementation sequence.
10. Risk and compatibility report.

After the audit, begin implementing the modules in manageable phases.

For each phase:

- Explain what will be implemented.
- Identify files that need modification.
- Reuse existing components.
- Implement backend and frontend.
- Create safe migrations.
- Add permissions.
- Add tests.
- Execute tests.
- Fix errors.
- Verify existing functionality.
- Update the completion tracker.

**FINAL OBJECTIVE:**

Transform my existing Industrial Loss Intelligence & Complete ERP into a fully integrated enterprise ERP covering accounting, GST, inventory, manufacturing, procurement, sales, POS, banking, branch management, outstanding, approvals, security, integrations and industrial intelligence.

The final product must be reliable, scalable, secure, maintainable, responsive and commercially deployable.

**Most important: Preserve the existing working project and extend it professionally. Do not rebuild it from scratch.**
