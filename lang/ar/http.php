<?php

return [
    // L-V28a: a record that does not exist (or is hidden) answers this, never the model class or the id.
    'not_found' => 'العنصر المطلوب غير موجود.',
    // G-10 / H-04: a refusal because the record is the caller's own (code own_record).
    'own_record' => 'لا يمكنك تعديل بياناتك أو سجلاتك بنفسك. اطلب ذلك من عضو آخر في الموارد البشرية (أو من المدير التنفيذي أو معاونه إن لم يوجد غيرك).',
    // BE-03: the default 403 (a denial without a message of its own).
    'forbidden' => 'ليست لديك صلاحية للقيام بهذا الإجراء.',
    // V28: the default 401 (no or expired access token).
    'unauthenticated' => 'لم يتم تسجيل الدخول.',
    // V28: the default 429 (a rate limit; Retry-After says when to try again).
    'too_many_attempts' => 'محاولات كثيرة جداً، حاول مرة أخرى لاحقاً.',
];
