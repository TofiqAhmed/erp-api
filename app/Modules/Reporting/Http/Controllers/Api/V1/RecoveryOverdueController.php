<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerBills;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyReceivables;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Customers with bills of so many days or more, for a salesman to go and
 * collect: what is due on those bills and how old the oldest is.
 */
class RecoveryOverdueController extends Controller
{
    private const DEFAULT_OVER = 60;

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyReceivables $receivables,
        private readonly TallyCustomerGroups $groups,
        private readonly TallyCustomerBills $bills,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'to' => ['required', 'date'],
            'over' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'salesman' => ['nullable', 'array', 'max:100'],
            'salesman.*' => ['string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $asOf = Carbon::parse($filters['to']);
        $over = (int) ($filters['over'] ?? self::DEFAULT_OVER);
        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        if ($company === null || ! $this->context->canSee($request->user())) {
            return response()->json(['as_of' => $asOf->toDateString(), 'over' => $over, 'customers' => [], 'salesman_options' => []]);
        }

        $owing = $this->receivables->customers($company, $asOf, $asOf)->where('outstanding', '>', 0);
        $accounts = $this->groups->accountNumbers($company);
        $search = trim($filters['search'] ?? '');
        $rows = $owing
            ->when($filters['salesman'] ?? null, fn (Collection $rows, array $salesmen) => $rows->whereIn('salesman', $salesmen))
            ->when($search !== '', fn (Collection $rows) => $rows->filter(fn (array $row): bool => mb_stripos($row['customer'], $search) !== false || ($accounts[$row['customer']] ?? null) === $search));
        $open = $this->bills->open($company, $rows->pluck('customer')->all(), $asOf);

        return response()->json([
            'as_of' => $asOf->toDateString(),
            'over' => $over,
            'customers' => $rows
                ->map(function (array $row) use ($accounts, $open, $over): ?array {
                    $bills = collect($open[$row['customer']] ?? []);
                    $old = $bills->where('days', '>=', $over);

                    return $old->isEmpty() ? null : [
                        'customer' => $row['customer'],
                        'account_no' => $accounts[$row['customer']] ?? null,
                        'salesman' => $row['salesman'],
                        'amount' => round($old->sum('pending'), 2),
                        'days' => $old->max('days'),
                        // Some of it has no date in the ERP, so it may be older still.
                        'or_more' => $old->contains('undated', true),
                        'outstanding' => $row['outstanding'],
                        'bills' => $bills->all(),
                    ];
                })
                ->filter()
                ->sortBy([['account_no', 'asc'], ['customer', 'asc']])
                ->values(),
            'salesman_options' => $owing->pluck('salesman')->unique()->sort()->values(),
        ]);
    }
}
