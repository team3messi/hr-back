<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

/** The validated rooms import (RoomImportValidator::plan): apply only when errors is empty. */
final readonly class RoomImportPlan
{
    /**
     * @param  list<ImportRowError>  $errors
     * @param  list<PlannedRoom>  $rooms
     */
    public function __construct(
        public array $errors,
        public array $rooms,
    ) {}
}
