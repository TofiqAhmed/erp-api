<?php

namespace App\Modules\Hr\Services;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The login account that goes with an employee: created with them, and
 * switched off unless they are active.
 */
class EmployeeAccount
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * Creates a user who can sign in, limited to the employee's branch, and
     * links it to the employee.
     */
    public function create(Employee $employee, string $email, string $password, string $role): User
    {
        $employee->loadMissing('branch');

        $user = User::create([
            'name' => $employee->name,
            'email' => $email,
            'password' => Hash::make($password),
            'employee_code' => $employee->employee_code,
            'company_id' => $employee->branch->company_id,
            'branch_id' => $employee->branch_id,
            'is_active' => $employee->canSignIn(),
        ]);

        $user->assignRole($role);

        OrgScopeAssignment::create([
            'user_id' => $user->id,
            'scope_type' => 'branch',
            'scope_id' => $employee->branch_id,
        ]);
        $this->scopeResolver->forgetCacheFor($user);

        $this->link($employee, $user);

        return $user;
    }

    /**
     * Makes this account the employee's login. It starts switched off unless
     * the employee is active.
     */
    public function link(Employee $employee, User $user): void
    {
        $employee->forceFill(['user_id' => $user->id, 'email' => $user->email])->save();

        if (! $employee->canSignIn()) {
            $this->protectSuperAdmin($user);
            $user->forceFill(['is_active' => false])->save();
        }
    }

    /**
     * Only an active employee can sign in. Signing out is
     * forced so an open session ends at once.
     */
    public function syncWithStatus(Employee $employee): void
    {
        $user = $employee->user;

        if ($user === null) {
            return;
        }

        $shouldBeActive = $employee->canSignIn();

        if ($user->is_active === $shouldBeActive) {
            return;
        }

        if ($shouldBeActive) {
            $this->protectSuperAdmin($user);
            $user->forceFill(['is_active' => true])->save();
        } else {
            $this->disable($employee);
        }
    }

    /**
     * Switches the login off and ends any open session.
     */
    public function disable(Employee $employee): void
    {
        $user = $employee->user;

        if ($user === null) {
            return;
        }

        $this->protectSuperAdmin($user);
        $user->forceFill(['is_active' => false])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $user->tokens()->delete();
    }

    private function protectSuperAdmin(User $user): void
    {
        $actor = auth()->user();

        abort_if(
            $actor instanceof User && ! $actor->canManageSuperAdmins($user),
            403,
            'Only a Super Admin can change a Super Admin’s login.'
        );
    }
}
