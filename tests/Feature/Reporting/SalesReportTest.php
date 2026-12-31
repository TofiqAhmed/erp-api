<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallySale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SalesReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/sales?from=2026-03-10&to=2026-03-11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();

        $this->send([
            // The two days before, for the comparison.
            $this->voucher('inv-p', 'E CASH INVOICE', '2026-03-08', '57.50', [[self::RICE, '5.00 Bag', false, '50.00']]),
            $this->voucher('inv-a', 'E CASH INVOICE', '2026-03-10', '115.00', [[self::RICE, '10.00 Bag', false]]),
            $this->voucher('inv-b', 'E CREDIT INVOICE', '2026-03-11', '230.00', [[self::RICE, '5.00 Bag', false], [self::SAGO, '20.00 Bag', false]]),
            $this->voucher('ret-a', 'E CASH SALES RETURN', '2026-03-11', '23.00', [[self::RICE, '2.00 Bag', true, '20.00']]),
            $this->voucher('pur-a', 'Credit Purchase', '2026-03-11', '500.00', [[self::RICE, '40.00 Bag', true]]),
        ]);
    }

    public function test_it_totals_tally_bills_and_compares_with_the_period_before(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.sales', 'sales.view');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('period.previous_from', '2026-03-08')
            ->assertJsonPath('summary.sales', 345)
            ->assertJsonPath('summary.returns', 23)
            ->assertJsonPath('summary.net_sales', 322)
            ->assertJsonPath('summary.vat', 15, 'two invoices less one return, 15 each')
            ->assertJsonPath('summary.net_before_vat', 307)
            ->assertJsonPath('summary.invoices', 2)
            ->assertJsonPath('summary.return_vouchers', 1)
            ->assertJsonPath('summary.avg_invoice', 172.5)
            ->assertJsonPath('summary.selling_days', 2)
            ->assertJsonPath('summary.previous.net_sales', 57.5)
            ->assertJsonPath('summary.sales_change_pct', 460)
            ->assertJsonCount(2, 'daily')
            ->assertJsonPath('daily.1.net', 207)
            ->assertJsonCount(3, 'voucher_types')
            ->assertJsonPath('customers.0.party', 'Nabeel Traders')
            ->assertJsonPath('customers.0.net', 322);
    }

    public function test_products_and_categories_come_from_the_bill_lines_before_vat(): void
    {
        $this->actingAsUserOf(null, 'reports.sales', 'sales.view');

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(2, 'products')
            ->assertJsonPath('products.0.product.part_no', '101003')
            ->assertJsonPath('products.0.qty', 15)
            ->assertJsonPath('products.0.sales', 200)
            ->assertJsonPath('products.0.returned_qty', 2)
            ->assertJsonPath('products.0.returns', 20)
            ->assertJsonPath('products.0.net', 180)
            ->assertJsonPath('products.0.days_sold', 2)
            ->assertJsonPath('products.1.net', 100)
            ->assertJsonPath('summary.products_returned', 1)
            ->assertJsonPath('categories.0.category.name', 'Rice')
            ->assertJsonPath('categories.0.net', 280);

        $this->assertArrayNotHasKey('gross_profit', $response->json('summary'), 'Tally bills carry no cost');

        $this->getJson(self::URL.'&filter=returns')->assertJsonCount(1, 'products')->assertJsonPath('products.0.product.part_no', '101003');
        $this->getJson(self::URL.'&summary_only=1')->assertJsonCount(0, 'products')->assertJsonPath('summary.net_sales', 322);
    }

    public function test_voucher_type_customer_and_salesman_choose_the_bills_every_figure_is_made_from(): void
    {
        $this->master('ledger_group', 'Sundry Debtors', 'Current Assets');
        $this->master('ledger_group', 'Noman Customers', 'Sundry Debtors');
        $this->master('ledger', 'Noman Recovery', 'Cash Recovery');
        $this->master('ledger', 'Bagala One', 'Noman Customers');
        TallySale::query()->where('voucher_number', 'INV-B')->firstOrFail()->update(['party' => 'Bagala One', 'party_ledger' => 'Bagala One']);
        $this->actingAsUserOf(null, 'reports.sales', 'sales.view');

        foreach (['voucher_type[]=E CREDIT INVOICE', 'customer[]=Bagala One', 'salesman[]=Noman'] as $filter) {
            $this->getJson(self::URL.'&'.$filter)->assertOk()
                ->assertJsonPath('summary.net_sales', 230)
                ->assertJsonPath('summary.invoices', 1)
                ->assertJsonPath('summary.previous.net_sales', 0)
                ->assertJsonCount(1, 'daily')
                ->assertJsonCount(1, 'customers')
                ->assertJsonCount(2, 'products')
                ->assertJsonPath('summary.products_returned', 0)
                ->assertJsonPath('categories.0.net', 200)
                ->assertJsonPath('options.salesmen', ['Noman'])
                ->assertJsonPath('options.customers', ['Bagala One', 'Nabeel Traders'])
                ->assertJsonCount(3, 'options.voucher_types');
        }

        $this->getJson(self::URL.'&salesman[]=Noman&customer[]=Nabeel Traders')->assertOk()
            ->assertJsonPath('summary.net_sales', 0)
            ->assertJsonCount(0, 'products');
    }

    public function test_each_customer_names_its_salesman(): void
    {
        $this->master('ledger_group', 'Sundry Debtors', 'Current Assets');
        $this->master('ledger_group', 'Noman Customers', 'Sundry Debtors');
        $this->master('ledger', 'Noman Recovery', 'Cash Recovery');
        $this->master('ledger', 'Bagala One', 'Noman Customers');
        $bill = TallySale::query()->where('voucher_number', 'INV-B')->firstOrFail();
        $this->actingAsUserOf(null, 'reports.sales', 'sales.view');

        // On the customer's account, then paid in cash.
        foreach (['Bagala One', 'Cash'] as $ledger) {
            $bill->update(['party' => 'Bagala One', 'party_ledger' => $ledger]);
            $salesmen = array_column($this->getJson(self::URL)->assertOk()->json('customers'), 'salesmen', 'party');
            $this->assertEquals(['Bagala One' => ['Noman'], 'Nabeel Traders' => []], $salesmen);
        }
    }

    public function test_details_list_the_bills_customers_and_products_behind_a_figure(): void
    {
        $this->actingAsUserOf(null, 'reports.sales');
        $url = '/api/v1/reports/sales/details?from=2026-03-10&to=2026-03-11';
        $report = $this->getJson(self::URL)->json();

        $bills = $this->getJson("$url&view=bills")->assertOk()
            ->assertJsonPath('totals.net', 322)
            ->assertJsonPath('before_vat', false)
            ->assertJsonPath('rows_total', 3)
            ->assertJsonPath('rows.2.number', 'INV-A');
        $this->getJson("$url&view=bills&sort=amount&direction=asc")->assertJsonPath('rows.0.amount', -23)->assertJsonPath('rows.2.amount', 230);
        $this->getJson("$url&view=bills&kind=return")->assertJsonCount(1, 'rows')->assertJsonPath('totals.net', -23);
        $this->getJson("$url&view=customers&voucher_type[]=E CASH INVOICE")->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.net', 115);

        // A search finds bills by number or customer, and the totals follow it.
        $this->getJson("$url&view=bills&search=inv-a")->assertJsonCount(1, 'rows')->assertJsonPath('rows_total', 1)->assertJsonPath('rows.0.number', 'INV-A');
        $this->getJson("$url&view=bills&search=".urlencode('%'))->assertJsonCount(0, 'rows');

        // A product and a category count their own lines, before VAT, as the report does.
        $rice = $report['products'][0];
        $this->getJson("$url&view=bills&product=".urlencode($rice['stock_item']))->assertOk()
            ->assertJsonPath('totals.net', $rice['net'])
            ->assertJsonPath('before_vat', true)
            ->assertJsonCount(3, 'rows')
            ->assertJsonPath('rows.2.qty', 10);
        $this->getJson("$url&view=products&category=".$report['categories'][0]['category']['id'])->assertOk()
            ->assertJsonPath('totals.net', 280)
            ->assertJsonCount(2, 'rows');
        $this->getJson("$url&view=products&category=0")->assertJsonCount(0, 'rows')->assertJsonPath('totals.net', 0);

        $credit = collect($bills->json('rows'))->firstWhere('number', 'INV-B');
        $this->getJson("$url&view=products&voucher=".$credit['id'])->assertJsonCount(2, 'rows')->assertJsonPath('totals.net', 230);
    }

    public function test_details_need_the_report_permission_and_the_company(): void
    {
        $url = '/api/v1/reports/sales/details?from=2026-03-10&to=2026-03-11&view=bills';

        $this->actingAsUserOf(null, 'sales.view');
        $this->getJson($url)->assertForbidden();

        $this->actingAsUserOf($this->uae, 'reports.sales');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'rows')->assertJsonPath('totals.net', 0);
    }

    public function test_users_of_another_company_see_an_empty_report(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.sales', 'sales.view');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('period', null)
            ->assertJsonPath('summary.net_sales', 0)
            ->assertJsonCount(0, 'products');
    }

    public function test_it_needs_the_report_permission(): void
    {
        $this->actingAsUserOf(null, 'sales.view');

        $this->getJson(self::URL)->assertForbidden();
    }
}
