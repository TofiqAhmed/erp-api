<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Categories come from Tally stock groups and units from Tally units, so each
 * keeps the GUID of the Tally master it mirrors. A unit's code is its Tally
 * name, and compound ones ("Ctn of 48 Pcs") are longer than ten characters.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            $table->string('tally_guid')->nullable()->unique()->after('id');
        });

        Schema::table('units_of_measure', function (Blueprint $table) {
            $table->string('tally_guid')->nullable()->unique()->after('id');
            $table->string('code', 60)->change();
        });
    }

    public function down(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropUnique(['tally_guid']);
            $table->dropColumn('tally_guid');
        });

        Schema::table('units_of_measure', function (Blueprint $table) {
            $table->dropUnique(['tally_guid']);
            $table->dropColumn('tally_guid');
            $table->string('code', 10)->change();
        });
    }
};
