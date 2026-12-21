<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetTallySyncDataTest extends TestCase
{
    use RefreshDatabase;

    private function seedSyncData(): void
    {
        $company = 'Reham Food Trading LLC - (from 1-Jan-26)';
        TallySyncState::query()->create(['company_name' => $company, 'stream' => 'agent', 'last_alter_id' => 5]);
        TallyMaster::query()->create(['company_name' => $company, 'entity' => 'ledger', 'guid' => 'l-1', 'alter_id' => 1, 'name' => 'Cash', 'payload' => [], 'synced_at' => now()]);
        $voucher = TallyVoucher::query()->create(['company_name' => $company, 'guid' => 'v-1', 'alter_id' => 2, 'voucher_type' => 'Payment', 'voucher_date' => '2026-12-01', 'payload' => [], 'synced_at' => now()]);
        DB::table('tally_ledger_postings')->insert(['tally_voucher_id' => $voucher->id, 'company_name' => $company, 'ledger_name' => 'Cash', 'amount_raw' => '-5', 'amount' => -5]);
    }

    public function test_it_empties_every_tally_sync_table_and_nothing_else(): void
    {
        $this->seedSyncData();
        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $tokenUser = User::query()->where('email', 'tally-sync@system.local')->firstOrFail();
        $tokenUser->createToken('agent', ['tally:sync']);
        $usersBefore = User::query()->count();
        $tokensBefore = $tokenUser->tokens()->count();

        $this->artisan('tally-sync:reset', ['--force' => true])->assertSuccessful();

        foreach (['tally_ledger_postings', 'tally_vouchers', 'tally_masters', 'tally_sync_states'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame($tokensBefore, $tokenUser->tokens()->count(), 'the agent keeps its token');
    }

    public function test_it_asks_first_and_changes_nothing_when_told_no(): void
    {
        $this->seedSyncData();

        $this->artisan('tally-sync:reset')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->assertFailed();

        $this->assertSame(1, TallyVoucher::query()->count());
        $this->assertSame(1, DB::table('tally_ledger_postings')->count());
    }
}
