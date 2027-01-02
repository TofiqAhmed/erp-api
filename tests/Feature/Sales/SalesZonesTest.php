<?php

namespace Tests\Feature\Sales;

use App\Models\User;
use App\Modules\Sales\Models\SalesArea;
use App\Modules\Sales\Models\SalesZone;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SalesZonesTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const EVERY = ['sales-zones.view', 'sales-zones.manage', 'sales-zones.assign', 'sales-zones.delete-covers', 'reports.recovery'];

    private SalesArea $makkah;

    private SalesArea $jarwal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00');
        $this->setUpTallyBook();
        $this->master('voucher_type', 'Cash Receipt', 'Receipt');

        foreach (['Sundry Debtors' => 'Current Assets', 'Khadim Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        foreach (['Khadim Recovery' => 'Cash Recovery', 'Noman Recovery' => 'Cash Recovery', 'Zakir Recovery' => 'Cash Recovery', 'Bakala' => 'Khadim Customers', 'Corner' => 'Khadim Customers', 'Noor' => 'Noman Customers'] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }

        $zone = SalesZone::query()->create(['company_name' => self::COMPANY, 'name' => 'Zone 1']);
        $this->makkah = $zone->areas()->create(['name' => 'MAKKAH']);
        $this->jarwal = $zone->areas()->create(['name' => 'JARWAL']);
    }

    public function test_the_recovery_of_a_covered_location_is_the_commission_of_who_covered(): void
    {
        $this->send([
            $this->entry('s-1', 'E CREDIT INVOICE', '2026-12-05', ['Bakala' => '-500.00'], 'Sales'),
            $this->entry('s-2', 'E CREDIT INVOICE', '2026-12-12', ['Bakala' => '-300.00'], 'Sales'),
            $this->entry('s-3', 'E CREDIT INVOICE', '2026-12-12', ['Corner' => '-70.00'], 'Sales'),
            // Before the cover, and on its last day with a customer of another location in the voucher.
            $this->entry('r-1', 'Cash Receipt', '2026-12-09', ['Bakala' => '1150.00'], 'Khadim Recovery'),
            $this->entry('r-2', 'Cash Receipt', '2026-12-15', ['Bakala' => '2300.00', 'Corner' => '1150.00'], 'Khadim Recovery', '345.00'),
            // Collected by someone else: it stays with them.
            $this->entry('r-3', 'Cash Receipt', '2026-12-12', ['Bakala' => '575.00'], 'Zakir Recovery'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->khadimHas($this->makkah, $this->jarwal);
        $this->place($this->makkah, 'Bakala')->assertNoContent();
        $this->place($this->jarwal, 'Corner')->assertNoContent();
        $this->assertEquals(['Khadim' => 4255, 'Zakir' => 575], $this->commission()->map->recovery->all());

        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-15')->assertNoContent();

        $rows = $this->commission();
        // Of the voucher of 3,450 with a discount of 345, two thirds were Bakala's.
        $this->assertEquals(['Khadim' => 2185, 'Noman' => 2070, 'Zakir' => 575], $rows->map->recovery->sortKeys()->all());
        $this->assertEquals([54, 57], [$rows['Noman']['payable'], $rows['Khadim']['payable']]);
        $this->assertEquals([300, 570], [$rows['Noman']['sales'], $rows['Khadim']['sales']]);
        $part = $rows['Noman']['sold'][0];
        $this->assertSame(['Khadim', '2026-12-10', '2026-12-15', 'MAKKAH'], [$part['customers_of'], $part['from'], $part['to'], $part['area_cover']['area']]);

        // What the figures open adds up to them.
        $url = '/api/v1/reports/recovery/sales/customers?month=2026-12&salesman=Khadim';
        $this->assertEquals([300], $this->getJson("$url&from=2026-12-10&to=2026-12-15&area_cover={$part['area_cover']['id']}")->assertOk()->json('customers.*.net_sales'));
        $this->assertEquals([500, 70], $this->getJson("$url&less_covers=1")->json('customers.*.net_sales'));
        $this->assertEquals([800, 70], $this->getJson($url)->json('customers.*.net_sales'));
        $report = '/api/v1/reports/recovery?from=2026-12-01&to=2026-12-31&salesman[]=Noman';
        $this->assertEquals(2070, $this->getJson("$report&for_commission=1")->json('summary.recovered'));
        $this->assertEquals(0, $this->getJson($report)->json('summary.recovered'));

        // Which location and customer it came from: the same money as the commission counts.
        $cover = "/api/v1/sales-areas/covers/{$part['area_cover']['id']}/recovery";
        $this->getJson($cover)->assertOk()
            ->assertJsonPath('covers_for', 'Khadim')
            ->assertJsonPath('areas', [['zone' => 'Zone 1', 'area' => 'MAKKAH', 'customers' => 1]])
            ->assertJsonCount(1, 'receipts')
            ->assertJsonPath('receipts.0.customer', 'Bakala')
            ->assertJsonPath('receipts.0.area', 'MAKKAH')
            ->assertJsonPath('receipts.0.recovery', 2070);
        // Of the same leave, another location.
        $this->cover([$this->jarwal], 'Noman', '2026-12-10', '2026-12-15')->assertNoContent();
        $this->assertEquals(['Bakala' => 2070, 'Corner' => 1035], collect($this->getJson($cover)->json('receipts'))->pluck('recovery', 'customer')->sortKeys()->all());
        $this->assertEquals(3105, $this->commission()['Noman']['recovery']);
        $other = $this->history()->where('area', 'JARWAL')->firstWhere('salesman', 'Noman')['id'];
        $this->postJson("/api/v1/sales-areas/covers/$other/end", ['last_day' => null])->assertNoContent();
        $this->getJson("/api/v1/sales-areas/covers/$other/recovery")->assertNotFound();

        // Cancelled, everything goes back, and the history keeps it.
        $this->postJson("/api/v1/sales-areas/covers/{$part['area_cover']['id']}/end", ['last_day' => null])->assertNoContent();
        $this->assertEquals(['Khadim' => 4255, 'Zakir' => 575], $this->commission()->map->recovery->all());
        $this->assertSame('cancelled', $this->history()->firstWhere('covers_for', 'Khadim')['status']);

        // Deleted, the money goes back too and the history has nothing of it.
        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-15')->assertNoContent();
        $this->assertEquals(2070, $this->commission()['Noman']['recovery']);
        foreach ($this->history()->whereNotNull('covers_for') as $row) {
            $this->deleteJson("/api/v1/sales-areas/covers/{$row['id']}")->assertNoContent();
        }
        $this->assertEquals(['Khadim' => 4255, 'Zakir' => 575], $this->commission()->map->recovery->all());
        $this->assertSame([null, null], $this->history()->pluck('covers_for')->all());
        // A salesman's own days are no cover.
        $this->deleteJson("/api/v1/sales-areas/covers/{$this->history()->first()['id']}")->assertNotFound();
    }

    public function test_a_cover_ended_early_counts_up_to_its_last_day(): void
    {
        $this->send([
            $this->entry('r-1', 'Cash Receipt', '2026-12-12', ['Bakala' => '100.00'], 'Khadim Recovery'),
            $this->entry('r-2', 'Cash Receipt', '2026-12-13', ['Bakala' => '30.00'], 'Khadim Recovery'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->khadimHas($this->makkah);
        $this->place($this->makkah, 'Bakala');
        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-31')->assertNoContent();
        $cover = $this->getJson('/api/v1/sales-zones?month=2026-12')->assertOk()
            ->assertJsonPath('zones.0.areas.0.salesman', 'Khadim')
            ->assertJsonPath('zones.0.areas.0.customers', 1)
            ->assertJsonPath('zones.0.areas.0.recovery', 130)
            ->assertJsonPath('zones.0.areas.0.cover.salesman', 'Noman')
            ->json('zones.0.areas.0.cover.id');

        $this->postJson("/api/v1/sales-areas/covers/$cover/end", ['last_day' => '2026-12-12'])->assertNoContent();

        $this->assertEquals(['Khadim' => 30, 'Noman' => 100], $this->commission()->map->recovery->sortKeys()->all());
        $row = $this->history()->firstWhere('covers_for', 'Khadim');
        $this->assertSame(['ended', '2026-12-12', auth()->user()->name], [$row['status'], $row['to_date'], $row['closed_by']]);
    }

    public function test_leave_of_before_the_zones_were_entered_can_be_covered(): void
    {
        $this->send([
            $this->entry('r-1', 'Cash Receipt', '2026-11-16', ['Bakala' => '100.00'], 'Khadim Recovery'),
            $this->entry('r-2', 'Cash Receipt', '2026-11-20', ['Bakala' => '30.00'], 'Khadim Recovery'),
            $this->entry('r-3', 'Cash Receipt', '2026-11-21', ['Bakala' => '40.00'], 'Noman Recovery'),
            $this->entry('r-4', 'Cash Receipt', '2026-11-22', ['Bakala' => '50.00'], 'Zakir Recovery'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        // His from December on, and another's later.
        $this->khadimHas($this->makkah);
        $this->assign([$this->makkah], 'Zakir', '2026-12-20')->assertNoContent();
        $this->place($this->makkah, 'Bakala')->assertNoContent();

        $this->cover([$this->makkah], 'Noman', '2026-11-17', '2026-11-30')->assertNoContent();

        $this->assertSame('Khadim', $this->history()->firstWhere('salesman', 'Noman')['covers_for']);
        $rows = collect($this->getJson('/api/v1/reports/recovery/commission?month=2026-11')->assertOk()->json('salesmen'))->keyBy('salesman');
        $this->assertEquals([100, 70], [$rows['Khadim']['recovery'], $rows['Noman']['recovery']]);
        // Also what they collected there in their own name, nobody else's.
        $cover = $this->history()->firstWhere('salesman', 'Noman')['id'];
        $this->assertEquals(['Khadim' => 30, 'Noman' => 40], collect($this->getJson("/api/v1/sales-areas/covers/$cover/recovery")->json('receipts'))->pluck('recovery', 'in_name_of')->sortKeys()->all());

        // Two salesmen's days need a cover each.
        $this->cover([$this->makkah], 'Noman', '2026-12-15', '2026-12-25')->assertJsonValidationErrors('to_date');
        $this->cover([$this->makkah], 'Noman', '2026-12-20', '2026-12-25')->assertNoContent();
    }

    public function test_covers_that_cannot_be_are_refused(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->khadimHas($this->makkah);

        $this->cover([$this->jarwal], 'Noman', '2026-12-10', '2026-12-15')->assertJsonValidationErrors('area_ids');
        $this->cover([$this->makkah], 'Khadim', '2026-12-10', '2026-12-15')->assertJsonValidationErrors('salesman');
        $this->cover([$this->makkah], 'Office', '2026-12-10', '2026-12-15')->assertJsonValidationErrors('salesman');
        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-09')->assertJsonValidationErrors('to_date');
        // One of several refused: none is saved.
        $this->cover([$this->makkah, $this->jarwal], 'Noman', '2026-12-10', '2026-12-15')->assertUnprocessable();
        $this->assertCount(1, $this->history());

        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-15')->assertNoContent();
        $this->cover([$this->makkah], 'Zakir', '2026-12-15', '2026-12-16')->assertJsonValidationErrors('from_date');
        $whole = ['salesman' => 'Khadim', 'covered_by' => 'Zakir', 'from_date' => '2026-12-15', 'to_date' => '2026-12-16'];
        $this->postJson('/api/v1/reports/recovery/covers', $whole)->assertJsonValidationErrors('from_date');
        $this->postJson('/api/v1/reports/recovery/covers', [...$whole, 'from_date' => '2026-12-16'])->assertCreated();
        $this->cover([$this->makkah], 'Noman', '2026-12-16', '2026-12-17')->assertJsonValidationErrors('from_date');
    }

    public function test_a_new_salesman_ends_the_earlier_ones_days(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->khadimHas($this->makkah);
        $this->assign([$this->makkah], 'Khadim', '2026-12-10')->assertJsonValidationErrors('salesman');
        $this->assign([$this->makkah], 'Zakir', '2027-01-01')->assertNoContent();
        // Put right: Noman's from an earlier day on, so Zakir's never begins.
        $this->assign([$this->makkah], 'Noman', '2026-12-16')->assertNoContent();

        $this->assertEquals([
            ['Zakir', '2027-01-01', 'cancelled'], ['Noman', '2026-12-16', 'active'], ['Khadim', '2026-12-01', 'ended'],
        ], $this->history()->map(fn (array $row): array => [$row['salesman'], $row['from_date'], $row['status']])->all());
        $this->assertSame('2026-12-15', $this->history()->firstWhere('salesman', 'Khadim')['to_date']);

        $this->cover([$this->makkah], 'Zakir', '2026-12-18', '2026-12-22')->assertNoContent();
        $this->assign([$this->makkah], 'Khadim', '2026-12-20')->assertJsonValidationErrors('from_date');
        $this->assign([$this->makkah], 'Khadim', '2026-12-23')->assertNoContent();
    }

    public function test_a_customer_who_moves_keeps_the_earlier_days_in_the_earlier_location(): void
    {
        $this->send([
            $this->entry('r-1', 'Cash Receipt', '2026-12-24', ['Bakala' => '100.00'], 'Khadim Recovery'),
            $this->entry('r-2', 'Cash Receipt', '2026-12-25', ['Bakala' => '30.00', 'Corner' => '5.00'], 'Khadim Recovery'),
            $this->entry('s-1', 'E CREDIT INVOICE', '2026-12-24', ['Bakala' => '-500.00'], 'Sales'),
            $this->entry('s-2', 'E CREDIT INVOICE', '2026-12-25', ['Bakala' => '-80.00'], 'Sales'),
            $this->entry('s-3', 'E CASH SALES RETURN', '2026-12-25', ['Bakala' => '20.00'], 'Sales'),
            $this->entry('s-4', 'E CREDIT INVOICE', '2026-11-30', ['Corner' => '-9.00'], 'Sales'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->place($this->makkah, 'Bakala', 'Corner')->assertNoContent();
        // A slip put right on the same day leaves nothing behind.
        $this->place($this->jarwal, 'Corner')->assertNoContent();
        $this->assertDatabaseCount('sales_area_customers', 2);

        $this->travelTo('2026-12-25 10:00');
        $this->place($this->jarwal, 'Bakala')->assertNoContent();
        $areas = $this->getJson('/api/v1/sales-zones')->assertOk()->json('zones.0.areas');
        $this->assertEquals([[0, 500, 100], [2, 60, 35]], array_map(fn (array $area): array => [$area['customers'], $area['sales'], $area['recovery']], $areas));

        // Always there, after all: the earlier days follow, also of who is there already.
        $this->postJson('/api/v1/sales-areas/customers', ['area_id' => $this->jarwal->id, 'customers' => ['ledger-Bakala'], 'always' => true])->assertNoContent();
        $areas = $this->getJson('/api/v1/sales-zones')->assertOk()->json('zones.0.areas');
        $this->assertEquals([[0, 0, 0], [2, 560, 135]], array_map(fn (array $area): array => [$area['customers'], $area['sales'], $area['recovery']], $areas));
        $this->assertDatabaseCount('sales_area_customers', 2);

        $this->place(null, 'Bakala')->assertNoContent();
        $bakala = collect($this->getJson('/api/v1/sales-areas/customers')->assertOk()->json('customers'))->firstWhere('name', 'Bakala');
        $this->assertEquals([null, 'Khadim', 560, 130], [$bakala['area_id'], $bakala['salesman'], $bakala['sales'], $bakala['recovery']]);
        $this->postJson('/api/v1/sales-areas/customers', ['area_id' => $this->makkah->id, 'customers' => ['ledger-Khadim Recovery']])->assertJsonValidationErrors('customers');
    }

    public function test_zones_and_locations_are_added_renamed_and_removed(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $zone = $this->postJson('/api/v1/sales-zones', ['name' => 'Zone 2'])->assertCreated()->json('id');
        $this->postJson('/api/v1/sales-zones', ['name' => 'Zone 2'])->assertJsonValidationErrors('name');
        $area = $this->postJson('/api/v1/sales-areas', ['sales_zone_id' => $zone, 'name' => 'AL-HADA'])->assertCreated()->json('id');
        // Not in another zone either, however it is written.
        foreach (['AL-HADA', 'Al Hada', 'makkah'] as $name) {
            $this->postJson('/api/v1/sales-areas', ['sales_zone_id' => $zone, 'name' => $name])->assertJsonValidationErrors('name');
        }
        $this->putJson("/api/v1/sales-areas/$area", ['sales_zone_id' => $zone, 'name' => 'Makkah'])->assertJsonValidationErrors('name');
        // One the sheet had twice can be moved, and written better.
        $twice = SalesArea::query()->create(['sales_zone_id' => $zone, 'name' => 'MAKKAH']);
        $this->putJson("/api/v1/sales-areas/{$twice->id}", ['sales_zone_id' => $zone, 'name' => 'Makkah'])->assertOk();
        $twice->delete();
        $this->putJson("/api/v1/sales-areas/$area", ['sales_zone_id' => $zone, 'name' => 'TAIF'])->assertOk()->assertJsonPath('name', 'TAIF');
        $this->deleteJson("/api/v1/sales-zones/$zone")->assertUnprocessable();
        $this->deleteJson("/api/v1/sales-areas/$area")->assertNoContent();
        $this->deleteJson("/api/v1/sales-zones/$zone")->assertNoContent();

        $this->khadimHas($this->makkah);
        $this->deleteJson("/api/v1/sales-areas/{$this->makkah->id}")->assertUnprocessable();
    }

    public function test_a_location_taken_out_of_its_zone_keeps_everything_and_waits_for_another(): void
    {
        $this->send([$this->entry('r-1', 'Cash Receipt', '2026-12-12', ['Bakala' => '100.00'], 'Khadim Recovery')]);
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->khadimHas($this->makkah);
        $this->place($this->makkah, 'Bakala')->assertNoContent();
        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-31')->assertNoContent();
        $zone = $this->postJson('/api/v1/sales-zones', ['name' => 'Zone 2'])->json('id');
        $move = fn (?int $to, int ...$ids): TestResponse => $this->postJson('/api/v1/sales-areas/zone', ['area_ids' => $ids, 'sales_zone_id' => $to]);

        // Straight from one zone to another is not what this is for.
        $move($zone, $this->makkah->id)->assertUnprocessable();
        $move(null, $this->makkah->id)->assertNoContent();

        $this->getJson('/api/v1/sales-zones')->assertOk()
            ->assertJsonPath('zones.0.areas.*.name', ['JARWAL'])
            ->assertJsonPath('unassigned.0.name', 'MAKKAH')
            ->assertJsonPath('unassigned.0.salesman', 'Khadim')
            ->assertJsonPath('unassigned.0.customers', 1)
            ->assertJsonPath('unassigned.0.recovery', 100)
            ->assertJsonPath('unassigned.0.cover.salesman', 'Noman');
        $this->assertEquals(100, $this->commission()['Noman']['recovery']);
        $this->assertSame(['No zone'], $this->history()->pluck('zone')->unique()->all());
        // Its name stays taken, and it can be renamed as it is.
        $this->postJson('/api/v1/sales-areas', ['sales_zone_id' => $zone, 'name' => 'Makkah'])->assertJsonValidationErrors('name');
        $this->putJson("/api/v1/sales-areas/{$this->makkah->id}", ['sales_zone_id' => null, 'name' => 'Makkah'])->assertOk();
        $this->putJson("/api/v1/sales-areas/{$this->jarwal->id}", ['sales_zone_id' => null, 'name' => 'JARWAL'])->assertJsonValidationErrors('sales_zone_id');

        // Two of one name do not fit in a zone.
        $twice = SalesArea::query()->create(['sales_zone_id' => $zone, 'name' => 'MAKKAH']);
        $move($zone, $this->makkah->id)->assertUnprocessable();
        $twice->delete();
        $move($zone, $this->makkah->id)->assertNoContent();
        $this->getJson('/api/v1/sales-zones')->assertJsonPath('zones.1.areas.0.name', 'Makkah')->assertJsonPath('unassigned', []);

        $this->actingAsUserOf($this->ksa, 'sales-zones.view', 'sales-zones.assign');
        $move(null, $this->makkah->id)->assertForbidden();
        $this->actingAsUserOf($this->uae, ...self::EVERY);
        $this->assertNotSame(204, $move(null, $this->makkah->id)->status());
        $this->assertSame($zone, $this->makkah->refresh()->sales_zone_id);
    }

    public function test_each_permission_opens_its_part_only(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->khadimHas($this->makkah);
        $this->cover([$this->makkah], 'Noman', '2026-12-10', '2026-12-31');
        $cover = $this->history()->firstWhere('covers_for', 'Khadim')['id'];

        $this->actingAsUserOf($this->ksa, 'sales-zones.view');
        $this->getJson('/api/v1/sales-zones')->assertOk();
        $this->getJson("/api/v1/sales-areas/covers/$cover/recovery")->assertOk();
        $this->place($this->makkah, 'Bakala')->assertForbidden();
        $this->assign([$this->makkah], 'Noman', '2027-01-01')->assertForbidden();
        $this->cover([$this->makkah], 'Zakir', '2026-12-01', '2026-12-02')->assertForbidden();
        $this->postJson("/api/v1/sales-areas/covers/$cover/end", ['last_day' => null])->assertForbidden();

        $this->actingAsUserOf($this->ksa, 'sales-zones.manage');
        $this->place($this->makkah, 'Bakala')->assertNoContent();
        $this->cover([$this->makkah], 'Zakir', '2026-12-01', '2026-12-02')->assertForbidden();

        $this->actingAsUserOf($this->ksa, 'sales-zones.assign');
        $this->cover([$this->makkah], 'Zakir', '2026-12-01', '2026-12-02')->assertNoContent();
        $this->postJson('/api/v1/sales-zones', ['name' => 'Zone 2'])->assertForbidden();

        // Whoever may add and end covers may not delete them for that.
        $this->actingAsUserOf($this->ksa, 'sales-zones.view', 'sales-zones.manage', 'sales-zones.assign');
        $this->deleteJson("/api/v1/sales-areas/covers/$cover")->assertForbidden();
        $this->actingAsUserOf($this->ksa, 'sales-zones.delete-covers');
        $this->deleteJson("/api/v1/sales-areas/covers/$cover")->assertNoContent();

        foreach ([[$this->uae, self::EVERY], [$this->ksa, ['reports.recovery']]] as [$company, $permissions]) {
            $this->actingAsUserOf($company, ...$permissions);
            foreach (['sales-zones', 'sales-areas/customers', 'sales-areas/assignments'] as $path) {
                $this->getJson("/api/v1/$path")->assertForbidden();
            }
        }
    }

    public function test_the_zones_and_locations_are_loaded_once_and_apart(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $this->artisan('sales:load-zones')->assertFailed();
        SalesArea::query()->update(['sales_zone_id' => null]);
        SalesZone::query()->delete();
        // Locations without a zone are not doubled either.
        $this->artisan('sales:load-zones')->assertFailed();
        $this->assertDatabaseCount('sales_zones', 0);

        SalesArea::query()->delete();
        $this->artisan('sales:load-zones')->assertSuccessful();

        $page = $this->getJson('/api/v1/sales-zones')->assertOk()->assertJsonCount(91, 'unassigned');
        $this->assertSame(['Zone 1', 'Zone 1 & 2', 'Zone 3', 'Zone 3 & 9', ...array_map(fn (int $number): string => "Zone $number", range(4, 17))], $page->json('zones.*.name'));
        $this->assertSame([], $page->json('zones.*.areas.*'));
        $this->assertDatabaseCount('sales_area_assignments', 0);
        $this->assertDatabaseCount('sales_area_customers', 0);
    }

    public function test_the_locations_are_put_in_the_zones_of_the_sheet(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        SalesArea::query()->delete();
        SalesZone::query()->delete();

        // With nothing there yet, the zones and locations are made first.
        $this->artisan('sales:assign-zones')->assertSuccessful();
        $page = $this->getJson('/api/v1/sales-zones')->assertOk()->assertJsonCount(0, 'unassigned');
        $zones = collect($page->json('zones'))->mapWithKeys(fn (array $zone): array => [$zone['name'] => array_column($zone['areas'], 'name')]);
        $this->assertSame([3, 5, 4, 4, 4, 2, 4, 5, 4, 7, 11, 11, 7, 6, 3, 5, 3, 3], $zones->map(fn (array $names): int => count($names))->values()->all());
        $this->assertSame(['MAKKAH', 'MALKAN', 'JAMOOM', 'BAHRAH', 'BIN LADEN CAMP'], $zones['Zone 1 & 2']);
        $this->assertDatabaseCount('sales_area_assignments', 0);

        // What someone placed elsewhere stays there; what has no zone goes back.
        $zone = SalesZone::query()->create(['company_name' => self::COMPANY, 'name' => 'Zone 20']);
        SalesArea::query()->where('name', 'ZAHIDI')->update(['sales_zone_id' => $zone->id]);
        SalesArea::query()->where('name', 'MAKKAH')->update(['sales_zone_id' => null]);
        $this->artisan('sales:assign-zones')->expectsOutputToContain('ZAHIDI')->assertSuccessful();
        $this->assertSame(['ZAHIDI'], $zone->areas()->pluck('name')->all());
        $this->assertSame(2, SalesArea::query()->where('name', 'MAKKAH')->whereNotNull('sales_zone_id')->distinct()->count('sales_zone_id'));
        $this->assertDatabaseCount('sales_areas', 91);
    }

    public function test_zones_made_before_they_followed_the_sheet_are_put_right(): void
    {
        SalesArea::query()->delete();
        SalesZone::query()->delete();
        $this->artisan('sales:assign-zones')->assertSuccessful();
        $zone = fn (string $name): SalesZone => SalesZone::query()->where('name', $name)->sole();
        $niaz = $zone('Zone 3 & 9');
        foreach (['GULAIL' => ['Zone 3', 'GULAIL (Niaz)'], 'MADAIN FAHAD' => ['Zone 3', 'MADAIN FAHAD'], 'WADI MAREEKH' => ['Zone 9', 'WADI MAREEKH (Niaz)'], 'SULEMAN CAMP' => ['Zone 9', 'SULEMAN CAMP']] as $name => [$in, $was]) {
            $niaz->areas()->where('name', $name)->update(['sales_zone_id' => $zone($in)->id, 'name' => $was]);
        }
        $niaz->update(['name' => 'Zone 18']);
        // Already taken out by hand.
        SalesArea::query()->where('name', 'GULAIL (Niaz)')->update(['sales_zone_id' => null]);
        $zone('Zone 1 & 2')->update(['name' => 'Zone 2']);

        $this->artisan('sales:assign-zones')->assertSuccessful();
        $this->assertSame(['GULAIL', 'MADAIN FAHAD', 'WADI MAREEKH', 'SULEMAN CAMP'], $zone('Zone 3 & 9')->areas()->orderBy('id')->pluck('name')->all());
        $this->assertSame([5, 4, 7], [$zone('Zone 1 & 2')->areas()->count(), $zone('Zone 3')->areas()->count(), $zone('Zone 9')->areas()->count()]);
        $this->assertDatabaseCount('sales_zones', 18);
        $this->assertDatabaseCount('sales_areas', 91);
    }

    public function test_nothing_is_assigned_when_a_zone_is_missing(): void
    {
        // Only Zone 1 is there.
        SalesArea::query()->update(['sales_zone_id' => null]);
        $this->artisan('sales:assign-zones')->assertFailed();
        $this->assertDatabaseMissing('sales_areas', ['sales_zone_id' => SalesZone::query()->value('id')]);
    }

    public function test_the_locations_are_given_to_the_salesmen_of_the_sheet(): void
    {
        $this->travelTo('2027-01-02 10:00');
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $by = ['--by' => User::query()->firstOrFail()->email];
        SalesArea::query()->delete();
        SalesZone::query()->delete();

        // Tally does not have all of the salesmen yet.
        $this->artisan('sales:assign-salesmen', $by)->expectsOutputToContain('Shabeeb')->assertFailed();
        $this->assertDatabaseCount('sales_areas', 0);
        foreach (['Shabeeb', 'Nishaj', 'Qasim', 'Niaz', 'Mazhar'] as $name) {
            $this->master('ledger', "$name Recovery", 'Cash Recovery');
        }
        $this->app->forgetScopedInstances();

        $this->artisan('sales:assign-zones')->assertSuccessful();
        $area = fn (string $name, int|string $zone): SalesArea => SalesArea::query()->where('name', $name)->whereRelation('zone', 'name', "Zone $zone")->firstOrFail();
        // Written by hand before: another salesman than the sheet's.
        $this->assign([$area('TAIF', 13)], 'Zakir', '2026-12-31')->assertNoContent();

        $this->artisan('sales:assign-salesmen', [...$by, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('sales_area_assignments', 1);
        $this->artisan('sales:assign-salesmen', $by)->expectsOutputToContain('TAIF (Zone 13): Zakir')->assertSuccessful();
        $this->artisan('sales:assign-salesmen', $by)->assertSuccessful();

        $rows = collect($this->getJson('/api/v1/sales-areas/assignments')->assertOk()->json('assignments'));
        $this->assertCount(80, $rows);
        $written = $rows->where('area', '!==', 'TAIF');
        $this->assertSame(['2027-01-01'], $written->pluck('from_date')->unique()->values()->all());
        $this->assertSame(['2027-01-01'], $written->map(fn (array $row): string => substr($row['created_at'], 0, 10))->unique()->values()->all());
        $this->assertEquals(
            ['Khadim' => 3, 'Mazhar' => 3, 'Niaz' => 15, 'Nishaj' => 9, 'Noman' => 7, 'Qasim' => 9, 'Shabeeb' => 29, 'Zakir' => 5],
            $rows->countBy('salesman')->sortKeys()->all(),
        );
        $holder = fn (string $name, int|string $zone): string => $area($name, $zone)->assignments()->sole()->salesman;
        $this->assertSame(['Khadim', 'Noman', 'Shabeeb', 'Niaz', 'Qasim', 'Zakir', 'Niaz'], [
            $holder('MAKKAH', 1), $holder('MAKKAH', '1 & 2'), $holder('GULAIL', 3), $holder('GULAIL', '3 & 9'), $holder('HI SAFA', 7), $holder('HI SAFA', 8), $holder('HAMDANIA', 11),
        ]);
        $this->assertSame(0, $area('HAMDANIA', 15)->assignments()->count());

        // One salesman in every zone but the one changed by hand.
        $this->assertEquals(['Zone 13'], $rows->groupBy('zone')->filter(fn (Collection $own): bool => $own->unique('salesman')->count() > 1)->keys()->all());

        // Made anew only when agreed: what was written by hand goes too.
        $this->place($area('TAIF', 13), 'Bakala')->assertNoContent();
        $first = SalesZone::query()->min('id');
        $this->artisan('sales:assign-salesmen', [...$by, '--fresh' => true, '--dry-run' => true])->expectsOutputToContain('1 customers')->assertSuccessful();
        $this->artisan('sales:assign-salesmen', [...$by, '--fresh' => true])->expectsConfirmation('This cannot be undone. Delete them?', 'no')->assertFailed();
        $this->assertSame($first, SalesZone::query()->min('id'));
        $this->assertDatabaseCount('sales_area_customers', 1);

        $this->artisan('sales:assign-salesmen', [...$by, '--fresh' => true])->expectsConfirmation('This cannot be undone. Delete them?', 'yes')->assertSuccessful();
        $this->assertSame('Nishaj', $holder('TAIF', 13));
        $this->assertDatabaseCount('sales_zones', 18);
        $this->assertDatabaseCount('sales_areas', 91);
        $this->assertDatabaseCount('sales_area_assignments', 80);
        $this->assertDatabaseCount('sales_area_customers', 0);
    }

    public function test_the_customers_of_a_salesman_are_divided_between_the_salesmans_locations(): void
    {
        $this->actingAsUserOf($this->ksa, ...self::EVERY);
        $user = auth()->user();
        $this->artisan('sales:divide-customers', ['--by' => $user->email])->assertFailed();
        $this->khadimHas($this->makkah, $this->jarwal);
        // The place that comes last counts, and the city only where there is no other.
        foreach (['Talaja Jarwal - Makkah', 'Bagala KAKIA', 'Hotel One', 'Hotel Two'] as $name) {
            $this->master('ledger', $name, 'Khadim Customers');
        }
        $this->app->forgetScopedInstances();
        $this->place($this->jarwal, 'Bakala')->assertNoContent();
        $in = fn (SalesArea $area): array => TallyMaster::query()->whereIn('tally_masters.guid', $area->customers()->select('tally_guid'))->orderBy('name')->pluck('name')->all();

        $this->artisan('sales:divide-customers', ['--by' => $user->email, '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('sales_area_customers', 1);

        foreach ([1, 2] as $time) {
            $this->artisan('sales:divide-customers', ['--by' => $user->email])->expectsOutputToContain('Noman 1')->assertSuccessful();
            $this->assertSame(['Bagala KAKIA', 'Corner', 'Hotel One'], $in($this->makkah), "Time $time");
            $this->assertSame(['Bakala', 'Hotel Two', 'Talaja Jarwal - Makkah'], $in($this->jarwal));
        }
    }

    private function khadimHas(SalesArea ...$areas): void
    {
        $this->assign($areas, 'Khadim', '2026-12-01')->assertNoContent();
    }

    /** @param  array<int, SalesArea>  $areas */
    private function assign(array $areas, string $salesman, string $from): TestResponse
    {
        return $this->postJson('/api/v1/sales-areas/assignments', ['area_ids' => array_column($areas, 'id'), 'salesman' => $salesman, 'from_date' => $from]);
    }

    /** @param  array<int, SalesArea>  $areas */
    private function cover(array $areas, string $salesman, string $from, string $to): TestResponse
    {
        return $this->postJson('/api/v1/sales-areas/covers', ['area_ids' => array_column($areas, 'id'), 'salesman' => $salesman, 'from_date' => $from, 'to_date' => $to]);
    }

    private function place(?SalesArea $area, string ...$customers): TestResponse
    {
        return $this->postJson('/api/v1/sales-areas/customers', ['area_id' => $area?->id, 'customers' => array_map(fn (string $name): string => "ledger-$name", $customers)]);
    }

    private function history(): Collection
    {
        return collect($this->getJson('/api/v1/sales-areas/assignments')->assertOk()->json('assignments'));
    }

    private function commission(): Collection
    {
        return collect($this->getJson('/api/v1/reports/recovery/commission?month=2026-12')->assertOk()->json('salesmen'))->keyBy('salesman');
    }

    /**
     * @param  array<string, string>  $customers  Amount by customer
     * @return array<string, mixed>
     */
    private function entry(string $guid, string $type, string $date, array $customers, string $other, string $discount = '0'): array
    {
        $lines = collect($customers)->map(fn (string $amount, string $name): array => ['ledger_name' => $name, 'amount_raw' => $amount])->values();
        $total = array_sum($customers);
        $lines->push(['ledger_name' => $other, 'amount_raw' => (string) -($total - (float) $discount)]);
        if ($discount !== '0') {
            $lines->push(['ledger_name' => 'Discount', 'amount_raw' => "-$discount"]);
        }

        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => $type, 'voucher_number' => strtoupper($guid),
            'voucher_date' => $date, 'party_ledger' => array_key_first($customers), 'amount_raw' => (string) $total,
            'payload' => ['is_optional' => false, 'ledger_entries' => $lines->all(), 'inventory_entries' => []],
        ];
    }
}
