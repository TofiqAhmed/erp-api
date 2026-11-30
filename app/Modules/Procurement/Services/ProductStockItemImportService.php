<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ProductStockItemImportService
{
    /**
     * Import products from the "Name of Item / Under / Units / per" stock item
     * export. Column A holds the product name with its part number in a
     * trailing "(12345)", "(IMP-12345)" or "(LOC-12345)" group, column B the category name (matched against
     * product_categories.name), column C the unit, and column D the per unit.
     *
     * @return array{summary: array<string, int|bool>, rows: array<int, array<string, mixed>>}
     */
    public function import(string $path, bool $commit): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        $categoriesByName = ProductCategory::query()
            // A top-level category wins over a sub-category of the same name.
            ->orderByRaw('parent_id IS NULL')
            ->pluck('id', 'name')
            ->mapWithKeys(fn (int $id, string $name) => [$this->normalize($name) => $id])
            ->all();

        $existingCodes = Product::query()
            ->select('part_no', 'sku')
            ->get()
            ->flatMap(fn (Product $product) => array_filter([$product->part_no, $product->sku]))
            ->map(fn (string $code) => $this->normalize($code))
            ->flip()
            ->all();

        $seenInFile = [];
        $rows = [];
        $toCreate = [];

        for ($row = 2; $row <= $highestRow; $row++) {
            $rawName = trim((string) $sheet->getCell("A{$row}")->getFormattedValue());
            $rawCategory = trim((string) $sheet->getCell("B{$row}")->getFormattedValue());
            $rawUnit = trim((string) $sheet->getCell("C{$row}")->getFormattedValue());
            $rawPerUnit = trim((string) $sheet->getCell("D{$row}")->getFormattedValue());

            if ($rawName === '') {
                continue;
            }

            [$name, $partNo, $reason] = $this->splitPartNo($rawName);
            $categoryId = null;

            if ($reason === null) {
                $categoryId = $categoriesByName[$this->normalize($rawCategory)] ?? null;

                if ($categoryId === null) {
                    $reason = "Category \"{$rawCategory}\" was not found.";
                } else {
                    $key = $this->normalize($partNo);

                    if (isset($existingCodes[$key])) {
                        $reason = "Part number {$partNo} already exists.";
                    } elseif (isset($seenInFile[$key])) {
                        $reason = "Part number {$partNo} is duplicated in the file.";
                    } else {
                        $seenInFile[$key] = true;
                    }
                }
            }

            $valid = $reason === null;

            $rows[] = [
                'row_number' => $row,
                'raw_name' => $rawName,
                'name' => $name,
                'part_no' => $partNo,
                'category' => $rawCategory,
                'category_id' => $categoryId,
                'unit' => $rawUnit !== '' ? $rawUnit : null,
                'per_unit' => $rawPerUnit !== '' ? $rawPerUnit : null,
                'valid' => $valid,
                'reason' => $reason,
            ];

            if ($valid) {
                $toCreate[] = [
                    'category_id' => $categoryId,
                    'sku' => $partNo,
                    'part_no' => $partNo,
                    'name' => $name,
                    'unit' => $rawUnit !== '' ? $rawUnit : null,
                    'per_unit' => $rawPerUnit !== '' ? $rawPerUnit : null,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        if ($commit && $toCreate !== []) {
            collect($toCreate)->chunk(200)->each(fn ($chunk) => DB::table('products')->insert($chunk->all()));
        }

        $validCount = count($toCreate);

        return [
            'summary' => [
                'total_rows' => count($rows),
                'valid' => $validCount,
                'invalid' => count($rows) - $validCount,
                'imported' => $commit ? $validCount : 0,
                'committed' => $commit,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array{0: string, 1: string|null, 2: string|null} [clean name, part no, error reason]
     */
    private function splitPartNo(string $rawName): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $rawName));

        if (! preg_match('/^(.*)\(([^()]*)\)\s*$/', $name, $matches)) {
            return [$name, null, 'No part number found in parentheses at the end of the name.'];
        }

        $partNo = trim($matches[2]);

        // Plain digits, optionally prefixed with "IMP-" or "LOC-".
        if (! preg_match('/^(?:(?:IMP|LOC)-)?\d+$/i', $partNo)) {
            return [$name, null, "Part number \"{$partNo}\" is not valid."];
        }

        return [trim($matches[1]), mb_strtoupper($partNo), null];
    }

    private function normalize(string $value): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $value)));
    }
}
