<?php

namespace App\Modules\Masters\Imports;

use App\Modules\Shared\Imports\ImportColumn;
use App\Modules\Shared\Imports\Importer;
use App\Modules\Shared\Imports\ImportSession;

/**
 * Selling rates from a spreadsheet (M0 onboarding): one row per item × branch (or every branch the uploader works in) × unit ×
 * price list. Each rate goes through `RateMaintenance` as the rate form does and is a **draft** until the batch is sent for approval;
 * the overlap with another live rate is checked again when it is sent (under the item's lock), as for a typed-in rate.
 */
final class RateImporter implements Importer
{
    public function key(): string
    {
        return 'rates';
    }

    public function label(): string
    {
        return 'Rates from a spreadsheet';
    }

    public function description(): string
    {
        return 'One row per item and branch (or ALL your branches). Valid rows become draft rates, to be sent for approval together; a rate that is already there (same item, branch, unit, price list, start date and rate) is not imported again.';
    }

    public function permission(): string
    {
        return 'rate.import';
    }

    public function columns(): array
    {
        return [
            new ImportColumn('item', 'Item', true, 'Code, name or alias of an approved, active item.', 'FB-M10-50', text: true, aliases: ['Item Code', 'Item Name', 'Product', 'SKU', 'Code']),
            new ImportColumn('branch', 'Branch', true, 'Code of one of your branches, or ALL for every branch you work in.', 'AHD', text: true, aliases: ['Branch Code', 'Location']),
            new ImportColumn('unit', 'Unit', false, 'Name or code of a unit the item has. Blank means its base unit.', 'NOS', aliases: ['UOM', 'Per']),
            new ImportColumn('price_list', 'Price List', false, 'Name or code of an active price list. Blank means the standard rate.', '', aliases: ['Price List Name', 'List']),
            new ImportColumn('rate', 'Rate', true, 'Rupees per unit, before GST, more than zero, up to 4 decimals.', '6.25', aliases: ['Price', 'Selling Price', 'Selling Rate', 'MRP', 'Amount']),
            new ImportColumn('effective_from', 'Effective From', false, 'DD-MM-YYYY or YYYY-MM-DD. Blank means today.', '01-04-2026', text: true, aliases: ['From', 'Valid From', 'Start Date', 'Applicable From']),
            new ImportColumn('effective_to', 'Effective To', false, 'Last day the rate applies. Blank means until further notice.', '', text: true, aliases: ['To', 'Valid To', 'Valid Till', 'End Date']),
            new ImportColumn('remarks', 'Remarks', false, 'Anything else worth knowing.', '', aliases: ['Notes', 'Note', 'Comment']),
        ];
    }

    public function rules(): array
    {
        return [
            'Row 1 holds the column headings. Common alternatives are recognised (“Item Code”, “UOM”, “Valid From”…), extra columns are ignored, and on the screen you can say which of your columns feeds which field.',
            'Every row needs an Item, a Branch and a Rate. The item must already be approved and active: import and approve items first.',
            'Branch ALL makes the same rate in every active branch you work in (one rate per branch). You can only give rates to branches you work in.',
            'A rate that is already there — the same item, branch, unit, price list, start date and rate — is not imported again: the row is shown as “already a rate”. So uploading the same file twice adds nothing the second time.',
            'The same item, branch, unit and price list twice in one file is a mistake in the file: the second row is rejected.',
            'Two live rates for the same item, branch, unit and price list may not overlap. A new price for an item that already has one means ending the old rate first (on its page). The overlap is checked again when the rates are sent for approval.',
            'Every imported rate is a draft. After the import, press “Send for approval” to send them all at once; the approvers are told once, not once per rate.',
            'Rows with problems are skipped and listed in an error report with the reason; every other row is imported. The check shows exactly what would happen; nothing is saved until you confirm.',
        ];
    }

    public function examples(): array
    {
        return [
            ['item' => 'FB-M10-50', 'branch' => 'AHD', 'unit' => 'NOS', 'price_list' => '', 'rate' => '6.25', 'effective_from' => '01-04-2026', 'effective_to' => '', 'remarks' => ''],
            ['item' => 'FB-M10-50', 'branch' => 'ALL', 'unit' => 'BOX', 'price_list' => 'Dealer', 'rate' => '560', 'effective_from' => '', 'effective_to' => '31-03-2027', 'remarks' => 'Dealer box price'],
        ];
    }

    public function counterLabels(): array
    {
        return [
            'already_rates' => 'Already a rate (skipped)',
            'rates' => 'Rates made (a row for ALL makes one per branch)',
        ];
    }

    public function begin(int $companyId, ?int $userId = null, array $options = []): ImportSession
    {
        return new RateImportSession($companyId, $userId, $options);
    }
}
