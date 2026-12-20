<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TallySyncIngestTest extends TestCase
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
        $plain = $user->createToken('test-agent', ['tally:sync'])->plainTextToken;

        return ['Authorization' => 'Bearer '.$plain];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function voucher(string $guid, int $alterId, array $overrides = []): array
    {
        return array_merge([
            'guid' => $guid,
            'alter_id' => $alterId,
            'voucher_type' => 'Sales',
            'voucher_number' => 'S-1',
            'voucher_date' => '2026-12-18',
            'party_ledger' => 'Customer A',
            'amount_raw' => '1234.5600',
            'is_cancelled' => false,
            'payload' => ['ledger_entries' => [['ledger' => 'Customer A', 'amount' => '-1234.56']]],
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>
     */
    private function batch(array $records, ?string $uuid = null): array
    {
        return [
            'batch_uuid' => $uuid ?? (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'records' => $records,
        ];
    }

    public function test_vouchers_are_stored_with_the_exact_amount_text(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('guid-1', 10)]), $headers)
            ->assertOk()
            ->assertJsonPath('status', 'applied')
            ->assertJsonPath('written', 1)
            ->assertJsonPath('last_alter_id', 10);

        $voucher = TallyVoucher::query()->where('guid', 'guid-1')->firstOrFail();
        $this->assertSame('1234.5600', $voucher->amount_raw);
        // The exact text is amount_raw; the DECIMAL copy is only for queries (SQLite, used by tests, trims trailing zeros).
        $this->assertEquals(1234.56, (float) $voucher->getRawOriginal('amount'));
        $this->assertSame('Customer A', $voucher->payload['ledger_entries'][0]['ledger']);
    }

    public function test_a_batch_sent_twice_is_applied_once(): void
    {
        $headers = $this->agentHeaders();
        $payload = $this->batch([$this->voucher('guid-1', 10)]);

        $this->postJson('/api/v1/tally-sync/vouchers', $payload, $headers)->assertJsonPath('status', 'applied');
        $this->postJson('/api/v1/tally-sync/vouchers', $payload, $headers)
            ->assertOk()
            ->assertJsonPath('status', 'duplicate')
            ->assertJsonPath('written', 0);

        $this->assertSame(1, TallyVoucher::query()->count());
    }

    public function test_an_edited_voucher_updates_in_place_and_an_older_copy_never_overwrites_it(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('guid-1', 10)]), $headers)->assertOk();
        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('guid-1', 12, ['amount_raw' => '999.0000'])]), $headers)
            ->assertJsonPath('written', 1);
        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('guid-1', 11, ['amount_raw' => '1.0000'])]), $headers)
            ->assertJsonPath('written', 0);

        $voucher = TallyVoucher::query()->where('guid', 'guid-1')->firstOrFail();
        $this->assertSame(1, TallyVoucher::query()->count());
        $this->assertSame(12, $voucher->alter_id);
        $this->assertSame('999.0000', $voucher->amount_raw);
    }

    public function test_state_tells_the_agent_where_to_resume(): void
    {
        $headers = $this->agentHeaders();

        $this->getJson('/api/v1/tally-sync/state?company_name='.urlencode(self::COMPANY), $headers)
            ->assertOk()
            ->assertJsonPath('vouchers.last_alter_id', 0);

        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('a', 5), $this->voucher('b', 9)]), $headers)->assertOk();

        $this->getJson('/api/v1/tally-sync/state?company_name='.urlencode(self::COMPANY), $headers)
            ->assertJsonPath('vouchers.last_alter_id', 9)
            ->assertJsonPath('masters.last_alter_id', 0);
    }

    public function test_masters_are_stored(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'entity' => 'stock_item',
            'records' => [[
                'guid' => 'item-1', 'alter_id' => 3, 'name' => '10 Kg CHICK PEAS', 'parent' => 'Lentils',
                'opening_balance_raw' => '12.500', 'payload' => ['base_units' => 'Kg'],
            ]],
        ], $headers)->assertOk()->assertJsonPath('written', 1);

        $this->assertDatabaseHas('tally_masters', ['guid' => 'item-1', 'entity' => 'stock_item', 'opening_balance_raw' => '12.500']);
    }

    public function test_reconcile_returns_exact_totals_per_voucher_type(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([
            $this->voucher('a', 1, ['amount_raw' => '100.10']),
            $this->voucher('b', 2, ['amount_raw' => '200.20']),
            $this->voucher('c', 3, ['voucher_type' => 'Purchase', 'amount_raw' => '5.00']),
            $this->voucher('d', 4, ['voucher_date' => '2026-11-01', 'amount_raw' => '7.00']),
        ]), $headers)->assertOk();

        $response = $this->getJson('/api/v1/tally-sync/reconcile?company_name='.urlencode(self::COMPANY).'&from=2026-12-01&to=2026-12-31', $headers)
            ->assertOk();

        $sales = collect($response->json('voucher_types'))->firstWhere('voucher_type', 'Sales');
        $this->assertSame(2, $sales['count']);
        $this->assertEquals(300.30, (float) $sales['amount_total']);
        $this->assertCount(2, $response->json('voucher_types'));
    }

    public function test_a_voucher_with_an_empty_payload_is_accepted(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('a', 1, ['payload' => []])]), $headers)
            ->assertOk()
            ->assertJsonPath('written', 1);
    }

    public function test_an_invalid_amount_is_rejected(): void
    {
        $headers = $this->agentHeaders();

        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('a', 1, ['amount_raw' => '1,234.50'])]), $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records.0.amount_raw');

        $this->assertSame(0, TallyVoucher::query()->count());
    }

    public function test_a_normal_user_cannot_use_the_sync_endpoints(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson('/api/v1/tally-sync/state?company_name=x')->assertForbidden();
        $this->postJson('/api/v1/tally-sync/vouchers', $this->batch([$this->voucher('a', 1)]))->assertForbidden();
    }

    public function test_a_wildcard_token_is_refused(): void
    {
        $user = User::factory()->create();
        $wildcard = $user->createToken('login')->plainTextToken;

        $this->getJson('/api/v1/tally-sync/state?company_name=x', ['Authorization' => 'Bearer '.$wildcard])->assertForbidden();
    }

    public function test_a_request_without_a_token_is_unauthenticated(): void
    {
        $this->getJson('/api/v1/tally-sync/state?company_name=x')->assertUnauthorized();
    }

    public function test_issuing_a_token_replaces_the_previous_one_and_limits_it_to_syncing(): void
    {
        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $this->artisan('tally-sync:issue-token')->assertSuccessful();

        $user = User::query()->where('email', 'tally-sync@system.local')->firstOrFail();
        $this->assertSame(1, $user->tokens()->where('name', 'tally-agent')->count());
        $this->assertSame(['tally:sync'], $user->tokens()->first()->abilities);
    }

    public function test_every_kind_of_tally_master_is_accepted_including_payroll(): void
    {
        $headers = $this->agentHeaders();

        foreach (['ledger_group', 'voucher_type', 'cost_category', 'cost_centre', 'currency', 'employee', 'employee_group', 'pay_head', 'attendance_type'] as $entity) {
            $this->postJson('/api/v1/tally-sync/masters', [
                'batch_uuid' => (string) Str::uuid(),
                'company_name' => self::COMPANY,
                'entity' => $entity,
                'records' => [['guid' => "g-{$entity}", 'alter_id' => 1, 'name' => ucfirst($entity), 'payload' => []]],
            ], $headers)->assertOk()->assertJsonPath('status', 'applied');
        }

        $this->assertDatabaseCount('tally_masters', 9);
        $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'entity' => 'nonsense',
            'records' => [['guid' => 'x', 'alter_id' => 1, 'name' => 'X', 'payload' => []]],
        ], $headers)->assertUnprocessable();
    }
}
