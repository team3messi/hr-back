<?php

declare(strict_types=1);

return [
    'empty_file' => 'الملف لا يحتوي على أي سطور.',
    'unknown_format' => 'تعذر التعرف على صيغة الملف. ارفع سجل حضور ZKTeco (attlog) أو ملف CSV بالعناوين fingerprint_id,punched_at.',
    'csv_header_missing' => 'يجب أن يبدأ ملف CSV بسطر العناوين fingerprint_id,punched_at.',
    'utf16' => 'الملف محفوظ بترميز UTF-16. احفظه بترميز UTF-8 ثم ارفعه مرة أخرى.',
    'fingerprint_taken_by_deleted' => 'رقم البصمة هذا مسجل لموظف محذوف. استعد ذلك الموظف أو امسح رقم بصمته أولاً.',
    'employee_has_other_fingerprint' => 'لدى هذا الموظف رقم بصمة مختلف بالفعل.',
    'fingerprint_taken' => 'رقم البصمة هذا مسجل لموظف آخر.',
    'no_unmatched_punches' => 'لا توجد بصمات غير مطابقة لرقم البصمة هذا.',
    'invalid' => [
        'columns' => 'السطر لا يحتوي على الأعمدة المتوقعة.',
        'fingerprint_id' => 'رقم البصمة مفقود أو غير صالح.',
        'punched_at' => 'الوقت غير صالح (الصيغة المتوقعة YYYY-MM-DD HH:MM:SS أو YYYY-MM-DD HH:MM).',
        'encoding' => 'رقم البصمة أو الوقت ليس نصاً صالحاً (ترميز UTF-8 غير صالح أو أحرف تحكم).',
        'too_old' => 'الوقت أقدم من سنتين.',
        'future' => 'الوقت في المستقبل.',
        'own_punch' => 'بصمتك الخاصة: يجب أن يستوردها عضو آخر في الموارد البشرية.',
    ],
];
