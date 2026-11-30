<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderItem;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PurchaseOrderChargeRevisionTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;

    private PurchaseOrder $order;

    private PurchaseOrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $this->officer = User::factory()->create(['branch_id' => $branch->id]);
        $this->officer->givePermissionTo(
            Permission::findOrCreate('purchase-orders.create', 'web'),
            Permission::findOrCreate('purchase-orders.view', 'web'),
        );
        OrgScopeAssignment::create(['user_id' => $this->officer->id, 'scope_type' => 'branch', 'scope_id' => $branch->id]);

        $supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'Supplier']);
        $currency = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $uom = UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag']);
        $product = Product::create(['category_id' => $category->id, 'sku' => 'R-1', 'name' => 'Basmati']);

        $this->order = PurchaseOrder::create([
            'po_number' => 'PO-1', 'company_id' => $company->id, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-09-01', 'currency_id' => $currency->id, 'exchange_rate_to_sar' => 3.75, 'pi_amount' => 1000,
            'total_sar_amount' => 3750, 'payment_type' => 'CREDIT', 'status' => 'COMPLETED', 'created_by' => $this->officer->id,
        ]);

        $this->item = $this->order->items()->create([
            'product_id' => $product->id, 'qty' => 100, 'order_qty' => 100, 'uom_id' => $uom->id, 'price_per_unit' => 10,
            'price_basis' => 'PER_BAG', 'currency_id' => $currency->id, 'line_amount' => 1000,
            'freight_amount' => 5, 'additional_cost' => 2, 'direct_cost' => 44.5, 'markup_percent' => 20, 'selling_price' => 53.4,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(float $freight, float $additional, string $reason = 'Final forwarder invoice'): array
    {
        return ['reason' => $reason, 'items' => [['id' => $this->item->id, 'freight_amount' => $freight, 'additional_cost' => $additional]]];
    }

    public function test_charges_of_a_completed_order_can_be_revised_and_every_change_is_kept(): void
    {
        Sanctum::actingAs($this->officer);
        $url = "/api/v1/purchase-orders/{$this->order->id}/charge-revisions";

        $this->postJson($url, $this->payload(8, 3))->assertOk();
        $response = $this->postJson($url, $this->payload(6, 3, 'Credit note'))->assertOk();

        $item = $this->item->fresh();
        $this->assertEquals(6, $item->freight_amount);
        $this->assertEquals(3, $item->additional_cost);
        // 44.5 + (6 + 3) - (5 + 2) = 46.5, then 20% markup on top.
        $this->assertEquals(46.5, $item->direct_cost);
        $this->assertEquals(55.8, $item->selling_price);
        $this->assertEquals(3750, $this->order->fresh()->total_sar_amount);

        $response->assertJsonCount(2, 'data.charge_revisions')
            ->assertJsonPath('data.charge_revisions.0.reason', 'Credit note')
            ->assertJsonPath('data.charge_revisions.0.revised_by.name', $this->officer->name)
            ->assertJsonPath('data.charge_revisions.0.changes.0.freight_amount.old', 8)
            ->assertJsonPath('data.charge_revisions.0.changes.0.freight_amount.new', 6)
            ->assertJsonPath('data.charge_revisions.1.changes.0.freight_amount.old', 5);
    }

    public function test_a_new_markup_reprices_the_line_and_is_kept_in_the_history(): void
    {
        Sanctum::actingAs($this->officer);

        $payload = $this->payload(5, 2, 'New margin');
        $payload['items'][0]['markup_percent'] = 30;

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/charge-revisions", $payload)
            ->assertOk()
            ->assertJsonPath('data.charge_revisions.0.changes.0.markup_percent.old', 20)
            ->assertJsonPath('data.charge_revisions.0.changes.0.markup_percent.new', 30);

        // Same charges, so direct cost stays 44.5 and is marked up by 30%.
        $this->assertEquals(44.5, $this->item->fresh()->direct_cost);
        $this->assertEquals(57.85, $this->item->fresh()->selling_price);
    }

    public function test_each_product_of_an_order_keeps_its_own_charges(): void
    {
        $second = $this->item->replicate();
        $second->product_id = Product::create(['category_id' => ProductCategory::first()->id, 'sku' => 'R-2', 'name' => 'Sella'])->id;
        $second->fill(['freight_amount' => 1, 'additional_cost' => 1, 'direct_cost' => 20, 'markup_percent' => 10, 'selling_price' => 22])->save();
        $third = $second->replicate();
        $third->save();

        Sanctum::actingAs($this->officer);

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/charge-revisions", [
            'reason' => 'Final invoices',
            'items' => [
                ['id' => $this->item->id, 'freight_amount' => 9, 'additional_cost' => 2],
                ['id' => $second->id, 'freight_amount' => 1, 'additional_cost' => 4],
                ['id' => $third->id, 'freight_amount' => 1, 'additional_cost' => 1],
            ],
        ])->assertOk()
            // The untouched third product is left out of the history.
            ->assertJsonCount(2, 'data.charge_revisions.0.changes');

        $this->assertEquals([9, 2, 48.5], [$this->item->fresh()->freight_amount, $this->item->fresh()->additional_cost, $this->item->fresh()->direct_cost]);
        $this->assertEquals([1, 4, 23], [$second->fresh()->freight_amount, $second->fresh()->additional_cost, $second->fresh()->direct_cost]);
        $this->assertEquals(25.3, $second->fresh()->selling_price);
        $this->assertEquals(20, $third->fresh()->direct_cost);
    }

    public function test_a_reason_and_a_real_change_are_required(): void
    {
        Sanctum::actingAs($this->officer);
        $url = "/api/v1/purchase-orders/{$this->order->id}/charge-revisions";

        $this->postJson($url, $this->payload(8, 3, ''))->assertJsonValidationErrors('reason');
        $this->postJson($url, $this->payload(5, 2))->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('purchase_order_charge_revisions', 0);
    }

    public function test_a_draft_order_is_edited_normally_instead(): void
    {
        $this->order->update(['status' => 'DRAFT']);
        Sanctum::actingAs($this->officer);

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/charge-revisions", $this->payload(8, 3))
            ->assertForbidden();
    }
}
