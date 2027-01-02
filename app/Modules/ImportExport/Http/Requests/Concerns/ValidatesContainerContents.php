<?php

namespace App\Modules\ImportExport\Http\Requests\Concerns;

use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use Illuminate\Contracts\Validation\Validator;

trait ValidatesContainerContents
{
    /**
     * A shipment stays within the branches this person may see: its own branch
     * and the orders it is made from. What is on it already may stay.
     */
    protected function validateBranchAccess(Validator $validator): void
    {
        $branchIds = app(ScopeResolver::class)->accessibleBranchIds($this->user());

        if ($validator->errors()->isNotEmpty() || $branchIds === null) {
            return;
        }

        if ($this->filled('branch_id') && ! in_array($this->integer('branch_id'), $branchIds, true)) {
            $validator->errors()->add('branch_id', 'You do not have access to this branch.');
        }

        $lines = collect($this->input('items', []))->pluck('purchase_order_item_id')->filter()->unique()
            ->diff($this->route('shipment')?->items()->pluck('purchase_order_item_id') ?? []);

        // The order's own scope leaves out those of other branches.
        if (PurchaseOrderItem::query()->whereIn('id', $lines)->whereHas('purchaseOrder')->count() !== $lines->count()) {
            $validator->errors()->add('items', 'You do not have access to one of these purchase orders.');
        }
    }

    /**
     * The containers hold nothing that is not on the shipment. Of what is, they
     * may hold more or less than its qty: suppliers load what they load.
     */
    protected function validateContainerContents(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! $this->has('containers')) {
            return;
        }

        $key = fn (array $line): string => ($line['purchase_order_item_id'] ?? null)
            ? "line-{$line['purchase_order_item_id']}-{$line['product_id']}"
            : "product-{$line['product_id']}";

        $onShipment = collect($this->input('items', []))->map($key);
        $inContainers = collect($this->input('containers'))->flatMap(fn (array $container): array => $container['items'])->map($key);

        if ($inContainers->diff($onShipment)->isNotEmpty()) {
            $validator->errors()->add('containers', 'A container holds a product that is not on this shipment.');
        }
    }
}
