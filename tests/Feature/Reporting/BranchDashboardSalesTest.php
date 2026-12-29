<?php

namespace Tests\Feature\Reporting;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class BranchDashboardSalesTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->travelTo('2026-11-30');
    }

    private function actingAsManagerOf(Company $company): void
    {
        $this->actingAsUserOf($company, 'inventory.view', 'reports.sales');
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $company->country_id, 'name' => 'Main', 'code' => 'B'.$company->id, 'type' => 'branch']);
        Auth::user()->update(['branch_id' => $branch->id]);
    }

    public function test_daily_sales_are_tallys_invoices_less_returns(): void
    {
        $this->send([
            $this->bill('s-1', 'E CREDIT INVOICE', '2026-11-02', 'Corner Shop', '1000.00', self::RICE),
            $this->bill('s-2', 'E CASH INVOICE', '2026-11-02', 'Bakala', '500.00', self::RICE),
            $this->bill('s-3', 'E CASH SALES RETURN', '2026-11-02', 'Bakala', '200.00', self::RICE),
            $this->bill('s-4', 'E CASH INVOICE', '2026-11-05', 'Bakala', '70.00', self::RICE),
        ]);
        $this->actingAsManagerOf($this->ksa);

        $this->assertEquals([
            ['date' => '2026-11-02', 'value' => 1300],
            ['date' => '2026-11-05', 'value' => 70],
        ], $this->getJson('/api/v1/dashboard/branch')->assertOk()->json('daily_sales'));

        // Another company's users see none of it.
        $this->actingAsManagerOf($this->uae);
        $this->getJson('/api/v1/dashboard/branch')->assertOk()->assertJsonPath('daily_sales', []);
    }

    public function test_only_the_last_fourteen_days_with_a_bill_are_shown(): void
    {
        $this->send(array_map(
            fn (int $day): array => $this->bill("d-{$day}", 'E CASH INVOICE', sprintf('2026-11-%02d', $day), 'Bakala', '10.00', self::RICE),
            range(1, 16),
        ));
        $this->actingAsManagerOf($this->ksa);

        $days = $this->getJson('/api/v1/dashboard/branch')->assertOk()->assertJsonCount(14, 'daily_sales')->json('daily_sales.*.date');
        $this->assertSame(['2026-11-03', '2026-11-16'], [$days[0], $days[13]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bill(string $guid, string $type, string $date, string $customer, string $amount, string $item): array
    {
        $isReturn = $type === 'E CASH SALES RETURN';

        return [
            ...$this->voucher($guid, $type, $date, $amount, [[$item, '1.00 Bag', $isReturn, $amount]], [
                'details' => ['partyname' => $customer],
                'ledger_entries' => [['ledger_name' => $customer, 'amount_raw' => $isReturn ? $amount : "-$amount"]],
            ]),
            'party_ledger' => $customer,
        ];
    }
}
