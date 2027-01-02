<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\ApprovalWorkflow;
use App\Modules\Access\Models\BranchRolePermission;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Supplier;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PurchaseOrderNotificationTest extends TestCase
{
    use RefreshDatabase;

    private ApprovalWorkflow $workflow;

    private Branch $jeddah;

    private Branch $riyadh;

    private User $officer;

    private User $manager;

    private User $superAdmin;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        $this->workflow = ApprovalWorkflow::create(['module' => 'purchase_orders', 'name' => 'Standard Approval', 'is_active' => true]);
        $this->workflow->steps()->create(['step_order' => 1, 'is_final' => true]);

        $this->officer = $this->makeUser('Procurement/Import Officer', $this->jeddah);
        $this->manager = $this->makeUser('Branch Manager', $this->jeddah);
        $this->superAdmin = $this->makeUser('Super Admin', null);

        $this->order = PurchaseOrder::create([
            'po_number' => 'PO-1', 'company_id' => $company->id, 'branch_id' => $this->jeddah->id,
            'supplier_id' => Supplier::create(['code' => 'SUP-1', 'name' => 'Al Noor'])->id, 'order_date' => '2026-09-01',
            'currency_id' => Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$'])->id,
            'exchange_rate_to_sar' => 3.75, 'pi_amount' => 1000, 'total_sar_amount' => 3750, 'payment_type' => 'CREDIT',
            'status' => 'DRAFT', 'created_by' => $this->officer->id,
        ]);
    }

    private function makeUser(string $role, ?Branch $branch): User
    {
        $user = User::factory()->create(['branch_id' => $branch?->id]);
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => $branch ? 'branch' : 'global', 'scope_id' => $branch?->id]);

        return $user;
    }

    private function act(User $user, string $action, array $data = []): void
    {
        Sanctum::actingAs($user);
        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/{$action}", $data)->assertOk();
    }

    public function test_everyone_who_may_approve_the_order_is_told_when_it_is_sent(): void
    {
        $elsewhere = $this->makeUser('Branch Manager', $this->riyadh);
        $accountant = $this->makeUser('Accountant', $this->jeddah);
        $inactive = $this->makeUser('Branch Manager', $this->jeddah);
        $inactive->update(['is_active' => false]);

        $this->act($this->officer, 'submit');

        foreach ([$this->manager, $this->superAdmin] as $approver) {
            $data = $approver->notifications()->sole()->data;
            $this->assertSame("{$this->officer->name} sent a purchase order for approval", $data['title']);
            $this->assertSame('PO-1, Al Noor, SAR 3,750.00', $data['message']);
            $this->assertSame("/purchase-orders/{$this->order->id}", $data['url']);
        }
        foreach ([$this->officer, $elsewhere, $accountant, $inactive] as $other) {
            $this->assertSame(0, $other->notifications()->count());
        }
    }

    public function test_it_follows_the_permissions_set_for_the_branch(): void
    {
        BranchRolePermission::create([
            'branch_id' => $this->jeddah->id, 'role_id' => Role::findByName('Branch Manager', 'web')->id, 'permissions' => ['purchase-orders.view'],
        ]);
        $accountant = $this->makeUser('Accountant', $this->jeddah);
        Role::findByName('Accountant', 'web')->givePermissionTo('purchase-orders.approve');

        $this->act($this->officer, 'submit');

        $this->assertSame(0, $this->manager->notifications()->count());
        $this->assertSame(1, $accountant->notifications()->count());
    }

    public function test_the_requester_is_told_of_an_approval_and_the_other_approvers_are_done(): void
    {
        $colleague = $this->makeUser('Branch Manager', $this->jeddah);
        $this->act($this->officer, 'submit');
        $this->act($this->manager, 'approve', ['comment' => 'Go ahead']);

        $notification = $this->officer->notifications()->sole();
        $this->assertSame('purchase-order.approved', $notification->type);
        $this->assertSame('Your purchase order was approved', $notification->data['title']);
        $this->assertSame("PO-1, Al Noor, SAR 3,750.00. Approved by {$this->manager->name}. Go ahead", $notification->data['message']);
        $this->assertSame(0, $colleague->unreadNotifications()->count());
    }

    public function test_super_admins_hear_of_every_decision_someone_else_takes(): void
    {
        $this->act($this->officer, 'submit');
        $this->act($this->manager, 'reject', ['comment' => 'Too much']);

        // In place of the request, which is settled.
        $notification = $this->superAdmin->unreadNotifications()->sole();
        $this->assertSame('purchase-order.rejected', $notification->type);
        $this->assertSame("{$this->manager->name} rejected a purchase order", $notification->data['title']);
        $this->assertSame("PO-1, Al Noor, SAR 3,750.00. Sent by {$this->officer->name}. Too much", $notification->data['message']);
    }

    public function test_a_super_admin_who_sent_the_order_hears_of_the_decision_once(): void
    {
        $this->act($this->superAdmin, 'submit');
        $this->act($this->manager, 'approve');

        $this->assertSame('Your purchase order was approved', $this->superAdmin->notifications()->sole()->data['title']);
    }

    public function test_the_requester_is_told_of_a_rejection_with_the_reason(): void
    {
        $this->act($this->officer, 'submit');
        $this->act($this->superAdmin, 'reject', ['comment' => 'Price too high']);

        $notification = $this->officer->notifications()->sole();
        $this->assertSame('purchase-order.rejected', $notification->type);
        $this->assertStringEndsWith("Rejected by {$this->superAdmin->name}. Price too high", $notification->data['message']);
        $this->assertSame(0, $this->superAdmin->unreadNotifications()->count());
    }

    public function test_the_one_who_sent_it_hears_back_even_when_someone_else_created_it(): void
    {
        $sender = $this->makeUser('Procurement/Import Officer', $this->jeddah);

        $this->act($sender, 'submit');
        $this->act($this->manager, 'approve');

        $this->assertSame(1, $sender->notifications()->count());
        $this->assertSame(0, $this->officer->notifications()->count());
    }

    public function test_the_requester_only_hears_of_the_final_approval(): void
    {
        $this->workflow->steps()->update(['is_final' => false]);
        $this->workflow->steps()->create(['step_order' => 2, 'is_final' => true]);

        $this->act($this->officer, 'submit');
        $this->act($this->manager, 'approve');
        $this->assertSame(0, $this->officer->notifications()->count());
        $this->assertSame(2, $this->superAdmin->notifications()->count());

        $this->act($this->superAdmin, 'approve');
        $this->assertSame('purchase-order.approved', $this->officer->notifications()->sole()->type);
    }

    public function test_a_waiting_order_is_edited_only_with_the_permission_and_only_while_it_waits(): void
    {
        $url = "/api/v1/purchase-orders/{$this->order->id}";
        $this->act($this->officer, 'submit');
        $this->putJson($url, ['notes' => 'No permission'])->assertForbidden();

        $this->officer->givePermissionTo('purchase-orders.edit-pending');
        Sanctum::actingAs($this->officer->fresh());
        $this->putJson($url, ['notes' => 'Allowed'])->assertOk()
            ->assertJsonPath('data.status', 'PENDING_APPROVAL')->assertJsonPath('data.notes', 'Allowed');

        // Approvers hear of the change, in place of what they were told before.
        $this->assertSame('purchase-order.changed', $this->manager->unreadNotifications()->sole()->type);

        $this->act($this->manager, 'approve');
        Sanctum::actingAs($this->officer->fresh());
        $this->putJson($url, ['notes' => 'Too late'])->assertForbidden();

        // After approval there is a permission of its own, until completion.
        $this->officer->givePermissionTo('purchase-orders.edit-approved');
        Sanctum::actingAs($this->officer->fresh());
        $this->putJson($url, ['notes' => 'After approval'])->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.notes', 'After approval');

        $this->order->update(['status' => 'COMPLETED']);
        $this->putJson($url, ['notes' => 'Completed'])->assertForbidden();
    }
}
