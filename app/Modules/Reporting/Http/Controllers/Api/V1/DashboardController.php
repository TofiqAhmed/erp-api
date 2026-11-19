<?php

namespace App\Modules\Reporting\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Procurement\Models\PurchaseOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

class DashboardController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchIds = $this->scopeResolver->accessibleBranchIds($user);

        // PurchaseOrder/Shipment carry HasOrgScope, so every query below is
        // already filtered to $user's accessible branches automatically.
        return response()->json([
            'pending_purchase_orders_count' => PurchaseOrder::query()->where('status', 'PENDING_APPROVAL')->count(),
            'draft_purchase_orders_count' => PurchaseOrder::query()->where('status', 'DRAFT')->count(),
            'approved_purchase_orders_total_sar_this_month' => (float) PurchaseOrder::query()
                ->where('status', 'APPROVED')
                ->whereMonth('approved_at', now()->month)
                ->whereYear('approved_at', now()->year)
                ->sum('total_sar_amount'),
            'pending_shipments_count' => Shipment::query()->where('status', '!=', 'COMPLETE')->count(),
            'near_expiry_batches_count' => StockBatch::query()
                ->when($branchIds !== null, fn ($query) => $query->whereHas('warehouse', fn ($q) => $q->whereIn('branch_id', $branchIds)))
                ->where('status', 'AVAILABLE')
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', now()->addDays(30))
                ->count(),
            'po_status_breakdown' => PurchaseOrder::query()
                ->select('status', DB::raw('count(*) as count'))
                ->groupBy('status')
                ->get(),
            'monthly_purchase_totals' => $this->monthlyPurchaseTotals(),
            'recent_activity' => $this->recentActivity(),
        ]);
    }

    /**
     * Last 6 months of approved purchase order totals, grouped in PHP so the
     * query stays portable across MySQL (prod) and SQLite (tests).
     */
    private function monthlyPurchaseTotals(): array
    {
        $since = now()->subMonths(5)->startOfMonth();

        $orders = PurchaseOrder::query()
            ->where('status', '!=', 'DRAFT')
            ->where('order_date', '>=', $since)
            ->get(['order_date', 'total_sar_amount']);

        $months = collect(range(0, 5))->map(fn ($i) => now()->subMonths(5 - $i)->format('Y-m'));

        $totals = $orders->groupBy(fn ($order) => $order->order_date->format('Y-m'))
            ->map(fn ($group) => (float) $group->sum('total_sar_amount'));

        return $months->map(fn ($month) => [
            'month' => $month,
            'total_sar' => $totals->get($month, 0.0),
        ])->values()->all();
    }

    /**
     * Latest activity on purchase orders and shipments. Subjects the user
     * can't access come back null via the models' own org-scope and are
     * filtered out here — no separate scoping logic needed.
     */
    private function recentActivity(): array
    {
        return Activity::query()
            ->whereIn('subject_type', [PurchaseOrder::class, Shipment::class])
            ->with('subject', 'causer')
            ->latest()
            ->limit(30)
            ->get()
            ->filter(fn (Activity $activity) => $activity->subject !== null)
            ->take(10)
            ->map(fn (Activity $activity) => [
                'id' => $activity->id,
                'description' => $activity->description,
                'subject_type' => class_basename($activity->subject_type),
                'subject_label' => $activity->subject instanceof PurchaseOrder
                    ? $activity->subject->po_number
                    : $activity->subject->bl_number,
                'causer_name' => $activity->causer?->name,
                'created_at' => $activity->created_at,
            ])
            ->values()
            ->all();
    }
}
