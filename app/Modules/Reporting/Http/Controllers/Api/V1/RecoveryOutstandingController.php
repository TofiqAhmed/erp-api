<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallyCustomerGroups;
use App\Modules\TallySync\Services\TallyReceivables;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * What is still to be recovered at the end of a period, by salesman and by
 * customer. A customer counts under the salesman whose group it is in, even
 * when someone else collects from it.
 */
class RecoveryOutstandingController extends Controller
{
    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallyReceivables $receivables,
        private readonly TallyCustomerGroups $groups,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.recovery'), 403);

        $filters = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'salesman' => ['nullable', 'array', 'max:100'],
            'salesman.*' => ['string', 'max:255'],
            'customer' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:255'],
        ]);

        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        $all = $company === null || ! $this->context->canSee($request->user())
            ? collect()
            : $this->receivables->customers($company, Carbon::parse($filters['from']), Carbon::parse($filters['to']));
        $accounts = $all->isEmpty() ? [] : $this->groups->accountNumbers($company);

        $rows = $all
            ->when($filters['salesman'] ?? null, fn (Collection $rows, array $salesmen) => $rows->whereIn('salesman', $salesmen))
            ->when($filters['customer'] ?? null, fn (Collection $rows, string $customer) => $rows->where('customer', $customer))
            ->when($filters['search'] ?? null, fn (Collection $rows, string $search) => $rows->filter(fn (array $row): bool => mb_stripos($row['customer'], trim($search)) !== false || ($accounts[$row['customer']] ?? null) === trim($search)));

        return response()->json([
            'summary' => $this->totals($rows),
            'salesmen' => $rows
                ->groupBy('salesman')
                ->map(fn (Collection $group, string $salesman): array => [
                    'salesman' => $salesman,
                    'is_salesman' => $group->first()['is_salesman'],
                    ...$this->totals($group),
                ])
                ->sortByDesc('outstanding')
                ->values(),
            'customers' => $rows
                ->filter(fn (array $row): bool => $row['outstanding'] != 0)
                ->sortByDesc('outstanding')
                ->map(fn (array $row): array => [...$row, 'account_no' => $accounts[$row['customer']] ?? null])
                ->values(),
            'salesman_options' => $all->pluck('salesman')->unique()->sort()->values(),
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{customers: int, opening: float, added: float, cleared: float, outstanding: float, cleared_pct: float|null}
     */
    private function totals(Collection $rows): array
    {
        $due = $rows->sum('opening') + $rows->sum('added');

        return [
            'customers' => $rows->where('outstanding', '>', 0)->count(),
            'opening' => round($rows->sum('opening'), 2),
            'added' => round($rows->sum('added'), 2),
            'cleared' => round($rows->sum('cleared'), 2),
            'outstanding' => round($rows->sum('outstanding'), 2),
            'cleared_pct' => $due > 0 ? round($rows->sum('cleared') / $due * 100, 1) : null,
        ];
    }
}
