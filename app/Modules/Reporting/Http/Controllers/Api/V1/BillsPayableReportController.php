<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\TallySync\Services\TallyCompanyContext;
use App\Modules\TallySync\Services\TallySupplierBills;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Suppliers' bills not paid in full on a day, the soonest due first, as in
 * Tally's Bills Payable. Money paid ahead is listed apart from the bills.
 *
 * The due filters narrow the list of bills only: the summary always covers
 * every bill of the chosen suppliers, so its figures can lead to a filter.
 */
class BillsPayableReportController extends Controller
{
    private const DUE = ['overdue', 'week', 'month', 'later'];

    public function __construct(
        private readonly TallyCompanyContext $context,
        private readonly TallySupplierBills $bills,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('reports.bills-payable'), 403);

        $filters = $request->validate([
            'as_of' => ['nullable', 'date'],
            'supplier' => ['nullable', 'array', 'max:100'],
            'supplier.*' => ['string', 'max:255'],
            'group' => ['nullable', 'in:local,overseas'],
            'currency' => ['nullable', 'in:SAR,USD,AED'],
            'search' => ['nullable', 'string', 'max:255'],
            'due' => ['nullable', 'in:'.implode(',', self::DUE)],
            'due_from' => ['nullable', 'date'],
            'due_to' => ['nullable', 'date'],
        ]);

        $asOf = CarbonImmutable::parse($filters['as_of'] ?? today())->startOfDay();
        $company = $this->context->tallyCompany();

        // Users of another company, and every user before Tally first reports, see nothing.
        $all = $company === null || ! $this->context->canSee($request->user()) ? collect() : $this->bills->open($company, $asOf);

        $rows = $all
            ->when($filters['supplier'] ?? null, fn (Collection $rows, array $names) => $rows->whereIn('supplier', $names))
            ->when($filters['group'] ?? null, fn (Collection $rows, string $group) => $rows->where('group', $group))
            ->when($filters['currency'] ?? null, fn (Collection $rows, string $currency) => $rows->filter(fn (array $row): bool => ($row['currency'] ?? 'SAR') === $currency))
            ->when($filters['search'] ?? null, fn (Collection $rows, string $search) => $rows->filter(
                fn (array $row): bool => mb_stripos($row['supplier'].' '.$row['reference'], trim($search)) !== false,
            ));

        [$payable, $advances] = $rows->partition(fn (array $row): bool => $row['pending'] > 0);

        return response()->json([
            'as_of' => $asOf->toDateString(),
            'summary' => [
                'bills' => $payable->count(),
                'suppliers' => $payable->unique('supplier')->count(),
                'pending' => round($payable->sum('pending'), 2),
                ...$this->dueTotals($payable),
                'advances' => round(-$advances->sum('pending'), 2),
                'balance' => round($rows->sum('pending'), 2),
            ],
            'bills' => $payable
                ->when($filters['due'] ?? null, fn (Collection $rows, string $due) => $rows->filter(fn (array $row): bool => $this->dueOf($row) === $due))
                ->when($filters['due_from'] ?? null, fn (Collection $rows, string $from) => $rows->filter(fn (array $row): bool => $row['due_date'] !== null && $row['due_date'] >= CarbonImmutable::parse($from)->toDateString()))
                ->when($filters['due_to'] ?? null, fn (Collection $rows, string $to) => $rows->filter(fn (array $row): bool => $row['due_date'] !== null && $row['due_date'] <= CarbonImmutable::parse($to)->toDateString()))
                // Bills without a due date come last.
                ->sortBy([fn (array $a, array $b): int => [$a['due_date'] ?? '9999', $a['supplier'], $a['reference']] <=> [$b['due_date'] ?? '9999', $b['supplier'], $b['reference']]])
                ->values(),
            'advances' => $advances->sortBy('pending')->values(),
            'supplier_options' => $all->pluck('supplier')->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
        ]);
    }

    /**
     * Overdue, due within 7 days, within 30, or later; a bill due on the day
     * itself is not overdue yet.
     *
     * @param  array<string, mixed>  $row
     */
    private function dueOf(array $row): ?string
    {
        return match (true) {
            $row['days_overdue'] === null => null,
            $row['days_overdue'] > 0 => 'overdue',
            $row['days_overdue'] >= -7 => 'week',
            $row['days_overdue'] >= -30 => 'month',
            default => 'later',
        };
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $bills
     * @return array{due: array<string, array{bills: int, pending: float}>}
     */
    private function dueTotals(Collection $bills): array
    {
        $groups = $bills->groupBy(fn (array $row): string => $this->dueOf($row) ?? 'unknown');

        return ['due' => collect(self::DUE)->mapWithKeys(fn (string $due): array => [$due => [
            'bills' => $groups->get($due, collect())->count(),
            'pending' => round($groups->get($due, collect())->sum('pending'), 2),
        ]])->all()];
    }
}
