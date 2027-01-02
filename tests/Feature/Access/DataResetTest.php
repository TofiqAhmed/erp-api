<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DataResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Supplier::create(['code' => 'SUP-TEST', 'name' => 'Test Supplier']);
        UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag']);
        DB::table('document_number_counters')->delete();
        User::factory()->create();
        Storage::disk('local')->put('purchase-order-documents/1/a.pdf', 'x');
    }

    public function test_the_command_empties_the_data_after_asking(): void
    {
        $this->artisan('data:reset-transactions')->expectsConfirmation('Are you sure you want to run this command?', 'no')->assertFailed();
        Storage::disk('local')->assertExists('purchase-order-documents/1/a.pdf');

        $this->artisan('data:reset-transactions', ['--force' => true])->assertSuccessful();
        Storage::disk('local')->assertMissing('purchase-order-documents/1/a.pdf');
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_no_web_address_deletes_data(): void
    {
        config(['app.data_reset_key' => 'test-key']);

        $this->getJson('/api/v1/system/reset-data?key=test-key')->assertNotFound();
    }
}
