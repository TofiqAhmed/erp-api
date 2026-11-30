<?php

namespace App\Modules\Inventory\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Inventory\Exceptions\InvalidTallyExportException;
use App\Modules\Inventory\Http\Requests\ImportStockSummaryRequest;
use App\Modules\Inventory\Models\StockSummaryImport;
use App\Modules\Inventory\Services\TallyStockSummaryImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StockSummaryImportController extends Controller
{
    public function __construct(
        private readonly TallyStockSummaryImportService $importer,
        private readonly ScopeResolver $scopeResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('inventory.view'), 403);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $imports = StockSummaryImport::query()
            ->with(['branch', 'warehouse', 'importedBy'])
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->orderByDesc('as_of_date')
            ->limit(50)
            ->get();

        return response()->json(['data' => $imports]);
    }

    public function sample(Request $request): StreamedResponse
    {
        abort_unless($request->user()->can('inventory.receive'), 403);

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
        }, 'stock-summary-import-sample.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function import(ImportStockSummaryRequest $request): JsonResponse
    {
        $branchId = (int) $request->input('branch_id');
        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());
        abort_if($branchIds !== null && ! in_array($branchId, $branchIds, true), 403);

        try {
            $result = $this->importer->import(
                $request->file('file')->getRealPath(),
                $branchId,
                $request->user()->id,
                commit: $request->boolean('commit'),
            );
        } catch (InvalidTallyExportException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($result);
    }
}
