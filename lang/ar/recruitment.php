<?php

declare(strict_types=1);

return [
    'read_only' => 'هذا المرشح للقراءة فقط (تم تحويله إلى موظف أو حُذفت بياناته).',
    'stage_not_allowed' => 'لا يمكن نقل المرشح من هذه المرحلة إلى المرحلة المطلوبة.',
    'already_converted' => 'تم تحويل هذا المرشح إلى موظف مسبقاً.',
    'convert_accepted_only' => 'يُحوَّل إلى موظف المرشح المقبول فقط.',
    'cv_not_pdf' => 'يجب أن تكون السيرة الذاتية ملف PDF.',
    'notifications' => [
        'recruitment_candidate_new' => ['title' => 'مرشح جديد', 'body' => 'مرشح جديد لقسم :department: :candidate.'],
        'recruitment_interview_scheduled' => ['title' => 'موعد مقابلة', 'body' => 'حُدِّدت مقابلة :candidate (:department) في :at.'],
        'recruitment_notes_added' => ['title' => 'ملاحظات مقابلة', 'body' => 'أُضيفت ملاحظات مقابلة للمرشح :candidate (:department).'],
    ],
];
