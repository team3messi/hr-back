<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** Every authorized read or action written to complaint_access_logs (§13.2-7). */
enum ComplaintAccessAction: string
{
    case Viewed = 'viewed';
    case Filed = 'filed';
    case AttachmentUploaded = 'attachment_uploaded';
    case AttachmentDownloaded = 'attachment_downloaded';
    case MessagePosted = 'message_posted';
    case LevelRaised = 'level_raised';
    case Forwarded = 'forwarded';
    case Taken = 'taken';
    case Assigned = 'assigned';
    case Escalated = 'escalated';
    case Closed = 'closed';
    case Disclosed = 'disclosed';
    case AccessLogViewed = 'access_log_viewed';
}
