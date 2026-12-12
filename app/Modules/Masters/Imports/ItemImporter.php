<?php

namespace App\Modules\Masters\Imports;

use App\Modules\Shared\Imports\ImportColumn;
use App\Modules\Shared\Imports\Importer;
use App\Modules\Shared\Imports\ImportSession;

/**
 * Items from a spreadsheet (M0 onboarding): one row per item. The Purchase part (name, group, units, HSN, GST, cost…) is
 * saved through `ItemService` as Purchase does; a complete Purchase part is sent on to Inventory; and when the row also
 * gives the Inventory part (code, aliases, batch / expiry) and the uploader works the Inventory desk, that is saved too.
 * Every item stays a draft until the batch is sent for approval from the import page.
 */
final class ItemImporter implements Importer
{
    public function key(): string
    {
        return 'items';
    }

    public function label(): string
    {
        return 'Items from a spreadsheet';
    }

    public function description(): string
    {
        return 'One row per item. Valid rows become draft items — with Inventory when the Purchase details are complete — to be sent for approval together; an item that already exists (same name, code or alias) is not imported again.';
    }

    public function permission(): string
    {
        return 'item.import';
    }

    public function columns(): array
    {
        return [
            new ImportColumn('name', 'Name', true, 'The item’s name. Unique in the company.', 'Hex Bolt M10 x 50', aliases: ['Item Name', 'Item', 'Product', 'Product Name', 'Description of Goods', 'Stock Item']),
            new ImportColumn('group', 'Item Group', true, 'Name or code of an active item group (Masters → Item groups).', 'Fasteners', aliases: ['Group', 'Category', 'Stock Group', 'Product Group']),
            new ImportColumn('base_unit', 'Base Unit', true, 'Name or code of an active unit: stock is kept in it.', 'NOS', aliases: ['Unit', 'UOM', 'Units', 'Primary Unit']),
            new ImportColumn('other_units', 'Other Units', false, 'Up to 10, as “unit=how many base units”, separated by “;”. A unit that cannot be split needs a whole number.', 'BOX=100; CTN=1000', aliases: ['Alternate Units', 'Conversions', 'Alt Units']),
            new ImportColumn('hsn_code', 'HSN Code', false, '4, 6 or 8 digits. With a GST rate it completes the Purchase details, and the item goes on to Inventory.', '73181500', text: true, aliases: ['HSN', 'HSN/SAC', 'SAC', 'HSN Code/SAC']),
            new ImportColumn('gst_rate', 'GST Rate', false, 'Percent: one of the slabs (0, 0.25, 3, 5, 12, 18, 28…).', '18', aliases: ['GST', 'GST %', 'Tax Rate', 'IGST Rate']),
            new ImportColumn('po_tolerance', 'PO Tolerance %', false, 'How much more than ordered may be received, 0–100. Blank means 0.', '5', aliases: ['Tolerance', 'Tolerance %']),
            new ImportColumn('standard_cost', 'Standard Cost', false, 'Rupees per base unit, up to 4 decimals. Used to value stock until purchases give an average.', '4.50', aliases: ['Cost', 'Cost Price', 'Purchase Rate', 'Rate']),
            new ImportColumn('brand', 'Brand', false, 'Name or code of an active brand (Masters → Brands).', 'Unbrako', aliases: ['Make', 'Manufacturer']),
            new ImportColumn('description', 'Description', false, 'Anything else about the item.', 'Zinc plated, grade 8.8', aliases: ['Details', 'Specification', 'Remarks']),
            new ImportColumn('code', 'Item Code', false, 'Inventory’s part: your code for the item (letters, digits, ". _ - /"). Unique in the company.', 'FB-M10-50', text: true, aliases: ['Code', 'SKU', 'Part No', 'Part Number']),
            new ImportColumn('aliases', 'Aliases', false, 'Inventory’s part: other names people use, separated by “;” (up to 20).', 'M10 bolt; Bolt 10x50', aliases: ['Alias', 'Other Names']),
            new ImportColumn('tracking', 'Batch Tracking', false, 'Inventory’s part: Yes to keep stock by batch. An item that expires must be tracked by batch.', 'No', aliases: ['Batch', 'Batch Wise', 'Track Batches']),
            new ImportColumn('has_expiry', 'Expires', false, 'Inventory’s part: Yes if the item has an expiry date.', 'No', aliases: ['Has Expiry', 'Expiry']),
            new ImportColumn('shelf_life_days', 'Shelf Life Days', false, 'Inventory’s part: for an item that expires, 1–36500.', '', aliases: ['Shelf Life']),
        ];
    }

    public function rules(): array
    {
        return [
            'Row 1 holds the column headings. Common alternatives are recognised (“Item Name”, “UOM”, “HSN/SAC”…), extra columns are ignored, and on the screen you can say which of your columns feeds which field.',
            'Every row needs a Name, an Item Group and a Base Unit; groups, units and brands must already exist (by name or code).',
            'An item with an HSN code and a GST rate has complete Purchase details and is passed on to Inventory. Without them it stays with Purchase, to be finished on its page.',
            'Item Code, Aliases, Batch Tracking, Expires and Shelf Life are Inventory’s part: they are saved only for someone who works the Inventory desk (anyone else must leave them empty). An item needs a code before it can be sent for approval.',
            'An item that already exists — the same name, or a code or alias another item already has — is not imported again and is not changed: the row is shown as “already an item”. So uploading the same file twice adds nothing the second time.',
            'The same name or code twice in one file is a mistake in the file: the second row is rejected.',
            'Every imported item is a draft. After the import, press “Send for approval” to send the ones with a code at once; the approvers are told once, not once per item.',
            'Stock levels per branch (minimum, reorder, maximum) are not imported: set them on the item’s page or the reorder list.',
            'Rows with problems are skipped and listed in an error report with the reason; every other row is imported. The check shows exactly what would happen; nothing is saved until you confirm.',
        ];
    }

    public function examples(): array
    {
        return [
            ['name' => 'Hex Bolt M10 x 50', 'group' => 'Fasteners', 'base_unit' => 'NOS', 'other_units' => 'BOX=100', 'hsn_code' => '73181500', 'gst_rate' => '18', 'po_tolerance' => '5', 'standard_cost' => '4.50', 'brand' => '', 'description' => 'Zinc plated, grade 8.8', 'code' => 'FB-M10-50', 'aliases' => 'M10 bolt', 'tracking' => 'No', 'has_expiry' => 'No', 'shelf_life_days' => ''],
            ['name' => 'Cutting Oil 20 L', 'group' => 'Consumables', 'base_unit' => 'NOS', 'other_units' => '', 'hsn_code' => '27101990', 'gst_rate' => '18', 'po_tolerance' => '', 'standard_cost' => '2450', 'brand' => '', 'description' => '', 'code' => 'CON-OIL-20', 'aliases' => '', 'tracking' => 'Yes', 'has_expiry' => 'Yes', 'shelf_life_days' => '730'],
        ];
    }

    public function counterLabels(): array
    {
        return [
            'already_items' => 'Already an item (skipped)',
            'with_inventory' => 'Passed on to Inventory',
            'coded' => 'With an item code (can be sent for approval)',
            'with_purchase' => 'Left with Purchase (no HSN or GST rate)',
            'other_units' => 'Other units added',
        ];
    }

    public function begin(int $companyId, ?int $userId = null, array $options = []): ImportSession
    {
        return new ItemImportSession($companyId, $userId, $options);
    }
}
