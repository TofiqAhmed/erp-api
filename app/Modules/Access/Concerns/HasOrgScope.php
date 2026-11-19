<?php

namespace App\Modules\Access\Concerns;

trait HasOrgScope
{
    protected static function bootHasOrgScope(): void
    {
        static::addGlobalScope(new OrgScope);
    }
}
