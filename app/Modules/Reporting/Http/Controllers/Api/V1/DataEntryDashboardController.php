<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncController;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyCompanyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataEntryDashboardController extends Controller
{
    /**
     * Minutes without word from the Tally agent before the data is called
     * out of date.
     */
    private const STALE_AFTER_MINUTES = 30;

    public function __construct(private readonly TallyCompanyContext $context) {}

    /**
     * Sales and stock now come from Tally, not from uploads, so a data entry
     * operator's dashboard shows how fresh that data is and the stock counts
     * open to them.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->context->canSee($user) || ($company = $this->context->tallyCompany()) === null) {
            return response()->json(['tally' => null, 'stock_counts' => []]);
        }

        $agent = TallySyncState::query()->where('company_name', $company)->where('stream', TallySyncController::STREAM_AGENT)->first();
        $lastSync = $agent?->last_synced_at;

        $counts = ! $user->can('stock-counts.count') ? collect() : StockCount::query()
            ->where('status', StockCount::COUNTING)
            ->whereDate('count_date', '<=', today())
            ->withCount(['entries as my_entries' => fn ($query) => $query->where('counted_by', $user->id)])
            ->orderByDesc('count_date')
            ->get();

        return response()->json([
            'tally' => [
                'company' => $company,
                'last_synced_at' => $lastSync?->toIso8601String(),
                'is_stale' => $lastSync === null || $lastSync->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)),
                'last_voucher_date' => TallyVoucher::query()->where('company_name', $company)->where('deleted_in_tally', false)->max('voucher_date'),
            ],
            'stock_counts' => $counts->map(fn (StockCount $count): array => [
                'id' => $count->id,
                'reference' => $count->reference,
                'title' => $count->title,
                'count_date' => $count->count_date->toDateString(),
                'round' => $count->round,
                'my_entries' => $count->my_entries,
            ]),
        ]);
    }
}
