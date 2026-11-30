<?php

namespace App\Modules\Procurement\Services;

use App\Models\User;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderChargeRevisionService
{
    /**
     * Apply new freight, additional cost and markup to an order's lines and
     * record what changed. Direct cost moves by the same amount the charges
     * did. With the same markup, selling price moves by that amount plus
     * markup, so a hand-set price keeps its override; a new markup prices the
     * line afresh from its direct cost.
     *
     * @param  array<int, array{id: int, freight_amount: float|string|null, additional_cost: float|string|null, markup_percent?: float|string|null}>  $lines
     *
     * @throws ValidationException when nothing actually changes
     */
    public function revise(PurchaseOrder $purchaseOrder, array $lines, string $reason, User $user): void
    {
        DB::transaction(function () use ($purchaseOrder, $lines, $reason, $user): void {
            $items = $purchaseOrder->items()->with('product')->lockForUpdate()->get()->keyBy('id');
            $changes = [];

            foreach ($lines as $line) {
                $item = $items->get($line['id']);
                $change = $item ? $this->applyLine($item, $line) : null;

                if ($change !== null) {
                    $changes[] = $change;
                }
            }

            if ($changes === []) {
                throw ValidationException::withMessages(['items' => 'No freight, additional cost or markup was changed.']);
            }

            $purchaseOrder->chargeRevisions()->create([
                'revised_by' => $user->id,
                'reason' => $reason,
                'changes' => $changes,
            ]);
        });
    }

    /**
     * @param  array{id: int, freight_amount: float|string|null, additional_cost: float|string|null, markup_percent?: float|string|null}  $line
     * @return array<string, mixed>|null null when this line is unchanged
     */
    private function applyLine(PurchaseOrderItem $item, array $line): ?array
    {
        $old = $this->figures($item);
        $delta = round(
            (float) $line['freight_amount'] + (float) $line['additional_cost']
            - (float) $old['freight_amount'] - (float) $old['additional_cost'],
            4
        );

        $markup = array_key_exists('markup_percent', $line) ? $line['markup_percent'] : $old['markup_percent'];
        $markup = $markup === null ? null : (float) $markup;
        $markupChanged = $markup !== $old['markup_percent'];

        if (
            ! $markupChanged
            && (float) $line['freight_amount'] === (float) $old['freight_amount']
            && (float) $line['additional_cost'] === (float) $old['additional_cost']
        ) {
            return null;
        }

        $item->freight_amount = $line['freight_amount'];
        $item->additional_cost = $line['additional_cost'];
        $item->markup_percent = $markup;

        if ($old['direct_cost'] !== null) {
            $item->direct_cost = round($old['direct_cost'] + $delta, 4);
        }

        if ($markup !== null && $markupChanged && $item->direct_cost !== null) {
            $item->selling_price = round((float) $item->direct_cost * (1 + $markup / 100), 4);
        } elseif ($markup !== null && ! $markupChanged && $old['selling_price'] !== null) {
            $item->selling_price = round($old['selling_price'] + $delta * (1 + $markup / 100), 4);
        }

        $item->save();
        $new = $this->figures($item);

        return [
            'item_id' => $item->id,
            'product_name' => $item->product?->name,
            ...collect($old)->map(fn (?float $value, string $field) => ['old' => $value, 'new' => $new[$field]])->all(),
        ];
    }

    /**
     * @return array{freight_amount: float|null, additional_cost: float|null, direct_cost: float|null, markup_percent: float|null, selling_price: float|null}
     */
    private function figures(PurchaseOrderItem $item): array
    {
        $number = fn (mixed $value): ?float => $value === null ? null : (float) $value;

        return [
            'freight_amount' => $number($item->freight_amount),
            'additional_cost' => $number($item->additional_cost),
            'direct_cost' => $number($item->direct_cost),
            'markup_percent' => $number($item->markup_percent),
            'selling_price' => $number($item->selling_price),
        ];
    }
}
