<?php

namespace App\Modules\TallySync\Services;

use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Organization\Models\Company;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;

/**
 * Which Tally company the ERP reads, and which ERP company that data
 * belongs to (config('tally-sync.erp_company')), so a user scoped to
 * another company sees none of it.
 */
class TallyCompanyContext
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    /**
     * The Tally company that reported last, or null before any has.
     */
    public function tallyCompany(): ?string
    {
        return TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name')
            ?? TallyMaster::query()->value('company_name');
    }

    public function erpCompanyId(): ?int
    {
        return Company::query()->where('name', config('tally-sync.erp_company'))->value('id');
    }

    /**
     * Whether the user may see the Tally company's data: users of every
     * company may, and so may those of the ERP company it belongs to.
     */
    public function canSee(User $user): bool
    {
        $companyIds = $this->scopeResolver->accessibleCompanyIds($user);

        return $companyIds === null || in_array($this->erpCompanyId(), $companyIds, true);
    }
}
