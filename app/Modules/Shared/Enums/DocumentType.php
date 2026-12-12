<?php

namespace App\Modules\Shared\Enums;

/**
 * Every record type that can go through the approval workflow and/or carry a
 * document number. The value doubles as the permission "form" key
 * (e.g. `quotation` => `quotation.approve`).
 */
enum DocumentType: string
{
    case Ledger = 'ledger';
    case Item = 'item';
    case Rate = 'rate';
    case Lead = 'lead';
    case Deal = 'deal';
    case Quotation = 'quotation';
    case SalesOrder = 'sales_order';
    case SalesInvoice = 'sales_invoice';
    case SalesReturn = 'sales_return';
    case Shipment = 'shipment';
    case PurchaseOrder = 'purchase_order';
    case Grn = 'grn';
    case PurchaseReturn = 'purchase_return';
    case PurchaseRequisition = 'purchase_requisition';
    case Rfq = 'rfq';
    case StockCount = 'stock_count';
    case LossIncident = 'loss_incident';
    case CorrectiveAction = 'corrective_action';
    case Budget = 'budget';
    case Campaign = 'campaign';
    case MessageTemplate = 'message_template';
    case Bom = 'bom';
    case ProductionOrder = 'production_order';
    case InspectionPlan = 'inspection_plan';
    case Inspection = 'inspection';
    case NonConformance = 'non_conformance';
    case MaintenanceOrder = 'maintenance_order';
    case JobWork = 'job_work';
    case Ticket = 'ticket';
    case Commission = 'commission';
    case Tender = 'tender';
    case UpgradeOffer = 'upgrade_offer';
    case PaymentVoucher = 'payment_voucher';
    case ReceiptVoucher = 'receipt_voucher';
    case ContraVoucher = 'contra_voucher';
    case JournalVoucher = 'journal_voucher';
    case OpeningBalance = 'opening_balance';
    // A3a: vouchers the system makes from approved documents — no number series of their own (they carry the document's number), never approved by a person
    case SalesVoucher = 'sales_voucher';
    case CreditNoteVoucher = 'credit_note_voucher';

    public function label(): string
    {
        return match ($this) {
            self::Ledger => 'Ledger',
            self::Item => 'Item',
            self::Rate => 'Rate Master',
            self::Lead => 'Lead',
            self::Deal => 'Deal',
            self::Quotation => 'Quotation',
            self::SalesOrder => 'Sales Order',
            self::SalesInvoice => 'Sales Invoice',
            self::SalesReturn => 'Sales Return / Credit Note',
            self::Shipment => 'Shipment',
            self::PurchaseOrder => 'Purchase Order',
            self::Grn => 'Goods Receipt',
            self::PurchaseReturn => 'Purchase Return / Debit Note',
            self::PurchaseRequisition => 'Purchase Requisition',
            self::Rfq => 'Request for Quotation',
            self::StockCount => 'Stock Count',
            self::LossIncident => 'Loss Incident',
            self::CorrectiveAction => 'Corrective / Preventive Action',
            self::Budget => 'Budget',
            self::Campaign => 'Campaign',
            self::MessageTemplate => 'Message Template',
            self::Bom => 'Bill of Materials',
            self::ProductionOrder => 'Production Order',
            self::InspectionPlan => 'Inspection Plan',
            self::Inspection => 'Inspection',
            self::NonConformance => 'Non-conformance Report',
            self::MaintenanceOrder => 'Maintenance Work Order',
            self::JobWork => 'Job Work Order',
            self::Ticket => 'Support Ticket',
            self::Commission => 'Commission Run',
            self::Tender => 'Tender Bid',
            self::UpgradeOffer => 'Upgrade Offer (buyback)',
            self::PaymentVoucher => 'Payment Voucher',
            self::ReceiptVoucher => 'Receipt Voucher',
            self::ContraVoucher => 'Contra Voucher',
            self::JournalVoucher => 'Journal Voucher',
            self::OpeningBalance => 'Opening Balances',
            self::SalesVoucher => 'Sales Voucher (automatic)',
            self::CreditNoteVoucher => 'Credit Note Voucher (automatic)',
        };
    }

    /**
     * Does a document of this type have a value that approval levels can be graded by? These are the types whose model answers `approvalAmount()`; a type that does not is never
     * offered an "amount from" on the Approval levels screen.
     */
    public function hasValue(): bool
    {
        return in_array($this, [self::PurchaseOrder, self::SalesOrder, self::Quotation, self::SalesReturn, self::Budget, self::Commission, self::StockCount, self::PurchaseReturn, self::PurchaseRequisition, self::Tender, self::UpgradeOffer,
            self::PaymentVoucher, self::ReceiptVoucher, self::ContraVoucher, self::JournalVoucher, self::OpeningBalance], true);
    }

    /** Made only by the system from a document that was itself approved: no approval levels, no approval mode, never in a person's approval queue. */
    public function isMadeBySystem(): bool
    {
        return in_array($this, [self::SalesVoucher, self::CreditNoteVoucher], true);
    }

    /** Permission form key used for `{form}.approve`, `{form}.comment`, ... */
    public function permissionKey(): string
    {
        return $this->value;
    }

    /** Number-series prefix; null for masters that carry a user-assigned code instead of a document number. */
    public function prefix(): ?string
    {
        return match ($this) {
            self::Lead => 'LD',
            self::Deal => 'DL',
            self::Quotation => 'QT',
            self::SalesOrder => 'SO',
            self::SalesInvoice => 'SI',
            self::SalesReturn => 'SR',
            self::Shipment => 'SH',
            self::PurchaseOrder => 'PO',
            self::Grn => 'GRN',
            self::PurchaseReturn => 'PR',
            self::PurchaseRequisition => 'RQ',
            self::Rfq => 'RFQ',
            self::StockCount => 'SC',
            self::LossIncident => 'LI',
            self::CorrectiveAction => 'CA',
            self::Campaign => 'CP',
            self::ProductionOrder => 'MO',
            self::Inspection => 'QI',
            self::NonConformance => 'NCR',
            self::MaintenanceOrder => 'MW',
            self::JobWork => 'JW',
            self::Ticket => 'TK',
            self::Tender => 'TN',
            self::UpgradeOffer => 'UO',
            self::PaymentVoucher => 'PV',
            self::ReceiptVoucher => 'RV',
            self::ContraVoucher => 'CV',
            self::JournalVoucher => 'JV',
            self::OpeningBalance => 'OB',
            default => null,
        };
    }

    public function isNumbered(): bool
    {
        return $this->prefix() !== null;
    }

    /** @return list<self> */
    public static function numbered(): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $t->isNumbered()));
    }
}
