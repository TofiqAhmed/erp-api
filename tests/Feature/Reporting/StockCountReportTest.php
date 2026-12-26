<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class StockCountReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/stock-count';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
    }

    private function openCount(string $reference, string $date, string $status = StockCount::COUNTING): StockCount
    {
        return StockCount::query()->create([
            'reference' => $reference, 'title' => "Count {$reference}", 'company_name' => self::COMPANY, 'count_date' => $date,
            'status' => $status, 'round' => 1, 'created_by' => User::factory()->create()->id,
        ]);
    }

    public function test_it_gives_every_item_and_entry_of_the_latest_count_not_cancelled(): void
    {
        $this->openCount('SC-1', '2026-03-01');
        $count = $this->openCount('SC-2', '2026-03-05');
        $this->openCount('SC-3', '2026-03-09', StockCount::CANCELLED);
        $counter = User::factory()->create(['name' => 'Ali']);
        // Rice was counted short, then counted again; sago nobody counted.
        foreach ([[1, 60, 'Rack A'], [2, 98, null]] as [$round, $qty, $place]) {
            StockCountEntry::query()->create([
                'stock_count_id' => $count->id, 'round' => $round, 'stock_item' => self::RICE, 'qty' => $qty,
                'unit' => 'Bag', 'note' => $place, 'counted_by' => $counter->id,
            ]);
        }
        $this->actingAsUserOf($this->ksa, 'reports.stock-count');

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('count.reference', 'SC-2')
            ->assertJsonPath('counts.*.reference', ['SC-3', 'SC-2', 'SC-1'])
            ->assertJsonPath('comparison.totals.short', 1)
            ->assertJsonPath('comparison.totals.not_counted', 1)
            ->assertJsonCount(2, 'entries')
            ->assertJsonPath('entries.0.place', 'Rack A')
            ->assertJsonPath('entries.0.counted_by', 'Ali')
            ->assertJsonPath('entries.1.place', null);

        $rice = collect($response->json('comparison.rows'))->firstWhere('stock_item', self::RICE);
        $this->assertEquals([100, 60, 98, -2], [$rice['system_qty'], $rice['first_count'], $rice['counted_qty'], $rice['difference']]);
    }

    public function test_another_count_can_be_picked_and_an_unknown_one_is_not_found(): void
    {
        $first = $this->openCount('SC-1', '2026-03-01');
        $this->openCount('SC-2', '2026-03-05');
        $this->actingAsUserOf($this->ksa, 'reports.stock-count');

        $this->getJson(self::URL."?count={$first->id}")->assertOk()->assertJsonPath('count.reference', 'SC-1');
        $this->getJson(self::URL.'?count=999')->assertNotFound();
    }

    public function test_it_is_empty_before_any_count_and_closed_to_other_companies(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.stock-count');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('count', null)->assertJsonPath('entries', []);

        $this->actingAsUserOf($this->uae, 'reports.stock-count');
        $this->getJson(self::URL)->assertForbidden();
    }
}
