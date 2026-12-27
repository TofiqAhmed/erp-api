<?php

namespace Tests\Feature\TallySync;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class TallyLedgerRenameTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const COMMISSION = '/api/v1/reports/recovery/commission?month=2026-11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->master('voucher_type', 'Bank Receipt', 'Receipt');

        foreach (['Sundry Debtors' => 'Current Assets', 'Khadim Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Bank Accounts' => 'Current Assets'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        foreach (['Khadim Recovery' => 'Cash Recovery', 'Noman Recovery' => 'Cash Recovery', 'AL RAJHI BANK' => 'Bank Accounts', 'Mataam' => 'Khadim Customers', 'Bakala' => 'Noman Customers'] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }

        $this->send([
            $this->entry('s-1', 'E CREDIT INVOICE', '2026-11-02', 'Mataam', '-9000.00'),
            $this->entry('r-1', 'Bank Receipt', '2026-11-16', 'Mataam', '4000.00'),
            $this->entry('r-2', 'Bank Receipt', '2026-11-17', 'Bakala', '300.00'),
        ]);
    }

    public function test_a_renamed_customers_sales_and_receipts_stay_in_the_reports(): void
    {
        $this->rename(['Mataam' => 'Mataam Hi Riyan']);
        // Sent late, still with the old name.
        $this->send([$this->entry('r-3', 'Bank Receipt', '2026-11-28', 'Mataam', '2415.00')]);

        $this->assertKhadim(9000, 6415);
        $this->assertDatabaseMissing('tally_ledger_postings', ['ledger_name' => 'Mataam']);
        $this->assertDatabaseMissing('tally_vouchers', ['party_ledger' => 'Mataam']);
        $this->assertDatabaseMissing('tally_sales', ['party_ledger' => 'Mataam']);
        $this->getJson('/api/v1/reports/recovery?from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertJsonPath('customers.0.customer', 'Mataam Hi Riyan')
            ->assertJsonPath('customers.0.bank', 6415);

        $this->artisan('tally-sync:rebuild-postings')->assertSuccessful();
        $this->assertKhadim(9000, 6415);
    }

    public function test_two_ledgers_that_swap_names_keep_their_own_vouchers(): void
    {
        $this->rename(['Mataam' => 'Bakala', 'Bakala' => 'Mataam']);

        $this->assertEquals(-5000, DB::table('tally_ledger_postings')->where('ledger_name', 'Bakala')->sum('amount'));
        $this->assertEquals(300, DB::table('tally_ledger_postings')->where('ledger_name', 'Mataam')->sum('amount'));
    }

    public function test_a_name_changed_before_names_were_kept_can_be_told(): void
    {
        TallyMaster::query()->where('entity', 'ledger')->where('name', 'Mataam')->update(['name' => 'Mataam Hi Riyan']);
        $this->assertKhadim(0, 0);

        $this->artisan('tally-sync:ledger-renamed', ['old' => 'Bakala', 'new' => 'Mataam Hi Riyan'])->assertFailed();
        $this->artisan('tally-sync:ledger-renamed', ['old' => 'Mataam', 'new' => 'Nobody'])->assertFailed();
        $this->artisan('tally-sync:ledger-renamed', ['old' => 'Matam', 'new' => 'Mataam Hi Riyan'])->assertFailed();
        $this->artisan('tally-sync:ledger-renamed', ['old' => 'Mataam', 'new' => 'Mataam Hi Riyan'])->assertSuccessful();

        $this->assertKhadim(9000, 4000);
    }

    private function assertKhadim(float $sales, float $recovery): void
    {
        $this->actingAsUserOf(null, 'reports.recovery');
        $row = collect($this->getJson(self::COMMISSION)->assertOk()->json('salesmen'))->firstWhere('salesman', 'Khadim');
        $this->assertEquals([$sales, $recovery], [$row['sales'] ?? 0, $row['recovery'] ?? 0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $guid, string $type, string $date, string $customer, string $amount): array
    {
        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => $type, 'voucher_number' => $guid,
            'voucher_date' => $date, 'party_ledger' => $customer, 'amount_raw' => $amount,
            'payload' => ['is_optional' => false, 'inventory_entries' => [], 'ledger_entries' => [
                ['ledger_name' => $customer, 'amount_raw' => $amount],
                ['ledger_name' => 'AL RAJHI BANK', 'amount_raw' => (string) -(float) $amount],
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $names  The new name by the old one
     */
    private function rename(array $names): void
    {
        $records = [];

        foreach ($names as $old => $new) {
            $records[] = ['guid' => "ledger-$old", 'alter_id' => 9, 'name' => $new, 'parent' => $old === 'Mataam' ? 'Khadim Customers' : 'Noman Customers', 'payload' => ['x' => 1]];
        }

        $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'entity' => 'ledger', 'records' => $records,
        ], ['Authorization' => 'Bearer '.$this->token])->assertOk();
    }
}
