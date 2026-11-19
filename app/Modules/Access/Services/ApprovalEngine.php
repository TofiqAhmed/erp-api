<?php

namespace App\Modules\Access\Services;

use App\Models\User;
use App\Modules\Access\Models\ApprovalRequest;
use App\Modules\Access\Models\ApprovalRequestAction;
use App\Modules\Access\Models\ApprovalWorkflow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ApprovalEngine
{
    /**
     * Start an approval request against the active workflow for a module,
     * picking the workflow whose amount range covers the given amount.
     */
    public function submit(Model $approvable, User $requester, string $module, ?float $amount = null): ApprovalRequest
    {
        $workflow = ApprovalWorkflow::query()
            ->where('module', $module)
            ->where('is_active', true)
            ->when($amount !== null, fn ($query) => $query
                ->where(fn ($q) => $q->whereNull('min_amount')->orWhere('min_amount', '<=', $amount))
                ->where(fn ($q) => $q->whereNull('max_amount')->orWhere('max_amount', '>=', $amount))
            )
            ->orderBy('id')
            ->firstOrFail();

        return ApprovalRequest::create([
            'approvable_type' => $approvable->getMorphClass(),
            'approvable_id' => $approvable->getKey(),
            'approval_workflow_id' => $workflow->id,
            'current_step_order' => 1,
            'status' => 'pending',
            'requested_by' => $requester->id,
            'requested_at' => now(),
        ]);
    }

    /**
     * Record an approval on the request's current step and advance it,
     * finalizing the request once the final step is approved.
     */
    public function approve(ApprovalRequest $request, User $actor, ?string $comment = null): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $actor, $comment) {
            $step = $request->currentStep();

            ApprovalRequestAction::create([
                'approval_request_id' => $request->id,
                'approval_step_id' => $step->id,
                'actor_user_id' => $actor->id,
                'action' => 'approved',
                'comment' => $comment,
                'acted_at' => now(),
            ]);

            if ($step->is_final) {
                $request->update(['status' => 'approved', 'completed_at' => now()]);
            } else {
                $nextStep = $request->workflow->steps->firstWhere('step_order', $request->current_step_order + 1);
                $request->update(['current_step_order' => $nextStep->step_order]);
            }

            return $request->fresh();
        });
    }

    /**
     * Record a rejection and close the request out.
     */
    public function reject(ApprovalRequest $request, User $actor, ?string $comment = null): ApprovalRequest
    {
        return DB::transaction(function () use ($request, $actor, $comment) {
            $step = $request->currentStep();

            ApprovalRequestAction::create([
                'approval_request_id' => $request->id,
                'approval_step_id' => $step->id,
                'actor_user_id' => $actor->id,
                'action' => 'rejected',
                'comment' => $comment,
                'acted_at' => now(),
            ]);

            $request->update(['status' => 'rejected', 'completed_at' => now()]);

            return $request->fresh();
        });
    }
}
