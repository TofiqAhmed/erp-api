<?php

namespace Tests\Feature\Hr;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\EmployeeDocument;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeAccountAndDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:5173';

    private Branch $jeddah;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-06-15');
        // The operational roles come from the seeder, not the migrations.
        Role::findOrCreate('Warehouse Staff', 'web');
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
    }

    private function actingAsHr(bool $canCreateUsers = true): User
    {
        $user = User::factory()->create();
        $user->assignRole('Human Resource');

        if ($canCreateUsers) {
            $user->givePermissionTo(Permission::findOrCreate('organization.manage-users', 'web'));
        }

        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global', 'scope_id' => null]);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'branch_id' => $this->jeddah->id, 'employee_code' => 'E-1', 'name' => 'Ali Khan', 'is_saudi' => false,
            'joining_date' => '2020-01-01', 'basic_salary' => 5000, ...$overrides,
        ];
    }

    public function test_an_employee_keeps_the_iqama_expiry_and_how_many_days_are_left(): void
    {
        $this->actingAsHr();

        $id = $this->postJson('/api/v1/hr/employees', $this->payload(['iqama_expiry_date' => '2026-07-15']))
            ->assertCreated()->json('data.id');

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.iqama_expiry_date', '2026-07-15')
            ->assertJsonPath('data.iqama_days_left', 30)
            ->assertJsonPath('data.status', 'active');
    }

    public function test_a_login_is_created_with_the_employee_and_it_can_sign_in(): void
    {
        $this->actingAsHr();

        $id = $this->postJson('/api/v1/hr/employees', $this->payload([
            'email' => 'ali@example.test', 'create_login' => true, 'password' => 'Secret#123', 'role' => 'Warehouse Staff',
        ]))->assertCreated()->json('data.id');

        $employee = Employee::findOrFail($id);
        $user = User::where('email', 'ali@example.test')->firstOrFail();
        $this->assertSame($user->id, $employee->user_id);
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->hasRole('Warehouse Staff'));
        $this->assertSame($this->jeddah->id, $user->branch_id);
        $this->assertDatabaseHas('org_scope_assignments', ['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.login.email', 'ali@example.test')
            ->assertJsonPath('data.login.role', 'Warehouse Staff')
            ->assertJsonPath('data.login.is_active', true);

        $this->app['auth']->forgetGuards();
        Auth::shouldUse('web');
        $this->withHeader('Origin', self::ORIGIN)->getJson('/sanctum/csrf-cookie');
        $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/v1/login', ['email' => 'ali@example.test', 'password' => 'Secret#123'])
            ->assertOk()
            ->assertJsonPath('user.email', 'ali@example.test');
    }

    public function test_a_login_needs_an_email_password_and_role_and_the_right_to_add_users(): void
    {
        $this->actingAsHr();
        $this->postJson('/api/v1/hr/employees', $this->payload(['create_login' => true]))
            ->assertJsonValidationErrors(['email', 'password', 'role']);

        User::factory()->create(['email' => 'taken@example.test']);
        $this->postJson('/api/v1/hr/employees', $this->payload(['email' => 'taken@example.test', 'create_login' => true, 'password' => 'Secret#123', 'role' => 'Warehouse Staff']))
            ->assertJsonValidationErrors(['email']);
        $this->assertDatabaseCount('hr_employees', 0);

        $this->actingAsHr(canCreateUsers: false);
        $this->postJson('/api/v1/hr/employees', $this->payload(['email' => 'ali@example.test', 'create_login' => true, 'password' => 'Secret#123', 'role' => 'Warehouse Staff']))
            ->assertForbidden();
    }

    public function test_hr_cannot_give_an_employee_the_super_admin_role(): void
    {
        Role::findOrCreate('Super Admin', 'web');
        $this->actingAsHr();
        $login = ['email' => 'boss@example.test', 'password' => 'Secret#123', 'role' => 'Super Admin'];

        $this->postJson('/api/v1/hr/employees', $this->payload([...$login, 'create_login' => true]))
            ->assertJsonValidationErrors(['role']);

        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->assertCreated()->json('data.id');
        $this->postJson("/api/v1/hr/employees/{$id}/login", $login)->assertJsonValidationErrors(['role']);
        $this->assertDatabaseMissing('users', ['email' => 'boss@example.test']);
    }

    public function test_a_login_can_be_added_later_to_an_employee_without_one(): void
    {
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->assertCreated()->json('data.id');

        $this->postJson("/api/v1/hr/employees/{$id}/login", ['email' => 'late@example.test', 'password' => 'Secret#123', 'role' => 'Warehouse Staff'])
            ->assertCreated();
        $this->assertNotNull(Employee::findOrFail($id)->user_id);

        $this->postJson("/api/v1/hr/employees/{$id}/login", ['email' => 'again@example.test', 'password' => 'Secret#123', 'role' => 'Warehouse Staff'])
            ->assertJsonValidationErrors(['email']);
    }

    public function test_resigning_switches_off_the_login_and_coming_back_switches_it_on(): void
    {
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload([
            'email' => 'ali@example.test', 'create_login' => true, 'password' => 'Secret#123', 'role' => 'Warehouse Staff',
        ]))->json('data.id');
        $user = User::where('email', 'ali@example.test')->firstOrFail();

        // The last working day is not typed in: resigning stamps today.
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['email' => 'ali@example.test', 'status' => 'resigned']))->assertOk();
        $this->assertSame(today()->toDateString(), Employee::findOrFail($id)->end_date->toDateString());
        $this->assertFalse($user->refresh()->is_active);
        $this->assertSame($user->id, Employee::findOrFail($id)->user_id);

        // Only an active employee can sign in: on leave and inactive cannot.
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['email' => 'ali@example.test', 'status' => 'on_leave']))->assertOk();
        $this->assertFalse($user->refresh()->is_active);
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['email' => 'ali@example.test', 'status' => 'inactive']))->assertOk();
        $this->assertFalse($user->refresh()->is_active);
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['email' => 'ali@example.test', 'status' => 'active']))->assertOk();
        $this->assertTrue($user->refresh()->is_active);
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['email' => 'ali@example.test', 'status' => 'on_leave']))->assertOk();
        $this->assertNull(Employee::findOrFail($id)->end_date);
        $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonPath('data.status', 'on_leave');
    }

    public function test_an_end_date_in_the_past_needs_the_resigned_status(): void
    {
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->json('data.id');

        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['status' => 'active', 'end_date' => '2026-06-01']))
            ->assertJsonValidationErrors(['end_date']);
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['status' => 'active', 'end_date' => '2026-09-01']))->assertOk();
    }

    public function test_several_documents_are_uploaded_privately_and_only_hr_can_fetch_them(): void
    {
        Storage::fake('local');
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->json('data.id');

        $this->post("/api/v1/hr/employees/{$id}/documents", [
            'category' => 'IQAMA',
            'files' => [UploadedFile::fake()->create('iqama.pdf', 120, 'application/pdf'), UploadedFile::fake()->image('passport.jpg')],
        ], ['Accept' => 'application/json'])->assertCreated();

        $documents = $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonCount(2, 'data.documents')->json('data.documents');
        $this->assertSame('IQAMA', $documents[0]['category']);
        $this->assertArrayNotHasKey('path', $documents[0]);
        Storage::disk('local')->assertExists(EmployeeDocument::findOrFail($documents[0]['id'])->path);

        $this->get("/api/v1/hr/employees/{$id}/documents/{$documents[0]['id']}")->assertOk()->assertDownload();

        $this->deleteJson("/api/v1/hr/employees/{$id}/documents/{$documents[0]['id']}")->assertNoContent();
        $this->assertDatabaseCount('hr_employee_documents', 1);

        $this->post("/api/v1/hr/employees/{$id}/documents", ['category' => 'IQAMA', 'files' => [UploadedFile::fake()->create('virus.exe', 10)]], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors(['files.0']);

        // Someone without HR rights can't even see the employee.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/v1/hr/employees/{$id}/documents/{$documents[1]['id']}")->assertNotFound();
    }

    public function test_a_new_employee_gets_the_next_code_in_the_sequence(): void
    {
        $this->actingAsHr();

        $this->getJson('/api/v1/hr/employees/next-code')->assertOk()->assertJsonPath('data.employee_code', 'RFT-EMP-001');

        $first = $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => null]))->assertCreated()->json('data.id');
        $second = $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => '']))->assertCreated()->json('data.id');
        $this->assertSame('RFT-EMP-001', Employee::findOrFail($first)->employee_code);
        $this->assertSame('RFT-EMP-002', Employee::findOrFail($second)->employee_code);

        // A code typed in another format doesn't disturb the sequence; a typed RFT code moves it on.
        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'OLD-77']))->assertCreated();
        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'RFT-EMP-009']))->assertCreated();
        $this->getJson('/api/v1/hr/employees/next-code')->assertJsonPath('data.employee_code', 'RFT-EMP-010');

        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'RFT-EMP-009']))->assertJsonValidationErrors(['employee_code']);
        $this->putJson("/api/v1/hr/employees/{$first}", $this->payload(['employee_code' => null]))->assertJsonValidationErrors(['employee_code']);
    }

    public function test_the_code_counts_employees_of_every_branch(): void
    {
        $this->actingAsHr();
        $this->postJson('/api/v1/hr/employees', $this->payload(['employee_code' => 'RFT-EMP-005']))->assertCreated();

        // Someone who only sees another branch is still given the next free code.
        $other = Branch::create(['company_id' => $this->jeddah->company_id, 'country_id' => $this->jeddah->country_id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);
        $user = User::factory()->create();
        $user->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $other->id]);
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/hr/employees/next-code')->assertJsonPath('data.employee_code', 'RFT-EMP-006');
    }

    /**
     * A big colourful PNG, like a scanned page: heavy as PNG, light as JPEG.
     */
    private function scan(string $name, int $width, int $height): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, ((int) ($x * 255 / $width) << 16) | ((int) ($y * 255 / $height) << 8) | (int) (($x + $y) * 255 / ($width + $height)));
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'scan');
        imagepng($image, $path, 1);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    public function test_a_large_picture_is_shrunk_and_a_pdf_is_left_alone(): void
    {
        Storage::fake('local');
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->json('data.id');

        $scan = $this->scan('iqama scan.png', 2400, 1600);
        $original = $scan->getSize();
        $pdf = UploadedFile::fake()->create('contract.pdf', 80, 'application/pdf');

        $this->post("/api/v1/hr/employees/{$id}/documents", ['category' => 'IQAMA', 'files' => [$scan, $pdf]], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('uploaded_bytes', $original + $pdf->getSize());

        $documents = EmployeeDocument::query()->where('employee_id', $id)->orderBy('id')->get();
        $picture = $documents[0];
        $this->assertSame('image/jpeg', $picture->mime_type);
        $this->assertSame('iqama scan.jpg', $picture->original_name);
        $this->assertStringEndsWith('.jpg', $picture->path);
        $this->assertLessThan($original / 2, $picture->size);

        // Shrunk to the size limit, same shape.
        [$width, $height] = getimagesizefromstring(Storage::disk('local')->get($picture->path));
        $this->assertSame(2000, $width);
        $this->assertSame(1333, $height);

        $this->assertSame('application/pdf', $documents[1]->mime_type);
        $this->assertSame('contract.pdf', $documents[1]->original_name);
        $this->assertSame(80 * 1024, $documents[1]->size);
    }

    public function test_a_picture_that_would_not_get_smaller_is_kept_as_it_is(): void
    {
        Storage::fake('local');
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->json('data.id');

        // A flat-colour PNG is already tiny; turning it into a JPEG would only grow it.
        $flat = UploadedFile::fake()->image('stamp.png', 300, 200);
        $this->post("/api/v1/hr/employees/{$id}/documents", ['category' => 'OTHER', 'files' => [$flat]], ['Accept' => 'application/json'])->assertCreated();

        $document = EmployeeDocument::query()->where('employee_id', $id)->firstOrFail();
        $this->assertSame('image/png', $document->mime_type);
        $this->assertSame('stamp.png', $document->original_name);
    }

    public function test_a_photo_is_stored_as_a_small_square_and_can_be_viewed_and_removed(): void
    {
        Storage::fake('local');
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload())->json('data.id');

        $this->post("/api/v1/hr/employees/{$id}/photo", ['photo' => UploadedFile::fake()->image('me.png', 1600, 900)], ['Accept' => 'application/json'])
            ->assertCreated();

        $path = Employee::query()->findOrFail($id)->photo_path;
        [$width, $height] = getimagesizefromstring(Storage::disk('local')->get($path));
        $this->assertSame(600, $width);
        $this->assertSame(600, $height);

        $this->get("/api/v1/hr/employees/{$id}/photo")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->getJson("/api/v1/hr/employees/{$id}")->assertJsonPath('data.has_photo', true)->assertJsonMissingPath('data.photo_path');

        $this->deleteJson("/api/v1/hr/employees/{$id}/photo")->assertNoContent();
        Storage::disk('local')->assertMissing($path);
        $this->get("/api/v1/hr/employees/{$id}/photo")->assertNotFound();
    }

    public function test_iqama_and_passport_numbers_are_saved(): void
    {
        $this->actingAsHr();
        $id = $this->postJson('/api/v1/hr/employees', $this->payload(['iqama_number' => '2456789012', 'passport_number' => 'AB1234567', 'passport_expiry_date' => '2030-05-01']))->assertCreated()->json('data.id');

        $this->getJson("/api/v1/hr/employees/{$id}")
            ->assertJsonPath('data.iqama_number', '2456789012')
            ->assertJsonPath('data.passport_number', 'AB1234567')
            ->assertJsonPath('data.passport_expiry_date', '2030-05-01');
        $this->putJson("/api/v1/hr/employees/{$id}", $this->payload(['passport_number' => str_repeat('A', 31)]))->assertJsonValidationErrors(['passport_number']);
    }
}
