<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncBatch;
use App\Modules\TallySync\Models\TallySyncEvent;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallyAgentLineUsers;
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

    public function test_every_list_can_be_sorted_and_filtered(): void
    {
        $company = ['company_name' => self::COMPANY];
        foreach ([['9', 'Zain', 20, false, false], ['10', 'Ahmed', 100, true, false], ['8', 'Musa', 3, false, true]] as $i => [$number, $party, $amount, $cancelled, $removed]) {
            TallyVoucher::query()->create([...$company, 'guid' => "v-{$i}", 'alter_id' => $i, 'voucher_type' => 'Sales', 'voucher_number' => $number, 'voucher_date' => '2026-12-0'.($i + 1), 'party_ledger' => $party, 'amount_raw' => (string) $amount, 'amount' => $amount, 'is_cancelled' => $cancelled, 'deleted_in_tally' => $removed, 'synced_at' => now(), 'payload' => []]);
        }
        foreach ([['Cash', 'B', 5, false], ['Bank', 'C', 50, true], ['Drawings', 'A', 7, false]] as $i => [$name, $parent, $opening, $removed]) {
            TallyMaster::query()->create([...$company, 'entity' => 'ledger', 'guid' => "m-{$i}", 'alter_id' => $i, 'name' => $name, 'parent' => $parent, 'opening_balance' => $opening, 'deleted_in_tally' => $removed, 'synced_at' => now(), 'payload' => []]);
        }
        // 21:30 UTC on the 22nd is already the 23rd in Riyadh.
        foreach ([['voucher', 5, '2026-12-22 20:00:00'], ['ledger', 200, '2026-12-22 21:30:00'], ['voucher', 90, '2026-12-23 21:30:00']] as [$entity, $count, $at]) {
            TallySyncBatch::query()->create([...$company, 'batch_uuid' => (string) Str::uuid(), 'entity' => $entity, 'record_count' => $count, 'received_at' => $at]);
            TallySyncEvent::query()->insert([...$company, 'level' => 'info', 'message' => "sent {$entity} {$count}", 'occurred_at' => $at]);
        }
        Sanctum::actingAs($this->superAdmin());

        $list = fn (string $path, array $query, string $field): array => $this->getJson("/api/v1/tally-sync-admin/{$path}?".http_build_query([...$company, ...$query]))->assertOk()->json("data.*.{$field}");
        $riyadh23 = ['since' => '2026-12-22T21:00:00.000Z', 'before' => '2026-12-23T21:00:00.000Z'];

        $this->assertSame(['8', '10', '9'], $list('vouchers', [], 'voucher_number'));
        $this->assertSame(['8', '9', '10'], $list('vouchers', ['sort' => 'number', 'direction' => 'asc'], 'voucher_number'));
        $this->assertSame(['10', '9', '8'], $list('vouchers', ['sort' => 'amount', 'direction' => 'desc'], 'voucher_number'));
        $this->assertSame(['Ahmed', 'Musa', 'Zain'], $list('vouchers', ['sort' => 'party', 'direction' => 'asc'], 'party_ledger'));
        $this->assertSame(['9'], $list('vouchers', ['status' => 'active'], 'voucher_number'));
        $this->assertSame(['10'], $list('vouchers', ['status' => 'cancelled'], 'voucher_number'));
        $this->assertSame(['8'], $list('vouchers', ['status' => 'removed'], 'voucher_number'));

        $this->assertSame(['Bank', 'Cash', 'Drawings'], $list('masters', ['entity' => 'ledger'], 'name'));
        $this->assertSame(['Bank', 'Drawings', 'Cash'], $list('masters', ['entity' => 'ledger', 'sort' => 'opening', 'direction' => 'desc'], 'name'));
        $this->assertSame(['Bank'], $list('masters', ['entity' => 'ledger', 'deleted' => 1], 'name'));
        $this->assertSame(['Cash', 'Drawings'], $list('masters', ['entity' => 'ledger', 'deleted' => 0], 'name'));

        $this->assertSame([90, 200, 5], $list('batches', [], 'record_count'));
        $this->assertSame([5, 90, 200], $list('batches', ['sort' => 'records', 'direction' => 'asc'], 'record_count'));
        $this->assertSame([90, 5], $list('batches', ['entity' => 'voucher'], 'record_count'));
        $this->assertSame([200], $list('batches', $riyadh23, 'record_count'));

        $this->assertSame(['sent ledger 200', 'sent voucher 5', 'sent voucher 90'], $list('events', ['sort' => 'message', 'direction' => 'asc'], 'message'));
        $this->assertSame(['sent ledger 200'], $list('events', $riyadh23, 'message'));
        $this->assertSame(['sent voucher 90', 'sent voucher 5'], $list('events', ['search' => 'voucher'], 'message'));
        $this->assertSame(['sent voucher 5'], $list('events', ['per_page' => 2, 'page' => 2], 'message'));
        $this->getJson('/api/v1/tally-sync-admin/events?per_page=101')->assertUnprocessable();

        $this->getJson('/api/v1/tally-sync-admin/vouchers?sort=payload')->assertUnprocessable();
        $this->getJson('/api/v1/tally-sync-admin/batches?direction=sideways')->assertUnprocessable();
    }

    public function test_the_activity_tells_what_each_tally_user_did(): void
    {
        $headers = $this->agentHeaders();
        $voucher = fn (string $guid, int $alterId, ?string $user, string $type = 'Sales'): array => [
            'guid' => $guid, 'alter_id' => $alterId, 'voucher_type' => $type, 'voucher_number' => $guid,
            'voucher_date' => '2027-01-02', 'amount_raw' => '10.00', 'payload' => ['entered_by' => $user],
        ];
        $send = fn (string $path, array $records, array $more = []) => $this->postJson("/api/v1/tally-sync/{$path}", [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'records' => $records, ...$more,
        ], $headers)->assertOk();

        $send('vouchers', [$voucher('a', 1, 'FASAL'), $voucher('b', 2, 'fasal', 'Receipt'), $voucher('c', 3, 'Bilal'), $voucher('d', 4, null)]);
        // Read again without a change (a, c), and one that Bilal changed (b).
        $send('vouchers', [$voucher('a', 1, 'FASAL'), $voucher('c', 3, 'Bilal'), $voucher('b', 9, 'Bilal', 'Receipt')]);
        $send('masters', [['guid' => 'm', 'alter_id' => 5, 'name' => 'New Shop', 'payload' => ['enteredby' => 'qasim']]], ['entity' => 'ledger']);
        $this->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'events' => [['level' => 'info', 'message' => 'sent 2 batch(es)', 'at' => now()->toIso8601String()]],
        ], $headers)->assertOk();

        Sanctum::actingAs($this->superAdmin());
        $events = fn (array $query = []) => $this->getJson('/api/v1/tally-sync-admin/events?'.http_build_query(['sort' => 'message', 'direction' => 'asc', ...$query]))->assertOk();

        $events()->assertJsonPath('total', 5)->assertJsonPath('users', ['BILAL', 'FASAL', 'QASIM']);
        $this->assertSame(['1 changed voucher, dated 2027-01-02: Receipt 1', '1 new voucher, dated 2027-01-02: Sales 1'], $events(['user' => 'BILAL'])->json('data.*.message'));
        $this->assertSame(['1 new ledger: New Shop'], $events(['user' => 'QASIM'])->json('data.*.message'));
        $this->assertSame(['sent 2 batch(es)'], $events(['agent_only' => 1])->json('data.*.message'));
        $this->assertSame('QASIM', $events(['sort' => 'user', 'direction' => 'desc'])->json('data.0.tally_user'));
        $events(['search' => 'fasal'])->assertJsonPath('total', 1);

        $fasal = $events(['user' => 'FASAL'])->assertJsonPath('total', 1)->assertJsonPath('data.0.entity', 'voucher')->json('data.0');
        $this->assertStringStartsWith('2 new vouchers, dated 2027-01-02: ', $fasal['message']);
        $this->assertEqualsCanonicalizing(['a', 'b'], $this->getJson("/api/v1/tally-sync-admin/vouchers?event={$fasal['id']}")->assertOk()->json('data.*.guid'));

        $qasim = $events(['user' => 'QASIM'])->json('data.0.id');
        $this->assertSame(['New Shop'], $this->getJson("/api/v1/tally-sync-admin/masters?entity=ledger&event={$qasim}")->assertOk()->json('data.*.name'));
    }

    public function test_the_agents_own_lines_name_the_users_whose_work_they_brought(): void
    {
        $headers = $this->agentHeaders();
        $log = fn (string ...$messages) => $this->postJson('/api/v1/tally-sync/heartbeat', [
            'company_name' => self::COMPANY,
            'events' => array_map(fn (string $message): array => ['level' => 'info', 'message' => $message, 'at' => now()->toIso8601String()], $messages),
        ], $headers)->assertOk();
        $send = fn (string $path, array $record, array $more = []) => $this->postJson("/api/v1/tally-sync/{$path}", [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'records' => [$record], ...$more,
        ], $headers)->assertOk();
        $ledger = fn (int $alterId, string $user) => $send('masters', ['guid' => "m{$alterId}", 'alter_id' => $alterId, 'name' => "L{$alterId}", 'payload' => ['enteredby' => $user]], ['entity' => 'ledger']);
        $voucher = fn (int $alterId, string $date, string $user) => $send('vouchers', ['guid' => "v{$alterId}", 'alter_id' => $alterId, 'voucher_type' => 'Sales', 'voucher_date' => $date, 'payload' => ['entered_by' => $user]]);
        $start = now()->startOfSecond();

        $this->travelTo($start);
        $log('masters: 1 new/changed record(s) queued (AlterID now 5)');
        $ledger(5, 'fasal');
        $this->travelTo($start->copy()->addSeconds(90));
        $log('masters: 1 new/changed record(s) queued (AlterID now 6)', 'today 2027-01-02: 9 voucher(s) read in 0.5s, 2 new/changed queued', 'changed day 2026-12-31: 9 voucher(s) in 1.0s, 1 new/changed', 'rescan 2026-12-30: 9 voucher(s) in 1.0s, 0 new/changed');
        $this->travelTo($start->copy()->addSeconds(120));
        $ledger(6, 'qasim');
        $voucher(7, '2027-01-02', 'Bilal');
        $voucher(8, '2027-01-02', 'Firoz');
        $voucher(9, '2026-12-31', 'sadek');
        $log('sent 4 batch(es) to the ERP');

        // Two reads of one day, sent together: each line has its own user.
        $this->travelTo($start->copy()->addHour());
        $log('today 2027-01-02: 11 voucher(s) read in 0.5s, 1 new/changed queued');
        $this->travelTo($start->copy()->addHour()->addMinutes(2));
        $log('changed day 2027-01-02: 12 voucher(s) in 0.5s, 1 new/changed');
        $voucher(10, '2027-01-02', 'hassan');
        $voucher(11, '2027-01-02', 'ashil');

        Sanctum::actingAs($this->superAdmin());
        $users = fn (): array => collect($this->getJson('/api/v1/tally-sync-admin/events?agent_only=1')->assertOk()->json('data'))
            ->pluck('users', 'message')->sortKeys()->all();
        $expected = [
            'changed day 2026-12-31: 9 voucher(s) in 1.0s, 1 new/changed' => ['SADEK'],
            'changed day 2027-01-02: 12 voucher(s) in 0.5s, 1 new/changed' => ['ASHIL'],
            'masters: 1 new/changed record(s) queued (AlterID now 5)' => ['FASAL'],
            'masters: 1 new/changed record(s) queued (AlterID now 6)' => ['QASIM'],
            'rescan 2026-12-30: 9 voucher(s) in 1.0s, 0 new/changed' => [],
            'sent 4 batch(es) to the ERP' => [],
            'today 2027-01-02: 11 voucher(s) read in 0.5s, 1 new/changed queued' => ['HASSAN'],
            'today 2027-01-02: 9 voucher(s) read in 0.5s, 2 new/changed queued' => ['BILAL', 'FIROZ'],
        ];
        $this->assertSame($expected, $users());

        // The same from the records alone, for lines from before the users' work was written on arrival.
        $written = fn (): array => TallySyncEvent::query()->whereNotNull('tally_user')->orderBy('tally_user')->get()->map->only(['tally_user', 'message', 'guids'])->all();
        $before = $written();
        TallySyncEvent::query()->whereNotNull('tally_user')->delete();
        app(TallyAgentLineUsers::class)->writePast();
        $this->assertSame($before, $written());
        $this->assertSame($expected, $users());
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

    public function test_lists_narrow_to_one_exact_name_and_the_cancelled_count_matches_its_list(): void
    {
        Sanctum::actingAs($this->superAdmin());
        $voucher = fn (string $guid, string $party, array $more = []) => TallyVoucher::query()->create(['company_name' => self::COMPANY, 'guid' => $guid, 'alter_id' => 1, 'voucher_type' => 'Sales', 'voucher_number' => $guid, 'voucher_date' => '2026-12-01', 'party_ledger' => $party, 'synced_at' => now(), 'payload' => [], ...$more]);
        $voucher('n-1', 'Ali');
        $voucher('n-2', 'Ali Traders', ['is_cancelled' => true]);
        $voucher('n-3', 'Ali', ['is_cancelled' => true, 'deleted_in_tally' => true]);
        foreach ([['Ali', 'Debtors'], ['Ali Traders', 'Debtors'], ['Bank', 'Banks']] as [$name, $parent]) {
            TallyMaster::query()->create(['company_name' => self::COMPANY, 'entity' => 'ledger', 'guid' => "g-{$name}", 'alter_id' => 1, 'name' => $name, 'parent' => $parent, 'synced_at' => now(), 'payload' => []]);
        }
        $at = '&company_name='.urlencode(self::COMPANY);

        $this->getJson('/api/v1/tally-sync-admin/vouchers?party=Ali'.$at)->assertOk()->assertJsonPath('total', 2);
        $this->getJson('/api/v1/tally-sync-admin/vouchers?search=Ali'.$at)->assertJsonPath('total', 3);
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=ledger&name=Ali'.$at)->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=ledger&parent=Debtors'.$at)->assertJsonPath('total', 2);

        // Cancelled and then removed from Tally: counted once, as removed.
        $this->getJson('/api/v1/tally-sync-admin/vouchers?status=cancelled'.$at)->assertJsonPath('total', 1);
        $this->getJson('/api/v1/tally-sync-admin/overview?company_name='.urlencode(self::COMPANY))
            ->assertJsonPath('vouchers.cancelled', 1)->assertJsonPath('vouchers.deleted_in_tally', 1);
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
