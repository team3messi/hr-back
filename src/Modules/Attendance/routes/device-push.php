<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\DevicePushController;

/*
| ZKTeco ADMS push protocol, mounted at the ROOT (http(s)://<server>/iclock/...) by AttendanceServiceProvider,
| with throttle:600,1 and no token: devices are authenticated by serial number + IP allow-list (T8).
| Some firmware versions use the old ".aspx" paths, so both spellings are accepted.
*/

foreach (['', '.aspx'] as $suffix) {
    Route::get("iclock/cdata{$suffix}", [DevicePushController::class, 'handshake']);
    Route::post("iclock/cdata{$suffix}", [DevicePushController::class, 'receive']);
    Route::get("iclock/getrequest{$suffix}", [DevicePushController::class, 'pollCommands']);
    Route::post("iclock/devicecmd{$suffix}", [DevicePushController::class, 'commandResult']);
}
