<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallySyncRequest;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TallyCompareTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    /** @var array<string, string> */
    private array $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Date::setTestNow('2026-12-21 10:00:00');

        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $user = User::query()->where('email', 'tally-sync@system.local')->firstOrFail();
        $this->agent = ['Authorization' => 'Bearer '.$user->createToken('test-agent', ['tally:sync'])->plainTextToken];
        $this->reportIn(2);
    }

    private function reportIn(int $version): void
    {
        $this->asAgent()->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'status' => ['version' => $version, 'tally' => ['ok' => true, 'booksFrom' => '2026-01-01', 'lastVoucherDate' => '2026-12-21']],
        ], $this->agent)->assertOk();
    }

    private function asAgent(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));
        Sanctum::actingAs($admin, ['*']);

        return $this;
    }

    /** The ERP holds this voucher, sent by the agent; its two debits make its total differ from Tally's list. */
    private function held(string $guid, int $alterId, string $date, string $amount, string $type = 'Sales'): void
    {
        $this->asAgent()->postJson('/api/v1/tally-sync/vouchers', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY,
            'records' => [[
                'guid' => $guid, 'alter_id' => $alterId, 'voucher_type' => $type, 'voucher_number' => $guid, 'voucher_date' => $date,
                'party_ledger' => 'Customer', 'amount_raw' => (string) ((float) $amount + 0.38), 'is_cancelled' => false,
                'payload' => ['ledger_entries' => [['ledger_name' => 'Customer', 'amount_raw' => '-'.$amount], ['ledger_name' => 'Round off', 'amount_raw' => '-0.38']], 'inventory_entries' => []],
            ]],
        ], $this->agent)->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function listed(string $guid, int $alterId, string $date, string $amount): array
    {
        return ['guid' => $guid, 'alter_id' => $alterId, 'date' => $date, 'voucher_type' => 'Sales', 'voucher_number' => $guid, 'party_ledger' => 'Customer', 'amount' => $amount];
    }

    private function ask(string $from, string $to): int
    {
        return $this->asAdmin()->postJson('/api/v1/tally-sync-admin/requests', ['from' => $from, 'to' => $to, 'run_at' => 'now', 'kind' => 'compare'])
            ->assertCreated()->assertJsonPath('data.kind', 'compare')->json('data.id');
    }

    /**
     * @param  list<array<string, mixed>>  $vouchers
     */
    private function send(int $id, string $from, string $to, array $vouchers)
    {
        return $this->asAgent()->postJson("/api/v1/tally-sync/requests/{$id}/listing", [
            'company_name' => self::COMPANY, 'from' => $from, 'to' => $to, 'vouchers' => $vouchers,
        ], $this->agent);
    }

    private function finish(int $id, int $days): void
    {
        $this->asAgent()->postJson("/api/v1/tally-sync/requests/{$id}/progress", [
            'company_name' => self::COMPANY, 'status' => 'done', 'days_done' => $days, 'vouchers_read' => 5,
        ], $this->agent)->assertOk();
    }

    public function test_every_kind_of_difference_is_found_and_the_same_vouchers_are_not(): void
    {
        $this->held('same', 10, '2026-12-01', '100.00');
        $this->held('changed', 11, '2026-12-01', '50.00');
        $this->held('moved', 12, '2026-12-02', '70.00');
        $this->held('removed', 13, '2026-12-02', '30.00');
        $this->held('outside', 14, '2026-12-05', '1.00');
        $id = $this->ask('2026-12-01', '2026-12-03');

        $this->send($id, '2026-12-01', '2026-12-03', [
            $this->listed('same', 10, '2026-12-01', '100.00'),
            $this->listed('changed', 21, '2026-12-01', '55.00'),
            $this->listed('moved', 22, '2026-12-03', '70.00'),
            $this->listed('missing', 23, '2026-12-03', '9.50'),
        ])->assertOk()->assertJsonPath('data.differences', 4);
        $this->finish($id, 3);

        $result = $this->asAdmin()->getJson("/api/v1/tally-sync-admin/compare/{$id}")
            ->assertOk()
            ->assertJsonPath('now', now()->toJSON())
            ->assertJsonPath('summary', ['missing' => 1, 'changed' => 1, 'moved' => 1, 'removed' => 1])
            ->assertJsonPath('days_to_fix', 3)
            ->json('days');

        $days = collect($result)->keyBy('date');
        // The ERP's own total (100.38) is not Tally's figure for the voucher; the comparison uses Tally's on both sides.
        $this->assertEquals([2, 155, 2, 150], [$days['2026-12-01']['tally_count'], $days['2026-12-01']['tally_amount'], $days['2026-12-01']['erp_count'], $days['2026-12-01']['erp_amount']]);
        $this->assertEquals([0, 0, 2, 100, 1], [$days['2026-12-02']['tally_count'], $days['2026-12-02']['tally_amount'], $days['2026-12-02']['erp_count'], $days['2026-12-02']['erp_amount'], $days['2026-12-02']['removed']]);
        $this->assertEquals([2, 79.5, 0, 1, 1], [$days['2026-12-03']['tally_count'], $days['2026-12-03']['tally_amount'], $days['2026-12-03']['erp_count'], $days['2026-12-03']['missing'], $days['2026-12-03']['moved']]);

        $moved = $this->getJson("/api/v1/tally-sync-admin/compare/{$id}/vouchers?status=moved")->assertOk()->assertJsonPath('total', 1)->json('data.0');
        $this->assertSame(['2026-12-03', '2026-12-02'], [$moved['tally_date'], $moved['erp_date']]);
        $changed = $this->getJson("/api/v1/tally-sync-admin/compare/{$id}/vouchers?status=changed")->assertOk()->json('data.0');
        $this->assertEquals([55, 50], [(float) $changed['tally_amount'], (float) $changed['erp_amount']]);
        $this->getJson("/api/v1/tally-sync-admin/compare/{$id}/vouchers?search=miss&sort=number&direction=asc")->assertOk()->assertJsonPath('total', 1);
    }

    public function test_a_voucher_moved_to_another_stretch_counts_once_whichever_stretch_comes_first(): void
    {
        $this->held('later', 1, '2026-12-01', '10.00');
        $this->held('earlier', 2, '2026-12-10', '20.00');
        $id = $this->ask('2026-12-01', '2026-12-14');

        $newest = [$this->listed('later', 5, '2026-12-12', '10.00')];
        $oldest = [$this->listed('earlier', 6, '2026-12-02', '20.00')];
        $this->send($id, '2026-12-08', '2026-12-14', $newest)->assertOk();
        $this->send($id, '2026-12-01', '2026-12-07', $oldest)->assertOk();
        $this->send($id, '2026-12-01', '2026-12-07', $oldest)->assertOk(); // the same stretch once more

        $this->asAdmin()->getJson("/api/v1/tally-sync-admin/compare/{$id}")
            ->assertOk()
            ->assertJsonPath('summary', ['missing' => 0, 'changed' => 0, 'moved' => 2, 'removed' => 0])
            ->assertJsonPath('days_to_fix', 4);
    }

    public function test_a_voucher_wrongly_marked_removed_is_missing_and_a_newer_one_in_the_erp_is_no_difference(): void
    {
        $this->held('hidden', 1, '2026-12-01', '10.00');
        TallyVoucher::query()->where('guid', 'hidden')->update(['deleted_in_tally' => true]);
        $this->held('newer', 9, '2026-12-01', '10.00');
        $id = $this->ask('2026-12-01', '2026-12-01');

        $this->send($id, '2026-12-01', '2026-12-01', [
            $this->listed('hidden', 1, '2026-12-01', '10.00'), $this->listed('newer', 8, '2026-12-01', '10.00'),
        ])->assertOk();

        $this->asAdmin()->getJson("/api/v1/tally-sync-admin/compare/{$id}")
            ->assertJsonPath('summary', ['missing' => 1, 'changed' => 0, 'moved' => 0, 'removed' => 0]);
    }

    public function test_a_fix_reads_only_the_differing_days_again_and_then_compares_once_more(): void
    {
        $this->held('changed', 1, '2026-12-01', '10.00');
        $id = $this->ask('2026-12-01', '2026-12-20');
        $this->asAdmin()->postJson("/api/v1/tally-sync-admin/compare/{$id}/fix", ['run_at' => 'now'])->assertUnprocessable();

        $this->send($id, '2026-12-01', '2026-12-20', [
            $this->listed('changed', 2, '2026-12-01', '11.00'), $this->listed('missing', 3, '2026-12-15', '5.00'),
        ])->assertOk();
        $this->finish($id, 20);

        $this->asAdmin()->postJson("/api/v1/tally-sync-admin/compare/{$id}/fix", ['run_at' => 'now'])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'fetch')
            ->assertJsonPath('data.days', ['2026-12-01', '2026-12-15'])
            ->assertJsonPath('data.days_total', 2)
            ->assertJsonPath('data.resend', true);
        $this->postJson("/api/v1/tally-sync-admin/compare/{$id}/fix", ['run_at' => 'now'])->assertUnprocessable();

        $again = TallySyncRequest::query()->where('fixes_request_id', $id)->where('kind', 'compare')->firstOrFail();
        $this->assertSame(['2026-12-01', '2026-12-20', 20], [$again->from_date->toDateString(), $again->to_date->toDateString(), $again->days_total]);
    }

    public function test_nothing_differing_leaves_nothing_to_fix(): void
    {
        $id = $this->ask('2026-12-01', '2026-12-01');
        $this->send($id, '2026-12-01', '2026-12-01', [])->assertOk();
        $this->finish($id, 1);

        $this->asAdmin()->postJson("/api/v1/tally-sync-admin/compare/{$id}/fix", ['run_at' => 'now'])->assertUnprocessable();
    }

    public function test_an_older_agent_never_gets_a_comparison(): void
    {
        $id = $this->ask('2026-12-01', '2026-12-10');
        $next = '/api/v1/tally-sync/requests/next?company_name='.urlencode(self::COMPANY);

        $this->asAgent()->getJson($next, $this->agent)->assertOk()->assertJsonPath('data', null);
        $this->getJson($next.'&can_compare=1', $this->agent)->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.kind', 'compare');

        $this->reportIn(1);
        $this->asAdmin()->getJson('/api/v1/tally-sync-admin/requests')->assertOk()->assertJsonPath('can_compare', false);
        $this->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-01', 'to' => '2026-12-02', 'run_at' => 'now', 'kind' => 'compare'])
            ->assertUnprocessable();
    }

    public function test_a_request_kept_for_the_night_does_not_hold_up_one_for_now(): void
    {
        $night = $this->asAdmin()->postJson('/api/v1/tally-sync-admin/requests', ['from' => '2026-12-01', 'to' => '2026-12-02', 'run_at' => 'night'])->assertCreated()->json('data.id');
        $now = $this->ask('2026-12-01', '2026-12-02');
        $next = '/api/v1/tally-sync/requests/next?can_compare=1&company_name='.urlencode(self::COMPANY);

        $this->asAgent()->getJson($next.'&now_only=1', $this->agent)->assertJsonPath('data.id', $now);
        $this->getJson($next, $this->agent)->assertJsonPath('data.id', $night);
    }

    public function test_the_pace_is_the_middle_of_the_last_finished_ones_and_leaves_out_short_ones(): void
    {
        $this->asAdmin()->getJson('/api/v1/tally-sync-admin/requests')->assertOk()->assertJsonPath('pace.compare_seconds_per_day', null);

        foreach ([[10, 5], [10, 20], [10, 9000], [1, 60]] as [$days, $seconds]) {
            TallySyncRequest::query()->create([
                'company_name' => self::COMPANY, 'tally_company' => self::COMPANY, 'kind' => 'compare', 'status' => 'done', 'run_at' => 'now',
                'from_date' => '2026-12-01', 'to_date' => '2026-12-10', 'days_total' => $days, 'days_done' => $days,
                'started_at' => now(), 'finished_at' => now()->addSeconds($seconds),
            ]);
        }

        $pace = $this->getJson('/api/v1/tally-sync-admin/requests')->assertOk()->json('pace');
        $this->assertEquals(['compare_seconds_per_day' => 2, 'fetch_seconds_per_day' => null], $pace);
    }

    public function test_bad_lists_and_strangers_are_refused(): void
    {
        $id = $this->ask('2026-12-01', '2026-12-05');

        $this->send($id, '2026-12-01', '2026-12-02', [$this->listed('a', 1, '2026-12-04', '1.00')])->assertUnprocessable();
        $this->send($id, '2026-12-01', '2026-12-02', [['guid' => 'a']])->assertUnprocessable();
        $this->send($id, '2026-12-01', '2026-12-09', [])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson("/api/v1/tally-sync-admin/compare/{$id}")->assertForbidden();
        $this->getJson("/api/v1/tally-sync-admin/compare/{$id}/vouchers")->assertForbidden();
        $this->postJson("/api/v1/tally-sync-admin/compare/{$id}/fix", ['run_at' => 'now'])->assertForbidden();
    }

    public function test_an_emptied_day_is_flagged_only_when_the_agent_checked_it_twice(): void
    {
        $this->held('gone', 1, '2026-12-01', '10.00');
        $body = ['company_name' => self::COMPANY, 'date' => '2026-12-01', 'guids' => []];

        $this->asAgent()->postJson('/api/v1/tally-sync/vouchers/presence', $body, $this->agent)->assertUnprocessable();
        $this->postJson('/api/v1/tally-sync/vouchers/presence', $body + ['confirmed_empty' => true], $this->agent)
            ->assertOk()->assertJsonPath('marked_deleted', 1);
    }
}
