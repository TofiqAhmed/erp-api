<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Exceptions\InvalidTallyExportException;
use App\Modules\Inventory\Http\Requests\ImportDailySaleRequest;
use App\Modules\Inventory\Http\Resources\SaleImportResource;
use App\Modules\Inventory\Http\Resources\SaleResource;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Services\TallyDailySaleImportService;
use App\Modules\Inventory\Services\TallyStockSummaryImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SaleImportController extends Controller
{
    public function __construct(
        private readonly TallyDailySaleImportService $importer,
        private readonly TallyStockSummaryImportService $stockImporter,
        private readonly ScopeResolver $scopeResolver,
    ) {}

    /**
     * One row per day's import, with that day's totals.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAny(['inventory.view', 'sales.view']), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $imports = QueryBuilder::for(SaleImport::class)
            ->with('branch')
            ->withSum('sales as total_value_sum', 'value')
            ->withSum('sales as total_consumption_sum', 'consumption')
            ->withSum('sales as total_gross_profit_sum', 'gross_profit')
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->allowedFilters(
                AllowedFilter::exact('branch_id'),
                AllowedFilter::callback('from', fn ($query, $value) => $query->whereDate('sale_date', '>=', $value)),
                AllowedFilter::callback('to', fn ($query, $value) => $query->whereDate('sale_date', '<=', $value)),
            )
            ->allowedSorts('sale_date', 'created_at')
            ->defaultSort('-sale_date')
            ->paginate($request->integer('per_page', 15));

        return SaleImportResource::collection($imports)->response();
    }

    /**
     * The "View Order" detail for one day's import — every line item in it.
     */
    public function show(Request $request, SaleImport $saleImport): JsonResponse
    {
        abort_unless($request->user()->canAny(['inventory.view', 'sales.view']), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        abort_if($branchIds !== null && ! in_array($saleImport->branch_id, $branchIds, true), 403);

        $saleImport->load(['branch', 'warehouse', 'sales.product']);

        return response()->json([
            'id' => $saleImport->id,
            'sale_date' => $saleImport->sale_date?->format('Y-m-d'),
            'source_label' => $saleImport->source_label,
            'branch' => $saleImport->branch ? ['id' => $saleImport->branch->id, 'name' => $saleImport->branch->name] : null,
            'warehouse' => $saleImport->warehouse ? ['id' => $saleImport->warehouse->id, 'name' => $saleImport->warehouse->name] : null,
            'items' => SaleResource::collection($saleImport->sales)->resolve($request),
        ]);
    }

    /**
     * Removes one day's sales. Stock is left as it is: it follows the closing
     * balance in Tally's file, not these rows.
     */
    public function destroy(Request $request, SaleImport $saleImport): JsonResponse
    {
        abort_unless($request->user()->can('inventory.delete-sales'), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        abort_if($branchIds !== null && ! in_array($saleImport->branch_id, $branchIds, true), 403);

        DB::transaction(function () use ($request, $saleImport): void {
            // What was removed, by whom, stays on the Activity Logs page.
            activity()
                ->performedOn($saleImport)
                ->causedBy($request->user())
                ->withProperties([
                    'branch' => $saleImport->branch?->name,
                    'sale_date' => $saleImport->sale_date->format('Y-m-d'),
                    'rows' => $saleImport->sales()->count(),
                    'total_value' => (float) $saleImport->sales()->sum('value'),
                ])
                ->log('deleted sales');

            $saleImport->delete();
        });

        return response()->json(status: 204);
    }

    public function import(ImportDailySaleRequest $request): JsonResponse
    {
        $branchId = (int) $request->input('branch_id');
        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        abort_if($branchIds !== null && ! in_array($branchId, $branchIds, true), 403);

        $path = $request->file('file')->getRealPath();
        $userId = $request->user()->id;
        $commit = $request->boolean('commit');

        try {
            // The same daily file records the sales and syncs the stock, so
            // both are saved or neither is. Stock goes first because it
            // creates the branch warehouse the sale rows are attributed to.
            $result = DB::transaction(function () use ($path, $branchId, $userId, $commit): array {
                $stock = $this->stockImporter->import($path, $branchId, $userId, $commit);

                return [...$this->importer->import($path, $branchId, $userId, $commit), 'stock' => $stock];
            });
        } catch (InvalidTallyExportException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }

    public function sample(Request $request): StreamedResponse
    {
        abort_unless($request->user()->canAny(['inventory.receive', 'sales.import']), 403);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $today = now()->format('j-M-y');

        $sheet->setCellValue('B1', 'Your Company Name - (from 1-Jan-26)');
        $sheet->setCellValue('B2', "For {$today}");
        $sheet->fromArray(['', 'Opening Balance', '', '', 'Inwards', '', '', 'Outwards', '', '', '', '', '', 'Closing Balance'], null, 'A3');
        $sheet->fromArray(['', 'Quantity', 'Rate', 'Value', 'Quantity', 'Rate', 'Value', 'Quantity', 'Rate', 'Value', 'Consumption', 'Gross Profit', 'Perc %', 'Quantity', 'Rate', 'Value'], null, 'A4');
        $sheet->fromArray(['10 Kg CHICK PEAS ROASTED (CART)', '471.9000 CART', '60.00', '28314.00', '', '', '', '6.4000 CART', '65.00', '416.00', '384.00', '32.00', '7.69 %', '465.5000 CART', '60.00', '27930.00'], null, 'A5');
        $sheet->fromArray(['10 KG MATTA SHORT RICE VIJAY 10 KG', '50.00 Bag', '40.00', '2000.00', '', '', '', '', '', '', '', '', '', '50.00 Bag', '40.00', '2000.00'], null, 'A6');

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer): void {
            $writer->save('php://output');
        }, 'daily-sale-import-sample.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
