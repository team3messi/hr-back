<?php

declare(strict_types=1);

return [
    'not_open' => 'This custody is no longer open.',
    'quantity_exceeds_open' => 'The quantity must be more than 0 and at most the quantity still held (:open).',
    'not_awaiting_decision' => 'This return is not a damaged return waiting for a decision.',
    'transfer_partial' => 'Part of this custody was already returned or written off: return the rest instead of transferring it.',
    'transfer_same_holder' => 'This custody is already held by that employee or department.',
    'holder_inactive' => 'The new holder must be an active employee or department.',
    'receiver_not_allowed' => 'For a department, the receiver must be its custody follow-up person or its manager.',
    'count_not_open' => 'This count is no longer open.',
    'count_not_submitted' => 'Only a submitted count can be reviewed.',
    'line_not_in_count' => 'This line does not belong to the count.',
    'count_incomplete' => 'Every line must be counted before submitting.',
    'follower_not_in_department' => 'The follow-up person must be an active employee of this department.',
    'record_not_reportable' => 'Only your own open custody or your department\'s shared custody can be linked.',
];
