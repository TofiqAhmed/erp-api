<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Inventory\Models\StockLedgerEntry;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SaleImportTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Product $rice;

    private User $logisticsOfficer;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $this->rice = Product::create([
            'category_id' => $category->id,
            'sku' => '100001',
            'part_no' => '100001',
            'name' => 'RICE BASMATI 40 KG',
            'unit' => 'Bag',
        ]);

        $role = Role::findOrCreate('Warehouse/Logistics Officer', 'web');
        $role->givePermissionTo(Permission::findOrCreate('inventory.receive', 'web'));
        $role->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));

        $this->logisticsOfficer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->logisticsOfficer->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $this->logisticsOfficer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    /**
     * @param  array<int, array{name: string, outward?: string, rate?: string, value?: string}>  $rows
     */
    private function buildFile(string $asOfLabel, array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('B1', 'Reham Food Trading LLC - (from 1-Jan-26)');
        $sheet->setCellValue('B2', "For {$asOfLabel}");
        $sheet->fromArray(['', 'Opening Balance', '', '', 'Inwards', '', '', 'Outwards', '', '', '', '', '', 'Closing Balance'], null, 'A3');
        $sheet->fromArray(['', 'Quantity', 'Rate', 'Value', 'Quantity', 'Rate', 'Value', 'Quantity', 'Rate', 'Value', 'Consumption', 'Gross Profit', 'Perc %', 'Quantity'], null, 'A4');

        foreach ($rows as $index => $row) {
            $sheet->setCellValue('A'.(5 + $index), $row['name']);
            $sheet->setCellValue('H'.(5 + $index), $row['outward'] ?? '');
            $sheet->setCellValue('N'.(5 + $index), $row['closing'] ?? '');
            $sheet->setCellValue('B'.(5 + $index), $row['opening'] ?? '');
            $sheet->setCellValue('C'.(5 + $index), $row['opening_rate'] ?? '');
            $sheet->setCellValue('D'.(5 + $index), $row['opening_value'] ?? '');
            $sheet->setCellValue('O'.(5 + $index), $row['closing_rate'] ?? '');
            $sheet->setCellValue('P'.(5 + $index), $row['closing_value'] ?? '');
            $sheet->setCellValue('I'.(5 + $index), $row['rate'] ?? '');
            $sheet->setCellValue('J'.(5 + $index), $row['value'] ?? '');
            $sheet->setCellValue('K'.(5 + $index), $row['consumption'] ?? '');
            $sheet->setCellValue('L'.(5 + $index), $row['gross_profit'] ?? '');
            $sheet->setCellValue('M'.(5 + $index), $row['percent'] ?? '');
            $sheet->getStyle('M'.(5 + $index))->getNumberFormat()->setFormatCode('0.00" %"');
        }

        $path = tempnam(sys_get_temp_dir(), 'sale-import').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'sale.xlsx', null, null, true);
    }

    public function test_a_product_with_no_stock_starts_from_the_opening_balance_with_rate_and_value(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);
        $row = [
            'name' => 'RICE BASMATI 40 KG', 'opening' => '20.00 Bag', 'opening_rate' => '130.31', 'opening_value' => '2606.24',
            'outward' => '1.00 Bag', 'rate' => '135.00', 'value' => '135.00',
            'closing' => '19.00 Bag', 'closing_rate' => '130.31', 'closing_value' => '2475.93',
        ];
        $send = fn (bool $commit) => $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('8-Dec-26', [$row]), 'branch_id' => $this->jeddah->id, 'commit' => $commit,
        ])->assertOk();

        $send(false)->assertJsonPath('stock.summary.new_products', 1)->assertJsonPath('stock.summary.opening_value', 2606.24);
        $send(true);
        // Uploading the same file again changes nothing.
        $send(true)->assertJsonPath('stock.summary.new_products', 0);

        $this->assertSame(
            [['RECEIPT', 20.0], ['ADJUSTMENT', -1.0]],
            StockLedgerEntry::query()->orderBy('id')->get()->map(fn ($entry) => [$entry->type, (float) $entry->qty_delta])->all()
        );
        $this->getJson('/api/v1/stock-products')
            ->assertJsonPath('data.0.total_qty', 19)
            ->assertJsonPath('data.0.rate', 130.31)
            ->assertJsonPath('data.0.value', 2475.93)
            ->assertJsonPath('meta.total_value', 2475.93);
        $this->assertDatabaseHas('sales', ['qty' => 1, 'value' => 135]);
    }

    public function test_stock_that_the_next_file_leaves_out_or_blank_becomes_zero(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);
        $other = Product::create([...$this->rice->only(['category_id', 'unit']), 'sku' => '100002', 'part_no' => '100002', 'name' => 'COCONUT MILK']);
        $stock = fn (string $name) => [
            'name' => $name, 'opening' => '1.00 Bag', 'closing' => '1.00 Bag', 'closing_rate' => '57.03', 'closing_value' => '57.03',
        ];
        $send = fn (string $date, array $rows) => $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile($date, $rows), 'branch_id' => $this->jeddah->id, 'commit' => true,
        ])->assertOk();
        $send('8-Dec-26', [$stock($this->rice->name), $stock($other->name)]);

        // The rice shows blank and the coconut milk is not listed at all.
        $send('9-Dec-26', [['name' => $this->rice->name, 'opening' => '1.00 Bag', 'outward' => '1.00 Bag']])
            ->assertJsonPath('stock.summary.zeroed', 1)
            ->assertJsonPath('stock.summary.unmatched', 0);

        $this->getJson('/api/v1/stock-products')
            ->assertJsonPath('data.0.total_qty', 0)
            ->assertJsonPath('data.1.total_qty', 0)
            ->assertJsonPath('meta.total_value', 0);
    }

    public function test_preview_reads_outwards_quantity_and_skips_items_with_no_sale(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag', 'rate' => '65.00', 'value' => '416.00'],
            ['name' => 'SOMETHING ELSE', 'outward' => ''],
            ['name' => 'UNKNOWN ITEM', 'outward' => '2.00 Bag'],
        ]);

        $response = $this->postJson('/api/v1/sales/import', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ]);

        $response->assertOk();
        $response->assertJsonPath('summary.sale_date', '2026-11-26');
        // The no-sale row is excluded entirely — only 2 rows considered.
        $response->assertJsonPath('summary.total_rows', 2);
        $response->assertJsonPath('summary.matched', 1);
        $response->assertJsonPath('summary.unmatched', 1);
        $response->assertJsonPath('summary.committed', false);

        $rows = $response->json('rows');
        $this->assertTrue($rows[0]['valid']);
        $this->assertEquals(6.4, $rows[0]['qty']);
        $this->assertEquals(65, $rows[0]['rate']);
        $this->assertEquals(416, $rows[0]['value']);
        $this->assertFalse($rows[1]['valid']);
        $this->assertSame('No matching product found.', $rows[1]['reason']);

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_imports', 0);
    }

    public function test_a_value_only_row_with_no_outwards_quantity_is_still_imported(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        // Tally sometimes reports a value/profit adjustment for an item with
        // no Outwards quantity that day (e.g. a rate correction on a return).
        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'outward' => '', 'value' => '-1440.00', 'gross_profit' => '-1440.00'],
        ]);

        $response = $this->postJson('/api/v1/sales/import', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ]);

        $response->assertOk();
        $response->assertJsonPath('summary.total_rows', 1);
        $response->assertJsonPath('summary.matched', 1);

        $rows = $response->json('rows');
        $this->assertTrue($rows[0]['valid']);
        $this->assertEquals(0, $rows[0]['qty']);
        $this->assertEquals(-1440, $rows[0]['value']);
        $this->assertEquals(-1440, $rows[0]['gross_profit']);
        $this->assertStringContainsString('No Outwards quantity', $rows[0]['warnings'][0]);
    }

    public function test_consumption_of_a_sales_return_is_read_as_negative(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'outward' => '-2.00 Bag', 'value' => '-210.00', 'consumption' => '152.75', 'gross_profit' => '-57.25'],
        ]);

        $response = $this->postJson('/api/v1/sales/import', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ]);

        $response->assertOk();
        $this->assertEquals(-152.75, $response->json('rows.0.consumption'));
    }

    public function test_one_upload_records_the_sales_and_syncs_the_stock_to_the_closing_balance(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $rows = [['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag', 'closing' => '93.600 Bag']];

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', $rows),
            'branch_id' => $this->jeddah->id,
        ])->assertOk()->assertJsonPath('stock.summary.matched', 1);

        $this->assertDatabaseCount('stock_batches', 0);

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', $rows),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->assertDatabaseHas('stock_batches', ['product_id' => $this->rice->id, 'qty_remaining' => 93.6]);
        $this->assertDatabaseCount('stock_summary_imports', 1);
        $this->assertNotNull(SaleImport::query()->first()->warehouse_id);
    }

    public function test_next_days_opening_balance_is_reconciled_with_our_stock(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $upload = fn (string $date, string $opening, string $closing, bool $commit) => $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile($date, [
                ['name' => 'RICE BASMATI 40 KG', 'outward' => '1.000 Bag', 'opening' => $opening, 'closing' => $closing],
            ]),
            'branch_id' => $this->jeddah->id,
            'commit' => $commit,
        ])->assertOk();

        // Nothing to compare the very first upload with.
        $upload('26-Nov-26', '101.000 Bag', '100.000 Bag', true)
            ->assertJsonPath('stock.reconciliation.previous_date', null);

        $upload('27-Nov-26', '100.000 Bag', '99.000 Bag', false)
            ->assertJsonPath('stock.reconciliation.previous_date', '2026-11-26')
            ->assertJsonPath('stock.reconciliation.matched', 1)
            ->assertJsonCount(0, 'stock.reconciliation.differences');

        $upload('27-Nov-26', '95.000 Bag', '94.000 Bag', true)
            ->assertJsonPath('stock.reconciliation.differences.0.type', 'mismatch')
            ->assertJsonPath('stock.reconciliation.differences.0.difference', -5);

        // Uploading the same day again still compares against the 26th, not
        // against the stock that upload has since changed.
        $upload('27-Nov-26', '95.000 Bag', '94.000 Bag', false)
            ->assertJsonPath('stock.reconciliation.differences.0.system_qty', 100);
    }

    public function test_stock_we_hold_for_a_product_missing_from_the_file_is_reported(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '100.000 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('27-Nov-26', [['name' => 'SOMETHING ELSE', 'closing' => '5.000 Bag']]),
            'branch_id' => $this->jeddah->id,
        ])->assertOk()
            ->assertJsonPath('stock.reconciliation.differences.0.type', 'missing_from_file')
            ->assertJsonPath('stock.reconciliation.differences.0.system_qty', 100);
    }

    public function test_commit_records_the_days_sales(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag', 'rate' => '65.00', 'value' => '416.00'],
        ]);

        $response = $this->postJson('/api/v1/sales/import', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('sale_imports', [
            'branch_id' => $this->jeddah->id,
            'sale_date' => '2026-11-26',
            'matched_rows' => 1,
        ]);
        $this->assertDatabaseHas('sales', [
            'product_id' => $this->rice->id,
            'sale_date' => '2026-11-26',
            'qty' => 6.4,
            'rate' => 65,
            'value' => 416,
        ]);
    }

    public function test_reimporting_the_same_date_replaces_that_days_rows(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', [
                ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag', 'rate' => '65.00', 'value' => '416.00'],
            ]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', [
                ['name' => 'RICE BASMATI 40 KG', 'outward' => '8.000 Bag', 'rate' => '65.00', 'value' => '520.00'],
            ]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->assertDatabaseCount('sale_imports', 1);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('sales', ['qty' => 8]);
    }

    public function test_rejects_a_file_that_doesnt_match_the_tally_export_format(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['Name', 'Qty'], null, 'A1');
        $sheet->fromArray(['RICE BASMATI 40 KG', '10'], null, 'A2');
        $path = tempnam(sys_get_temp_dir(), 'bad-format').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $file = new UploadedFile($path, 'wrong.xlsx', null, null, true);

        $response = $this->postJson('/api/v1/sales/import', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('expected Tally export format', $response->json('message'));
    }

    public function test_index_lists_imports_with_aggregated_totals(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', [
                ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag', 'rate' => '65.00', 'value' => '416.00', 'consumption' => '384.00', 'gross_profit' => '32.00', 'percent' => '7.69'],
            ]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $response = $this->getJson('/api/v1/sales');

        $response->assertOk();
        $response->assertJsonPath('data.0.sale_date', '2026-11-26');
        $response->assertJsonPath('data.0.total_value', 416);
        $response->assertJsonPath('data.0.total_consumption', 384);
        $response->assertJsonPath('data.0.total_gross_profit', 32);
    }

    public function test_index_filters_imports_by_date_range(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        foreach (['24-Nov-26', '26-Nov-26'] as $date) {
            $this->postJson('/api/v1/sales/import', [
                'file' => $this->buildFile($date, [
                    ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag'],
                ]),
                'branch_id' => $this->jeddah->id,
                'commit' => true,
            ])->assertOk();
        }

        $this->getJson('/api/v1/sales?filter[from]=2026-11-25&filter[to]=2026-11-26')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sale_date', '2026-11-26');

        $this->getJson('/api/v1/sales?filter[to]=2026-11-24')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sale_date', '2026-11-24');
    }

    public function test_show_returns_the_days_line_items(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/sales/import', [
            'file' => $this->buildFile('26-Nov-26', [
                ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag', 'rate' => '65.00', 'value' => '416.00', 'consumption' => '384.00', 'gross_profit' => '32.00', 'percent' => '7.69'],
            ]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $saleImportId = SaleImport::query()->first()->id;

        $response = $this->getJson("/api/v1/sales/{$saleImportId}");

        $response->assertOk();
        $response->assertJsonPath('sale_date', '2026-11-26');
        $response->assertJsonPath('items.0.product.name', 'RICE BASMATI 40 KG');
        $response->assertJsonPath('items.0.qty', '6.400');
        $response->assertJsonPath('items.0.consumption', '384.000');
        $response->assertJsonPath('items.0.gross_profit', '32.00');
        $response->assertJsonPath('items.0.gross_profit_percent', '7.69');
    }

    public function test_user_without_inventory_receive_permission_cannot_import(): void
    {
        $role = Role::findOrCreate('Viewer Only', 'web');
        $role->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));
        $user = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
        Sanctum::actingAs($user);

        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'outward' => '6.400 Bag'],
        ]);

        $this->postJson('/api/v1/sales/import', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ])->assertForbidden();
    }
}
