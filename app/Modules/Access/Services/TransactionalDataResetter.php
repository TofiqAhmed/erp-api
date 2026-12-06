<?php

namespace App\Modules\Access\Services;

use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\PurchaseOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

/**
 * Empties the business data shown on the dashboards. Set-up data (users, roles,
 * companies, branches, warehouses, suppliers, categories, units, currencies and
 * approval workflows) is kept.
 */
class TransactionalDataResetter
{
    /**
     * Children come before their parents.
     */
    public const TABLES = [
        'approval_request_actions',
        'approval_requests',
        'stock_ledger_entries',
        'stock_batches',
        'stock_receipts',
        'stock_summary_imports',
        'sales',
        'sale_imports',
        'container_items',
        'containers',
        'shipment_items',
        'shipments',
        'purchase_order_payments',
        'purchase_order_documents',
        'purchase_order_charge_revisions',
        'purchase_order_item_packings',
        'purchase_order_items',
        'purchase_orders',
        'supplier_quote_items',
        'supplier_quotes',
        'supplier_items',
        'products',
        'document_number_counters',
    ];

    /**
     * Permanently deletes every row of the listed tables. TRUNCATE cannot be
     * rolled back.
     */
    public function reset(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            foreach (self::TABLES as $table) {
                DB::table($table)->truncate();
            }
        });

        Activity::query()
            ->whereIn('subject_type', [PurchaseOrder::class, Shipment::class, Product::class])
            ->delete();

        Storage::disk('public')->deleteDirectory('purchase-order-documents');
    }
}
