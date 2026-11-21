<?php

declare(strict_types=1);

return [
    'empty_file' => 'The file has no rows.',
    'unknown_format' => 'The file format could not be detected. Upload a ZKTeco attendance log (attlog) or a CSV with the header fingerprint_id,punched_at.',
    'csv_header_missing' => 'The CSV file must start with the header fingerprint_id,punched_at.',
    'utf16' => 'The file is saved as UTF-16. Save it as UTF-8 and upload it again.',
    'fingerprint_taken_by_deleted' => 'A deleted employee has this fingerprint ID. Restore that employee or clear its fingerprint ID first.',
    'employee_has_other_fingerprint' => 'This employee already has a different fingerprint ID.',
    'fingerprint_taken' => 'Another employee already has this fingerprint ID.',
    'no_unmatched_punches' => 'There are no unmatched punches for this fingerprint ID.',
    'invalid' => [
        'columns' => 'The line does not have the expected columns.',
        'fingerprint_id' => 'The fingerprint ID is missing or invalid.',
        'punched_at' => 'The time is invalid (expected YYYY-MM-DD HH:MM:SS or YYYY-MM-DD HH:MM).',
        'encoding' => 'The fingerprint ID or time is not valid text (invalid UTF-8 or control characters).',
        'too_old' => 'The time is more than 2 years ago.',
        'future' => 'The time is in the future.',
        'own_punch' => 'Your own punch: another HR member must import it.',
    ],
];
