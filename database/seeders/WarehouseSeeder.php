<?php

namespace Database\Seeders;

use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Seeder;

class WarehouseSeeder extends Seeder
{
    /**
     * Run the database seeds. One main warehouse per branch.
     */
    public function run(): void
    {
        Branch::all()->each(function (Branch $branch) {
            Warehouse::create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'name' => "{$branch->name} Warehouse",
                'city' => $branch->city,
            ]);
        });
    }
}
