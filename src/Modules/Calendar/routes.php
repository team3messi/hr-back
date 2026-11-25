<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Calendar\Http\Controllers\EmployeeScheduleController;
use Modules\Calendar\Http\Controllers\HolidayController;
use Modules\Calendar\Http\Controllers\ScheduleAssignmentController;
use Modules\Calendar\Http\Controllers\ScheduleOverrideController;
use Modules\Calendar\Http\Controllers\WorkingDaysController;
use Modules\Calendar\Http\Controllers\WorkScheduleController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::apiResource('schedules', WorkScheduleController::class)
        ->parameters(['schedules' => 'schedule']);

    Route::apiResource('schedule-assignments', ScheduleAssignmentController::class)
        ->except(['show'])
        ->parameters(['schedule-assignments' => 'assignment']);

    Route::apiResource('schedule-overrides', ScheduleOverrideController::class)
        ->except(['show'])
        ->parameters(['schedule-overrides' => 'override']);
    // H-31: a second person approves a company-wide override covering past dates.
    Route::post('schedule-overrides/{override}/approve', [ScheduleOverrideController::class, 'approve'])->whereUuid('override')->name('schedule-overrides.approve');
    // Owner decision 2026-11-22: reject (an approver) or withdraw (the requester) what waits.
    Route::post('schedule-overrides/{override}/reject', [ScheduleOverrideController::class, 'reject'])->whereUuid('override')->name('schedule-overrides.reject');
    Route::post('schedule-overrides/{override}/withdraw', [ScheduleOverrideController::class, 'withdraw'])->whereUuid('override')->name('schedule-overrides.withdraw');

    Route::apiResource('holidays', HolidayController::class)
        ->except(['show']);

    Route::get('calendar/working-days', WorkingDaysController::class)->name('calendar.working-days');
    Route::get('employees/{employee}/schedule', EmployeeScheduleController::class)->middleware('visible:employee')->name('employees.schedule');
});
