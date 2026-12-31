<?php

namespace App\Modules\Sales\Services;

use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Http\Request;

/**
 * Zones belong to the Tally company whose customers are in them.
 */
class SalesZoneAccess
{
    public function __construct(private readonly TallyCompanyContext $context) {}

    /**
     * The company, for a user who has one of the permissions and may see it.
     */
    public function company(Request $request, string ...$permissions): string
    {
        abort_unless($request->user()->canAny($permissions) && $this->context->canSee($request->user()), 403);

        return $this->context->tallyCompany() ?? abort(404, 'Tally has not sent any data yet.');
    }
}
