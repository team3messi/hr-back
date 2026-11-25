<?php

return [
    // L-V28a: a record that does not exist (or is hidden) answers this, never the model class or the id.
    'not_found' => 'العنصر المطلوب غير موجود.',
    // BE-03: the default 403 (a denial without a message of its own).
    'forbidden' => 'ليست لديك صلاحية للقيام بهذا الإجراء.',
    // V28: the default 401 (no or expired access token).
    'unauthenticated' => 'لم يتم تسجيل الدخول.',
    // V28: the default 429 (a rate limit; Retry-After says when to try again).
    'too_many_attempts' => 'محاولات كثيرة جداً، حاول مرة أخرى لاحقاً.',
];
