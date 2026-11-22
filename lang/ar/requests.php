<?php

declare(strict_types=1);

return [
    'fault_status' => [
        'open' => 'مفتوح',
        'in_progress' => 'قيد المعالجة',
        'resolved' => 'تم الحل',
        'closed_not_fault' => 'مغلق (ليس عطلاً)',
    ],
    'need_status' => [
        'pending' => 'قيد الانتظار',
        'completed' => 'منجز',
        'rejected' => 'مرفوض',
        'cancelled' => 'مسحوب',
    ],
    'employee_terminated' => 'انتهت خدمة هذا الموظف: لا يمكن تقديم طلبات جديدة له.',
    'restricted_copy_visible' => 'لا يمكن نسخ ملف مقيّد (مثل التقرير الطبي) إلى نوع مستند يراه مدراء الأقسام.',
    'cancelled_terminated' => 'أُلغي: انتهت خدمة الموظف.',
    'not_pending' => 'هذا الطلب لم يعد قيد الانتظار.',
    'invalid_status_change' => 'لا يمكن نقل بلاغ العطل من ":from" إلى ":to".',
    'note_required_not_fault' => 'وضّح سبب اعتبار البلاغ ليس عطلاً.',
    'history' => [
        'item_request_title' => '{0} لا مواد|{1} مادة واحدة|[2,*] :count مواد',
        'fingerprint_title' => 'تصحيح بصمة ليوم :date',
    ],

    // P-A06: a malformed keyset cursor.
    'invalid_cursor' => 'مؤشر الصفحة غير صالح.',
];
