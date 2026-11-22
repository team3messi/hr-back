<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Workflow\Http\Controllers\ApprovalChainController;
use Modules\Workflow\Http\Controllers\ApprovalDecisionController;
use Modules\Workflow\Http\Controllers\ApprovalInboxController;
use Modules\Workflow\Http\Controllers\ApprovalStepController;
use Modules\Workflow\Http\Controllers\DelegationController;
use Modules\Workflow\Http\Controllers\PendingApprovalController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('approvals/inbox', [ApprovalInboxController::class, 'index'])->name('approvals.inbox');
    // Phase 11 dashboard: oversight of pending (overdue) approvals, scoped (DH subtree / requests.view_all), never one's own.
    Route::get('approvals/pending', [PendingApprovalController::class, 'index'])->name('approvals.pending');
    // PDF §1 manager's file: the approval decisions a user made (own; others for requests.view_all or their manager).
    Route::get('approvals/decisions', [ApprovalDecisionController::class, 'index'])->name('approvals.decisions');
    Route::post('approval-steps/{approvalStep}/approve', [ApprovalStepController::class, 'approve'])->whereUuid('approvalStep')->name('approval-steps.approve');
    Route::post('approval-steps/{approvalStep}/reject', [ApprovalStepController::class, 'reject'])->whereUuid('approvalStep')->name('approval-steps.reject');

    Route::get('approval-chains', [ApprovalChainController::class, 'index'])->name('approval-chains.index');
    Route::get('approval-chains/{approvalChain}', [ApprovalChainController::class, 'show'])->whereUuid('approvalChain')->name('approval-chains.show');
    Route::patch('approval-chains/{approvalChain}', [ApprovalChainController::class, 'update'])->whereUuid('approvalChain')->name('approval-chains.update');
    Route::put('approval-chains/{approvalChain}/steps', [ApprovalChainController::class, 'syncSteps'])->whereUuid('approvalChain')->name('approval-chains.steps');

    Route::get('delegations', [DelegationController::class, 'index'])->name('delegations.index');
    Route::post('delegations', [DelegationController::class, 'store'])->name('delegations.store');
    Route::post('delegations/{delegation}/revoke', [DelegationController::class, 'revoke'])->whereUuid('delegation')->name('delegations.revoke');
});
