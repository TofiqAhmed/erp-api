<?php

namespace App\Modules\Reporting\Services;

use App\Models\User;
use App\Modules\Access\Concerns\OrgScope;
use App\Modules\Hr\Models\Employee;
use App\Modules\TallySync\Models\TallyEmployeeLedger;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;

/**
 * Which of Tally's salesmen a login is. HR links the "<name> Recovery" ledger
 * to the employee the login belongs to. Names alone are never matched here: a
 * wrong guess would show one salesman another's sales.
 */
class OwnSales
{
    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyCustomerGroups $groups,
    ) {}

    /**
     * Mostly one; none when no recovery ledger is linked.
     *
     * @return list<string>
     */
    public function salesmen(User $user): array
    {
        $company = $this->context->tallyCompany();
        $employee = Employee::query()->withoutGlobalScope(OrgScope::class)->where('user_id', $user->id)->first();

        if ($company === null || $employee === null) {
            return [];
        }

        $this->groups->load($company);

        return TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->where('parent', TallyCustomerGroups::RECOVERY_GROUP)
            ->where('deleted_in_tally', false)
            ->whereIn('guid', TallyEmployeeLedger::query()->where('employee_id', $employee->id)->select('tally_guid'))
            ->orderBy('name')
            ->pluck('name')
            ->map(fn (string $ledger): string => TallyCustomerGroups::recoveryName($ledger))
            ->filter(fn (string $name): bool => $this->groups->isSalesman($name))
            ->map(fn (string $name): string => (string) $this->groups->salesmanNamed($name))
            ->values()
            ->all();
    }
}
