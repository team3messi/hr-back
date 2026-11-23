<?php

declare(strict_types=1);

return [
    'reply_invalid' => 'يمكن للكتاب الصادر فقط أن يكون رداً على كتاب وارد تستطيع رؤيته.',
    'closed_read_only' => 'هذا الكتاب مغلق: أعد فتحه أولاً.',
    'concerns_only_grow' => 'يمكن إضافة الأشخاص المعنيين بالكتاب دون حذفهم.',
    'assignee_not_allowed' => 'لا يمكن إسناد هذا الكتاب إلى واحد أو أكثر من هؤلاء المستخدمين.',
    'status_invalid' => 'تغيير الحالة هذا غير مسموح.',
    'too_many_files' => 'لا يمكن أن يحتوي الكتاب على أكثر من :max مرفقات.',
    'file_type' => 'يجب أن يكون الملف PDF أو JPG أو PNG (يُفحص حسب محتواه).',
    'notifications' => [
        'correspondence_assigned' => [
            'plain' => ['title' => 'أُسند إليك كتاب', 'body' => 'أُسند إليك الكتاب :number: :subject'],
            'confidential' => ['title' => 'أُسند إليك كتاب سري', 'body' => 'أُسند إليك كتاب سري.'],
        ],
        'correspondence_due_soon' => [
            'plain' => ['title' => 'كتاب يقترب موعده', 'body' => 'موعد الكتاب :number في يوم العمل التالي: :subject'],
            'confidential' => ['title' => 'كتاب سري يقترب موعده', 'body' => 'موعد كتاب سري مسند إليك في يوم العمل التالي.'],
        ],
        'correspondence_overdue' => [
            'plain' => ['title' => 'كتاب متأخر', 'body' => 'تجاوز الكتاب :number موعده: :subject'],
            'confidential' => ['title' => 'كتاب سري متأخر', 'body' => 'تجاوز كتاب سري موعده.'],
        ],
    ],
];
