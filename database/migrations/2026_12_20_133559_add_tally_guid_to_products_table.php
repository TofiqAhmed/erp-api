<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // The Tally stock item this product follows; set by the Tally sync.
            $table->string('tally_guid')->nullable()->unique()->after('part_no');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['tally_guid']);
            $table->dropColumn('tally_guid');
        });
    }
};
