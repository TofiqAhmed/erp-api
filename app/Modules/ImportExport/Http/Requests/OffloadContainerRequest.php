<?php

namespace App\Modules\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class OffloadContainerRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('offload', [$this->route('shipment'), $this->route('container')]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Omit entirely to mark the container fully offloaded.
            'qty_offloaded' => ['sometimes', 'numeric', 'min:0'],
            // Received qty per product; the container total is their sum.
            'items' => ['sometimes', 'array'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.qty_offloaded' => ['required', 'numeric', 'min:0'],
            // Omit entirely to default to now.
            'unloaded_at' => ['sometimes', 'date'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $itemIds = $this->route('container')->items()->pluck('id')->sort()->values()->all();

            if ($this->has('items')) {
                $given = collect($this->input('items'))->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

                if ($given !== $itemIds) {
                    $validator->errors()->add('items', 'Enter the received qty for every product in this container.');
                }
            } elseif ($this->has('qty_offloaded') && count($itemIds) > 1) {
                $validator->errors()->add('items', 'This container holds several products; enter the received qty for each.');
            }
        });
    }
}
