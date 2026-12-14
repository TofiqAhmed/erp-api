<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\EmployeeDocument;
use App\Modules\Procurement\Services\DocumentUploadOptimizer;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Identity and employment papers of one employee (iqama, passport, contract…).
 * They live on the private disk and are only served to signed-in users with
 * HR access, never through a public link.
 */
class EmployeeDocumentController extends Controller
{
    private const DISK = 'local';

    public function __construct(private readonly DocumentUploadOptimizer $optimizer) {}

    public function store(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->canAny(['employees.create', 'employees.edit']), 403);

        $data = $request->validate([
            'category' => ['required', Rule::in(EmployeeDocument::CATEGORIES)],
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
        ]);

        $uploaded = 0;
        $stored = 0;

        // Pictures are shrunk before they are kept; PDFs and Word files as they are.
        foreach ($data['files'] as $file) {
            $uploaded += $file->getSize();
            $saved = $this->optimizer->store($file, "hr-documents/{$employee->id}", self::DISK);
            $stored += $saved['size'];

            $employee->documents()->create([
                ...$saved,
                'category' => $data['category'],
                'uploaded_by' => $request->user()->id,
            ]);
        }

        return response()->json([
            'message' => 'Uploaded.',
            'uploaded_bytes' => $uploaded,
            'stored_bytes' => $stored,
        ], 201);
    }

    public function download(Request $request, Employee $employee, EmployeeDocument $document): StreamedResponse
    {
        abort_unless($request->user()->can('employees.view'), 403);
        abort_unless($document->employee_id === $employee->id, 404);

        return response()->streamDownload(
            function () use ($document): void {
                echo $this->disk()->get($document->path);
            },
            $document->original_name,
            ['Content-Type' => $document->mime_type]
        );
    }

    public function destroy(Request $request, Employee $employee, EmployeeDocument $document): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);
        abort_unless($document->employee_id === $employee->id, 404);

        $this->disk()->delete($document->path);
        $document->delete();

        return response()->json(status: 204);
    }

    public function storePhoto(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->canAny(['employees.create', 'employees.edit']), 403);

        $request->validate(['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240']]);

        $saved = $this->optimizer->storeSquarePhoto($request->file('photo'), 'hr-photos', self::DISK);

        if ($employee->photo_path !== null) {
            $this->disk()->delete($employee->photo_path);
        }
        $employee->update(['photo_path' => $saved['path']]);

        return response()->json(['message' => 'Photo saved.', 'stored_bytes' => $saved['size']], 201);
    }

    public function photo(Request $request, Employee $employee): StreamedResponse
    {
        abort_unless($request->user()->canAny(['employees.view', 'leaves.view-requests', 'leaves.view-balances', 'leaves.approve']), 403);
        abort_if($employee->photo_path === null, 404);

        return response()->streamDownload(
            function () use ($employee): void {
                echo $this->disk()->get($employee->photo_path);
            },
            'photo.jpg',
            ['Content-Type' => 'image/jpeg'],
            'inline'
        );
    }

    public function destroyPhoto(Request $request, Employee $employee): JsonResponse
    {
        abort_unless($request->user()->can('employees.edit'), 403);

        if ($employee->photo_path !== null) {
            $this->disk()->delete($employee->photo_path);
            $employee->update(['photo_path' => null]);
        }

        return response()->json(status: 204);
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
