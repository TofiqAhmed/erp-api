<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TallySyncPresenceTest extends TestCase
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

    private function seedVoucher(string $guid, string $date): void
    {
        TallyVoucher::create([
            'company_name' => self::COMPANY, 'guid' => $guid, 'alter_id' => 1, 'voucher_type' => 'Sales',
            'voucher_date' => $date, 'payload' => [], 'synced_at' => now(),
        ]);
    }

    public function test_vouchers_missing_from_the_list_are_flagged_not_deleted(): void
    {
        $headers = $this->agentHeaders();
        $this->seedVoucher('a', '2026-12-18');
        $this->seedVoucher('b', '2026-12-18');
        $this->seedVoucher('other-day', '2026-12-19');

        $this->postJson('/api/v1/tally-sync/vouchers/presence', ['company_name' => self::COMPANY, 'date' => '2026-12-18', 'guids' => ['a']], $headers)
            ->assertOk()
            ->assertJsonPath('marked_deleted', 1)
            ->assertJsonPath('restored', 0);

        $this->assertTrue(TallyVoucher::query()->where('guid', 'b')->firstOrFail()->deleted_in_tally);
        $this->assertFalse(TallyVoucher::query()->where('guid', 'a')->firstOrFail()->deleted_in_tally);
        $this->assertFalse(TallyVoucher::query()->where('guid', 'other-day')->firstOrFail()->deleted_in_tally);
        $this->assertSame(3, TallyVoucher::query()->count());
    }

    public function test_a_voucher_that_reappears_is_restored(): void
    {
        $headers = $this->agentHeaders();
        $this->seedVoucher('a', '2026-12-18');
        TallyVoucher::query()->where('guid', 'a')->update(['deleted_in_tally' => true]);

        $this->postJson('/api/v1/tally-sync/vouchers/presence', ['company_name' => self::COMPANY, 'date' => '2026-12-18', 'guids' => ['a']], $headers)
            ->assertOk()
            ->assertJsonPath('restored', 1);

        $this->assertFalse(TallyVoucher::query()->where('guid', 'a')->firstOrFail()->deleted_in_tally);
    }

    public function test_an_empty_list_for_a_day_that_has_rows_is_refused(): void
    {
        $headers = $this->agentHeaders();
        $this->seedVoucher('a', '2026-12-18');

        $this->postJson('/api/v1/tally-sync/vouchers/presence', ['company_name' => self::COMPANY, 'date' => '2026-12-18', 'guids' => []], $headers)
            ->assertUnprocessable();

        $this->assertFalse(TallyVoucher::query()->where('guid', 'a')->firstOrFail()->deleted_in_tally);
    }

    public function test_an_empty_list_for_a_day_with_no_rows_is_fine(): void
    {
        $this->postJson('/api/v1/tally-sync/vouchers/presence', ['company_name' => self::COMPANY, 'date' => '2026-12-18', 'guids' => []], $this->agentHeaders())
            ->assertOk()
            ->assertJsonPath('existing', 0);
    }

    public function test_masters_missing_from_the_list_are_flagged(): void
    {
        $headers = $this->agentHeaders();
        foreach (['x', 'y'] as $guid) {
            TallyMaster::create([
                'company_name' => self::COMPANY, 'entity' => 'ledger', 'guid' => $guid, 'alter_id' => 1,
                'name' => $guid, 'payload' => [], 'synced_at' => now(),
            ]);
        }
        TallyMaster::create([
            'company_name' => self::COMPANY, 'entity' => 'godown', 'guid' => 'g', 'alter_id' => 1,
            'name' => 'g', 'payload' => [], 'synced_at' => now(),
        ]);

        $this->postJson('/api/v1/tally-sync/masters/presence', ['company_name' => self::COMPANY, 'entity' => 'ledger', 'guids' => ['x']], $headers)
            ->assertOk()
            ->assertJsonPath('marked_deleted', 1);

        $this->assertTrue(TallyMaster::query()->where('guid', 'y')->firstOrFail()->deleted_in_tally);
        $this->assertFalse(TallyMaster::query()->where('guid', 'g')->firstOrFail()->deleted_in_tally);
    }

    public function test_heartbeat_records_the_agent_and_its_last_error(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/heartbeat', ['company_name' => self::COMPANY, 'error' => 'Tally did not answer'], $headers)->assertOk();

        $this->getJson('/api/v1/tally-sync/state?company_name='.urlencode(self::COMPANY), $headers)
            ->assertJsonPath('agent.last_error', 'Tally did not answer');

        $this->postJson('/api/v1/tally-sync/heartbeat', ['company_name' => self::COMPANY], $headers)->assertOk();

        $this->getJson('/api/v1/tally-sync/state?company_name='.urlencode(self::COMPANY), $headers)
            ->assertJsonPath('agent.last_error', null);
    }

    public function test_presence_endpoints_need_the_agent_token(): void
    {
        $this->postJson('/api/v1/tally-sync/vouchers/presence', ['company_name' => self::COMPANY, 'date' => '2026-12-18', 'guids' => [(string) Str::uuid()]])
            ->assertUnauthorized();
    }
}
