<?php

namespace App\Modules\TallySync\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class PresenceTallyMastersRequest extends FormRequest
{
    public const MAX_GUIDS = 20000;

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
            'company_name' => ['required', 'string', 'max:255'],
            'entity' => ['required', 'string', 'in:'.implode(',', IngestTallyMastersRequest::ENTITIES)],
            'guids' => ['present', 'array', 'max:'.self::MAX_GUIDS],
            'guids.*' => ['required', 'string', 'max:255'],
        ];
    }
}
