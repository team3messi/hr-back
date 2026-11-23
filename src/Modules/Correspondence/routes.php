<?php

declare(strict_types=1);

// Each feature owns one file in routes/ (all mounted under /api/v1).
foreach (glob(__DIR__.'/routes/*.php') ?: [] as $file) {
    require $file;
}
