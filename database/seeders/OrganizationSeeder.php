<?php

namespace Database\Seeders;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Region;
use Illuminate\Database\Seeder;

class OrganizationSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $sar = Currency::create(['code' => 'SAR', 'name' => 'Saudi Riyal', 'symbol' => 'SAR', 'decimal_places' => 2]);
        $aed = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED', 'decimal_places' => 2]);
        $gbp = Currency::create(['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£', 'decimal_places' => 2]);
        Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2]);

        $middleEast = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $europe = Region::create(['code' => 'EUR', 'name' => 'Europe']);

        $saudiArabia = Country::create([
            'iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia',
            'region_id' => $middleEast->id, 'default_currency_id' => $sar->id, 'phone_code' => '+966',
        ]);
        $uae = Country::create([
            'iso2' => 'AE', 'iso3' => 'ARE', 'name' => 'United Arab Emirates',
            'region_id' => $middleEast->id, 'default_currency_id' => $aed->id, 'phone_code' => '+971',
        ]);
        $uk = Country::create([
            'iso2' => 'GB', 'iso3' => 'GBR', 'name' => 'United Kingdom',
            'region_id' => $europe->id, 'default_currency_id' => $gbp->id, 'phone_code' => '+44',
        ]);

        $ksaCompany = Company::create([
            'region_id' => $middleEast->id, 'country_id' => $saudiArabia->id,
            'name' => 'Reham Food KSA', 'legal_name' => 'Reham Food Trading Co. (KSA)', 'is_active' => true,
        ]);
        $uaeCompany = Company::create([
            'region_id' => $middleEast->id, 'country_id' => $uae->id,
            'name' => 'Reham Food UAE', 'legal_name' => 'Reham Food Trading FZE (UAE)', 'is_active' => true,
        ]);
        $ukCompany = Company::create([
            'region_id' => $europe->id, 'country_id' => $uk->id,
            'name' => 'Reham Food UK', 'legal_name' => 'Reham Food Trading Ltd (UK)', 'is_active' => true,
        ]);

        $branches = [
            Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Riyadh HQ', 'code' => 'KSA-RUH', 'city' => 'Riyadh', 'type' => 'hq']),
            Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Jeddah Branch', 'code' => 'KSA-JED', 'city' => 'Jeddah', 'type' => 'branch']),
            Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Dammam Branch', 'code' => 'KSA-DMM', 'city' => 'Dammam', 'type' => 'branch']),
            Branch::create(['company_id' => $uaeCompany->id, 'country_id' => $uae->id, 'name' => 'Dubai Branch', 'code' => 'UAE-DXB', 'city' => 'Dubai', 'type' => 'branch']),
            Branch::create(['company_id' => $ukCompany->id, 'country_id' => $uk->id, 'name' => 'London Branch', 'code' => 'UK-LON', 'city' => 'London', 'type' => 'branch']),
        ];

        foreach ($branches as $branch) {
            Department::create(['branch_id' => $branch->id, 'code' => 'PURCHASE', 'name' => 'Purchase / Import']);
            Department::create(['branch_id' => $branch->id, 'code' => 'WAREHOUSE', 'name' => 'Warehouse / Logistics']);
            Department::create(['branch_id' => $branch->id, 'code' => 'SALES', 'name' => 'Sales']);
            Department::create(['branch_id' => $branch->id, 'code' => 'FINANCE', 'name' => 'Finance / Accounts']);
        }
    }
}
