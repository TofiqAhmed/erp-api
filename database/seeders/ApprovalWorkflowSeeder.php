<?php

namespace Database\Seeders;

use App\Modules\Access\Models\ApprovalWorkflow;
use Illuminate\Database\Seeder;

class ApprovalWorkflowSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $workflow = ApprovalWorkflow::create([
            'module' => 'purchase_orders',
            'name' => 'Standard Purchase Order Approval',
            'is_active' => true,
        ]);

        // Single step, no fixed approver_role_id: any role holding
        // purchase-orders.approve within the requester's branch may act on it.
        $workflow->steps()->create([
            'step_order' => 1,
            'is_final' => true,
        ]);
    }
}
