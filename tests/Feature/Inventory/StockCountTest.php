<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Services\PackSizeService;
use App\Modules\Organization\Models\Company;
use App\Modules\Procurement\Models\Product;
use App\Modules\TallySync\Services\TallyCatalogSyncService;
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

    private const PASTE = 'LUNA TOMATO PASTE 24X400GM';

    private const SAUCE = 'SOY SAUCE MARKAPINA';

    /** Paste by the plain carton, 10.08 in hand; sauce by the "Bag of 12 Pcs", 5 in hand. */
    private function addPackedItems(): void
    {
        $this->master('unit', 'Pcs', null, ['issimpleunit' => 'Yes']);
        $this->master('unit', 'Ctn', null, ['issimpleunit' => 'Yes']);
        $this->master('unit', 'Bag of 12 Pcs', null, ['issimpleunit' => 'No', 'baseunits' => 'Bag', 'additionalunits' => 'Pcs', 'conversion' => '12']);
        $this->master('stock_item', self::PASTE, 'Rice', ['baseunits' => 'Ctn', 'mailingname' => ['101005'], 'openingbalance' => '10.08 Ctn']);
        $this->master('stock_item', self::SAUCE, 'Rice', ['baseunits' => 'Bag of 12 Pcs', 'mailingname' => ['101006'], 'openingbalance' => '5.00 Bag of 12 Pcs']);
        app(TallyCatalogSyncService::class)->sync(self::COMPANY, true);
    }

    public function test_loose_pieces_wait_for_the_manager_to_confirm_the_pack_size(): void
    {
        $this->addPackedItems();
        $id = $this->openCount();

        Sanctum::actingAs($this->ali);
        $this->getJson("/api/v1/stock-counts/{$id}/items?search=luna")->assertOk()
            ->assertJsonPath('data.0.takes_pieces', true)
            ->assertJsonPath('data.0.pcs_per_unit', null);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::PASTE, 'qty' => 9, 'pcs' => 6])
            ->assertCreated()->assertJsonPath('data.pcs', 6);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::PASTE, 'qty' => 0, 'pcs' => 7])->assertCreated();
        // The pack size is not for a counter to set.
        $this->putJson("/api/v1/stock-counts/{$id}/pack-size", ['stock_item' => self::PASTE, 'pcs_per_unit' => 12])->assertForbidden();

        $row = $this->rows($id)[self::PASTE];
        $this->assertSame('pack_size', $row['status']);
        $this->assertNull($row['difference']);
        $this->assertEquals([9, 13, 24], [$row['counted_full'], $row['counted_pcs'], $row['suggested_pcs_per_unit']]);

        $this->postJson("/api/v1/stock-counts/{$id}/stop")->assertOk();
        $this->postJson("/api/v1/stock-counts/{$id}/close")->assertUnprocessable();
        $this->putJson("/api/v1/stock-counts/{$id}/pack-size", ['stock_item' => self::PASTE, 'pcs_per_unit' => 1])->assertUnprocessable();
        $this->putJson("/api/v1/stock-counts/{$id}/pack-size", ['stock_item' => self::PASTE, 'pcs_per_unit' => 12])->assertOk();
        $this->assertDatabaseHas('products', ['name' => self::PASTE, 'pcs_per_unit' => 12, 'pcs_per_unit_confirmed_by' => $this->manager->id]);

        // 9 and 13 of 12 is 10.0833; Tally's 10.08 is the same carton and piece.
        $row = $this->rows($id)[self::PASTE];
        $this->assertEquals(10.0833, $row['counted_qty']);
        $this->assertSame('matched', $row['status']);

        // The closed result keeps the size it was worked out with.
        $this->postJson("/api/v1/stock-counts/{$id}/close")->assertOk();
        Product::query()->where('name', self::PASTE)->update(['pcs_per_unit' => 24]);
        $row = $this->rows($id)[self::PASTE];
        $this->assertEquals([10.0833, 12, 'matched'], [$row['counted_qty'], $row['pcs_per_unit'], $row['status']]);
    }

    public function test_the_pieces_in_a_carton_come_from_the_tally_item(): void
    {
        $this->addPackedItems();
        $biryani = 'BIG MEH BOMBAY BIRYANI 48x120gm';
        $noodles = 'NOODLES';
        $this->master('stock_item', $biryani, 'Rice', ['baseunits' => 'Ctn', 'additionalunits' => 'Pcs', 'denominator' => '1', 'conversion' => '48', 'openingbalance' => '4.11 Ctn = 197.00 Pcs']);
        $this->master('stock_item', $noodles, 'Rice', ['baseunits' => 'Ctn', 'additionalunits' => 'Pcs', 'denominator' => '1', 'conversion' => '40', 'openingbalance' => '2.01 Ctn']);
        app(TallyCatalogSyncService::class)->sync(self::COMPANY, true);
        $id = $this->openCount();
        $this->enter($this->ali, $id, $noodles, 2);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => $biryani, 'qty' => 3, 'pcs' => 36])
            ->assertCreated()->assertJsonPath('data.pcs_per_unit', 48);

        // (3 x 48 + 36) / 48 = 3.75, with nothing for a manager to confirm.
        $rows = $this->rows($id);
        $this->assertEquals([3.75, -0.36, 'short', true], [$rows[$biryani]['counted_qty'], $rows[$biryani]['difference'], $rows[$biryani]['status'], $rows[$biryani]['pack_fixed']]);
        $this->putJson("/api/v1/stock-counts/{$id}/pack-size", ['stock_item' => $biryani, 'pcs_per_unit' => 40])->assertUnprocessable();
        // Counted by the quantity alone, an item is compared as it always was.
        $this->assertEquals([2, -0.01, 'short'], [$rows[$noodles]['counted_qty'], $rows[$noodles]['difference'], $rows[$noodles]['status']]);

        $product = Product::query()->where('name', $biryani)->firstOrFail();
        Sanctum::actingAs($this->user($this->ksa, 'products.manage', 'products.view'));
        $this->getJson("/api/v1/products/{$product->id}")->assertJsonPath('data.pcs_per_unit', 48)->assertJsonPath('data.pcs_per_unit_from_tally', true);
        $this->putJson("/api/v1/products/{$product->id}", ['pcs_per_unit' => 40])->assertUnprocessable();
    }

    public function test_a_sack_tally_knows_by_weight_is_compared_by_its_kilos_when_the_name_agrees(): void
    {
        $this->addPackedItems();
        $sack = 'LEMON DRY SUMALI ( MEDIUM) 10 KG';
        $packets = 'LEMON SALT 1 KG X 25';
        $packs = 'BABA RICE 10 KG x 4 PC';
        $differs = 'SUNFLOWER EGYPT 20 KG';

        foreach ([$sack => '10', $packets => '25', $packs => '40', $differs => '25'] as $name => $kilos) {
            $this->master('stock_item', $name, 'Rice', ['baseunits' => 'Bag', 'additionalunits' => 'Kg', 'denominator' => '1', 'conversion' => $kilos, 'openingbalance' => '129.30 Bag']);
        }

        app(TallyCatalogSyncService::class)->sync(self::COMPANY, true);
        $id = $this->openCount();

        Sanctum::actingAs($this->ali);

        foreach ([$sack, $packets, $packs, $differs] as $name) {
            $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => $name, 'qty' => 123, 'pcs' => 11])->assertCreated();
        }

        $rows = $this->rows($id);
        // (123 x 10 + 11) / 10 = 124.1
        $this->assertEquals([124.1, -5.2, 'short', 10], [$rows[$sack]['counted_qty'], $rows[$sack]['difference'], $rows[$sack]['status'], $rows[$sack]['pcs_per_unit']]);
        $this->assertEquals([123.44, 25], [$rows[$packets]['counted_qty'], $rows[$packets]['pcs_per_unit']]);
        $this->assertSame(['pack_size', 4], [$rows[$packs]['status'], $rows[$packs]['suggested_pcs_per_unit']]);
        $this->assertSame('pack_size', $rows[$differs]['status']);

        // A manager can still say otherwise.
        $this->putJson("/api/v1/stock-counts/{$id}/pack-size", ['stock_item' => $sack, 'pcs_per_unit' => 20])->assertOk();
        $this->assertEquals(123.55, $this->rows($id)[$sack]['counted_qty']);
    }

    public function test_the_results_tell_where_items_were_counted_and_which_entries_lack_a_place(): void
    {
        $id = $this->openCount();
        $this->enter($this->ali, $id, self::RICE, 60, 'W/7-A');
        $this->enter($this->omar, $id, self::RICE, 20);
        $this->enter($this->omar, $id, self::RICE, 10, 'Office');

        $rows = $this->rows($id);
        $this->assertSame([['Office', 'W/7-A'], 1], [$rows[self::RICE]['places'], $rows[self::RICE]['entries_without_place']]);
        $this->assertSame([[], 0], [$rows[self::SAGO]['places'], $rows[self::SAGO]['entries_without_place']]);
    }

    public function test_one_missing_piece_is_short_and_a_unit_that_states_its_size_needs_no_confirming(): void
    {
        $this->addPackedItems();
        Product::query()->where('name', self::PASTE)->update(['pcs_per_unit' => 12]);
        $id = $this->openCount();
        $this->enter($this->ali, $id, self::PASTE, 10);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::SAUCE, 'qty' => 4, 'pcs' => 6])
            ->assertCreated()->assertJsonPath('data.pcs_per_unit', 12);

        $rows = $this->rows($id);
        $this->assertSame('short', $rows[self::PASTE]['status']);
        $this->assertEquals(4.5, $rows[self::SAUCE]['counted_qty']);
        $this->assertEquals(-0.5, $rows[self::SAUCE]['difference']);
        $this->putJson("/api/v1/stock-counts/{$id}/pack-size", ['stock_item' => self::SAUCE, 'pcs_per_unit' => 6])->assertUnprocessable();
    }

    public function test_pieces_go_with_full_units_only_and_can_be_changed(): void
    {
        $this->addPackedItems();
        $id = $this->openCount();
        Sanctum::actingAs($this->ali);
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::PASTE, 'qty' => 1.5, 'pcs' => 3])->assertUnprocessable();
        $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::PASTE, 'qty' => 1, 'pcs' => -3])->assertUnprocessable();

        $entry = $this->postJson("/api/v1/stock-counts/{$id}/entries", ['stock_item' => self::PASTE, 'qty' => 1, 'pcs' => 3])->json('data.id');
        $this->patchJson("/api/v1/stock-count-entries/{$entry}", ['qty' => 2, 'pcs' => 5])->assertOk()->assertJsonPath('data.pcs', 5);
        $this->getJson("/api/v1/stock-counts/{$id}/items?search=luna")
            ->assertJsonPath('data.0.my_qty', 2)->assertJsonPath('data.0.my_pcs', 5);
    }

    public function test_the_pack_size_is_guessed_from_the_name_only_when_it_is_clear(): void
    {
        $guess = fn (string $name, string $unit = 'Ctn'): ?int => app(PackSizeService::class)->suggested(new Product(['name' => $name, 'unit' => $unit]));

        $this->assertSame(24, $guess('Luna Tomato Paste 24X400Gm'));
        $this->assertSame(12, $guess('PINK SALT 1 KG X 12 PCS'));
        $this->assertSame(48, $guess('Suduri Syrup 1X48X120Ml'));
        $this->assertSame(4, $guess('RINO MILK ( 2.5 KILO x 4 Pc )'));
        $this->assertSame(48, $guess('MEH PAYA 48 P X 100 GM'));
        $this->assertNull($guess('LOTUS MONOSODIUM 454*20'));
        $this->assertNull($guess('SALT ROSTIN 50 KG'));
        $this->assertNull($guess('Luna Tomato Paste 24X400Gm', 'Pcs'));
        $this->assertSame(12, $guess('SPOONS', 'DZN'));
    }

    public function test_the_pack_size_can_be_set_on_the_product(): void
    {
        $product = Product::query()->where('name', self::RICE)->firstOrFail();
        Sanctum::actingAs($user = $this->user($this->ksa, 'products.manage', 'products.view'));
        $this->putJson("/api/v1/products/{$product->id}", ['pcs_per_unit' => 8])->assertOk()->assertJsonPath('data.pcs_per_unit', 8);
        $this->assertSame($user->id, $product->fresh()->pcs_per_unit_confirmed_by);
        // Saving something else leaves it alone.
        $this->putJson("/api/v1/products/{$product->id}", ['shelf_life_days' => 90])->assertOk()->assertJsonPath('data.pcs_per_unit', 8);
        $this->putJson("/api/v1/products/{$product->id}", ['pcs_per_unit' => null])->assertOk()->assertJsonPath('data.pcs_per_unit', null);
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
