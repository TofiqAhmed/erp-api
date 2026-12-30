<?php

namespace App\Modules\Procurement\Services;

use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\ContainerItem;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\ImportExport\Models\ShipmentItem;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Spatie\QueryBuilder\AllowedSort;

/**
 * The orders in which the purchase order list can be read, one per column.
 * An order with nothing in the column comes last either way.
 */
class PurchaseOrderSorts
{
    /** Status sorts by how far along the order is, not by its name. */
    private const STATUSES = ['DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED', 'REJECTED', 'CANCELLED'];

    /**
     * @return list<AllowedSort>
     */
    public static function all(): array
    {
        return [
            AllowedSort::field('po_number'),
            AllowedSort::field('created_at'),
            AllowedSort::field('order_date'),
            AllowedSort::field('total_sar_amount'),
            ListSorts::blanksLast('order_ref', "nullif(purchase_orders.order_ref, '')"),
            ListSorts::blanksLast('tally_import_number', "nullif(purchase_orders.tally_import_number, '')"),
            // Cast, as MySQL sorts an enum by its position and not its text.
            ListSorts::blanksLast('incoterm', 'cast(purchase_orders.incoterm as char)'),
            ListSorts::blanksLast('shipping_days', 'nullif(purchase_orders.shipping_days, 0)'),
            ListSorts::blanksLast('payment', 'cast(purchase_orders.payment_type as char)', 'nullif(purchase_orders.payment_days, 0)'),
            AllowedSort::callback('supplier', fn (Builder $query, bool $descending) => $query->orderBy(
                Supplier::query()->select('name')->whereColumn('suppliers.id', 'purchase_orders.supplier_id'),
                ListSorts::direction($descending),
            )),
            ListSorts::inOrder('status', 'purchase_orders.status', self::STATUSES),
            AllowedSort::callback('container_quantities', function (Builder $query, bool $descending) {
                $declared = self::declaredQuantity();

                $query->orderByRaw("({$declared->toSql()}) is null", $declared->getBindings())
                    ->orderBy($declared, ListSorts::direction($descending));
            }),
        ];
    }

    /** The declared figure of PurchaseOrder::containerQuantities(), in SQL. */
    private static function declaredQuantity(): QueryBuilder
    {
        $booked = fn (string $column) => ShipmentItem::query()
            ->join('purchase_order_items', 'purchase_order_items.id', '=', 'shipment_items.purchase_order_item_id')
            ->whereColumn('purchase_order_items.purchase_order_id', 'purchase_orders.id')
            ->select("shipment_items.{$column}");

        $contents = ContainerItem::query()
            ->whereColumn('container_items.container_id', 'containers.id')
            ->whereIn('container_items.purchase_order_item_id', $booked('purchase_order_item_id'))
            ->selectRaw('sum(container_items.qty)')
            ->toBase();

        return Container::query()
            ->whereIn('containers.shipment_id', Shipment::query()
                ->whereIn('shipments.id', $booked('shipment_id'))
                ->select('shipments.id'))
            ->selectRaw(
                'sum(case when exists (select 1 from container_items where container_items.container_id = containers.id)'
                    ." then ({$contents->toSql()}) else containers.qty_declared end)",
                $contents->getBindings(),
            )
            ->toBase();
    }
}
