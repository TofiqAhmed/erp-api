<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountEntry;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockCountReportController extends Controller
{
    public function __construct(
        private readonly StockCountService $counts,
        private readonly TallyCompanyContext $context,
    ) {}

    /**
     * One stock count in full: every item against the Tally stock, and every
     * entry behind it. Without ?count= it is the latest count that was not
     * cancelled. The list of counts is there to pick another.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('reports.stock-count') && $this->context->canSee($user), 403);

        $filters = $request->validate(['count' => ['nullable', 'integer']]);

        $all = StockCount::query()->orderByDesc('count_date')->orderByDesc('id')->get();
        $count = isset($filters['count'])
            ? $all->firstWhere('id', (int) $filters['count'])
            : $all->firstWhere('status', '!=', StockCount::CANCELLED);
        abort_if(isset($filters['count']) && $count === null, 404);

        return response()->json([
            'counts' => $all->map(fn (StockCount $row): array => [
                ...$row->only(['id', 'reference', 'title', 'status']),
                'count_date' => $row->count_date->toDateString(),
            ]),
            'count' => $count === null ? null : $this->about($count),
            'comparison' => $count === null ? null : $this->counts->comparison($count),
            'entries' => $count === null ? [] : $this->entries($count),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function about(StockCount $count): array
    {
        $count->load(['creator:id,name', 'closer:id,name', 'warehouse:id,name', 'category:id,name']);

        return [
            ...$count->only(['id', 'reference', 'title', 'status', 'round', 'notes', 'created_at', 'closed_at']),
            'count_date' => $count->count_date->toDateString(),
            'warehouse' => $count->warehouse?->name,
            'category' => $count->category?->name,
            'created_by' => $count->creator?->name,
            'closed_by' => $count->closer?->name,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entries(StockCount $count): array
    {
        return $count->entries()->with('counter:id,name')->orderBy('id')->get()
            ->map(fn (StockCountEntry $entry): array => [
                ...$entry->only(['id', 'round', 'stock_item', 'qty', 'pcs', 'unit', 'created_at']),
                'place' => blank($entry->note) ? null : $entry->note,
                'counted_by' => $entry->counter?->name,
            ])
            ->all();
    }
}
