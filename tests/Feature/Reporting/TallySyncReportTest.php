<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallySyncBatch;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class TallySyncReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/tally-sync?from=2026-11-01&to=2026-11-05';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        TallyVoucher::query()->delete();
        $this->travelTo('2026-12-01 09:00:00');

        $this->held('Receipt', '7', '2026-10-30', 'Ali', 10);
        $this->held('Receipt', '8', '2026-11-01', 'Ali', 20);
        $this->held('Receipt', '12', '2026-11-03', 'Musa', 30, ['is_cancelled' => true]);
        // Removed from Tally: its number is known, so 13 is not missing.
        $this->held('Receipt', '13', '2026-11-03', 'Musa', 40, ['deleted_in_tally' => true]);
        $this->held('Receipt', '14', '2026-11-03', 'Ali', 50);
        $this->held('Payment', '100', '2026-11-03', 'Zain', 5);
        // A new number series, not 1,899 vouchers left out.
        $this->held('Payment', '2000', '2026-11-04', 'Zain', 6);
        $this->held('Payment', 'A-1', '2026-11-04', null, 7);
        // A gap that lies outside the period.
        $this->held('Payment', '2001', '2026-11-20', 'Zain', 8);
        $this->held('Payment', '2008', '2026-11-21', 'Zain', 8);
    }

    private function held(string $type, string $number, string $date, ?string $party, float $amount, array $more = []): void
    {
        TallyVoucher::query()->create([
            'company_name' => self::COMPANY, 'guid' => "{$type}-{$number}", 'alter_id' => 1, 'voucher_type' => $type, 'voucher_number' => $number,
            'voucher_date' => $date, 'party_ledger' => $party, 'amount_raw' => (string) $amount, 'amount' => $amount, 'synced_at' => now(), 'payload' => [], ...$more,
        ]);
    }

    public function test_it_counts_the_period_by_day_type_and_party(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.tally-sync');

        $data = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('period.days', 5)
            ->assertJsonPath('period.latest_voucher', '2026-11-21')
            ->assertJsonPath('summary.vouchers', 6)
            ->assertJsonPath('summary.cancelled', 1)
            ->assertJsonPath('summary.removed', 1)
            ->assertJsonPath('summary.voucher_types', 2)
            ->assertJsonPath('summary.parties', 3)
            ->assertJsonPath('summary.days_without', 2)
            ->json();

        $this->assertSame(['2026-11-05', '2026-11-04', '2026-11-03', '2026-11-02', '2026-11-01'], array_column($data['days'], 'date'));
        $this->assertSame([0, 2, 3, 0, 1], array_column($data['days'], 'vouchers'));
        $this->assertEquals(85, $data['days'][2]['amount']);
        $this->assertSame('Receipt', $data['days'][2]['types'][0]['voucher_type']);

        $receipts = collect($data['voucher_types'])->firstWhere('voucher_type', 'Receipt');
        $this->assertEquals([3, 100, 1, 1, 2, 3], [$receipts['vouchers'], $receipts['amount'], $receipts['cancelled'], $receipts['removed'], $receipts['days'], $receipts['missing']]);

        $this->getJson(self::URL.'&voucher_type=Payment')->assertOk()
            ->assertJsonPath('summary.vouchers', 3)->assertJsonPath('summary.days_without', 3)->assertJsonPath('summary.missing_numbers', 0);
    }

    public function test_it_finds_the_numbers_that_never_came(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.tally-sync');

        $missing = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('summary.missing_numbers', 3)
            ->assertJsonPath('summary.missing_ranges', 1)
            ->json('missing');

        $this->assertCount(2, $missing);
        $this->assertSame(
            ['voucher_type' => 'Receipt', 'first' => 9, 'last' => 11, 'count' => 3, 'kind' => 'gap', 'from' => '2026-11-01', 'to' => '2026-11-03'],
            collect($missing)->firstWhere('voucher_type', 'Receipt'),
        );
        $this->assertSame('series', collect($missing)->firstWhere('voucher_type', 'Payment')['kind']);
    }

    public function test_its_permission_reads_the_records_but_neither_the_agent_nor_another_company(): void
    {
        $id = TallyVoucher::query()->value('id');
        $this->actingAsUserOf($this->ksa, 'reports.tally-sync');

        $this->getJson("/api/v1/tally-sync-admin/vouchers/{$id}")->assertOk();
        $this->getJson('/api/v1/tally-sync-admin/overview')->assertForbidden();
        $this->getJson('/api/v1/tally-sync-admin/requests')->assertForbidden();
        $this->postJson('/api/v1/tally-sync-admin/requests', [])->assertForbidden();

        $this->actingAsUserOf($this->uae, 'reports.tally-sync');
        $this->getJson(self::URL)->assertOk()->assertExactJson(['period' => null]);
        $this->getJson("/api/v1/tally-sync-admin/vouchers/{$id}")->assertForbidden();
        $this->getJson('/api/v1/tally-sync-admin/masters?entity=ledger')->assertForbidden();
    }

    public function test_it_tells_what_was_uploaded_on_the_readers_own_day(): void
    {
        TallySyncBatch::query()->delete();
        TallySyncState::query()->create(['company_name' => self::COMPANY, 'stream' => TallySyncState::STREAM_VOUCHERS, 'last_alter_id' => 1, 'last_synced_at' => now()]);
        TallyVoucher::query()->delete();
        $batch = fn (string $entity, int $records) => TallySyncBatch::query()->create([
            'batch_uuid' => Str::uuid(), 'company_name' => self::COMPANY, 'entity' => $entity, 'record_count' => $records, 'received_at' => now(),
        ]);

        // 23:30 on 1 December in Riyadh: the day before.
        $this->travelTo('2026-12-01 20:30:00');
        $batch('ledger', 4);
        $this->held('Receipt', '20', '2026-12-01', 'Ali', 10);
        // 00:30 on 2 December in Riyadh, though still 1 December in UTC.
        $this->travelTo('2026-12-01 21:30:00');
        $batch('voucher', 3);
        $this->held('Receipt', '21', '2026-11-15', 'Ali', 10);
        $this->held('Receipt', '22', '2026-12-02', 'Ali', 10);

        $this->actingAsUserOf($this->ksa, 'reports.tally-sync');
        $moments = 'since=2026-12-01T21:00:00.000Z&before=2026-12-02T21:00:00.000Z';

        $this->getJson("/api/v1/reports/tally-sync?from=2026-12-02&to=2026-12-02&today=2026-12-02&{$moments}")->assertOk()
            ->assertJsonPath('summary.vouchers', 1)
            ->assertJsonPath('days.0.date', '2026-12-02')
            ->assertJsonPath('uploads', [
                ['entity' => 'voucher', 'records' => 3, 'new' => 2, 'batches' => 1, 'last_received_at' => '2026-12-01T21:30:00.000000Z'],
                ['entity' => 'ledger', 'records' => 0, 'new' => 0, 'batches' => 0, 'last_received_at' => null],
            ]);

        // The lists behind those figures.
        $this->getJson("/api/v1/tally-sync-admin/vouchers?{$moments}")->assertOk()->assertJsonPath('total', 2);
        $this->getJson("/api/v1/tally-sync-admin/batches?{$moments}")->assertOk()->assertJsonPath('total', 1);
        $this->getJson("/api/v1/tally-sync-admin/masters?entity=ledger&{$moments}")->assertOk()->assertJsonPath('total', 0);
    }

    public function test_a_period_longer_than_a_year_is_refused(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.tally-sync');

        $this->getJson('/api/v1/reports/tally-sync?from=2025-01-01&to=2026-11-05')->assertUnprocessable();
    }
}
