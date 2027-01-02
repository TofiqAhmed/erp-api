<?php

namespace App\Modules\Sales\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesAreaCustomer;
use App\Modules\Sales\Services\SalesAreaBook;
use App\Modules\Sales\Services\SalesZoneAccess;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyRecoveryReader;
use App\Modules\TallySync\Services\TallySalesmanMonths;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Tally's customers and the location each is in. Tally has no location on a
 * customer, so they are placed here by hand.
 */
class SalesAreaCustomerController extends Controller
{
    public function __construct(
        private readonly SalesZoneAccess $access,
        private readonly TallyCustomerGroups $groups,
    ) {}

    public function index(Request $request, TallyRecoveryReader $reader, TallySalesmanMonths $months): JsonResponse
    {
        $company = $this->access->company($request, 'sales-zones.view', 'sales-zones.manage', 'sales-zones.assign');
        $month = Carbon::createFromFormat('!Y-m', $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? today()->format('Y-m'));

        $this->groups->load($company);
        $paid = $reader->receipts($company, $month, $month->copy()->endOfMonth())
            ->flatMap(fn (array $receipt): array => $receipt['lines'])
            ->groupBy('customer')
            ->map->sum('amount');
        $bought = $months->sold($company, $month, $month->copy()->endOfMonth())->groupBy('customer')->map->sum('amount');
        $guids = $this->guids($company);
        $accounts = $this->groups->accountNumbers($company);
        $areas = SalesAreaCustomer::query()->current()->pluck('sales_area_id', 'tally_guid');

        return response()->json(['customers' => collect($guids)
            ->map(fn (string $name, string $guid): array => [
                'guid' => $guid,
                'name' => $name,
                'account_no' => $accounts[$name] ?? null,
                // Whose group it is in in Tally.
                'salesman' => $this->groups->holderOf($name),
                'area_id' => $areas[$guid] ?? null,
                'sales' => round($bought[mb_strtoupper($name)] ?? 0, 2),
                'recovery' => round($paid[$name] ?? 0, 2),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()]);
    }

    public function store(Request $request, SalesAreaBook $book): Response
    {
        $company = $this->access->company($request, 'sales-zones.manage');
        $data = $request->validate([
            'area_id' => ['present', 'nullable', 'integer'],
            'customers' => ['required', 'array', 'max:1000'],
            'customers.*' => ['string', 'distinct', 'max:100'],
            // They were never where they are now: earlier months count in the new location too.
            'always' => ['nullable', 'boolean'],
        ]);
        $area = $data['area_id'] === null ? null : SalesArea::query()->ofCompany($company)->findOrFail($data['area_id']);

        $this->groups->load($company);
        if (array_diff($data['customers'], array_map('strval', array_keys($this->guids($company)))) !== []) {
            throw ValidationException::withMessages(['customers' => 'Some of these are no longer customers in Tally. Load the page again.']);
        }

        $book->place($data['customers'], $area, $request->user(), (bool) ($data['always'] ?? false));

        return response()->noContent();
    }

    /**
     * The customers still in Tally. The groups must be loaded.
     *
     * @return array<string, string> Name by guid
     */
    private function guids(string $company): array
    {
        return TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->where('deleted_in_tally', false)
            ->pluck('name', 'guid')
            ->filter(fn (string $name): bool => $this->groups->isCustomer($name))
            ->all();
    }
}
