<?php

namespace App\Modules\Masters\Imports;

use App\Modules\Shared\Imports\ImportColumn;
use App\Modules\Shared\Imports\Importer;
use App\Modules\Shared\Imports\ImportSession;

/**
 * Customers, suppliers and other ledgers from a spreadsheet (M0 onboarding): one row per ledger, with one address, one contact
 * and — for someone allowed to see them — bank details. Every row goes through `LedgerService` exactly as the ledger form does
 * and becomes a **draft**; the batch is then sent for approval from the import page.
 */
final class LedgerImporter implements Importer
{
    public function key(): string
    {
        return 'ledgers';
    }

    public function label(): string
    {
        return 'Ledgers (customers, suppliers…) from a spreadsheet';
    }

    public function description(): string
    {
        return 'One row per ledger, with one address and one contact. Valid rows become draft ledgers, to be sent for approval together; a ledger that already exists (same name or GSTIN) is not imported again.';
    }

    public function permission(): string
    {
        return 'ledger.import';
    }

    public function columns(): array
    {
        return [
            new ImportColumn('type', 'Type', true, 'Customer, Supplier, Bank, Cash, Expense or General. Purchase staff may import suppliers only.', 'Customer', aliases: ['Ledger Type', 'Party Type', 'Account Type']),
            new ImportColumn('name', 'Name', true, 'The name used in the books. Unique per type.', 'Shree Ganesh Traders', aliases: ['Ledger Name', 'Party Name', 'Party', 'Customer Name', 'Supplier Name', 'Company Name', 'Account Name']),
            new ImportColumn('code', 'Account Code', false, 'Your code for the ledger (letters, digits, "-" or "/"). Blank gives the next free one, e.g. CUS-00012.', 'CUS-00012', text: true, aliases: ['Code', 'Ledger Code', 'Party Code']),
            new ImportColumn('legal_name', 'Legal Name', false, 'As registered, when different from the name.', 'Shree Ganesh Traders Pvt Ltd', aliases: ['Registered Name']),
            new ImportColumn('group', 'Account Group', false, 'Name or code of an account group under the type’s standard group (Sundry Debtors, Sundry Creditors…). Blank uses the standard group.', 'Sundry Debtors', aliases: ['Group', 'Under']),
            new ImportColumn('customer_kind', 'Customer Kind', false, 'Customers only: B2B or B2C. Blank means B2B when a GSTIN is given, otherwise B2C. A B2B customer needs a GSTIN.', 'B2B', aliases: ['Kind', 'B2B/B2C']),
            new ImportColumn('gstin', 'GSTIN', false, '15 characters. Fills the PAN and the address’s state when those are blank.', '24AAACS1234F1Z5', text: true, aliases: ['GST No', 'GST Number', 'GSTIN/UIN', 'GST']),
            new ImportColumn('pan', 'PAN', false, '10 characters; must match the PAN inside the GSTIN.', 'AAACS1234F', text: true, aliases: ['PAN No', 'PAN Number', 'Income Tax PAN']),
            new ImportColumn('email', 'Email', false, 'The ledger’s e-mail address.', 'accounts@ganesh.example', aliases: ['E-mail', 'Email ID', 'Email Address']),
            new ImportColumn('phone', 'Phone', false, 'Office phone.', '079 2658 1234', text: true, aliases: ['Phone No', 'Telephone', 'Landline']),
            new ImportColumn('credit_days', 'Credit Days', false, 'Customers and suppliers: 0–365.', '30', aliases: ['Credit Period', 'Payment Terms', 'Due Days']),
            new ImportColumn('credit_limit', 'Credit Limit', false, 'Customers only: rupees.', '500000', aliases: ['Limit']),
            new ImportColumn('lead_time_days', 'Lead Time Days', false, 'Suppliers only: usual days from order to delivery, 0–365.', '7', aliases: ['Lead Time']),
            new ImportColumn('address', 'Address', false, 'Street address (line 1). An address needs a line 1, a state and a PIN code; it is the billing and shipping address.', '12 Ashram Road', aliases: ['Address Line 1', 'Address 1', 'Street', 'Billing Address']),
            new ImportColumn('address2', 'Address Line 2', false, 'Optional second line.', 'Near Income Tax Circle', aliases: ['Address 2', 'Area', 'Locality']),
            new ImportColumn('city', 'City', false, 'City or town.', 'Ahmedabad', aliases: ['Town']),
            new ImportColumn('state', 'State', false, 'Name, 2-letter code or GST code of the state. Blank takes the state of the GSTIN.', 'Gujarat'),
            new ImportColumn('district', 'District', false, 'Must exist under that state (Masters → Geography).', 'Ahmedabad'),
            new ImportColumn('pin_code', 'PIN Code', false, '6 digits.', '380009', text: true, aliases: ['Pincode', 'Pin', 'Postal Code', 'Zip']),
            new ImportColumn('contact_person', 'Contact Person', false, 'Who to speak to. A contact needs a mobile or an e-mail.', 'Meera Shah', aliases: ['Contact', 'Contact Name']),
            new ImportColumn('contact_designation', 'Contact Designation', false, 'Their role.', 'Accounts Manager', aliases: ['Designation']),
            new ImportColumn('contact_mobile', 'Contact Mobile', false, 'Ten digits (a leading +91 or 0 is fine).', '9876543210', text: true, aliases: ['Mobile', 'Mobile No', 'Mobile Number', 'Cell']),
            new ImportColumn('contact_email', 'Contact Email', false, 'Their e-mail address.', 'meera@ganesh.example', aliases: ['Contact E-mail']),
            new ImportColumn('bank_name', 'Bank Name', false, 'Customers, suppliers and bank ledgers. Only for someone allowed to see bank details; then IFSC and account number are required too.', 'State Bank of India', aliases: ['Bank']),
            new ImportColumn('bank_branch', 'Bank Branch', false, 'Branch of the bank.', 'Navrangpura'),
            new ImportColumn('account_holder', 'Account Holder', false, 'Name on the account.', 'Shree Ganesh Traders'),
            new ImportColumn('account_type', 'Account Type', false, 'Current, Savings, Cash credit or Overdraft.', 'Current'),
            new ImportColumn('account_number', 'Account Number', false, '9–18 digits. Stored encrypted; shown in full only to people allowed to see it.', '123456789012', text: true, aliases: ['Bank Account', 'Bank Account No', 'A/c No', 'Account No']),
            new ImportColumn('ifsc', 'IFSC', false, '11 characters.', 'SBIN0001234', text: true, aliases: ['IFSC Code']),
            new ImportColumn('remarks', 'Remarks', false, 'Anything else worth knowing.', 'Pays by RTGS', aliases: ['Notes', 'Note', 'Comment', 'Comments']),
        ];
    }

    public function rules(): array
    {
        return [
            'Row 1 holds the column headings. Common alternatives are recognised (“Party Name”, “GST No”, “Pincode”…), extra columns are ignored, and on the screen you can say which of your columns feeds which field.',
            'Every row needs a Type and a Name. Everything else is optional, but whatever is filled in is checked exactly as on the ledger form (GSTIN, PAN, PIN code, e-mail…).',
            'A ledger that already exists — the same type and name, or the same type and GSTIN — is not imported again and is not changed: the row is shown as “already a ledger”. So uploading the same file twice adds nothing the second time. Change an existing ledger on its own page.',
            'The same name or GSTIN twice in one file is a mistake in the file: the second row is rejected.',
            'Every imported ledger is a draft. After the import, press “Send for approval” to send them all at once; the approvers are told once, not once per ledger. A ledger cannot be used on documents until it is approved.',
            'Purchase staff may import suppliers only; Accounts imports every type. Bank details are imported only for someone allowed to see them — anyone else must leave the bank columns empty.',
            'Rows with problems are skipped and listed in an error report with the reason; every other row is imported. Correct the listed rows and upload them again.',
            'The check shows exactly what would happen. Nothing is saved until you confirm.',
        ];
    }

    public function examples(): array
    {
        return [
            ['type' => 'Customer', 'name' => 'Shree Ganesh Traders', 'code' => '', 'legal_name' => 'Shree Ganesh Traders Pvt Ltd', 'group' => '', 'customer_kind' => 'B2B', 'gstin' => '24AAACS1234F1Z5', 'pan' => '', 'email' => 'accounts@ganesh.example', 'phone' => '', 'credit_days' => '30', 'credit_limit' => '500000', 'lead_time_days' => '', 'address' => '12 Ashram Road', 'address2' => '', 'city' => 'Ahmedabad', 'state' => '', 'district' => 'Ahmedabad', 'pin_code' => '380009', 'contact_person' => 'Meera Shah', 'contact_designation' => 'Accounts', 'contact_mobile' => '9876543210', 'contact_email' => '', 'bank_name' => '', 'bank_branch' => '', 'account_holder' => '', 'account_type' => '', 'account_number' => '', 'ifsc' => '', 'remarks' => ''],
            ['type' => 'Supplier', 'name' => 'Ahmedabad Steel Corporation', 'code' => 'SUP-00031', 'legal_name' => '', 'group' => '', 'customer_kind' => '', 'gstin' => '', 'pan' => '', 'email' => '', 'phone' => '079 2658 1234', 'credit_days' => '45', 'credit_limit' => '', 'lead_time_days' => '7', 'address' => 'Plot 4, GIDC Naroda', 'address2' => '', 'city' => 'Ahmedabad', 'state' => 'Gujarat', 'district' => '', 'pin_code' => '382330', 'contact_person' => '', 'contact_designation' => '', 'contact_mobile' => '', 'contact_email' => '', 'bank_name' => 'State Bank of India', 'bank_branch' => 'Naroda', 'account_holder' => 'Ahmedabad Steel Corporation', 'account_type' => 'Current', 'account_number' => '123456789012', 'ifsc' => 'SBIN0001234', 'remarks' => ''],
        ];
    }

    public function counterLabels(): array
    {
        return [
            'already_ledgers' => 'Already a ledger (skipped)',
            'customers' => 'Customers',
            'suppliers' => 'Suppliers',
            'other_ledgers' => 'Other ledgers',
            'bank_details' => 'With bank details',
        ];
    }

    public function begin(int $companyId, ?int $userId = null, array $options = []): ImportSession
    {
        return new LedgerImportSession($companyId, $userId, $options);
    }
}
