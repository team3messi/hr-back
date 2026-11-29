<?php

declare(strict_types=1);

return [
    'not_open' => 'This custody is no longer open.',
    'quantity_exceeds_open' => 'The quantity must be more than 0 and at most the quantity still held (:open).',
    'not_awaiting_decision' => 'This return is not a damaged return waiting for a decision.',
    'transfer_partial' => 'Part of this custody was already returned or written off: return the rest instead of transferring it.',
    'transfer_same_holder' => 'This custody is already held by that employee or department.',
    'holder_inactive' => 'The new holder must be an active employee or department.',
    'receiver_not_allowed' => 'For a department, the receiver must be its manager.',
    'count_not_open' => 'This count is no longer open.',
    'count_already_open' => 'This room or department already has an open count.',
    'nothing_to_count' => 'This department holds no shared custody outside rooms to count.',
    'count_file' => [
        'unsupported' => 'Upload an Excel (.xlsx), Word (.docx) or PDF file.',
        'unreadable' => 'The file could not be read.',
        'pdf_no_text' => 'This PDF has no readable text (a scanned picture?). Upload an Excel or Word file, or a PDF saved from a program.',
        'no_rows' => 'No table with an item column and a quantity column was found in the file.',
        'too_many_rows' => 'The file has more than :max rows.',
        'nothing_matched' => 'No row of the file matches an item of this count.',
        'not_stored' => 'The file could not be saved.',
        'reasons' => [
            'item_missing' => 'The item name is empty.',
            'quantity_invalid' => 'The quantity is missing or not a valid number.',
            'item_not_found' => 'No item of this count has this name.',
            'duplicate_item' => 'The item appears more times in the file than in the count.',
            'conditions_conflict' => 'The conditions of this item cannot be combined (each needs a different condition).',
            'condition_unknown' => 'The condition was not understood; the recorded one is kept.',
        ],
    ],
    'count_review_removed' => 'Inventory count review was removed: a submitted count is final.',
    'line_not_in_count' => 'This line does not belong to the count.',
    'count_incomplete' => 'Every line must be counted before submitting.',
    'record_not_reportable' => 'Only your own open custody or your department\'s shared custody can be linked.',
    'import_disputes' => [
        'import_unknown' => 'This import does not exist or has not been applied.',
        'window_closed' => 'Imported custody can only be disputed within :days days of the import.',
        'not_your_import' => 'Only open custody imported in your name (or your department\'s, when you head it) can be disputed, one holder per dispute.',
        'already_disputed' => 'This import summary has already been disputed.',
        'already_decided' => 'This dispute has already been decided.',
        'imported_in_error' => 'Imported in error.',
        'notifications' => [
            'custody_import_dispute_submitted' => ['title' => 'Imported custody disputed', 'body' => ':submitter disputed :lines imported custody line(s).'],
            'custody_import_dispute_rejected' => ['title' => 'Custody dispute rejected', 'body' => 'Your dispute of :lines imported custody line(s) was rejected: the custody stands.'],
            'custody_import_dispute_upheld' => ['title' => 'Custody dispute upheld', 'body' => 'Your dispute of :lines imported custody line(s) was upheld.'],
        ],
    ],
    'rooms' => [
        'department_invalid' => 'The department must exist and be active.',
        'general_outside_hr' => 'A general room must belong to the HR department.',
        'department_has_custody' => 'The room still holds custody: move it before changing the room\'s department.',
    ],
    'split_not_room_custody' => 'Only department custody can be split by condition (not a serial unit).',
    'split_partial' => 'Custody partly returned or written off cannot be split.',
    'split_quantity' => 'The quantity must be more than zero and less than :max.',
    'split_same_condition' => 'Choose another condition than the one the custody has.',
    'registration_not_returnable' => 'Only returnable items can be registered in a room.',
    'room_counts' => [
        'conditions_sum' => 'The quantities per condition must add up to the counted quantity.',
        'sign_too_many' => 'Too many wrong passwords. Try again in a minute.',
        'notifications' => [
            'room_count_differences' => ['title' => 'Room count with differences', 'body' => 'The count of :room was signed with quantity or condition differences. They are recorded on the count; stock and custody are unchanged.'],
            'count_differences' => ['title' => 'Inventory count with differences', 'body' => 'The custody count of :department was completed with quantity or condition differences. They are recorded on the count; stock and custody are unchanged.'],
        ],
    ],
];
