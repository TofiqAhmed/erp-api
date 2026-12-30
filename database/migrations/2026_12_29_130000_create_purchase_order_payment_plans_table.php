<?php

use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The day a supplier is really going to be paid, which may be before or after
 * the day agreed, and the permission to plan it. Only Super Admin starts with
 * it; other roles get it on the Roles page.
 */
return new class extends Migration
{
    private const PERMISSION = 'purchase-orders.plan-payments';

    public function up(): void
    {
        Schema::create('purchase_order_payment_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            // In the order's own currency, same as purchase_order_payments.amount.
            $table->decimal('amount', 18, 2);
            $table->date('planned_date')->index();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            // The payment that carried it out; removing that payment reopens the plan.
            $table->foreignId('purchase_order_payment_id')->nullable()
                ->constrained('purchase_order_payments', indexName: 'payment_plans_payment_id_foreign')->nullOnDelete();
            $table->timestamp('reminded_day_before_at')->nullable();
            $table->timestamp('reminded_on_day_at')->nullable();
            $table->timestamps();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate(self::PERMISSION, 'web');
        Role::query()->where('name', 'Super Admin')->get()->each(fn (Role $role) => $role->givePermissionTo($permission));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        BranchRolePermission::query()->get()->each(fn (BranchRolePermission $list) => $list->update([
            'permissions' => array_values(array_diff($list->permissions, [self::PERMISSION])),
        ]));
        Permission::query()->where('name', self::PERMISSION)->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('purchase_order_payment_plans');
    }
};
