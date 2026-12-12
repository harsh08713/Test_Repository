<?php

namespace App\Modules\Accounting\Enums;

use App\Modules\Shared\Enums\DocumentType;

/**
 * The kinds of voucher. Each is its own document type — its own number series (PV/…, RV/…), approval levels and permissions (`payment_voucher.*`…), so a
 * company can let a cashier record receipts without letting them pay, and grade payments by amount.
 *
 *  - **payment**: money goes out of a cash or bank account (the *head*, credited) to the accounts on the lines (debited);
 *  - **receipt**: money comes into a cash or bank account (debited) from the accounts on the lines (credited);
 *  - **contra**: money moves between cash and bank accounts only (the head is credited, the lines debited);
 *  - **journal**: any other entry, debits and credits typed line by line — never a cash or bank account (use the three above);
 *  - **opening**: the balances the books start with, dated the first day of the first financial year, any account, debits = credits;
 *  - **sales** and **credit_note** (A3a): made **automatically** from an issued sales invoice and an approved sales return (SalesPosting), under the
 *    document's own number, already approved (the document was) — a person never makes, changes or reverses one; their rights are view / export / comment.
 */
enum VoucherType: string
{
    case Payment = 'payment';
    case Receipt = 'receipt';
    case Contra = 'contra';
    case Journal = 'journal';
    case Opening = 'opening';
    case Sales = 'sales';
    case CreditNote = 'credit_note';

    public function label(): string
    {
        return match ($this) {
            self::Payment => 'Payment',
            self::Receipt => 'Receipt',
            self::Contra => 'Contra',
            self::Journal => 'Journal',
            self::Opening => 'Opening balances',
            self::Sales => 'Sales',
            self::CreditNote => 'Credit note',
        };
    }

    /** Made by the system from an approved document (sales, credit note), never by a person. */
    public function isAutomatic(): bool
    {
        return in_array($this, [self::Sales, self::CreditNote], true);
    }

    public function documentType(): DocumentType
    {
        return match ($this) {
            self::Payment => DocumentType::PaymentVoucher,
            self::Receipt => DocumentType::ReceiptVoucher,
            self::Contra => DocumentType::ContraVoucher,
            self::Journal => DocumentType::JournalVoucher,
            self::Opening => DocumentType::OpeningBalance,
            self::Sales => DocumentType::SalesVoucher,
            self::CreditNote => DocumentType::CreditNoteVoucher,
        };
    }

    /** The permission form: `payment_voucher.create`, `opening_balance.approve`… */
    public function form(): string
    {
        return $this->documentType()->permissionKey();
    }

    /** Does the voucher have a cash / bank account at its head, with the lines on the other side? */
    public function hasHead(): bool
    {
        return in_array($this, [self::Payment, self::Receipt, self::Contra], true);
    }

    /** Which side the head is on: a payment and a contra take money out of it, a receipt puts money into it. */
    public function headSide(): ?string
    {
        return match ($this) {
            self::Payment, self::Contra => 'credit',
            self::Receipt => 'debit',
            default => null,
        };
    }

    public function headLabel(): string
    {
        return match ($this) {
            self::Payment => 'Paid from (cash or bank)',
            self::Receipt => 'Received into (cash or bank)',
            self::Contra => 'Moved out of (cash or bank)',
            default => '',
        };
    }

    public function linesLabel(): string
    {
        return match ($this) {
            self::Payment => 'Paid to',
            self::Receipt => 'Received from',
            self::Contra => 'Moved into',
            default => 'Entries',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::Payment => 'Money paid out of a cash or bank account: to a supplier, for an expense, an advance. Each line is an account debited.',
            self::Receipt => 'Money received into a cash or bank account: from a customer, a refund, a loan. Each line is an account credited.',
            self::Contra => 'Money moved between your own cash and bank accounts: a deposit, a withdrawal, a transfer between banks.',
            self::Journal => 'Any other entry — provisions, adjustments, transfers between accounts. Debits must equal credits; cash and bank accounts go on payments, receipts and contras.',
            self::Opening => 'The balance of each account on the day the books start. Debits must equal credits: put a difference you cannot explain yet on a suspense account.',
            self::Sales => 'Made automatically from an issued sales invoice: the customer debited, sales and output GST credited (Automatic posting).',
            self::CreditNote => 'Made automatically from an approved sales return: sales returns and output GST debited, the customer credited (Automatic posting).',
        };
    }

    /** @return list<self> */
    public static function ordered(): array
    {
        return [self::Payment, self::Receipt, self::Contra, self::Journal, self::Opening, self::Sales, self::CreditNote];
    }
}
