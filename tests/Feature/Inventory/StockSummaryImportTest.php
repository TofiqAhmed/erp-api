<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\StockReceipt;
use App\Modules\Inventory\Models\Warehouse;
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

class StockSummaryImportTest extends TestCase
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
            $sheet->setCellValue('N'.(5 + $index), $row['closing']);
        }

        $path = tempnam(sys_get_temp_dir(), 'stock-summary').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'stock-summary.xlsx', null, null, true);
    }

    public function test_preview_matches_products_without_persisting_anything(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'closing' => '100.00 Bag'],
            ['name' => 'UNKNOWN ITEM', 'closing' => '5.00 Bag'],
        ]);

        $response = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ]);

        $response->assertOk();
        $response->assertJsonPath('summary.as_of_date', '2026-11-26');
        $response->assertJsonPath('summary.total_rows', 2);
        $response->assertJsonPath('summary.matched', 1);
        $response->assertJsonPath('summary.unmatched', 1);
        $response->assertJsonPath('summary.committed', false);

        $rows = $response->json('rows');
        $this->assertTrue($rows[0]['valid']);
        $this->assertEquals(0, $rows[0]['previous_qty']);
        $this->assertEquals(100, $rows[0]['tally_qty']);
        $this->assertEquals(100, $rows[0]['delta']);
        $this->assertFalse($rows[1]['valid']);
        $this->assertSame('No matching product found.', $rows[1]['reason']);

        $this->assertDatabaseCount('warehouses', 0);
        $this->assertDatabaseCount('stock_batches', 0);
        $this->assertDatabaseCount('stock_summary_imports', 0);
    }

    public function test_commit_creates_a_warehouse_batch_and_receipt_entry_on_first_import(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $file = $this->buildFile('26-Nov-26', [
            ['name' => 'RICE BASMATI 40 KG', 'closing' => '100.00 Bag'],
        ]);

        $response = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('warehouses', ['branch_id' => $this->jeddah->id, 'name' => 'Jeddah Warehouse']);
        $this->assertDatabaseHas('stock_batches', [
            'product_id' => $this->rice->id,
            'batch_number' => 'TALLY-SYNC',
            'qty_remaining' => 100,
            'status' => 'AVAILABLE',
        ]);
        $this->assertDatabaseHas('stock_ledger_entries', ['type' => 'RECEIPT', 'qty_delta' => 100, 'balance_after' => 100]);
        $this->assertDatabaseHas('stock_summary_imports', [
            'branch_id' => $this->jeddah->id,
            'as_of_date' => '2026-11-26',
            'matched_rows' => 1,
        ]);
    }

    public function test_a_later_date_records_an_adjustment_entry_with_the_correct_delta(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '100.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $response = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('27-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '92.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('stock_batches', ['product_id' => $this->rice->id, 'qty_remaining' => 92]);
        $this->assertDatabaseHas('stock_ledger_entries', ['type' => 'ADJUSTMENT', 'qty_delta' => -8, 'balance_after' => 92]);
        $this->assertDatabaseCount('stock_ledger_entries', 2);
        $this->assertDatabaseCount('stock_summary_imports', 2);
    }

    public function test_reimporting_the_same_date_replaces_its_own_adjustment_without_double_counting(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '100.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('27-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '92.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        // Corrected file for the 26th, re-uploaded after the 27th already landed.
        $response = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '110.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ]);

        $response->assertOk();
        // Still exactly one import row for the 26th (updated in place) and one for the 27th.
        $this->assertDatabaseCount('stock_summary_imports', 2);
        // Still exactly one ledger entry per import (no duplicate left behind from the correction).
        $this->assertDatabaseCount('stock_ledger_entries', 2);
        // The 27th is still the more recent date, so it stays the governing
        // balance — correcting the (now older) 26th is recorded on the
        // ledger but can't un-supersede it.
        $this->assertDatabaseHas('stock_batches', ['product_id' => $this->rice->id, 'qty_remaining' => 92]);
        $this->assertDatabaseHas('stock_ledger_entries', ['qty_delta' => 18, 'balance_after' => 110]);
    }

    public function test_preview_and_sync_account_for_an_existing_real_stock_batch(): void
    {
        $warehouse = Warehouse::create([
            'company_id' => $this->jeddah->company_id,
            'branch_id' => $this->jeddah->id,
            'name' => 'Jeddah Warehouse',
            'is_active' => true,
        ]);

        $receipt = StockReceipt::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $this->rice->id,
            'received_date' => '2026-11-01',
            'received_by' => $this->logisticsOfficer->id,
            'gross_qty' => 500,
        ]);

        $receipt->batches()->create([
            'product_id' => $this->rice->id,
            'warehouse_id' => $warehouse->id,
            'batch_number' => 'PO-BATCH-001',
            'qty_received' => 500,
            'qty_remaining' => 500,
            'status' => 'AVAILABLE',
        ]);

        Sanctum::actingAs($this->logisticsOfficer);

        $preview = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '480.00 Bag']]),
            'branch_id' => $this->jeddah->id,
        ]);

        $preview->assertOk();
        $previewRows = $preview->json('rows');
        // The real purchase-order-received batch's 500 shows up as the
        // product's current stock, not 0.
        $this->assertEquals(500, $previewRows[0]['previous_qty']);
        $this->assertEquals(-20, $previewRows[0]['delta']);

        $response = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '480.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ]);

        $response->assertOk();
        // The real batch is untouched...
        $this->assertDatabaseHas('stock_batches', ['batch_number' => 'PO-BATCH-001', 'qty_remaining' => 500]);
        // ...and the sync batch plugs the gap so the product's total matches Tally (500 - 20 = 480).
        $this->assertDatabaseHas('stock_batches', ['batch_number' => 'TALLY-SYNC', 'qty_remaining' => -20]);
    }

    public function test_a_receipt_dated_after_the_file_is_not_erased_by_it(): void
    {
        $warehouse = Warehouse::create([
            'company_id' => $this->jeddah->company_id,
            'branch_id' => $this->jeddah->id,
            'name' => 'Jeddah Warehouse',
            'is_active' => true,
        ]);

        $receipt = StockReceipt::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $this->rice->id,
            'received_date' => '2026-11-28',
            'received_by' => $this->logisticsOfficer->id,
            'gross_qty' => 1000,
        ]);

        $receipt->batches()->create([
            'product_id' => $this->rice->id,
            'warehouse_id' => $warehouse->id,
            'batch_number' => 'PO-BATCH-003',
            'qty_received' => 1000,
            'qty_remaining' => 1000,
            'status' => 'AVAILABLE',
        ]);

        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '495.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->assertDatabaseHas('stock_batches', ['batch_number' => 'TALLY-SYNC', 'qty_remaining' => 495]);

        $this->getJson('/api/v1/stock-products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.total_qty', 1495)
            ->assertJsonCount(2, 'data.0.batches');
    }

    public function test_a_negative_sync_adjustment_still_counts_in_the_product_total(): void
    {
        $warehouse = Warehouse::create([
            'company_id' => $this->jeddah->company_id,
            'branch_id' => $this->jeddah->id,
            'name' => 'Jeddah Warehouse',
            'is_active' => true,
        ]);

        $receipt = StockReceipt::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $this->rice->id,
            'received_date' => '2026-11-01',
            'received_by' => $this->logisticsOfficer->id,
            'gross_qty' => 1000,
        ]);

        $receipt->batches()->create([
            'product_id' => $this->rice->id,
            'warehouse_id' => $warehouse->id,
            'batch_number' => 'PO-BATCH-004',
            'qty_received' => 1000,
            'qty_remaining' => 1000,
            'status' => 'AVAILABLE',
        ]);

        Sanctum::actingAs($this->logisticsOfficer);

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '800.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ])->assertOk();

        $this->getJson('/api/v1/stock-products?filter[status]=AVAILABLE&filter[search]=PO-BATCH')
            ->assertOk()
            ->assertJsonPath('data.0.total_qty', 800)
            ->assertJsonCount(2, 'data.0.batches');

        $this->getJson('/api/v1/stock-products?filter[status]=DEPLETED')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_a_same_day_real_receipt_is_excluded_from_reconciliation(): void
    {
        $warehouse = Warehouse::create([
            'company_id' => $this->jeddah->company_id,
            'branch_id' => $this->jeddah->id,
            'name' => 'Jeddah Warehouse',
            'is_active' => true,
        ]);

        // A purchase order received today, in our system — Tally's own
        // entry for the same PO hasn't necessarily happened yet.
        $receipt = StockReceipt::create([
            'warehouse_id' => $warehouse->id,
            'product_id' => $this->rice->id,
            'received_date' => '2026-11-26',
            'received_by' => $this->logisticsOfficer->id,
            'gross_qty' => 50,
        ]);

        $receipt->batches()->create([
            'product_id' => $this->rice->id,
            'warehouse_id' => $warehouse->id,
            'batch_number' => 'PO-BATCH-002',
            'qty_received' => 50,
            'qty_remaining' => 50,
            'status' => 'AVAILABLE',
        ]);

        Sanctum::actingAs($this->logisticsOfficer);

        // Today's Tally closing balance (0) doesn't include today's PO yet.
        $preview = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '0.00 Bag']]),
            'branch_id' => $this->jeddah->id,
        ]);

        $preview->assertOk();
        $previewRows = $preview->json('rows');
        // Current stock still honestly shows the real receipt...
        $this->assertEquals(50, $previewRows[0]['previous_qty']);
        // ...but it's excluded from the comparison, so there's no false
        // "lost 50" delta just because Tally hasn't recorded it yet.
        $this->assertEquals(0, $previewRows[0]['delta']);
        $this->assertEquals(50, $previewRows[0]['pending_qty']);

        $response = $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '0.00 Bag']]),
            'branch_id' => $this->jeddah->id,
            'commit' => true,
        ]);

        $response->assertOk();
        // The real receipt is untouched — today's purchase is never erased.
        $this->assertDatabaseHas('stock_batches', ['batch_number' => 'PO-BATCH-002', 'qty_remaining' => 50]);
    }

    public function test_downloaded_sample_file_can_be_previewed(): void
    {
        Sanctum::actingAs($this->logisticsOfficer);

        $download = $this->get('/api/v1/stock-summary-imports/sample')
            ->assertOk()
            ->assertDownload('stock-summary-import-sample.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'sample').'.xlsx';
        file_put_contents($path, $download->streamedContent());

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => new UploadedFile($path, 'sample.xlsx', null, null, true),
            'branch_id' => $this->jeddah->id,
        ])->assertOk()->assertJsonPath('summary.total_rows', 2);
    }

    public function test_user_without_inventory_receive_permission_cannot_import(): void
    {
        $role = Role::findOrCreate('Viewer Only', 'web');
        $role->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'));
        $user = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
        Sanctum::actingAs($user);

        $file = $this->buildFile('26-Nov-26', [['name' => 'RICE BASMATI 40 KG', 'closing' => '100.00 Bag']]);

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => $file,
            'branch_id' => $this->jeddah->id,
        ])->assertForbidden();
    }
}
