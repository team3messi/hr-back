<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

/** Values from devices are untrusted: logged as valid UTF-8 without control characters, at most 200 characters. */
final class DevicePushLog
{
    public const int MAX_LENGTH = 200;

    public static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '?', mb_scrub($value, 'UTF-8')) ?? '';

        return mb_substr($value, 0, self::MAX_LENGTH);
    }
}
