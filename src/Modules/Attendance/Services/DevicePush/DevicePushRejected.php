<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

use Illuminate\Http\Response;
use RuntimeException;

/**
 * A rejected ADMS request (T8). The device (or whoever probes the endpoint) always gets the same plain-text
 * 403 "ERROR", so it can't tell an unknown serial from a wrong IP; the reason is only in the warning log.
 */
final class DevicePushRejected extends RuntimeException
{
    public const string BODY = 'ERROR';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function render(): Response
    {
        return response(self::BODY, Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
