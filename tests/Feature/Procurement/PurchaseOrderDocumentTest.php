<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\PurchaseOrderDocument;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PurchaseOrderDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;

    private PurchaseOrder $order;

    private PurchaseOrder $otherOrder;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');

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

        [$this->order, $this->otherOrder] = array_map(fn (string $number) => PurchaseOrder::create([
            'po_number' => $number, 'company_id' => $company->id, 'branch_id' => $branch->id, 'supplier_id' => $supplier->id,
            'order_date' => '2026-09-01', 'currency_id' => $currency->id, 'exchange_rate_to_sar' => 3.75, 'pi_amount' => 1000,
            'total_sar_amount' => 3750, 'payment_type' => 'CREDIT', 'status' => 'APPROVED', 'created_by' => $this->officer->id,
        ]), ['PO-1', 'PO-2']);
    }

    private function upload(): string
    {
        Sanctum::actingAs($this->officer);

        $id = $this->post("/api/v1/purchase-orders/{$this->order->id}/documents", [
            'category' => 'PROFORMA',
            'file' => UploadedFile::fake()->createWithContent('proforma.pdf', "%PDF-1.4\nproforma"),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonMissingPath('data.url')->json('data.id');

        return "/api/v1/purchase-orders/{$this->order->id}/documents/{$id}";
    }

    public function test_an_uploaded_document_can_be_opened_through_the_api(): void
    {
        $url = $this->upload();
        $this->assertSame([], Storage::disk('public')->allFiles());

        $response = $this->get($url)->assertOk()->assertDownload('proforma.pdf');

        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame("%PDF-1.4\nproforma", $response->streamedContent());
    }

    public function test_a_document_is_only_opened_under_its_own_order(): void
    {
        $url = $this->upload();

        $this->getJson(str_replace("purchase-orders/{$this->order->id}/", "purchase-orders/{$this->otherOrder->id}/", $url))->assertNotFound();
    }

    public function test_someone_without_access_to_orders_cannot_open_it(): void
    {
        $url = $this->upload();

        // Someone outside the branch does not even find the order.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($url)->assertNotFound();

        // A colleague in the branch still needs the permission.
        $colleague = User::factory()->create(['branch_id' => $this->order->branch_id]);
        OrgScopeAssignment::create(['user_id' => $colleague->id, 'scope_type' => 'branch', 'scope_id' => $this->order->branch_id]);
        Sanctum::actingAs($colleague);
        $this->getJson($url)->assertForbidden();
    }

    public function test_a_file_missing_from_the_disk_is_not_found(): void
    {
        $url = $this->upload();
        Storage::disk('local')->delete(PurchaseOrderDocument::query()->sole()->path);

        $this->getJson($url)->assertNotFound();
    }
}
