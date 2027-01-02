<?php

namespace App\Modules\ImportExport\Http\Requests\Concerns;

use Illuminate\Contracts\Validation\Validator;

trait ValidatesContainerContents
{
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
