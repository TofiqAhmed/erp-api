<?php

namespace App\Modules\TallySync\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class IngestTallyMastersRequest extends FormRequest
{
    public const ENTITIES = [
        'ledger', 'stock_item', 'stock_group', 'stock_category', 'godown', 'unit',
        'ledger_group', 'voucher_type', 'cost_category', 'cost_centre', 'currency', 'budget',
        'employee', 'employee_group', 'pay_head', 'attendance_type',
    ];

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
            'entity' => ['required', 'string', 'in:'.implode(',', self::ENTITIES)],
            'records' => ['required', 'array', 'min:1', 'max:'.self::MAX_RECORDS],
            'records.*.guid' => ['required', 'string', 'max:255', 'distinct'],
            'records.*.alter_id' => ['required', 'integer', 'min:0'],
            'records.*.name' => ['required', 'string', 'max:255'],
            'records.*.parent' => ['nullable', 'string', 'max:255'],
            'records.*.opening_balance_raw' => ['nullable', 'string', 'regex:/^-?\d+(\.\d+)?$/', 'max:64'],
            'records.*.payload' => ['present', 'array'],
        ];
    }
}
