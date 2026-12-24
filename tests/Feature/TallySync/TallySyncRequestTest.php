<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallySyncRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TallySyncRequestTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    protected function setUp(): void
    {
        parent::setUp();
        Date::setTestNow('2026-12-21 10:00:00');
    }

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

    /**
     * @param  array<string, string>  $headers
     */
    private function agentReportsIn(array $headers): void
    {
        $this->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'status' => ['tally' => ['ok' => true, 'booksFrom' => '2026-01-01', 'lastVoucherDate' => '2026-12-21', 'companies' => [
                ['name' => self::COMPANY, 'booksFrom' => '2026-01-01', 'lastVoucherDate' => '2026-12-21'],
                ['name' => 'Reham Food 2025', 'booksFrom' => '2025-01-01', 'lastVoucherDate' => '2025-12-31'],
            ]]],
        ], $headers)->assertOk();
    }

    public function test_an_admin_asks_for_a_range_and_the_agent_works_through_it(): void
    {
        $agent = $this->agentHeaders();
        $this->agentReportsIn($agent);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->getJson('/api/v1/tally-sync-admin/requests')
            ->assertOk()
            ->assertJsonPath('company_name', self::COMPANY)
            ->assertJsonPath('tally.books_from', '2026-01-01')
            ->assertJsonPath('tally.last_voucher_date', '2026-12-21');

        // Starting before Tally's books is trimmed to the first day Tally has.
        $id = $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2025-12-01', 'to' => '2026-01-10', 'run_at' => 'now'])
            ->assertCreated()
            ->assertJsonPath('data.from_date', '2026-01-01')
            ->assertJsonPath('data.days_total', 10)
            ->json('data.id');

        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/tally-sync/requests/next?company_name='.urlencode(self::COMPANY), $agent)
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.days_done', 0);

        $progress = ['company_name' => self::COMPANY, 'status' => 'running', 'days_done' => 4, 'vouchers_read' => 120];
        $this->postJson("/api/v1/tally-sync/requests/{$id}/progress", $progress, $agent)
            ->assertOk()->assertJsonPath('data.status', 'running');

        $this->postJson("/api/v1/tally-sync/requests/{$id}/progress", ['days_done' => 10, 'vouchers_read' => 300, 'status' => 'done'] + $progress, $agent)
            ->assertOk()->assertJsonPath('data.status', 'done');

        $done = TallySyncRequest::query()->findOrFail($id);
        $this->assertSame([10, 300], [$done->days_done, $done->vouchers_read]);
        $this->assertNotNull($done->started_at);
        $this->assertNotNull($done->finished_at);

        $this->getJson('/api/v1/tally-sync/requests/next?company_name='.urlencode(self::COMPANY), $agent)
            ->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_cancelled_request_tells_the_agent_to_stop_and_stays_cancelled(): void
    {
        $agent = $this->agentHeaders();
        $this->agentReportsIn($agent);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $id = $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-01', 'to' => '2026-12-21', 'run_at' => 'night'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/tally-sync-admin/requests/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/tally-sync-admin/requests/{$id}/cancel")->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/tally-sync/requests/{$id}/progress", [
            'company_name' => self::COMPANY, 'status' => 'running', 'days_done' => 2, 'vouchers_read' => 5,
        ], $agent)->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(0, TallySyncRequest::query()->findOrFail($id)->days_done);
    }

    public function test_impossible_ranges_are_refused(): void
    {
        $this->agentReportsIn($this->agentHeaders());
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-10', 'to' => '2026-12-01', 'run_at' => 'now'])
            ->assertJsonValidationErrors('to');
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-20', 'to' => '2026-12-25', 'run_at' => 'now'])
            ->assertJsonValidationErrors('to');
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2025-06-01', 'to' => '2025-12-31', 'run_at' => 'now'])
            ->assertJsonValidationErrors('to');
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-01', 'to' => '2026-12-02', 'run_at' => 'tomorrow'])
            ->assertJsonValidationErrors('run_at');
    }

    public function test_an_older_year_is_asked_for_from_its_own_tally_company(): void
    {
        $agent = $this->agentHeaders();
        $this->agentReportsIn($agent);
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $this->getJson('/api/v1/tally-sync-admin/requests')
            ->assertOk()
            ->assertJsonPath('companies.0.name', self::COMPANY)
            ->assertJsonPath('companies.0.own', true)
            ->assertJsonPath('companies.1.name', 'Reham Food 2025')
            ->assertJsonPath('companies.1.books_from', '2025-01-01');

        $id = $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2024-06-01', 'to' => '2025-12-31', 'run_at' => 'night', 'tally_company' => 'Reham Food 2025'])
            ->assertCreated()
            ->assertJsonPath('data.tally_company', 'Reham Food 2025')
            ->assertJsonPath('data.from_date', '2025-01-01')
            ->assertJsonPath('data.days_total', 365)
            ->json('data.id');

        // Dates that belong to this company, and a company Tally does not have open, are refused.
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2025-12-01', 'to' => '2026-01-05', 'run_at' => 'now', 'tally_company' => 'Reham Food 2025'])
            ->assertJsonValidationErrors('to');
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2023-01-01', 'to' => '2023-01-31', 'run_at' => 'now', 'tally_company' => 'Closed Co'])
            ->assertJsonValidationErrors('tally_company');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/tally-sync/requests/next?company_name='.urlencode(self::COMPANY), $agent)
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.tally_company', 'Reham Food 2025');
    }

    public function test_only_a_super_admin_can_ask_and_only_the_agent_token_can_report(): void
    {
        $agent = $this->agentHeaders();
        $this->agentReportsIn($agent);

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson('/api/v1/tally-sync-admin/requests')->assertForbidden();
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-01', 'to' => '2026-12-02', 'run_at' => 'now'])->assertForbidden();
        $this->getJson('/api/v1/tally-sync/requests/next?company_name=x')->assertForbidden();
    }

    public function test_the_requests_can_be_sorted_and_filtered(): void
    {
        $this->agentReportsIn($this->agentHeaders());
        foreach ([['2026-12-01', '2026-12-05', 'now', 'done', 40, 'Zain'], ['2026-11-01', '2026-11-30', 'night', 'failed', 7, 'Ahmed'], ['2026-12-10', '2026-12-10', 'now', 'done', 300, 'Musa']] as [$from, $to, $runAt, $status, $vouchers, $name]) {
            TallySyncRequest::query()->create([
                'company_name' => self::COMPANY, 'tally_company' => self::COMPANY, 'from_date' => $from, 'to_date' => $to, 'run_at' => $runAt,
                'status' => $status, 'days_total' => 1, 'vouchers_read' => $vouchers, 'requested_by' => User::factory()->create(['name' => $name])->id,
            ]);
        }
        Sanctum::actingAs($this->superAdmin(), ['*']);

        $read = fn (string $query): array => $this->getJson("/api/v1/tally-sync-admin/requests?{$query}")->assertOk()->json('data.*.vouchers_read');

        $this->assertSame([300, 7, 40], $read(''));
        $this->assertSame([7, 40, 300], $read('sort=vouchers&direction=asc'));
        $this->assertSame([7, 40, 300], $read('sort=dates&direction=asc'));
        $this->assertSame([7, 300, 40], $read('sort=requester&direction=asc'));
        $this->assertSame([300, 40], $read('status=done'));
        $this->assertSame([7], $read('run_at=night'));
        $this->assertSame([40], $read('from=2026-12-05&to=2026-12-09'));
        $this->getJson('/api/v1/tally-sync-admin/requests?sort=company_name')->assertUnprocessable();
    }
}
