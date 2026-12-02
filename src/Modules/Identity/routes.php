<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Identity\Http\Controllers\AuthController;
use Modules\Identity\Http\Controllers\EmailChangeController;
use Modules\Identity\Http\Controllers\PasswordResetController;
use Modules\Identity\Http\Controllers\PasswordResetRequestController;
use Modules\Identity\Http\Controllers\PermissionController;
use Modules\Identity\Http\Controllers\RoleController;
use Modules\Identity\Http\Controllers\UserController;

Route::prefix('auth')->group(function (): void {
    Route::post('login', [AuthController::class, 'login'])->name('auth.login');
    // No Bearer token: authenticated by the HttpOnly refresh cookie.
    Route::post('refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1')->name('auth.refresh');
    // Bearer token OR refresh cookie (an expired access token must not block logging out).
    Route::post('logout', [AuthController::class, 'logout'])->middleware('throttle:30,1')->name('auth.logout');
    Route::middleware('throttle:6,1')->group(function (): void {
        Route::post('forgot-password', [PasswordResetController::class, 'forgot'])->name('auth.forgot-password');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->name('auth.reset-password');
        Route::post('confirm-email', [EmailChangeController::class, 'confirm'])->name('auth.confirm-email'); // G-41
    });

    // Reachable while the temporary password is still unchanged (no account.usable).
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('logout-all', [AuthController::class, 'logoutAll'])->name('auth.logout-all');
        Route::get('me', [AuthController::class, 'me'])->name('auth.me');
        Route::patch('me/locale', [AuthController::class, 'updateLocale'])->name('auth.me.locale');
        Route::post('change-password', [AuthController::class, 'changePassword'])->name('auth.change-password');
        Route::post('change-email', [AuthController::class, 'changeEmail'])->middleware(['account.usable', 'throttle:6,1'])->name('auth.change-email'); // V49
    });
});

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    // H-01: resets for accounts without an email, approved by the CEO / Deputy CEO.
    Route::get('password-reset-requests', [PasswordResetRequestController::class, 'index'])->name('password-reset-requests.index');
    Route::whereUuid('passwordResetRequest')->group(function (): void {
        Route::post('password-reset-requests/{passwordResetRequest}/approve', [PasswordResetRequestController::class, 'approve'])->name('password-reset-requests.approve');
        Route::post('password-reset-requests/{passwordResetRequest}/reject', [PasswordResetRequestController::class, 'reject'])->name('password-reset-requests.reject');
        Route::post('password-reset-requests/{passwordResetRequest}/cancel', [PasswordResetRequestController::class, 'cancel'])->name('password-reset-requests.cancel');
    });

    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::post('users/{user}/temporary-password', [UserController::class, 'issueTemporaryPassword'])
        ->name('users.temporary-password');
    Route::put('users/{user}/roles', [UserController::class, 'syncRoles'])->name('users.roles');
    Route::get('users/{user}', [UserController::class, 'show'])->whereUuid('user')->name('users.show');
    Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->whereUuid('user')->name('users.deactivate');
    Route::post('users/{user}/activate', [UserController::class, 'activate'])->whereUuid('user')->name('users.activate');

    Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
    Route::put('roles/{role}/permissions', [RoleController::class, 'syncPermissions'])->name('roles.permissions');
    Route::get('permissions', [PermissionController::class, 'index'])->name('permissions.index');
});
