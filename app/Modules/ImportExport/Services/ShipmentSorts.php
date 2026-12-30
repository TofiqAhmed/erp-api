<?php

namespace App\Modules\ImportExport\Services;

use App\Modules\ImportExport\Models\Container;
use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Services\ListSorts;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\AllowedSort;

/**
 * The orders in which the shipment list can be read, one per column. A
 * shipment with nothing in the column comes last either way.
 */
class ShipmentSorts
{
    /** Status sorts by how far along the shipment is, not by its name. */
    private const STATUSES = ['PENDING', 'PARTIALLY_UNLOADED', 'COMPLETE'];

    /**
     * @return list<AllowedSort>
     */
    public static function all(): array
    {
        return [
            AllowedSort::field('bl_number'),
            AllowedSort::field('created_at'),
            ListSorts::blanksLast('eta_date', 'shipments.eta_date'),
            ListSorts::blanksLast('fasah_number', "nullif(shipments.fasah_number, '')"),
            ListSorts::inOrder('status', 'shipments.status', self::STATUSES),
            AllowedSort::callback('supplier', fn (Builder $query, bool $descending) => $query->orderBy(
                Supplier::query()->select('name')->whereColumn('suppliers.id', 'shipments.supplier_id'),
                ListSorts::direction($descending),
            )),
            AllowedSort::callback('branch', fn (Builder $query, bool $descending) => $query->orderBy(
                Branch::query()->select('name')->whereColumn('branches.id', 'shipments.branch_id'),
                ListSorts::direction($descending),
            )),
            // Shown as "offloaded / all": by the first, then the second.
            AllowedSort::callback('containers', function (Builder $query, bool $descending) {
                $containers = fn () => Container::query()->selectRaw('count(*)')->whereColumn('containers.shipment_id', 'shipments.id');

                $query->orderBy($containers()->whereColumn('containers.qty_offloaded', '>=', 'containers.qty_declared'), ListSorts::direction($descending))
                    ->orderBy($containers(), ListSorts::direction($descending));
            }),
        ];
    }
}
