<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\AttendanceDeviceController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('attendance/devices', [AttendanceDeviceController::class, 'index'])->name('attendance.devices.index');
    Route::post('attendance/devices', [AttendanceDeviceController::class, 'store'])->name('attendance.devices.store');
    Route::get('attendance/devices/{device}', [AttendanceDeviceController::class, 'show'])->whereUuid('device')->name('attendance.devices.show');
    Route::patch('attendance/devices/{device}', [AttendanceDeviceController::class, 'update'])->whereUuid('device')->name('attendance.devices.update');
    Route::post('attendance/devices/{device}/approve', [AttendanceDeviceController::class, 'approve'])->whereUuid('device')->name('attendance.devices.approve');
});
