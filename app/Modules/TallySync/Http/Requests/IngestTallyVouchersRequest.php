<?php

namespace App\Modules\TallySync\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class IngestTallyVouchersRequest extends FormRequest
{
    public const MAX_RECORDS = 200;

    /**
     * The sync agent's token is checked by the route middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'batch_uuid' => ['required', 'uuid'],
            'company_name' => ['required', 'string', 'max:255'],
            'records' => ['required', 'array', 'min:1', 'max:'.self::MAX_RECORDS],
            'records.*.guid' => ['required', 'string', 'max:255', 'distinct'],
            'records.*.alter_id' => ['required', 'integer', 'min:0'],
            'records.*.voucher_type' => ['required', 'string', 'max:255'],
            'records.*.voucher_number' => ['nullable', 'string', 'max:255'],
            'records.*.voucher_date' => ['required', 'date_format:Y-m-d'],
            'records.*.party_ledger' => ['nullable', 'string', 'max:255'],
            'records.*.amount_raw' => ['nullable', 'string', 'regex:/^-?\d+(\.\d+)?$/', 'max:64'],
            'records.*.is_cancelled' => ['sometimes', 'boolean'],
            'records.*.payload' => ['present', 'array'],
        ];
    }
}
