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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
            ->assertJsonPath('data.total_sar_amount', '76296.00');

        $this->assertStringStartsWith('PO-JED-'.date('Y').'-', $response->json('data.po_number'));
        $this->assertDatabaseCount('purchase_order_items', 1);
    }

    public function test_pi_amount_multiplies_the_price_rate_by_order_qty_not_item_count(): void
    {
        Sanctum::actingAs($this->officer);

        $payload = $this->poPayload();
        $payload['items'][0] = [...$payload['items'][0], 'qty' => 1000, 'order_qty' => 25, 'price_per_unit' => 100, 'price_basis' => 'PER_MT'];

        $this->postJson('/api/v1/purchase-orders', $payload)
            ->assertCreated()
            ->assertJsonPath('data.pi_amount', '2500.00')
            ->assertJsonPath('data.total_sar_amount', '2550.00')
            ->assertJsonPath('data.items.0.line_amount', '2500.00');
    }

    public function test_documents_are_uploaded_into_a_category(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->officer);

        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');

        foreach (['PROFORMA', 'BAYAN', 'SHIPMENT', 'LAB_REPORT', 'OTHER'] as $category) {
            $this->postJson("/api/v1/purchase-orders/{$poId}/documents", [
                'category' => $category,
                'file' => UploadedFile::fake()->create("{$category}.pdf", 10, 'application/pdf'),
            ])->assertCreated()->assertJsonPath('data.category', $category);
        }

        $this->assertDatabaseCount('purchase_order_documents', 5);
        $this->assertDatabaseHas('purchase_order_documents', ['purchase_order_id' => $poId, 'category' => 'LAB_REPORT']);
    }

    public function test_document_upload_requires_a_valid_category(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->officer);

        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');
        $file = UploadedFile::fake()->create('a.pdf', 10, 'application/pdf');

        $this->postJson("/api/v1/purchase-orders/{$poId}/documents", ['file' => $file])
            ->assertUnprocessable()->assertJsonValidationErrors('category');

        $this->postJson("/api/v1/purchase-orders/{$poId}/documents", ['category' => 'BOGUS', 'file' => $file])
            ->assertUnprocessable()->assertJsonValidationErrors('category');
    }

    public function test_document_numbers_increment_sequentially_per_branch(): void
    {
        Sanctum::actingAs($this->officer);

        $first = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.po_number');
        $second = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.po_number');

        $this->assertSame('PO-JED-'.date('Y').'-0001', $first);
        $this->assertSame('PO-JED-'.date('Y').'-0002', $second);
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

    private function approvedPurchaseOrderId(): int
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');
        $this->postJson("/api/v1/purchase-orders/{$poId}/submit");

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/purchase-orders/{$poId}/approve");

        Sanctum::actingAs($this->officer);

        return $poId;
    }

    public function test_payments_build_a_history_and_track_paid_balance_and_status(): void
    {
        $poId = $this->approvedPurchaseOrderId();

        // PI amount is 74,800.00: an advance, then an ETA-based partial, then the rest.
        $this->postJson("/api/v1/purchase-orders/{$poId}/payments", [
            'amount' => 20000, 'payment_date' => '2026-11-20', 'reason_type' => 'ADVANCE', 'reason' => 'Advance payment',
        ])->assertCreated()->assertJsonPath('data.reason', 'Advance payment');

        $this->getJson("/api/v1/purchase-orders/{$poId}")
            ->assertJsonPath('data.payment_status', 'PARTIAL')
            ->assertJsonPath('data.paid_amount', '20000.00')
            ->assertJsonPath('data.balance_amount', '54800.00');

        $this->postJson("/api/v1/purchase-orders/{$poId}/payments", [
            'amount' => 54800, 'payment_date' => '2026-12-01', 'reason_type' => 'OTHER', 'reason' => 'Cleared after ETA',
        ])->assertCreated();

        $this->getJson("/api/v1/purchase-orders/{$poId}")
            ->assertJsonPath('data.payment_status', 'PAID')
            ->assertJsonPath('data.balance_amount', '0.00')
            ->assertJsonCount(2, 'data.payments');
    }

    public function test_a_payment_cannot_exceed_the_outstanding_balance(): void
    {
        $poId = $this->approvedPurchaseOrderId();

        $this->postJson("/api/v1/purchase-orders/{$poId}/payments", [
            'amount' => 80000, 'payment_date' => '2026-11-20', 'reason_type' => 'PARTIAL', 'reason' => 'Too much',
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');
    }

    public function test_payments_are_only_allowed_once_the_order_is_approved(): void
    {
        Sanctum::actingAs($this->officer);
        $poId = $this->postJson('/api/v1/purchase-orders', $this->poPayload())->json('data.id');

        $this->postJson("/api/v1/purchase-orders/{$poId}/payments", [
            'amount' => 100, 'payment_date' => '2026-11-20', 'reason_type' => 'ADVANCE', 'reason' => 'Advance payment',
        ])->assertForbidden();
    }

    public function test_a_payment_can_be_removed(): void
    {
        $poId = $this->approvedPurchaseOrderId();

        $paymentId = $this->postJson("/api/v1/purchase-orders/{$poId}/payments", [
            'amount' => 100, 'payment_date' => '2026-11-20', 'reason_type' => 'ADVANCE', 'reason' => 'Advance payment',
        ])->json('data.id');

        $this->deleteJson("/api/v1/purchase-orders/{$poId}/payments/{$paymentId}")->assertNoContent();
        $this->assertDatabaseCount('purchase_order_payments', 0);
    }

    public function test_payments_are_locked_once_the_order_is_fully_paid(): void
    {
        $poId = $this->approvedPurchaseOrderId();

        $paymentId = $this->postJson("/api/v1/purchase-orders/{$poId}/payments", [
            'amount' => 74800, 'payment_date' => '2026-11-20', 'reason_type' => 'BALANCE', 'reason' => 'Final / balance payment',
        ])->json('data.id');

        $this->deleteJson("/api/v1/purchase-orders/{$poId}/payments/{$paymentId}")
            ->assertUnprocessable();

        $this->assertDatabaseCount('purchase_order_payments', 1);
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
