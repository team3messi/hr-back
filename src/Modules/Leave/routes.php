<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Leave\Http\Controllers\BalanceController;
use Modules\Leave\Http\Controllers\EntitlementDefaultController;
use Modules\Leave\Http\Controllers\EntitlementOverrideController;
use Modules\Leave\Http\Controllers\LeaveRequestController;
use Modules\Leave\Http\Controllers\LeaveTypeController;
use Modules\Leave\Http\Controllers\QuoteController;
use Modules\Leave\Http\Controllers\YearEndController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('leave-types', [LeaveTypeController::class, 'index'])->name('leave-types.index');
    Route::post('leave-types', [LeaveTypeController::class, 'store'])->name('leave-types.store');
    Route::patch('leave-types/{leaveType}', [LeaveTypeController::class, 'update'])->whereUuid('leaveType')->name('leave-types.update');
    Route::get('leave-types/{leaveType}/entitlements', [EntitlementDefaultController::class, 'show'])->whereUuid('leaveType')->name('leave-types.entitlements.show');
    Route::put('leave-types/{leaveType}/entitlements', [EntitlementDefaultController::class, 'update'])->whereUuid('leaveType')->name('leave-types.entitlements.update');

    Route::prefix('employees/{employee}')->whereUuid('employee')->middleware('visible:employee')->group(function (): void {
        Route::get('leave-types/available', [LeaveTypeController::class, 'available'])->name('employees.leave-types.available');
        Route::get('leave-entitlements', [EntitlementOverrideController::class, 'index'])->name('employees.leave-entitlements.index');
        Route::post('leave-entitlements', [EntitlementOverrideController::class, 'store'])->name('employees.leave-entitlements.store');
        Route::get('leave-balances', [BalanceController::class, 'index'])->name('employees.leave-balances.index');
        Route::get('leave-balances/history', [BalanceController::class, 'history'])->name('employees.leave-balances.history');
        Route::post('leave-balances/opening', [BalanceController::class, 'opening'])->name('employees.leave-balances.opening');
        Route::post('leave-balances/adjustments', [BalanceController::class, 'adjust'])->name('employees.leave-balances.adjust');
        Route::get('leave-year-end', [YearEndController::class, 'index'])->name('employees.leave-year-end.index');
        Route::put('leave-year-end/{leaveType}', [YearEndController::class, 'choose'])->whereUuid('leaveType')->name('employees.leave-year-end.choose');
    });

    Route::delete('leave-entitlements/{entitlement}', [EntitlementOverrideController::class, 'destroy'])->whereUuid('entitlement')->name('leave-entitlements.destroy');
    Route::get('leave-balances', [BalanceController::class, 'team'])->name('leave-balances.team');
    Route::post('leave-requests/quote', QuoteController::class)->name('leave-requests.quote');
    Route::get('leave-requests', [LeaveRequestController::class, 'index'])->name('leave-requests.index');
    Route::post('leave-requests', [LeaveRequestController::class, 'store'])->name('leave-requests.store');
    Route::prefix('leave-requests/{leaveRequest}')->whereUuid('leaveRequest')->middleware('visible:leaveRequest')->group(function (): void {
        Route::get('/', [LeaveRequestController::class, 'show'])->name('leave-requests.show');
        Route::post('withdraw', [LeaveRequestController::class, 'withdraw'])->name('leave-requests.withdraw');
        Route::post('cancel', [LeaveRequestController::class, 'cancel'])->name('leave-requests.cancel');
        Route::post('shorten', [LeaveRequestController::class, 'shorten'])->name('leave-requests.shorten');
        Route::post('attachments', [LeaveRequestController::class, 'attach'])->name('leave-requests.attachments.store');
    });
    Route::get('leave-payouts', [YearEndController::class, 'payouts'])->name('leave-payouts.index');
    Route::post('leave-payouts/{payout}/approve', [YearEndController::class, 'approve'])->whereUuid('payout')->name('leave-payouts.approve');
    Route::post('leave-payouts/{payout}/reject', [YearEndController::class, 'reject'])->whereUuid('payout')->name('leave-payouts.reject');
    Route::get('leave-calendar', [LeaveRequestController::class, 'calendar'])->name('leave-calendar');
});
