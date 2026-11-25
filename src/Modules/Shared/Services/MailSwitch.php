<?php

declare(strict_types=1);

namespace Modules\Shared\Services;

/**
 * Whether this installation sends email at all (MAIL_ENABLED, config hr.mail.enabled; default off: the client has no
 * email service). Off: no email is queued or sent anywhere; in-app notifications still go out, and nothing that would
 * rely on an emailed link is offered. A missing key counts as off.
 */
final class MailSwitch
{
    public static function enabled(): bool
    {
        return config('hr.mail.enabled') === true;
    }
}
