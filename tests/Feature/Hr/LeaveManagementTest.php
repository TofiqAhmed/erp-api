<?php

namespace Tests\Feature\Hr;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Access\Services\ActiveCompanyContext;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveManagementTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $hr;

    private User $worker;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15');
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $this->hr = User::factory()->create();
        $this->hr->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $this->hr->id, 'scope_type' => 'global', 'scope_id' => null]);

        $this->worker = User::factory()->create();
        $this->employee = $this->makeEmployee(['user_id' => $this->worker->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeEmployee(array $overrides = []): Employee
    {
        return Employee::create([
            'branch_id' => $this->branch->id, 'employee_code' => 'E-1', 'name' => 'Ali', 'job_title' => 'Chef',
            'is_saudi' => false, 'joining_date' => '2025-01-01', 'status' => 'active',
            ...$overrides,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function balance(): array
    {
        Sanctum::actingAs($this->worker);

        return $this->getJson('/api/v1/hr/my-leave')->assertOk()->json('data.balance');
    }

    private function ask(string $from, string $to, string $type = 'annual'): int
    {
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/v1/hr/my-leave', ['type' => $type, 'start_date' => $from, 'end_date' => $to])->assertCreated();

        return (int) Leave::query()->max('id');
    }

    public function test_a_request_is_held_until_approved_and_then_comes_off_the_balance(): void
    {
        $id = $this->ask('2026-07-01', '2026-07-10');
        $this->assertSame([21, 10, 11], array_values(array_intersect_key($this->balance(), array_flip(['balance', 'pending', 'available']))));

        // Nobody decides on their own leave.
        $this->worker->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $this->worker->id, 'scope_type' => 'global', 'scope_id' => null]);
        $this->postJson("/api/v1/hr/leaves/{$id}/approve")->assertForbidden();

        Sanctum::actingAs($this->hr);
        $this->getJson('/api/v1/hr/leaves')->assertJsonPath('data.0.status', 'pending')->assertJsonPath('data.0.paid_days', 10);
        $this->postJson("/api/v1/hr/leaves/{$id}/approve")->assertOk();
        $this->postJson("/api/v1/hr/leaves/{$id}/approve")->assertJsonValidationErrors(['status']);
        $this->assertSame(11, $this->balance()['balance']);

        // Back three days early.
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/leaves/{$id}/shorten", ['end_date' => '2026-07-07'])->assertOk();
        $this->assertSame(14, $this->balance()['balance']);

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/leaves/{$id}/cancel")->assertOk();
        $this->assertSame(21, $this->balance()['balance']);
    }

    public function test_days_beyond_the_paid_balance_put_it_in_minus(): void
    {
        $this->ask('2026-07-01', '2026-07-25');

        $this->assertDatabaseHas('hr_leaves', ['days' => 25, 'paid_days' => 25, 'unpaid_days' => 0]);
        $this->assertSame(-4, $this->balance()['available']);
    }

    public function test_the_paid_days_follow_the_designation_and_then_the_person(): void
    {
        Sanctum::actingAs($this->hr);
        $this->postJson('/api/v1/hr/leave-policies', ['scope' => 'job_title', 'value' => 'chef', 'paid_days' => 15])->assertCreated();
        $balance = $this->balance();
        $this->assertSame([15, 15, 15], [$balance['balance'], $balance['paid_per_year'], $balance['unpaid_per_year']]);

        Sanctum::actingAs($this->hr);
        $this->postJson('/api/v1/hr/leave-policies', ['scope' => 'employee', 'value' => (string) $this->employee->id, 'paid_days' => 30])->assertCreated();
        $this->assertSame(30, $this->balance()['balance']);
    }

    public function test_leftover_days_can_be_entered_and_carry_over_can_be_capped(): void
    {
        Sanctum::actingAs($this->hr);
        $this->putJson("/api/v1/hr/employees/{$this->employee->id}/leave-balance", ['balance' => 12, 'as_of' => '2026-06-01'])->assertOk();
        $this->assertSame(12, $this->balance()['balance']);

        // The next year's days are added on the joining anniversary.
        $this->travelTo('2027-01-02');
        $this->assertSame(33, $this->balance()['balance']);

        Sanctum::actingAs($this->hr);
        $this->putJson('/api/v1/hr/settings', [
            'leave_days' => 21, 'senior_leave_days' => 30, 'senior_after_years' => 5, 'ticket_every_years' => 1, 'max_carry_forward' => 5,
        ])->assertOk();
        $this->assertSame(26, $this->balance()['balance']);
    }

    public function test_someone_with_global_access_can_save_the_rules_while_viewing_one_company(): void
    {
        $this->app->make(ActiveCompanyContext::class)->set($this->branch->company_id, [$this->branch->id]);
        Sanctum::actingAs($this->hr);

        $this->putJson('/api/v1/hr/settings', [
            'leave_days' => 21, 'senior_leave_days' => 30, 'senior_after_years' => 5, 'ticket_every_years' => 1, 'leave_allotment' => 'as_earned',
        ])->assertOk()->assertJsonPath('data.leave_allotment', 'as_earned');
    }

    public function test_an_old_employee_continues_from_the_balance_entered_for_them(): void
    {
        Sanctum::actingAs($this->hr);
        $this->putJson('/api/v1/hr/settings', [
            'leave_days' => 21, 'senior_leave_days' => 30, 'senior_after_years' => 5, 'ticket_every_years' => 1, 'leave_allotment' => 'as_earned',
        ])->assertOk();
        $old = $this->makeEmployee(['employee_code' => 'E-OLD', 'joining_date' => '2016-01-01']);

        // Ten years of service: what they took in the past is already inside the 40 days they have left.
        $this->putJson("/api/v1/hr/employees/{$old->id}/leave-balance", ['balance' => 40, 'as_of' => '2026-01-01'])->assertOk();

        // 165 days since 1 Jan at 30 days a year = 13 more days earned.
        $this->getJson("/api/v1/hr/employees/{$old->id}")->assertJsonPath('data.leave.balance', 53);

        $this->postJson("/api/v1/hr/employees/{$old->id}/leaves", ['type' => 'annual', 'start_date' => '2026-06-01', 'end_date' => '2026-06-05'])->assertCreated();
        $this->getJson("/api/v1/hr/employees/{$old->id}")->assertJsonPath('data.leave.balance', 48);
    }

    public function test_an_employee_can_ask_for_more_days_than_the_balance_and_hr_arranges_them(): void
    {
        // 21 paid days are available; ask for 40 days, more than the paid and unpaid days together.
        $id = $this->ask('2026-07-01', '2026-08-09');

        $leave = Leave::query()->findOrFail($id);
        $this->assertSame('pending', $leave->status);
        $this->assertSame(40, $leave->days);
        $this->assertSame(40, $leave->paid_days);
        $this->assertSame(0, $leave->unpaid_days);

        Sanctum::actingAs($this->hr);
        $this->getJson("/api/v1/hr/leaves/{$id}")->assertOk()
            ->assertJsonPath('data.employee.name', 'Ali')
            ->assertJsonPath('data.balance.balance', 21)
            ->assertJsonPath('data.from_balance_days', 40);

        // Approving all of it leaves the balance in minus.
        $this->postJson("/api/v1/hr/leaves/{$id}/approve")->assertOk();
        $this->assertSame(-19, $this->balance()['balance']);

        Sanctum::actingAs($this->worker);
        $this->getJson("/api/v1/hr/leaves/{$id}")->assertForbidden();
    }

    public function test_hr_can_make_the_days_beyond_the_balance_unpaid(): void
    {
        $id = $this->ask('2026-07-01', '2026-08-09');

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/leaves/{$id}/approve", ['paid_days' => 10])->assertOk();
        $this->assertSame(11, $this->balance()['available']);
    }

    public function test_the_air_ticket_is_decided_by_whoever_approves_the_leave(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->worker);
        // An employee cannot put a ticket on their own request.
        $this->postJson('/api/v1/hr/my-leave', [
            'type' => 'annual', 'start_date' => '2026-07-01', 'end_date' => '2026-07-10', 'ticket_type' => 'full',
        ])->assertCreated();
        $leave = Leave::query()->firstOrFail();
        $this->assertNull($leave->ticket_type);

        Sanctum::actingAs($this->hr);
        $this->post("/api/v1/hr/leaves/{$leave->id}/approve", [
            'ticket_type' => 'partial',
            'ticket_attachment' => UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf'),
            'visa_attachment' => UploadedFile::fake()->create('visa.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->get("/api/v1/hr/leaves/{$leave->id}/attachment?file=visa")->assertOk();
        $this->getJson("/api/v1/hr/leaves/{$leave->id}")->assertJsonPath('data.leave.ticket_type', 'partial');
        $this->get("/api/v1/hr/leaves/{$leave->id}/attachment?file=ticket")->assertOk();
    }

    public function test_an_employee_can_change_a_request_only_while_it_is_pending(): void
    {
        $id = $this->ask('2026-07-01', '2026-07-10');
        $change = ['type' => 'casual', 'start_date' => '2026-07-05', 'end_date' => '2026-07-07', 'note' => 'Shorter'];

        $this->postJson("/api/v1/hr/my-leave/{$id}", $change)->assertOk();
        $this->assertDatabaseHas('hr_leaves', ['id' => $id, 'type' => 'casual', 'days' => 3, 'paid_days' => 3, 'note' => 'Shorter']);

        // Someone else cannot change it.
        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/my-leave/{$id}", $change)->assertNotFound();

        // HR was looking at the request as it was before the change.
        $this->postJson("/api/v1/hr/leaves/{$id}/approve", ['seen' => 'annual|2026-07-01|2026-07-10'])
            ->assertJsonValidationErrors(['status']);
        $this->postJson("/api/v1/hr/leaves/{$id}/approve", ['seen' => 'casual|2026-07-05|2026-07-07'])->assertOk();

        Sanctum::actingAs($this->worker);
        $this->postJson("/api/v1/hr/my-leave/{$id}", $change)->assertStatus(422);
    }

    public function test_sick_leave_keeps_the_balance_and_its_certificate_is_kept_private(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->worker);
        $this->post('/api/v1/hr/my-leave', [
            'type' => 'sick', 'start_date' => '2026-06-10', 'end_date' => '2026-06-12',
            'attachment' => UploadedFile::fake()->create('note.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $leave = Leave::query()->firstOrFail();

        $this->assertSame(21, $this->balance()['available']);
        $this->get("/api/v1/hr/leaves/{$leave->id}/attachment")->assertOk();

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/hr/leaves/{$leave->id}/attachment")->assertForbidden();
        $this->postJson("/api/v1/hr/my-leave/{$leave->id}/withdraw")->assertNotFound();
        $this->getJson('/api/v1/hr/leaves')->assertForbidden();
        $this->getJson('/api/v1/hr/my-leave')->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_rejection_needs_a_reason_and_annual_leave_cannot_be_asked_for_the_past(): void
    {
        Sanctum::actingAs($this->worker);
        $this->postJson('/api/v1/hr/my-leave', ['start_date' => '2026-06-01', 'end_date' => '2026-06-02'])
            ->assertJsonValidationErrors(['start_date']);
        $id = $this->ask('2026-07-01', '2026-07-02');

        Sanctum::actingAs($this->hr);
        $this->postJson("/api/v1/hr/leaves/{$id}/reject")->assertJsonValidationErrors(['decision_note']);
        $this->postJson("/api/v1/hr/leaves/{$id}/reject", ['decision_note' => 'Busy week'])->assertOk();
        $this->assertSame(21, $this->balance()['available']);
    }
}
