<?php

namespace App\Modules\Access\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'employee_code' => $this->employee_code,
            'is_active' => $this->is_active,
            'invited_at' => $this->invited_at,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'roles' => $this->getRoleNames(),
            // The user's data-access scope (global, or a branch/company/...).
            'org_scope' => $this->whenLoaded('orgScopeAssignments', fn () => $this->orgScopeAssignments->first()?->only(['scope_type', 'scope_id'])),
            'departments' => $this->whenLoaded('departments', fn () => $this->departments->map(fn ($department) => [
                'id' => $department->id,
                'name' => $department->name,
                'is_primary' => (bool) $department->pivot->is_primary,
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
