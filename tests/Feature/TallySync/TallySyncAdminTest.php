<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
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
}
