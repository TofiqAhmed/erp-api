<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\ApprovalWorkflow;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PurchaseOrderLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Supplier $supplier;

    private Product $product;

    private UnitOfMeasure $uom;

    private Currency $aed;

    private User $officer;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $this->aed = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED']);
        $this->uom = UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag']);
        $category = ProductCategory::create(['code' => 'LENTILS', 'name' => 'Lentils']);
        $this->product = Product::create(['category_id' => $category->id, 'sku' => 'LENT-TEST', 'name' => 'Test Dal', 'default_uom_id' => $this->uom->id]);
        $this->supplier = Supplier::create(['code' => 'SUP-TEST', 'name' => 'Test Supplier']);

        $workflow = ApprovalWorkflow::create(['module' => 'purchase_orders', 'name' => 'Standard Approval', 'is_active' => true]);
        $workflow->steps()->create(['step_order' => 1, 'is_final' => true]);

        $createRole = Role::findOrCreate('Procurement Officer', 'web');
        $createRole->givePermissionTo(Permission::findOrCreate('purchase-orders.create', 'web'));
        $createRole->givePermissionTo(Permission::findOrCreate('purchase-orders.view', 'web'));

        $approveRole = Role::findOrCreate('Branch Manager', 'web');
        $approveRole->givePermissionTo(Permission::findOrCreate('purchase-orders.approve', 'web'));
        $approveRole->givePermissionTo(Permission::findOrCreate('purchase-orders.view', 'web'));

        $this->officer = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->officer->assignRole($createRole);
        OrgScopeAssignment::create(['user_id' => $this->officer->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        $this->manager = User::factory()->create(['branch_id' => $this->jeddah->id]);
        $this->manager->assignRole($approveRole);
        OrgScopeAssignment::create(['user_id' => $this->manager->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);
    }

    private function poPayload(): array
    {
        return [
            'branch_id' => $this->jeddah->id,
            'supplier_id' => $this->supplier->id,
            'order_date' => '2026-11-19',
            'currency_id' => $this->aed->id,
            'exchange_rate_to_sar' => 1.02,
            'war_surcharge_amount' => 100,
            'payment_type' => 'CREDIT',
            'items' => [
                [
                    'product_id' => $this->product->id,
                    'qty' => 1700,
                    'uom_id' => $this->uom->id,
                    'price_per_unit' => 44,
                    'price_basis' => 'PER_BAG',
                ],
            ],
        ];
    }

    public function test_officer_can_list_purchase_orders(): void
    {
        Sanctum::actingAs($this->officer);

        $this->postJson('/api/v1/purchase-orders', $this->poPayload())->assertCreated();

        $this->getJson('/api/v1/purchase-orders')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_officer_can_list_purchase_orders_filtered_by_status(): void
    {
        Sanctum::actingAs($this->officer);

        $this->postJson('/api/v1/purchase-orders', $this->poPayload())->assertCreated();

        $this->getJson('/api/v1/purchase-orders?filter[status]=APPROVED')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_procurement_officer_can_create_a_draft_purchase_order_with_computed_totals(): void
    {
        Sanctum::actingAs($this->officer);

        $response = $this->postJson('/api/v1/purchase-orders', $this->poPayload());

        $response->assertCreated()
            ->assertJsonPath('data.status', 'DRAFT')
            ->assertJsonPath('data.pi_amount', '74800.00')
            ->assertJsonPath('data.total_sar_amount', '76398.00');

        $this->assertStringStartsWith('PO-JED-2026-', $response->json('data.po_number'));
        $this->assertDatabaseCount('purchase_order_items', 1);
    }

    public function test_document_numbers_increment_sequentially_per_branch(): void
    {
        Sanctum::actingAs($this->officer);

        $first = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.po_number');
        $second = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.po_number');

        $this->assertSame('PO-JED-2026-0001', $first);
        $this->assertSame('PO-JED-2026-0002', $second);
    }

    public function test_full_submit_and_approve_lifecycle(): void
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');

        $submitResponse = $this->postJson("/api/v1/purchase-orders/{$poId}/submit");
        $submitResponse->assertOk()->assertJsonPath('data.status', 'PENDING_APPROVAL');

        Sanctum::actingAs($this->manager);
        $approveResponse = $this->postJson("/api/v1/purchase-orders/{$poId}/approve", ['comment' => 'Looks good']);

        $approveResponse->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.approved_by.id', $this->manager->id);
    }

    public function test_full_submit_and_reject_lifecycle(): void
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$poId}/submit");

        Sanctum::actingAs($this->manager);
        $rejectResponse = $this->postJson("/api/v1/purchase-orders/{$poId}/reject", ['comment' => 'Price too high']);

        $rejectResponse->assertOk()->assertJsonPath('data.status', 'REJECTED');
    }

    public function test_creator_without_approve_permission_cannot_approve_their_own_po(): void
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$poId}/submit");

        $this->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertForbidden();
    }

    public function test_cannot_approve_a_po_that_is_still_draft(): void
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/purchase-orders/{$poId}/approve")->assertForbidden();
    }

    public function test_cannot_edit_a_po_once_it_is_no_longer_draft(): void
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$poId}/submit");

        $this->putJson("/api/v1/purchase-orders/{$poId}", ['notes' => 'trying to sneak an edit in'])
            ->assertForbidden();
    }
}
