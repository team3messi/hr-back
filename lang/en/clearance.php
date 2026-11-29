<?php

declare(strict_types=1);

return [
    'end_of_service' => 'Cancelled at the end of service.',
    'not_complete' => 'The certificate can only be reissued once the clearance is complete.',
    'already_complete' => 'The clearance is complete and its certificate was issued.',
    'items_pending' => 'The certificate cannot be issued while an item is pending.',
    'custody_item_by_custody_flows' => 'Custody items close only through the custody return or write-off.',
    'item_by_reassignment' => 'This item closes when someone else is appointed or the evaluation is reassigned.',
    'item_not_pending' => 'This item is not pending.',
    'certificate' => [
        'title' => 'Clearance certificate',
        'body' => 'The company certifies that the employee :name (employee number :number), whose service ended on :date, has cleared all custody and obligations towards the company.',
        'issued_on' => 'Issued on',
        'supersedes' => 'This certificate supersedes the one issued on :date.',
    ],
    'notifications' => [
        'clearance_reminder' => ['title' => 'Clearance still incomplete', 'body' => 'The clearance of :employee is still incomplete.'],
        'clearance_opened' => ['title' => 'Clearance opened', 'body' => 'A clearance was opened for :employee.'],
        'clearance_completed' => ['title' => 'Clearance complete', 'body' => 'The clearance of :employee is complete and its certificate was issued.'],
    ],
];
