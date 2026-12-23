<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Organization\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class StockCountTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private User $manager;

    private User $ali;

    private User $omar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();

        // Rice opens at 100 bags, sago at 50; 10 rice bags are sold on 1 March.
        $this->send([$this->voucher('inv-1', 'E CASH INVOICE', '2026-03-01', '115.00', [[self::RICE, '10.00 Bag', false]])]);

        $this->manager = $this->user($this->ksa, 'stock-counts.manage', 'stock-counts.view');
        $this->ali = $this->user($this->ksa, 'stock-counts.count');
        $this->omar = $this->user($this->ksa, 'stock-counts.count');
    }

    private function user(?Company $company, string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
        OrgScopeAssignment::create($company === null
            ? ['user_id' => $user->id, 'scope_type' => 'global']
            : ['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $company->id]);

        return $user;
    }

    private function openCount(string $date = '2026-03-01'): int
    {
        Sanctum::actingAs($this->manager);

        return $this->postJson('/api/v1/stock-counts', ['count_date' => $date, 'title' => 'March count'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'counting')
            ->json('data.id');
    }

    private function enter(User $counter, int $countId, string $item, float $qty, ?string $note = null): int
    {
        Sanctum::actingAs($counter);

        return $this->postJson("/api/v1/stock-counts/{$countId}/entries", ['stock_item' => $item, 'qty' => $qty, 'note' => $note])
            ->assertCreated()
            ->json('data.id');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rows(int $countId): array
    {
        Sanctum::actingAs($this->manager);

        return collect($this->getJson("/api/v1/stock-counts/{$countId}")->assertOk()->json('data.comparison.rows'))->keyBy('stock_item')->all();
    }

    public function test_counters_add_up_against_the_tally_stock_of_the_count_date_and_never_see_it(): void
    {
        $id = $this->openCount();
        $this->assertSame('SC-'.today()->format('Y').'-001', StockCount::query()->value('reference'));

        $this->enter($this->ali, $id, self::RICE, 60, 'Rack A');
        $this->enter($this->omar, $id, self::RICE, 25, 'Rack B');

        // The counter sees the count and their own entries, but not the system quantity.
        Sanctum::actingAs($this->ali);
        $this->getJson('/api/v1/stock-counts')->assertOk()->assertJsonPath('data.0.can_count', true);
        $this->getJson("/api/v1/stock-counts/{$id}")->assertOk()->assertJsonPath('data.comparison', null);
        $this->getJson("/api/v1/stock-counts/{$id}/entries")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.qty', 60);
        $this->getJson("/api/v1/stock-counts/{$id}/items?search=golden 1121")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.my_qty', 60)->assertJsonMissingPath('data.0.system_qty');

        $rows = $this->rows($id);
        $this->assertSame(90, (int) $rows[self::RICE]['system_qty']);
        $this->assertEquals(85, $rows[self::RICE]['counted_qty']);
        $this->assertEquals(-5, $rows[self::RICE]['difference']);
        $this->assertSame('short', $rows[self::RICE]['status']);
        $this->assertCount(2, $rows[self::RICE]['counters']);
        $this->assertSame('not_counted', $rows[self::SAGO]['status']);
    }

    public function test_my_entries_are_only_the_users_own_even_for_someone_who_sees_the_results(): void
    {
        $id = $this->openCount();
        $this->manager->givePermissionTo(Permission::findOrCreate('stock-counts.count', 'web'));
        $this->enter($this->ali, $id, self::RICE, 60);
        $this->enter($this->manager->fresh(), $id, self::RICE, 7);

        $this->getJson("/api/v1/stock-counts/{$id}/entries?mine=1")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.counted_by.id', $this->manager->id);
        // The results still list everyone's.
        $this->getJson("/api/v1/stock-counts/{$id}/entries")->assertOk()->assertJsonCount(2, 'data');

        // A counter gets no more by leaving the filter out.
        Sanctum::actingAs($this->omar);
        $this->getJson("/api/v1/stock-counts/{$id}/entries?mine=0")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_recount_replaces_the_first_count_of_only_the_items_asked_for(): void
    {
        $id = $this->openCount();
        $this->enter($this->ali, $id, self::RICE, 80);
        $this->enter($this->ali, $id, self::SAGO, 50);

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/stock-counts/{$id}/recount", ['stock_items' => [self::RICE]])->assertUnprocessable();
        $this->postJson("/api/v1/stock-counts/{$id}/stop")->assertOk()->assertJsonPath('data.status', 'review');

        // Counting is closed while the manager reviews.
        Sanctum::actingAs($this->ali);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::RICE, 'qty' => 1])->assertUnprocessable();

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/stock-counts/{$id}/recount", ['stock_items' => [self::RICE]])->assertOk()
            ->assertJsonPath('data.round', 2)->assertJsonPath('data.status', 'counting');
        $this->assertSame('recount', $this->rows($id)[self::RICE]['status']);

        Sanctum::actingAs($this->omar);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::SAGO, 'qty' => 1])->assertUnprocessable();
        $this->getJson("/api/v1/stock-counts/{$id}/items")->assertJsonCount(1, 'data');
        $this->enter($this->omar, $id, self::RICE, 90);

        $rows = $this->rows($id);
        $this->assertEquals(90, $rows[self::RICE]['counted_qty']);
        $this->assertEquals(80, $rows[self::RICE]['first_count']);
        $this->assertSame('matched', $rows[self::RICE]['status']);
        $this->assertSame('matched', $rows[self::SAGO]['status']);
    }

    public function test_closing_keeps_the_result_even_if_tally_changes_later(): void
    {
        $id = $this->openCount();
        $this->enter($this->ali, $id, self::RICE, 88);

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/stock-counts/{$id}/close")->assertUnprocessable();
        $this->postJson("/api/v1/stock-counts/{$id}/stop")->assertOk();
        $this->postJson("/api/v1/stock-counts/{$id}/close")->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.closed_by.id', $this->manager->id)
            ->assertJsonPath('data.comparison.totals.short', 1)
            ->assertJsonPath('data.comparison.totals.not_counted', 1);

        // A late voucher for that day changes Tally, not the closed result.
        $this->app['auth']->forgetGuards();
        $this->send([$this->voucher('inv-late', 'E CASH INVOICE', '2026-03-01', '23.00', [[self::RICE, '2.00 Bag', false]])]);
        Sanctum::actingAs($this->manager);
        $this->assertEquals(-2, $this->rows($id)[self::RICE]['difference']);
        $this->postJson("/api/v1/stock-counts/{$id}/cancel")->assertUnprocessable();
    }

    public function test_counters_change_only_their_own_entries_of_the_open_round(): void
    {
        $id = $this->openCount();
        $mine = $this->enter($this->ali, $id, self::RICE, 10);

        Sanctum::actingAs($this->omar);
        $this->patchJson("/api/v1/stock-count-entries/{$mine}", ['qty' => 99])->assertForbidden();
        $this->deleteJson("/api/v1/stock-count-entries/{$mine}")->assertForbidden();

        Sanctum::actingAs($this->ali);
        $this->patchJson("/api/v1/stock-count-entries/{$mine}", ['qty' => 12, 'note' => 'Recounted'])->assertOk()->assertJsonPath('data.qty', 12);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::RICE, 'qty' => -1])->assertUnprocessable();
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => 'NOT AN ITEM', 'qty' => 1])->assertUnprocessable();
        $this->deleteJson("/api/v1/stock-count-entries/{$mine}")->assertNoContent();
    }

    public function test_a_count_dated_ahead_opens_to_counters_on_its_date(): void
    {
        $id = $this->openCount(today()->addDay()->toDateString());

        Sanctum::actingAs($this->ali);
        $this->getJson('/api/v1/stock-counts')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::RICE, 'qty' => 1])->assertUnprocessable();

        $this->travel(1)->days();
        $this->getJson('/api/v1/stock-counts')->assertJsonCount(1, 'data');
        $this->enter($this->ali, $id, self::RICE, 1);
    }

    public function test_only_managers_run_counts_and_other_companies_see_none(): void
    {
        Sanctum::actingAs($this->ali);
        $this->postJson('/api/v1/stock-counts', ['count_date' => '2026-03-01'])->assertForbidden();

        $id = $this->openCount();

        Sanctum::actingAs($this->ali);
        $this->postJson("/api/v1/stock-counts/{$id}/stop")->assertForbidden();

        Sanctum::actingAs($this->user($this->uae, 'stock-counts.manage', 'stock-counts.count'));
        $this->getJson('/api/v1/stock-counts')->assertForbidden();

        Sanctum::actingAs($this->user(null));
        $this->getJson('/api/v1/stock-counts')->assertForbidden();

        // Accounts see the results without changing anything.
        Sanctum::actingAs($this->user(null, 'stock-counts.view'));
        $this->getJson("/api/v1/stock-counts/{$id}")->assertOk()->assertJsonPath('data.can_manage', false);
        $this->postJson("/api/v1/stock-counts/{$id}/stop")->assertForbidden();
    }

    public function test_the_inventory_counter_role_counts_and_managers_get_the_new_permissions(): void
    {
        $this->artisan('db:seed', ['--class' => 'RolesAndPermissionsSeeder'])->assertSuccessful();

        $counter = User::factory()->create();
        $counter->assignRole('Inventory Counter');
        $this->assertTrue($counter->can('stock-counts.count'));
        $this->assertFalse($counter->can('stock-counts.manage'));

        $manager = User::factory()->create();
        $manager->assignRole('Branch Manager');
        $this->assertTrue($manager->can('stock-counts.manage'));
        $this->assertFalse($manager->can('stock-counts.delete'));

        $admin = User::factory()->create();
        $admin->assignRole('Super Admin');
        $this->assertTrue($admin->can('stock-counts.delete'));
    }

    public function test_deleting_a_count_needs_its_own_permission_and_removes_its_entries(): void
    {
        $id = $this->openCount();
        $this->enter($this->ali, $id, self::RICE, 5);

        // Running counts is not enough to delete one.
        Sanctum::actingAs($this->manager);
        $this->getJson("/api/v1/stock-counts/{$id}")->assertJsonPath('data.can_delete', false);
        $this->deleteJson("/api/v1/stock-counts/{$id}")->assertForbidden();

        Sanctum::actingAs($this->user($this->uae, 'stock-counts.view', 'stock-counts.delete'));
        $this->deleteJson("/api/v1/stock-counts/{$id}")->assertForbidden();

        Sanctum::actingAs($this->user($this->ksa, 'stock-counts.view', 'stock-counts.delete'));
        $this->getJson("/api/v1/stock-counts/{$id}")->assertJsonPath('data.can_delete', true);
        $this->deleteJson("/api/v1/stock-counts/{$id}")->assertNoContent();

        $this->assertDatabaseCount('stock_counts', 0);
        $this->assertDatabaseCount('stock_count_entries', 0);
        $this->getJson("/api/v1/stock-counts/{$id}")->assertNotFound();
    }
}
