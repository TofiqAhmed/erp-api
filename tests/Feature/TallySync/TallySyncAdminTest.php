<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TallySyncAdminTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    /**
     * @return array<string, string>
     */
    private function agentHeaders(): array
    {
        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $user = User::query()->where('email', 'tally-sync@system.local')->firstOrFail();

        return ['Authorization' => 'Bearer '.$user->createToken('test-agent', ['tally:sync'])->plainTextToken];
    }

    private function superAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));

        return $admin;
    }

    public function test_heartbeat_stores_the_agent_status_and_relayed_log_lines(): void
    {
        $this->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'error' => null,
            'status' => ['version' => 1, 'queue' => ['pending' => 2]],
            'events' => [
                ['level' => 'info', 'message' => 'backfill 2026-12-17: 440 voucher(s)', 'at' => now()->subMinutes(10)->toIso8601String()],
                ['level' => 'error', 'message' => 'Tally did not answer', 'at' => now()->subMinutes(5)->toIso8601String()],
            ],
        ], $this->agentHeaders())->assertOk();

        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/tally-sync-admin/overview')
            ->assertOk()
            ->assertJsonPath('company_name', self::COMPANY)
            ->assertJsonPath('agent.online', true)
            ->assertJsonPath('agent.details.queue.pending', 2);

        $this->getJson('/api/v1/tally-sync-admin/events')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('counts_24h.error', 1)
            ->assertJsonPath('counts_24h.warn', 0)
            ->assertJsonPath('data.0.message', 'Tally did not answer');

        $this->getJson('/api/v1/tally-sync-admin/events?level=error')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_overview_counts_what_the_agent_delivered(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/vouchers', [
            'batch_uuid' => (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'records' => [[
                'guid' => 'g-1', 'alter_id' => 5, 'voucher_type' => 'Sales', 'voucher_number' => 'S1',
                'voucher_date' => now()->toDateString(), 'amount_raw' => '1234.56', 'payload' => [],
            ]],
        ], $headers)->assertOk();

        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/tally-sync-admin/overview')
            ->assertOk()
            ->assertJsonPath('vouchers.total', 1)
            ->assertJsonPath('recent_days.0.count', 1)
            ->assertJsonPath('recent_days.0.types.0.voucher_type', 'Sales')
            ->assertJsonPath('last_24h.batches', 1)
            ->assertJsonPath('last_24h.records', 1)
            ->assertJsonPath('last_24h.by_entity.0.entity', 'voucher')
            ->assertJsonPath('last_24h.by_entity.0.records', 1);

        // MySQL answers "1234.5600", the SQLite used by the tests "1234.56": the same amount, compared numerically.
        $day = $this->getJson('/api/v1/tally-sync-admin/overview')->json('recent_days.0');
        $this->assertEquals('1234.56', $day['amount_total']);
        $this->assertEquals('1234.56', $day['types'][0]['amount_total']);

        $this->getJson('/api/v1/tally-sync-admin/batches')
            ->assertOk()
            ->assertJsonPath('data.0.entity', 'voucher')
            ->assertJsonPath('data.0.record_count', 1);
    }

    public function test_with_no_agent_yet_the_overview_is_empty(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/tally-sync-admin/overview')->assertOk()->assertJsonPath('company_name', null);
    }

    public function test_relayed_lines_older_than_two_weeks_are_dropped(): void
    {
        $this->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'events' => [['level' => 'info', 'message' => 'ancient', 'at' => now()->subDays(20)->toIso8601String()]],
        ], $this->agentHeaders())->assertOk();

        $this->assertDatabaseCount('tally_sync_events', 0);
    }

    public function test_a_bad_event_level_is_rejected(): void
    {
        $this->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'events' => [['level' => 'loud', 'message' => 'x', 'at' => '2026-12-20T01:00:00Z']],
        ], $this->agentHeaders())->assertUnprocessable();
    }

    public function test_only_super_admin_may_look(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/tally-sync-admin/overview')->assertForbidden();
        $this->getJson('/api/v1/tally-sync-admin/events')->assertForbidden();
        $this->getJson('/api/v1/tally-sync-admin/batches')->assertForbidden();
    }

    public function test_admin_can_browse_every_master_kind_with_all_its_fields_and_the_vouchers(): void
    {
        $headers = $this->agentHeaders();
        $send = fn (string $entity, array $records) => $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'entity' => $entity, 'records' => $records,
        ], $headers)->assertOk();

        $send('cost_centre', [
            ['guid' => 'e-1', 'alter_id' => 1, 'name' => 'Ali Khan', 'parent' => 'Drivers', 'payload' => ['forpayroll' => 'Yes', 'isemployeegroup' => 'No', 'designation' => 'Driver', 'dateofjoin' => '20200101']],
            ['guid' => 'e-2', 'alter_id' => 2, 'name' => 'Drivers', 'parent' => null, 'payload' => ['forpayroll' => 'Yes', 'isemployeegroup' => 'Yes']],
            ['guid' => 'c-1', 'alter_id' => 3, 'name' => 'Truck 1110', 'parent' => 'Vehicles', 'payload' => ['forpayroll' => 'No']],
        ]);
        $send('ledger', [
            ['guid' => 'l-1', 'alter_id' => 4, 'name' => 'Basic Salary', 'parent' => 'Staff Costs', 'payload' => ['paytype' => 'Earnings for Employees']],
            ['guid' => 'l-2', 'alter_id' => 5, 'name' => 'Cash', 'parent' => 'Cash-in-Hand', 'payload' => ['paytype' => 'Not Applicable']],
        ]);
        $send('budget', [['guid' => 'b-1', 'alter_id' => 6, 'name' => 'Budget 2026', 'parent' => null, 'payload' => ['useactuals' => 'No']]]);
        $this->postJson('/api/v1/tally-sync/vouchers', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY,
            'records' => [['guid' => 'v-1', 'alter_id' => 7, 'voucher_type' => 'Payment', 'voucher_number' => 'P-9', 'voucher_date' => '2026-12-01', 'party_ledger' => 'Cash', 'amount_raw' => '50.00', 'payload' => ['narration' => 'Fuel']]],
        ], $headers)->assertOk();
        $this->app['auth']->forgetGuards();

        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/tally-sync-admin/masters?entity=cost_centre&only=employees')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Ali Khan');
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=cost_centre&only=employee_groups')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=ledger&only=pay_heads')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.name', 'Basic Salary');
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=budget')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=cost_centre&search=truck')->assertOk()->assertJsonPath('data.0.guid', 'c-1');

        $id = $this->getJson('/api/v1/tally-sync-admin/masters?entity=cost_centre&only=employees')->json('data.0.id');
        $this->getJson("/api/v1/tally-sync-admin/masters/{$id}")->assertOk()->assertJsonPath('data.payload.designation', 'Driver');

        $vouchers = $this->getJson('/api/v1/tally-sync-admin/vouchers?voucher_type=Payment&search=P-9')->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('voucher_types.0', 'Payment')
            ->assertJsonPath('companies', [self::COMPANY])->assertJsonPath('company_name', self::COMPANY);
        $this->getJson('/api/v1/tally-sync-admin/vouchers/'.$vouchers->json('data.0.id'))->assertOk()->assertJsonPath('data.payload.narration', 'Fuel');

        // One day and type from the Recent days tab: a voucher removed from Tally is left out, as in the day totals.
        TallyVoucher::query()->create(['company_name' => self::COMPANY, 'guid' => 'v-2', 'alter_id' => 8, 'voucher_type' => 'Payment', 'voucher_number' => 'P-10', 'voucher_date' => '2026-12-01', 'deleted_in_tally' => true, 'synced_at' => now(), 'payload' => []]);
        $this->getJson('/api/v1/tally-sync-admin/vouchers?from=2026-12-01&to=2026-12-01&voucher_type=Payment')->assertJsonPath('total', 2);
        $this->getJson('/api/v1/tally-sync-admin/vouchers?from=2026-12-01&to=2026-12-01&voucher_type=Payment&without_removed=1')
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.voucher_number', 'P-9');

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=ledger')->assertForbidden();
        $this->getJson("/api/v1/tally-sync-admin/masters/{$id}")->assertForbidden();
    }
}
