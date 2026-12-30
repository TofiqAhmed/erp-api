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
use App\Modules\Procurement\Models\PurchaseOrderPaymentPlan;
use App\Modules\Procurement\Models\Supplier;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentPlanTest extends TestCase
{
    use RefreshDatabase;

    private Branch $jeddah;

    private Branch $riyadh;

    private User $planner;

    private User $superAdmin;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Carbon::setTestNow('2026-12-10 09:00:00');

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        $this->planner = $this->makeUser('Procurement/Import Officer', $this->jeddah);
        $this->planner->givePermissionTo('purchase-orders.plan-payments');
        $this->superAdmin = $this->makeUser('Super Admin', null);

        $this->order = PurchaseOrder::create([
            'po_number' => 'PO-1', 'company_id' => $company->id, 'branch_id' => $this->jeddah->id,
            'supplier_id' => Supplier::create(['code' => 'SUP-1', 'name' => 'Al Noor'])->id, 'order_date' => '2026-09-01',
            'currency_id' => Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$'])->id,
            'exchange_rate_to_sar' => 3.75, 'pi_amount' => 1000, 'total_sar_amount' => 3750, 'payment_type' => 'CREDIT',
            'status' => 'APPROVED', 'created_by' => $this->planner->id,
        ]);
    }

    private function makeUser(string $role, ?Branch $branch): User
    {
        $user = User::factory()->create(['branch_id' => $branch?->id]);
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => $branch ? 'branch' : 'global', 'scope_id' => $branch?->id]);

        return $user;
    }

    /** @return int the plan's id */
    private function plan(string $date = '2026-12-20', float $amount = 400): int
    {
        Sanctum::actingAs($this->planner);

        return $this->postJson('/api/v1/payment-plans', ['purchase_order_id' => $this->order->id, 'amount' => $amount, 'planned_date' => $date])
            ->assertCreated()->json('data.id');
    }

    /** Someone opens the app at this time (UTC). */
    private function appOpenedBy(User $user, string $at): void
    {
        Carbon::setTestNow($at);
        Cache::forget('payment-plan-reminders');
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/notifications')->assertOk();
    }

    /** @return list<string> */
    private function reminders(User $user): array
    {
        return $user->notifications()->where('type', 'like', 'payment-plan.%')->get()->pluck('type')->sort()->values()->all();
    }

    public function test_a_payment_is_planned_and_listed_with_what_is_left(): void
    {
        $this->plan();

        $row = $this->getJson('/api/v1/payment-plans')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame(['UPCOMING', '2026-12-20', 'PO-1', 'Al Noor', 'USD'], [$row['status'], $row['planned_date'], $row['order']['po_number'], $row['order']['supplier']['name'], $row['order']['currency']]);
        $this->assertEquals(1500, $row['amount_sar']);
        $this->getJson('/api/v1/payment-plans/orders')->assertJsonPath('data.0.unplanned', 600);

        $url = '/api/v1/payment-plans';
        $this->postJson($url, ['purchase_order_id' => $this->order->id, 'amount' => 601, 'planned_date' => '2026-12-21'])->assertJsonValidationErrors('amount');
        $this->postJson($url, ['purchase_order_id' => $this->order->id, 'amount' => 10, 'planned_date' => '2026-12-09'])->assertJsonValidationErrors('planned_date');
    }

    public function test_it_needs_the_permission_an_approved_order_and_the_users_own_branch(): void
    {
        $id = $this->plan();
        $data = ['purchase_order_id' => $this->order->id, 'amount' => 10, 'planned_date' => '2026-12-21'];

        Sanctum::actingAs($this->makeUser('Procurement/Import Officer', $this->jeddah));
        $this->getJson('/api/v1/payment-plans')->assertForbidden();
        $this->getJson('/api/v1/payment-plans/orders')->assertForbidden();
        $this->postJson('/api/v1/payment-plans', $data)->assertForbidden();
        $this->putJson("/api/v1/payment-plans/{$id}", $data)->assertForbidden();
        $this->deleteJson("/api/v1/payment-plans/{$id}")->assertForbidden();

        $elsewhere = $this->makeUser('Procurement/Import Officer', $this->riyadh);
        $elsewhere->givePermissionTo('purchase-orders.plan-payments');
        Sanctum::actingAs($elsewhere);
        $this->getJson('/api/v1/payment-plans')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/payment-plans', $data)->assertNotFound();
        $this->putJson("/api/v1/payment-plans/{$id}", $data)->assertNotFound();
        $this->deleteJson("/api/v1/payment-plans/{$id}")->assertNotFound();

        $this->order->update(['status' => 'PENDING_APPROVAL']);
        Sanctum::actingAs($this->planner);
        $this->postJson('/api/v1/payment-plans', $data)->assertForbidden();
    }

    public function test_the_planner_and_super_admins_are_reminded_the_day_before_and_on_the_day_once(): void
    {
        $this->plan();
        $other = $this->makeUser('Branch Manager', $this->riyadh);

        $this->appOpenedBy($other, '2026-12-18 12:00:00');
        $this->assertSame([], $this->reminders($this->superAdmin));

        // Set off by someone who cannot see the order, and by the planner alike.
        $this->appOpenedBy($other, '2026-12-19 08:00:00');
        $this->appOpenedBy($this->planner, '2026-12-19 10:00:00');
        foreach ([$this->superAdmin, $this->planner] as $user) {
            $this->assertSame(['payment-plan.tomorrow'], $this->reminders($user));
        }

        $this->appOpenedBy($this->planner, '2026-12-20 08:00:00');
        $this->appOpenedBy($other, '2026-12-20 12:00:00');
        $this->appOpenedBy($other, '2026-12-21 12:00:00');
        foreach ([$this->superAdmin, $this->planner] as $user) {
            $this->assertSame(['payment-plan.today', 'payment-plan.tomorrow'], $this->reminders($user));
        }
        $this->assertSame([], $this->reminders($other));

        $data = $this->superAdmin->notifications()->where('type', 'payment-plan.today')->sole()->data;
        $this->assertSame('Supplier payment planned for today', $data['title']);
        $this->assertSame("Al Noor, PO-1, USD 400.00, 20 Dec 2026. Planned by {$this->planner->name}.", $data['message']);
        $this->assertSame('/payment-planning?search=PO-1', $data['url']);
    }

    public function test_the_day_starts_at_midnight_in_saudi_arabia(): void
    {
        $this->plan();

        $this->appOpenedBy($this->planner, '2026-12-18 20:59:00');
        $this->assertSame([], $this->reminders($this->planner));
        $this->appOpenedBy($this->planner, '2026-12-18 21:01:00');
        $this->assertSame(['payment-plan.tomorrow'], $this->reminders($this->planner));
    }

    public function test_a_super_admin_who_plans_is_reminded_once(): void
    {
        $this->planner = $this->superAdmin;
        $this->plan();
        $this->appOpenedBy($this->superAdmin, '2026-12-20 08:00:00');

        $this->assertSame(['payment-plan.today'], $this->reminders($this->superAdmin));
    }

    public function test_a_new_day_is_reminded_of_afresh(): void
    {
        $id = $this->plan();
        $this->appOpenedBy($this->planner, '2026-12-19 08:00:00');
        $this->putJson("/api/v1/payment-plans/{$id}", ['amount' => 1000, 'planned_date' => '2026-12-25'])->assertOk()->assertJsonPath('data.amount', 1000);

        $this->appOpenedBy($this->planner, '2026-12-20 08:00:00');
        $this->assertCount(1, $this->reminders($this->planner));
        $this->appOpenedBy($this->planner, '2026-12-24 08:00:00');
        $this->assertCount(2, $this->reminders($this->planner));
    }

    public function test_the_payment_carries_out_its_plan_and_stops_the_reminders(): void
    {
        $id = $this->plan();
        $payment = ['amount' => 400, 'payment_date' => '2026-12-12', 'reason_type' => 'PARTIAL', 'reason' => 'Partial payment', 'payment_plan_id' => $id];
        $url = "/api/v1/purchase-orders/{$this->order->id}/payments";
        $paymentId = $this->postJson($url, $payment)->assertCreated()->json('data.id');

        $this->getJson('/api/v1/payment-plans')->assertJsonPath('data.0.status', 'PAID')->assertJsonPath('data.0.paid_on', '2026-12-12');
        $this->postJson($url, $payment)->assertJsonValidationErrors('payment_plan_id');
        $this->putJson("/api/v1/payment-plans/{$id}", ['amount' => 1, 'planned_date' => '2026-12-25'])->assertUnprocessable();
        $this->deleteJson("/api/v1/payment-plans/{$id}")->assertUnprocessable();
        $this->appOpenedBy($this->planner, '2026-12-19 08:00:00');
        $this->assertSame([], $this->reminders($this->planner));

        // Removing the payment opens the plan again.
        $this->deleteJson("{$url}/{$paymentId}")->assertNoContent();
        $this->getJson('/api/v1/payment-plans')->assertJsonPath('data.0.status', 'TOMORROW');
        $this->deleteJson("/api/v1/payment-plans/{$id}")->assertNoContent();
        $this->assertSame(0, PurchaseOrderPaymentPlan::query()->count());
    }

    public function test_an_order_paid_in_full_another_way_closes_its_plans(): void
    {
        $this->plan();
        $this->order->payments()->create(['amount' => 1000, 'payment_date' => '2026-12-12', 'reason_type' => 'BALANCE', 'reason' => 'Paid', 'created_by' => $this->planner->id]);

        $this->getJson('/api/v1/payment-plans')->assertJsonPath('data.0.status', 'CLOSED');
        $this->appOpenedBy($this->planner, '2026-12-19 08:00:00');
        $this->assertSame([], $this->reminders($this->planner));
    }
}
