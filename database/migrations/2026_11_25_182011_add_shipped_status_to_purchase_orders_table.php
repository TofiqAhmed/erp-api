<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // MySQL-only: SQLite (used in tests) has no ALTER COLUMN TYPE, and
        // its enum() is just a CHECK constraint that already allows any
        // string value, so no schema change is needed there.
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE purchase_orders MODIFY status ENUM(
                'DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED',
                'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED', 'CANCELLED'
            ) NOT NULL DEFAULT 'DRAFT'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("UPDATE purchase_orders SET status = 'PARTIALLY_SHIPPED' WHERE status = 'SHIPPED'");

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE purchase_orders MODIFY status ENUM(
                'DRAFT', 'PENDING_APPROVAL', 'APPROVED', 'REJECTED',
                'PARTIALLY_SHIPPED', 'COMPLETED', 'CANCELLED'
            ) NOT NULL DEFAULT 'DRAFT'");
        }
    }
};
