<?php

namespace Tests\Feature\Hr;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $otherBranchHr;

    private User $worker;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15');
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $elsewhere = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);

        $this->hr = $this->makeHr('global', null);
        $this->otherBranchHr = $this->makeHr('branch', $elsewhere->id);
        $this->worker = User::factory()->create();
        $this->employee = Employee::create([
            'branch_id' => $branch->id, 'user_id' => $this->worker->id, 'employee_code' => 'E-1', 'name' => 'Ali',
            'job_title' => 'Chef', 'is_saudi' => false, 'joining_date' => '2025-01-01', 'status' => 'active',
        ]);
    }

    private function makeHr(string $scope, ?int $scopeId): User
    {
        $user = User::factory()->create();
        $user->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => $scope, 'scope_id' => $scopeId]);

        return $user;
    }

    private function ask(): int
    {
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/v1/hr/my-leave', ['type' => 'annual', 'start_date' => '2026-07-01', 'end_date' => '2026-07-05'])->assertCreated();

        return (int) Leave::query()->max('id');
    }

    /**
     * @return list<string>
     */
    private function types(User $user): array
    {
        return $user->notifications()->pluck('type')->sort()->values()->all();
    }

    public function test_approvers_of_the_branch_hear_what_the_employee_does(): void
    {
        $id = $this->ask();
        $this->postJson("/api/v1/hr/my-leave/{$id}", ['type' => 'annual', 'start_date' => '2026-07-02', 'end_date' => '2026-07-05'])->assertOk();
        $this->postJson("/api/v1/hr/my-leave/{$id}/withdraw")->assertOk();

        $this->assertSame(['leave.changed', 'leave.requested', 'leave.withdrawn'], $this->types($this->hr));
        $this->assertSame([], $this->types($this->otherBranchHr));
        $this->assertSame([], $this->types($this->worker));
    }

    public function test_the_employee_hears_what_is_done_to_their_leave(): void
    {
        $id = $this->ask();

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/leaves/{$id}/approve", ['ticket_type' => 'full'])->assertOk();
        $this->postJson("/api/v1/hr/leaves/{$id}/cancel")->assertOk();
        $this->putJson("/api/v1/hr/employees/{$this->employee->id}/leave-balance", ['balance' => 5, 'as_of' => '2026-06-01'])->assertOk();

        $this->assertSame(['leave.approved', 'leave.balance', 'leave.cancelled'], $this->types($this->worker));
        $approved = $this->worker->notifications()->where('type', 'leave.approved')->sole();
        $this->assertSame("/hr/my-leave?leave={$id}", $approved->data['url']);
        $this->assertSame('Annual leave, 01/07/2026 to 05/07/2026 (5 days). Full air ticket.', $approved->data['message']);
    }

    public function test_ticket_details_are_kept_only_with_a_ticket(): void
    {
        $details = ['ticket_issued_date' => '2026-06-20', 'ticket_destination' => 'Karachi', 'ticket_amount' => '1500', 'ticket_note' => 'Return'];
        $id = $this->ask();

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/leaves/{$id}/approve", ['ticket_type' => 'partial', ...$details])->assertOk();
        $this->getJson("/api/v1/hr/leaves/{$id}")->assertOk()
            ->assertJsonPath('data.leave.ticket_destination', 'Karachi')
            ->assertJsonPath('data.leave.ticket_issued_date', '2026-06-20')
            ->assertJsonPath('data.leave.ticket_amount', 1500);

        $this->postJson("/api/v1/hr/employees/{$this->employee->id}/leaves", ['start_date' => '2026-08-01', 'end_date' => '2026-08-02', 'ticket_type' => 'none', ...$details])->assertCreated();
        $this->assertNull(Leave::query()->latest('id')->value('ticket_destination'));
    }

    public function test_a_person_reads_only_their_own_notifications(): void
    {
        $this->ask();

        Sanctum::actingAs($this->hr);
        $notification = $this->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.title', 'Ali sent a leave request')
            ->json('data.0.id');

        Sanctum::actingAs($this->worker);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/notifications/{$notification}/read")->assertNotFound();

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/notifications/{$notification}/read")->assertNoContent();
        $this->getJson('/api/v1/notifications')->assertJsonPath('unread_count', 0)->assertJsonPath('data.0.is_read', true);
    }
}
