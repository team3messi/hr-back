<?php

declare(strict_types=1);

return [
    'already_submitted' => 'تم تسليم هذا التقرير ولا يمكن تعديله بعد الآن.',
    'notifications' => [
        'report_pending' => 'لم يُسلَّم تقرير القسم بعد',
        'report_done' => 'تم تسليم تقرير القسم',
        'report_submitted' => [
            'title' => 'تم تسليم تقرير قسم',
            'body' => 'سلّم :department تقريره الشهري لشهر :month.',
        ],
        'month_end' => [
            'title' => 'التقييمات الشهرية وتقرير القسم',
            'body' => 'ينتهي شهر :month اليوم. في بداية الشهر القادم لديك :evaluations تقييم/تقييمات لإكمالها وتقرير :departments قسم/أقسام لتسليمه، قبل :deadline.',
        ],
        'reminder_line' => ':department: متبقٍ :remaining تقييم/تقييمات، :report',
        'reminder' => [
            'title' => 'التقييمات الشهرية والتقرير غير مكتملة',
            'body' => 'غير مكتمل لشهر :month: :departments. الموعد النهائي: :deadline.',
        ],
        'escalated' => [
            'title' => 'الأقسام المتأخرة لشهر :month',
            'body' => ':count قسم/أقسام تجاوزت الموعد النهائي ووُسمت بالتأخر: :departments. التقييمات التي تقيّمها الموارد البشرية وما زالت مفتوحة: :administration.',
        ],
        'evaluation_submitted' => [
            'title' => 'تقييمك لشهر :month',
            'body' => 'تقييمك الشهري لشهر :month جاهز. يرجى الاطلاع عليه وتأكيد الاستلام.',
        ],
        'evaluation_acknowledgment_due' => [
            'title' => 'يرجى تأكيد الاطلاع على تقييمك',
            'body' => 'تقييمك لشهر :month بانتظار تأكيد اطلاعك.',
        ],
        'evaluation_objection' => [
            'title' => 'اعتراض على تقييم',
            'body' => 'اعترض :employee على تقييمه لشهر :month.',
        ],
        'evaluation_responded' => [
            'title' => 'رد على ملاحظتك على التقييم',
            'body' => 'ردّت الموارد البشرية على ملاحظتك على تقييم شهر :month.',
        ],
        'evaluation_responded_evaluator' => [
            'title' => 'رد الموارد البشرية على تقييم',
            'body' => 'ردّت الموارد البشرية على ملاحظة :employee على تقييم شهر :month.',
        ],
        'evaluation_reopened' => [
            'title' => 'إعادة فتح تقييم',
            'body' => 'أعادت الموارد البشرية فتح تقييم :employee لشهر :month. يرجى مراجعته وتسليمه مجددًا.',
        ],
    ],
    'period_too_long' => 'لا يمكن أن تتجاوز فترة التقرير :days يومًا.',
];
