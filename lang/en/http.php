<?php

return [
    // L-V28a: a record that does not exist (or is hidden) answers this, never the model class or the id.
    'not_found' => 'The requested item was not found.',
    // G-10 / H-04: a refusal because the record is the caller's own (code own_record).
    'own_record' => 'You cannot change your own records. Ask another HR member (or the CEO or Deputy CEO when there is no other).',
    // BE-03: the default 403 (a denial without a message of its own).
    'forbidden' => 'You are not allowed to do this.',
    // V28: the default 401 (no or expired access token).
    'unauthenticated' => 'Unauthenticated.',
    // V28: the default 429 (a rate limit; Retry-After says when to try again).
    'too_many_attempts' => 'Too Many Attempts.',
];
