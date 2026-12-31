<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/**
 * Zones 1 to 18 and their locations, not yet put together, are there from the
 * first deploy. Does nothing where there are zones already, or no Tally data:
 * sales:load-zones can then be run by hand once Tally has reported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Artisan::call('sales:load-zones');
    }

    public function down(): void {}
};
