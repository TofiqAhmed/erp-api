<?php

namespace App\Modules\Access\Services;

/**
 * Per-request holder for the "viewing as company X" override a user with
 * multi-company access (global/region/country scope) can apply via the
 * sidebar company switcher. Bound as a singleton so the whole request shares
 * one instance; a fresh instance exists for every new request.
 */
class ActiveCompanyContext
{
    private ?int $companyId = null;

    /** @var list<int>|null */
    private ?array $branchIds = null;

    /**
     * @param  list<int>  $branchIds
     */
    public function set(int $companyId, array $branchIds): void
    {
        $this->companyId = $companyId;
        $this->branchIds = $branchIds;
    }

    public function companyId(): ?int
    {
        return $this->companyId;
    }

    /**
     * @return list<int>|null
     */
    public function branchIds(): ?array
    {
        return $this->branchIds;
    }
}
