<?php

return [
    'invalid_ip' => 'Each allowed address must be an IP address or a CIDR range (e.g. 203.0.113.10 or 203.0.113.0/24).',
    'release_by_approving_device' => 'This punch is held because its device awaits approval: approving the device releases it.',
    'punch_not_quarantined' => 'This punch is not waiting in quarantine.',
    'ip_range_not_allowed' => 'Each entry must be the device\'s single public IP address (a range such as /24 is not allowed).',
    'notifications' => [
        'registered' => ['title' => 'New attendance device', 'body' => 'A new fingerprint device :device (:serial) was registered by :actor. It stays pending until a second person approves it.'],
        'ips_changed' => ['title' => 'Attendance device re-pointed', 'body' => 'The allowed IP addresses of :device (:serial) were changed by :actor. It stays pending until a second person approves it.'],
    ],
];
