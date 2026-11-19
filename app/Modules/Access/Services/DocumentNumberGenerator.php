<?php

namespace App\Modules\Access\Services;

use App\Modules\Access\Models\DocumentNumberCounter;
use App\Modules\Organization\Models\Branch;
use Illuminate\Support\Facades\DB;

class DocumentNumberGenerator
{
    /**
     * Atomically issue the next race-safe document number for a branch,
     * formatted as "{documentType}-{branchCode}-{year}-{seq}".
     */
    public function next(Branch $branch, string $documentType): string
    {
        $year = (int) now()->year;

        $number = DB::transaction(function () use ($branch, $documentType, $year) {
            DB::table('document_number_counters')->insertOrIgnore([
                'branch_id' => $branch->id,
                'document_type' => $documentType,
                'year' => $year,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $counter = DocumentNumberCounter::query()
                ->where('branch_id', $branch->id)
                ->where('document_type', $documentType)
                ->where('year', $year)
                ->lockForUpdate()
                ->firstOrFail();

            $counter->increment('last_number');

            return $counter->last_number;
        });

        return sprintf('%s-%s-%d-%04d', $documentType, $branch->code, $year, $number);
    }
}
