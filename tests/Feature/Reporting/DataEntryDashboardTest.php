<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\TallySync\Http\Controllers\Api\V1\TallySyncController;
use App\Modules\TallySync\Models\TallySyncState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class DataEntryDashboardTest extends TestCase
{
    use BuildsTallyBook;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
    }

    private function openCount(string $date, string $status = StockCount::COUNTING): StockCount
    {
        return StockCount::create([
            'reference' => 'SC-'.$date, 'title' => "Count {$date}", 'company_name' => self::COMPANY,
            'count_date' => $date, 'status' => $status, 'round' => 1, 'created_by' => User::factory()->create()->id,
        ]);
    }

    public function test_it_shows_how_fresh_the_tally_data_is(): void
    {
        $this->send([$this->voucher('V-1', 'Sales', '2026-12-20', '100', [])]);
        TallySyncState::query()->updateOrCreate(
            ['company_name' => self::COMPANY, 'stream' => TallySyncController::STREAM_AGENT],
            ['last_alter_id' => 0, 'last_synced_at' => now()->subMinutes(5)],
        );

        $this->actingAsUserOf($this->ksa, 'products.view');
        $this->getJson('/api/v1/dashboard/data-entry')->assertOk()
            ->assertJsonPath('tally.company', self::COMPANY)
            ->assertJsonPath('tally.is_stale', false)
            ->assertJsonPath('tally.last_voucher_date', '2026-12-20')
            ->assertJsonPath('stock_counts', []);

        TallySyncState::query()->update(['last_synced_at' => now()->subHours(2)]);
        $this->getJson('/api/v1/dashboard/data-entry')->assertJsonPath('tally.is_stale', true);
    }

    public function test_counters_see_the_counts_open_to_them_today(): void
    {
        $open = $this->openCount(today()->toDateString());
        $this->openCount(today()->addDay()->toDateString());
        $this->openCount(today()->subDay()->toDateString(), StockCount::CLOSED);

        $this->actingAsUserOf($this->ksa, 'stock-counts.count');
        $this->getJson('/api/v1/dashboard/data-entry')->assertOk()
            ->assertJsonCount(1, 'stock_counts')
            ->assertJsonPath('stock_counts.0.id', $open->id)
            ->assertJsonPath('stock_counts.0.my_entries', 0);
    }

    public function test_users_of_another_company_see_no_tally_data(): void
    {
        $this->actingAsUserOf($this->uae, 'stock-counts.count');
        $this->getJson('/api/v1/dashboard/data-entry')->assertOk()
            ->assertJsonPath('tally', null)
            ->assertJsonPath('stock_counts', []);
    }
}
