<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PurchaseOrderSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $currency = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED']);
        $uom = UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag']);
        $category = ProductCategory::create(['code' => 'LENTILS', 'name' => 'Lentils']);
        $product = Product::create(['category_id' => $category->id, 'sku' => 'LENT', 'name' => 'Dal', 'default_uom_id' => $uom->id]);

        $user = User::factory()->create(['branch_id' => $branch->id]);
        $user->givePermissionTo(Permission::findOrCreate('purchase-orders.view', 'web'));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $branch->id]);
        Sanctum::actingAs($user);

        // PO-D leaves blank what can be left blank, and has no container.
        // A container listing its contents counts them; an older one, its total.
        $rows = [
            // supplier, ref, import no., date, incoterm, payment, days, shipping, total, status, declared, itemised
            'PO-A' => ['Beta', 'R3', 'I1', '2026-12-02', 'FOB', 'CREDIT', 30, 45, 900, 'PENDING_APPROVAL', 500, true],
            'PO-B' => ['Alpha', 'R1', 'I2', '2026-12-01', 'CIF', 'CREDIT', 120, 60, 1000, 'COMPLETED', 1200, false],
            'PO-C' => ['Delta', 'R2', 'I3', '2026-12-04', 'CNF', 'CASH', null, 15, 80, 'DRAFT', 90, true],
            'PO-D' => ['Gamma', null, '', '2026-12-03', null, 'CREDIT', null, null, 100, 'APPROVED', null, false],
        ];

        foreach ($rows as $number => [$supplierName, $ref, $import, $date, $incoterm, $payment, $days, $shipping, $total, $status, $declared, $itemised]) {
            $supplier = Supplier::create(['code' => $supplierName, 'name' => $supplierName]);
            $order = PurchaseOrder::create([
                'po_number' => $number, 'order_ref' => $ref, 'tally_import_number' => $import,
                'company_id' => $company->id, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id,
                'order_date' => $date, 'currency_id' => $currency->id, 'exchange_rate_to_sar' => 1,
                'pi_amount' => $total, 'total_sar_amount' => $total, 'payment_type' => $payment,
                'payment_days' => $days, 'incoterm' => $incoterm, 'shipping_days' => $shipping,
                'status' => $status, 'created_by' => $user->id,
            ]);

            if ($declared === null) {
                continue;
            }

            $item = $order->items()->create([
                'product_id' => $product->id, 'qty' => $declared, 'uom_id' => $uom->id, 'currency_id' => $currency->id,
                'price_per_unit' => 1, 'price_basis' => 'PER_BAG', 'line_amount' => $declared,
            ]);
            $shipment = Shipment::create([
                'bl_number' => "BL-{$number}", 'supplier_id' => $supplier->id, 'company_id' => $company->id,
                'branch_id' => $branch->id, 'created_by' => $user->id,
            ]);
            $shipment->items()->create(['purchase_order_item_id' => $item->id, 'product_id' => $product->id, 'qty' => $declared]);
            // The itemised container also carries goods of no order, not counted.
            $container = $shipment->containers()->create(['container_number' => "C-{$number}", 'qty_declared' => $itemised ? 5000 : $declared]);
            if ($itemised) {
                $container->items()->create(['purchase_order_item_id' => $item->id, 'product_id' => $product->id, 'qty' => $declared]);
                $container->items()->create(['product_id' => $product->id, 'qty' => 5000 - $declared]);
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function columns(): array
    {
        return [
            'supplier' => ['supplier', 'BACD', 'DCAB'],
            'order ref, blank last' => ['order_ref', 'BCAD', 'ACBD'],
            'import number, blank last' => ['tally_import_number', 'ABCD', 'CBAD'],
            'order date' => ['order_date', 'BADC', 'CDAB'],
            'incoterm, blank last' => ['incoterm', 'BCAD', 'ACBD'],
            'payment, then its days' => ['payment', 'CABD', 'BADC'],
            'shipping days, blank last' => ['shipping_days', 'CABD', 'BACD'],
            'total' => ['total_sar_amount', 'CDAB', 'BADC'],
            'declared quantity, none last' => ['container_quantities', 'CABD', 'BACD'],
            'status, by progress' => ['status', 'CADB', 'BDAC'],
        ];
    }

    #[DataProvider('columns')]
    public function test_the_list_sorts_by_each_column(string $column, string $ascending, string $descending): void
    {
        $this->assertSame($ascending, $this->listed($column));
        $this->assertSame($descending, $this->listed("-{$column}"));
    }

    public function test_equal_orders_keep_one_place_across_pages(): void
    {
        PurchaseOrder::query()->update(['incoterm' => 'CIF', 'created_at' => now()]);

        foreach (['incoterm', '-created_at'] as $sort) {
            $pages = array_map(fn (int $page) => $this->listed($sort, "&per_page=1&page={$page}"), [1, 2, 3, 4]);

            $this->assertSame('DCBA', implode('', $pages));
        }
    }

    public function test_an_unknown_column_is_refused(): void
    {
        $this->getJson('/api/v1/purchase-orders?sort=notes')->assertStatus(400);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function filters(): array
    {
        return [
            'PO number' => ['search=po-b', 'B'],
            'order ref' => ['search=r2', 'C'],
            'supplier' => ['search=alph', 'B'],
            'import number' => ['search=i1', 'A'],
            'order date' => ['search=2026-12-03', 'D'],
            'order date, day first' => ['search=3/12/2026', 'D'],
            'every word counts' => ['search=beta 2026-12-02', 'A'],
            'words of different orders' => ['search=beta r2', ''],
            'no wildcards' => ['search=%25', ''],
            'dates, both included' => ['from=2026-12-02&filter[to]=2026-12-03', 'AD'],
            'payment' => ['payment_type=CASH', 'C'],
            'incoterms' => ['incoterm=FOB,CIF', 'AB'],
            'import number missing' => ['import_number=MISSING', 'D'],
            'import number added' => ['import_number=ADDED', 'ABC'],
            'import number added or not' => ['import_number=ADDED,MISSING', 'ABCD'],
        ];
    }

    #[DataProvider('filters')]
    public function test_the_list_can_be_narrowed(string $filter, string $expected): void
    {
        [$name, $value] = explode('=', $filter, 2);

        $this->assertSame($expected, $this->listed('tally_import_number', "&filter[{$name}]={$value}"));
    }

    public function test_it_narrows_to_suppliers_and_lists_those_with_orders(): void
    {
        Supplier::create(['code' => 'Z', 'name' => 'Without orders']);
        $suppliers = $this->getJson('/api/v1/purchase-orders')->assertOk()->json('suppliers');

        $this->assertSame(['Alpha', 'Beta', 'Delta', 'Gamma'], array_column($suppliers, 'name'));
        $this->assertSame('BC', $this->listed('supplier', "&filter[supplier_id]={$suppliers[0]['id']},{$suppliers[2]['id']}"));
    }

    public function test_a_date_that_is_none_is_refused(): void
    {
        $this->getJson('/api/v1/purchase-orders?filter[from]=soon')->assertUnprocessable();
    }

    private function listed(string $sort, string $query = ''): string
    {
        return collect($this->getJson("/api/v1/purchase-orders?sort={$sort}{$query}")->assertOk()->json('data'))
            ->map(fn (array $order) => substr($order['po_number'], -1))
            ->implode('');
    }
}
