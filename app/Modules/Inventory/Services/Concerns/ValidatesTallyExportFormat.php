<?php

namespace App\Modules\Inventory\Services\Concerns;

use App\Modules\Inventory\Exceptions\InvalidTallyExportException;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

trait ValidatesTallyExportFormat
{
    /**
     * Tally's daily stock/sale export always carries these section headers
     * on row 3 (Opening Balance / Inwards / Outwards / Closing Balance,
     * each with Quantity/Rate/Value sub-columns on row 4). If they're not
     * there, the uploaded file isn't that export — fail with a clear
     * message instead of silently reading the wrong cells.
     */
    private function assertTallyExportFormat(Worksheet $sheet): void
    {
        $inwards = mb_strtolower(trim((string) $sheet->getCell('E3')->getValue()));
        $outwards = mb_strtolower(trim((string) $sheet->getCell('H3')->getValue()));
        $closing = mb_strtolower(trim((string) $sheet->getCell('N3')->getValue()));

        if (! str_contains($inwards, 'inwards') || ! str_contains($outwards, 'outwards') || ! str_contains($closing, 'closing balance')) {
            throw new InvalidTallyExportException(
                'This file doesn\'t match the expected Tally export format — row 3 should have "Opening Balance", "Inwards", "Outwards" and "Closing Balance" section headers. Please upload the exact file exported from Tally, without changing its layout.'
            );
        }
    }
}
