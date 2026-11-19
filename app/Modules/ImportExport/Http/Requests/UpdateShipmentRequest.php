<?php

namespace App\Modules\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateShipmentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('shipment'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'bl_number' => ['sometimes', 'string', 'max:60'],
            'supplier_id' => ['sometimes', 'integer', 'exists:suppliers,id'],
            'fasah_number' => ['nullable', 'string', 'max:60'],
            'eta_date' => ['nullable', 'date'],
        ];
    }
}
