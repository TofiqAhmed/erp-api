<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->decimal('exchange_rate_to_sar', 12, 6)->nullable()->after('decimal_places');
            $table->boolean('is_default')->default(false)->after('exchange_rate_to_sar');
        });

        // SAR is the system's base currency — its rate to itself is fixed.
        // USD keeps being the default PO currency, same as the hardcoded
        // behaviour this replaces, with the rate that was hardcoded as the
        // form's starting value.
        DB::table('currencies')->where('code', 'SAR')->update(['exchange_rate_to_sar' => 1]);
        DB::table('currencies')->where('code', 'USD')->update(['exchange_rate_to_sar' => 3.76, 'is_default' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('currencies', function (Blueprint $table) {
            $table->dropColumn(['exchange_rate_to_sar', 'is_default']);
        });
    }
};
