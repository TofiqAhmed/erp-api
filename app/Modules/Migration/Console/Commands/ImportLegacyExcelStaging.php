<?php

namespace App\Modules\Migration\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

#[Signature('app:import-legacy-excel-staging
    {--order-book= : Path to RFT ORDER BOOK xlsx}
    {--unload-register= : Path to UNLOAD REGISTER xlsx}')]
#[Description('Stage 1: read the two legacy Excel files verbatim into staging tables (no normalization).')]
class ImportLegacyExcelStaging extends Command
{
    private const DEFAULT_ORDER_BOOK = 'Z:\AAPK\ORDER BOOK\RFT ORDER BOOK  23.xlsx';

    private const DEFAULT_UNLOAD_REGISTER = 'Z:\TOUFEEQ\UNLOAD REGISTER.xlsx';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $orderBookPath = $this->option('order-book') ?: self::DEFAULT_ORDER_BOOK;
        $unloadRegisterPath = $this->option('unload-register') ?: self::DEFAULT_UNLOAD_REGISTER;

        if (! is_file($orderBookPath)) {
            $this->error("Order book file not found: {$orderBookPath}");

            return self::FAILURE;
        }

        if (! is_file($unloadRegisterPath)) {
            $this->error("Unload register file not found: {$unloadRegisterPath}");

            return self::FAILURE;
        }

        DB::table('staging_order_book_rows')->truncate();
        DB::table('staging_unload_register_rows')->truncate();

        $orderBookCount = $this->importOrderBook($orderBookPath);
        $this->info("Staged {$orderBookCount} order book rows.");

        $unloadCount = $this->importUnloadRegister($unloadRegisterPath);
        $this->info("Staged {$unloadCount} unload register rows.");

        return self::SUCCESS;
    }

    private function importOrderBook(string $path): int
    {
        $sheet = IOFactory::load($path)->getSheetByName('O.BOOK');
        $highestRow = $sheet->getHighestRow();
        $rows = [];

        for ($row = 3; $row <= $highestRow; $row++) {
            $sr = trim((string) $sheet->getCell("A{$row}")->getFormattedValue());

            if ($sr === '' || ! is_numeric($sr)) {
                continue;
            }

            $rows[] = [
                'excel_row_number' => $row,
                'sr_raw' => $sr,
                'order_date_raw' => trim((string) $sheet->getCell("B{$row}")->getFormattedValue()),
                'sord_cont_no_raw' => trim((string) $sheet->getCell("C{$row}")->getFormattedValue()),
                'supplier_raw' => trim((string) $sheet->getCell("D{$row}")->getFormattedValue()),
                'ind_raw' => trim((string) $sheet->getCell("E{$row}")->getFormattedValue()),
                'qty_raw' => trim((string) $sheet->getCell("F{$row}")->getFormattedValue()),
                'item_type_raw' => trim((string) $sheet->getCell("G{$row}")->getFormattedValue()),
                'per_mton_raw' => trim((string) $sheet->getCell("H{$row}")->getFormattedValue()),
                'war_surcharge_raw' => trim((string) $sheet->getCell("I{$row}")->getFormattedValue()),
                'currency_raw' => trim((string) $sheet->getCell("J{$row}")->getFormattedValue()),
                'pi_amount_raw' => trim((string) $sheet->getCell("K{$row}")->getFormattedValue()),
                'after_war_risk_raw' => trim((string) $sheet->getCell("L{$row}")->getFormattedValue()),
                'sar_amount_raw' => trim((string) $sheet->getCell("M{$row}")->getFormattedValue()),
                'type_raw' => trim((string) $sheet->getCell("N{$row}")->getFormattedValue()),
                'status_raw' => trim((string) $sheet->getCell("O{$row}")->getFormattedValue()),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        collect($rows)->chunk(200)->each(fn ($chunk) => DB::table('staging_order_book_rows')->insert($chunk->all()));

        return count($rows);
    }

    private function importUnloadRegister(string $path): int
    {
        $sheet = IOFactory::load($path)->getSheetByName('UNLOAD REGISTER');
        $highestRow = $sheet->getHighestRow();
        $rows = [];

        for ($row = 5; $row <= $highestRow; $row++) {
            $sn = trim((string) $sheet->getCell("A{$row}")->getFormattedValue());

            if ($sn === '' || ! is_numeric($sn)) {
                continue;
            }

            $rows[] = [
                'excel_row_number' => $row,
                'sn_raw' => $sn,
                'bl_no_raw' => trim((string) $sheet->getCell("B{$row}")->getFormattedValue()),
                'supplier_raw' => trim((string) $sheet->getCell("C{$row}")->getFormattedValue()),
                'no_of_container_raw' => trim((string) $sheet->getCell("D{$row}")->getFormattedValue()),
                'item_raw' => trim((string) $sheet->getCell("E{$row}")->getFormattedValue()),
                'packing_raw' => trim((string) $sheet->getCell("F{$row}")->getFormattedValue()),
                'fasah_no_raw' => trim((string) $sheet->getCell("G{$row}")->getFormattedValue()),
                'qty_raw' => trim((string) $sheet->getCell("H{$row}")->getFormattedValue()),
                'off_load_raw' => trim((string) $sheet->getCell("I{$row}")->getFormattedValue()),
                'balance_raw' => trim((string) $sheet->getCell("J{$row}")->getFormattedValue()),
                'status_raw' => trim((string) $sheet->getCell("K{$row}")->getFormattedValue()),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        collect($rows)->chunk(200)->each(fn ($chunk) => DB::table('staging_unload_register_rows')->insert($chunk->all()));

        return count($rows);
    }
}
