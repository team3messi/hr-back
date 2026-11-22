<?php

declare(strict_types=1);

// Clearance API routes (/api/v1): one file per feature in routes/.
foreach (glob(__DIR__.'/routes/*.php') ?: [] as $file) {
    require $file;
}
