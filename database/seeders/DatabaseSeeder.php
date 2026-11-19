<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Region;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);
        $this->call(OrganizationSeeder::class);
        $this->call(ProcurementSeeder::class);
        $this->call(ApprovalWorkflowSeeder::class);
        $this->call(WarehouseSeeder::class);

        $middleEast = Region::where('code', 'MEA')->firstOrFail();
        $ksaCompany = Company::where('name', 'Reham Food KSA')->firstOrFail();
        $jeddah = Branch::where('code', 'KSA-JED')->firstOrFail();
        $saudiArabia = $ksaCompany->country_id;

        $this->makeUser('Super Admin', 'admin@rehamfood.test', 'Super Admin', ['scope_type' => 'global']);

        $this->makeUser('Nasser Al-Dosari', 'company.admin@rehamfood.test', 'Company Admin',
            ['scope_type' => 'company', 'scope_id' => $ksaCompany->id], companyId: $ksaCompany->id);

        $this->makeUser('Reem Al-Harbi', 'regional.director@rehamfood.test', 'Regional Director',
            ['scope_type' => 'region', 'scope_id' => $middleEast->id]);

        $this->makeUser('Khalid Al-Qahtani', 'country.manager@rehamfood.test', 'Country Manager',
            ['scope_type' => 'country', 'scope_id' => $saudiArabia], companyId: $ksaCompany->id);

        $this->makeUser('Faisal Noor', 'branch.manager@rehamfood.test', 'Branch Manager',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Ahmed Khan', 'procurement.officer@rehamfood.test', 'Procurement/Import Officer',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Usman Tariq', 'warehouse.officer@rehamfood.test', 'Warehouse/Logistics Officer',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Sara Al-Mutairi', 'finance.viewer@rehamfood.test', 'Finance Viewer',
            ['scope_type' => 'company', 'scope_id' => $ksaCompany->id], companyId: $ksaCompany->id);

        $this->makeUser('Lina Al-Shehri', 'sales.executive@rehamfood.test', 'Sales Executive',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Mona Al-Zahrani', 'invoicing.officer@rehamfood.test', 'Sales Invoicing & Cash Officer',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Bilal Hussain', 'warehouse.staff@rehamfood.test', 'Warehouse Staff',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Tariq Mehmood', 'driver@rehamfood.test', 'Driver',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);

        $this->makeUser('Shahid Iqbal', 'loader@rehamfood.test', 'Loader',
            ['scope_type' => 'branch', 'scope_id' => $jeddah->id], companyId: $ksaCompany->id, branchId: $jeddah->id);
    }

    /**
     * @param  array{scope_type: string, scope_id?: int}  $scope
     */
    private function makeUser(string $name, string $email, string $role, array $scope, ?int $companyId = null, ?int $branchId = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'company_id' => $companyId,
            'branch_id' => $branchId,
        ]);

        $user->assignRole($role);

        OrgScopeAssignment::create([
            'user_id' => $user->id,
            'scope_type' => $scope['scope_type'],
            'scope_id' => $scope['scope_id'] ?? null,
        ]);

        return $user;
    }
}
