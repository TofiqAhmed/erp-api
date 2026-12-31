<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A location can be taken out of its zone and wait for another one. It then
 * needs a company of its own, which was the zone's until now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_areas', function (Blueprint $table): void {
            $table->string('company_name')->default('')->after('id')->index();
        });
        DB::table('sales_areas')->update([
            'company_name' => DB::raw('(select company_name from sales_zones where sales_zones.id = sales_areas.sales_zone_id)'),
        ]);
        Schema::table('sales_areas', function (Blueprint $table): void {
            $table->unsignedBigInteger('sales_zone_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('sales_areas')->whereNull('sales_zone_id')->exists()) {
            throw new RuntimeException('Put every location in a zone first.');
        }

        Schema::table('sales_areas', function (Blueprint $table): void {
            $table->unsignedBigInteger('sales_zone_id')->nullable(false)->change();
        });
        Schema::table('sales_areas', function (Blueprint $table): void {
            $table->dropIndex(['company_name']);
            $table->dropColumn('company_name');
        });
    }
};
