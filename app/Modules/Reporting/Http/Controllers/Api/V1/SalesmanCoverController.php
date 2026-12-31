<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Services\SalesAreaCovers;
use App\Modules\TallySync\Models\SalesmanCover;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Writes down who covered for a salesman, so the sales of those days count
 * for the one who made them.
 */
class SalesmanCoverController extends Controller
{
    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyCustomerGroups $groups,
        private readonly SalesAreaCovers $areaCovers,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $this->groups->load($company);
        $names = Rule::in($this->groups->salesmen());

        $data = $request->validate([
            'salesman' => ['required', 'string', $names],
            'covered_by' => ['required', 'string', $names, 'different:salesman'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);

        // A day's sales can go to one salesman only.
        $other = SalesmanCover::query()
            ->during($company, Carbon::parse($data['from_date']), Carbon::parse($data['to_date']))
            ->where('salesman', $data['salesman'])
            ->first();

        if ($other !== null) {
            throw ValidationException::withMessages(['from_date' => "{$other->covered_by} already covers {$other->salesman} from {$other->from_date->format('d/m/Y')} to {$other->to_date->format('d/m/Y')}."]);
        }

        $area = $this->areaCovers->during($company, Carbon::parse($data['from_date']), Carbon::parse($data['to_date']))->firstWhere('covers_for', $data['salesman']);

        if ($area !== null) {
            throw ValidationException::withMessages(['from_date' => "{$area->salesman} covers {$area->area->name} for {$area->covers_for} on some of these days, on the Sales zones page."]);
        }

        $cover = SalesmanCover::query()->create([...$data, 'company_name' => $company, 'created_by' => $request->user()->id]);

        return response()->json($cover, 201);
    }

    public function destroy(Request $request, int $cover): Response
    {
        SalesmanCover::query()->where('company_name', $this->company($request))->findOrFail($cover)->delete();

        return response()->noContent();
    }

    private function company(Request $request): string
    {
        abort_unless($request->user()->can('reports.recovery') && $this->context->canSee($request->user()), 403);

        return $this->context->tallyCompany() ?? abort(404);
    }
}
