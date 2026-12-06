<?php

namespace App\Modules\ImportExport\Http\Requests\Concerns;

use Illuminate\Contracts\Validation\Validator;

trait ValidatesContainerContents
{
    /**
     * Every shipment item must be split across the containers in full: no more
     * and no less than its qty, and nothing that is not on the shipment.
     */
    protected function validateContainerContents(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! $this->has('containers')) {
            return;
        }

        $key = fn (array $line): string => ($line['purchase_order_item_id'] ?? null)
            ? "line-{$line['purchase_order_item_id']}-{$line['product_id']}"
            : "product-{$line['product_id']}";

        $total = fn (array $lines) => collect($lines)
            ->groupBy($key)
            ->map(fn ($group) => round($group->sum(fn ($line) => (float) $line['qty']), 3));

        $expected = $total($this->input('items', []));
        $allocated = $total(collect($this->input('containers'))->flatMap(fn ($container) => $container['items'])->all());

        if ($allocated->keys()->diff($expected->keys())->isNotEmpty()) {
            $validator->errors()->add('containers', 'A container holds a product that is not on this shipment.');
        }

        foreach ($expected as $itemKey => $qty) {
            $inContainers = $allocated->get($itemKey, 0.0);

            if (abs($inContainers - $qty) >= 0.001) {
                $validator->errors()->add('containers', "Container quantities add up to {$inContainers}, but the item count is {$qty}.");
            }
        }
    }
}
