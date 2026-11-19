<?php

declare(strict_types=1);

/*
| Attendance API routes (/api/v1). Each feature owns one file in routes/ (all loaded here), so parallel workers never
| edit the same routes file. routes/device-push.php is NOT loaded here: it's mounted at the root by the provider.
*/

foreach (glob(__DIR__.'/routes/*.php') ?: [] as $file) {
    if (basename($file) !== 'device-push.php') {
        require $file;
    }
}
