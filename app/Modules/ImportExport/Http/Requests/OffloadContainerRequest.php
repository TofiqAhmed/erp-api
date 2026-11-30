<?php

namespace App\Modules\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class OffloadContainerRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('offload', $this->route('shipment'));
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
            // Omit entirely to default to now.
            'unloaded_at' => ['sometimes', 'date'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
