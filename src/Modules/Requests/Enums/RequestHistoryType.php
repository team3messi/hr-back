<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

/** The request kinds in an employee's request history (§1 employee file). Complaints are never part of it. */
enum RequestHistoryType: string
{
    case Leave = 'leave';
    case HourlyLeave = 'hourly_leave';
    case AdministrativeNeed = 'administrative_need';
    case ItemRequest = 'item_request';
    case FingerprintCorrection = 'fingerprint_correction';
    case Memo = 'memo';
    case FaultReport = 'fault_report';

    /** The morph alias of the subject (approval instances, deep links). */
    public function morphAlias(): string
    {
        return match ($this) {
            self::Leave, self::HourlyLeave => 'leave_request',
            default => $this->value,
        };
    }

    /** The hr-front path of a row. */
    public function path(string $id): string
    {
        return match ($this) {
            self::ItemRequest => "/store/requests/{$id}",
            self::FaultReport => "/fault-reports/{$id}",
            default => "/requests/{$this->morphAlias()}/{$id}",
        };
    }
}
