<?php

namespace Tests\Feature\Reporting;

use App\Modules\Hr\Models\Employee;
use App\Modules\Organization\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

/**
 * Each report opens with its own permission alone, and with no other.
 */
class ReportPermissionsTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const REPORTS = [
        'orders' => ['reports.orders', 'reports/orders'],
        'sales' => ['reports.sales', 'reports/sales'],
        'recovery' => ['reports.recovery', 'reports/recovery'],
        'outstanding' => ['reports.recovery', 'reports/recovery/outstanding?from=2026-03-01&to=2026-03-31'],
        'inventory' => ['reports.inventory', 'reports/inventory'],
        'inventory details' => ['reports.inventory', 'reports/inventory/details?from=2026-03-01&to=2026-03-31'],
        'supplier details' => ['reports.suppliers', 'reports/suppliers/1'],
        'employee documents' => ['reports.employee-documents', 'reports/employee-documents'],
        'payments' => ['reports.payments', 'reports/payments'],
        'bills payable' => ['reports.bills-payable', 'reports/bills-payable'],
        'suppliers' => ['reports.suppliers', 'reports/suppliers'],
        'stock count' => ['reports.stock-count', 'reports/stock-count'],
        'tally sync' => ['reports.tally-sync', 'reports/tally-sync'],
        'tally sync vouchers' => ['reports.tally-sync', 'tally-sync-admin/vouchers'],
        'tally sync masters' => ['reports.tally-sync', 'tally-sync-admin/masters?entity=ledger'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function reports(): array
    {
        return self::REPORTS;
    }

    #[DataProvider('reports')]
    public function test_a_report_opens_with_its_own_permission_alone(string $permission, string $url): void
    {
        $this->actingAsUserOf($this->ksa, $permission);

        $this->getJson('/api/v1/'.$url)->assertOk();
    }

    public function test_the_employee_documents_report_sends_no_other_hr_details(): void
    {
        $branch = Branch::create(['company_id' => $this->ksa->id, 'country_id' => $this->ksa->country_id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        Employee::create([
            'branch_id' => $branch->id, 'employee_code' => 'E-1', 'name' => 'Ali', 'is_saudi' => false, 'joining_date' => '2020-01-01',
            'iqama_number' => '2000000001', 'iqama_expiry_date' => '2026-05-01', 'iban' => 'SA0000', 'phone' => '0500000000',
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.employee-documents');

        $this->getJson('/api/v1/reports/employee-documents')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.iqama_number', '2000000001')
            ->assertJsonPath('data.0.branch.name', 'Jeddah')
            ->assertJsonMissingPath('data.0.iban')
            ->assertJsonMissingPath('data.0.phone');
        $this->getJson('/api/v1/hr/employees')->assertForbidden();

        $this->actingAsUserOf($this->uae, 'reports.employee-documents');
        $this->getJson('/api/v1/reports/employee-documents')->assertOk()->assertJsonCount(0, 'data');
    }

    #[DataProvider('reports')]
    public function test_every_other_report_permission_does_not_open_it(string $permission, string $url): void
    {
        $others = array_diff(array_unique(array_column(self::REPORTS, 0)), [$permission]);
        $this->actingAsUserOf($this->ksa, 'reports.view', 'inventory.view', 'sales.view', 'employees.view', ...$others);

        $this->getJson('/api/v1/'.$url)->assertForbidden();
    }
}
