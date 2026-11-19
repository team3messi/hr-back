<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Models\ApprovalChain;

/**
 * Replaces the steps of a chain (D1, audited). Applies to NEW requests only: submitted requests keep the
 * steps they were snapshotted with.
 */
final class SyncApprovalChainSteps
{
    /**
     * @param  list<array{approver_kind: string, approver_role: string|null, label_ar: string, label_en: string|null, reminder_after_working_days: int|null, escalate_after_working_days: int|null}>  $steps
     */
    public function handle(ApprovalChain $chain, array $steps): ApprovalChain
    {
        DB::transaction(function () use ($chain, $steps): void {
            ApprovalChain::query()->whereKey($chain->id)->lockForUpdate()->first();

            $chain->steps()->get()->each->delete();

            foreach ($steps as $index => $step) {
                $kind = ApproverKind::from($step['approver_kind']);

                $chain->steps()->create([
                    'position' => $index + 1,
                    'approver_kind' => $kind,
                    'approver_role' => $kind === ApproverKind::Role ? $step['approver_role'] : null,
                    'label_ar' => $step['label_ar'],
                    'label_en' => $step['label_en'],
                    'reminder_after_working_days' => $step['reminder_after_working_days'],
                    'escalate_after_working_days' => $kind === ApproverKind::DepartmentManager ? $step['escalate_after_working_days'] : null,
                ]);
            }

            $chain->touch();
        });

        return $chain->load('steps');
    }
}
