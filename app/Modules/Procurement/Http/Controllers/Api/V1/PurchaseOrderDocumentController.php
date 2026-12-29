<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Http\Requests\StorePurchaseOrderDocumentRequest;
use App\Modules\Procurement\Http\Resources\PurchaseOrderDocumentResource;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderDocument;
use App\Modules\Procurement\Services\DocumentUploadOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchaseOrderDocumentController extends Controller
{
    public function __construct(private DocumentUploadOptimizer $optimizer) {}

    public function store(StorePurchaseOrderDocumentRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $stored = $this->optimizer->store($request->file('file'), "purchase-order-documents/{$purchaseOrder->id}");

        $document = $purchaseOrder->documents()->create([
            ...$stored,
            'category' => $request->validated('category'),
            'uploaded_by' => $request->user()->id,
        ]);

        return (new PurchaseOrderDocumentResource($document->load('uploadedBy')))->response()->setStatusCode(201);
    }

    /**
     * Sends the file through the API rather than a public /storage link, so it
     * needs no storage symlink on the server and only opens for those who may
     * see the order.
     */
    public function download(PurchaseOrder $purchaseOrder, PurchaseOrderDocument $document): StreamedResponse
    {
        abort_unless($document->purchase_order_id === $purchaseOrder->id, 404);
        $this->authorize('view', $purchaseOrder);

        $disk = Storage::disk('public');
        abort_unless($disk->exists($document->path), 404);

        return $disk->download($document->path, $document->original_name, ['Content-Type' => $document->mime_type]);
    }

    public function destroy(PurchaseOrder $purchaseOrder, PurchaseOrderDocument $document): JsonResponse
    {
        abort_unless($document->purchase_order_id === $purchaseOrder->id, 404);
        $this->authorize('manageDocuments', $purchaseOrder);

        Storage::disk('public')->delete($document->path);
        $document->delete();

        return response()->json(status: 204);
    }
}
