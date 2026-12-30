<?php

namespace Tests\Feature\ImportExport;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ShipmentSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = fn (string $name) => Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'type' => 'branch']);
        [$riyadh, $jeddah, $dammam] = [$branch('Riyadh'), $branch('Jeddah'), $branch('Dammam')];

        $user = User::factory()->create(['branch_id' => $jeddah->id]);
        $user->givePermissionTo(Permission::findOrCreate('shipments.view', 'web'));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        Sanctum::actingAs($user);

        $rows = [
            // supplier, branch, FASAH, status, containers offloaded, containers in all
            'A' => ['Beta', $riyadh, 'F3', 'PARTIALLY_UNLOADED', 1, 3],
            'B' => ['Gamma', $jeddah, null, 'COMPLETE', 2, 2],
            'C' => ['Alpha', $dammam, 'F1', 'PENDING', 0, 1],
        ];

        foreach ($rows as $number => [$supplierName, $at, $fasah, $status, $offloaded, $all]) {
            $shipment = Shipment::create([
                'bl_number' => $number, 'supplier_id' => Supplier::create(['code' => $supplierName, 'name' => $supplierName])->id,
                'company_id' => $company->id, 'branch_id' => $at->id, 'fasah_number' => $fasah, 'status' => $status, 'created_by' => $user->id,
            ]);
            foreach (range(1, $all) as $n) {
                $shipment->containers()->create(['container_number' => "{$number}-{$n}", 'qty_declared' => 10, 'qty_offloaded' => $n <= $offloaded ? 10 : 0]);
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function columns(): array
    {
        return [
            'B/L number' => ['bl_number', 'ABC', 'CBA'],
            'supplier' => ['supplier', 'CAB', 'BAC'],
            'branch' => ['branch', 'CBA', 'ABC'],
            'FASAH number, blank last' => ['fasah_number', 'CAB', 'ACB'],
            'containers offloaded' => ['containers', 'CAB', 'BAC'],
            'status, by progress' => ['status', 'CAB', 'BAC'],
        ];
    }

    #[DataProvider('columns')]
    public function test_the_list_sorts_by_each_column(string $column, string $ascending, string $descending): void
    {
        $listed = fn (string $sort): string => collect($this->getJson("/api/v1/shipments?sort={$sort}")->assertOk()->json('data'))->pluck('bl_number')->implode('');

        $this->assertSame($ascending, $listed($column));
        $this->assertSame($descending, $listed("-{$column}"));
    }
}
