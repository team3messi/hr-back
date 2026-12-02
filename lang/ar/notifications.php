<?php

declare(strict_types=1);

return [
    'open' => 'فتح في بوابة الموارد البشرية',
    'request_types' => [
        'leave' => 'الإجازة',
        'administrative_need' => 'الاحتياج الإداري',
        'fingerprint_correction' => 'تصحيح البصمة',
        'store_item' => 'المواد المخزنية',
        'memo' => 'المطالعة',
    ],
    'approval' => [
        'submitted_on_behalf' => [
            'title' => 'تم تقديم طلب نيابةً عنك',
            'body' => 'قدّم :submitter طلب :type نيابةً عنك.',
        ],
        'step_activated' => [
            'title' => 'طلب بانتظار قرارك',
            'body' => 'طلب :type الخاص بـ :requester بانتظار قرارك (:step).',
        ],
        'step_reminded' => [
            'title' => 'تذكير: طلب بانتظار قرارك',
            'body' => 'تذكير: طلب :type الخاص بـ :requester ما زال بانتظار قرارك (:step).',
        ],
        'escalated_from_you' => [
            'title' => 'نُقل الطلب إلى المستوى التالي',
            'body' => 'لم يُبتّ في طلب :type الخاص بـ :requester في الوقت المحدد فنُقل إلى المستوى التالي.',
        ],
        'escalated' => [
            'title' => 'نُقل طلبك إلى المستوى التالي',
            'body' => 'لم يُبتّ في طلب :type الخاص بـ :requester في الوقت المحدد فنُقل إلى المعتمد التالي (:step).',
        ],
        'approved' => [
            'title' => 'تمت الموافقة على الطلب',
            'body' => 'تمت الموافقة على طلب :type الخاص بـ :requester.',
            'body_with_note' => 'تمت الموافقة على طلب :type الخاص بـ :requester. ملاحظة: :note',
        ],
        'completed' => [
            'title' => 'تم إنجاز الطلب',
            'body' => 'تم إنجاز طلب :type الخاص بـ :requester.',
            'body_with_note' => 'تم إنجاز طلب :type الخاص بـ :requester. ملاحظة: :note',
        ],
        'rejected' => [
            'title' => 'تم رفض الطلب',
            'body' => 'تم رفض طلب :type الخاص بـ :requester.',
            'body_with_note' => 'تم رفض طلب :type الخاص بـ :requester. السبب: :note',
        ],
        'withdrawn' => [
            'title' => 'تم سحب الطلب',
            'body' => 'تم سحب طلب :type الخاص بـ :requester.',
            'body_with_note' => 'تم سحب طلب :type الخاص بـ :requester. السبب: :note',
        ],
        'cancelled' => [
            'title' => 'تم إلغاء الطلب',
            'body' => 'تم إلغاء طلب :type الخاص بـ :requester.',
            'body_with_note' => 'تم إلغاء طلب :type الخاص بـ :requester. السبب: :note',
        ],
    ],
    // Approval progress for the requester (receipt and intermediate steps; never the approvers' names).
    'approval_progress' => [
        'received' => [
            'title' => 'تم استلام الطلب',
            'body' => 'تم استلام طلب :type الخاص بك وهو بانتظار: :step.',
        ],
        'advanced' => [
            'title' => 'تقدّم طلبك إلى المرحلة التالية',
            'body' => 'اجتاز طلب :type الخاص بـ :requester مرحلة «:done» وهو الآن بانتظار: :step.',
        ],
    ],

    // Custody returns, department counts and handover reminders (notifications build).
    'custody_return' => [
        'awaiting_decision' => [
            'title' => 'مادة مُرجَعة تالفة بانتظار قرار',
            'body' => 'أُرجعت :quantity × :item تالفة وهي بانتظار قرارك (إصلاح أو شطب).',
        ],
        'decided' => [
            'title' => 'قرار بشأن مادة تالفة',
            'body' => 'تقرّر بشأن :item التالفة (:quantity) التي أرجعتها: :decision.',
        ],
        'decisions' => [
            'repaired' => 'أُصلحت وأُعيدت إلى المخزن',
            'written_off' => 'شُطبت',
        ],
    ],
    'handover_reminder' => [
        'due' => [
            'title' => 'يرجى تأكيد استلام عهدة',
            'body' => 'لم تؤكد بعد استلام التسليم رقم :number. يرجى مراجعة المواد وتأكيد الاستلام.',
        ],
    ],

    'attendance_absent' => [
        'employee' => [
            'title' => 'سُجّل غيابك',
            'body' => 'سُجّلت غائباً (بدون عذر) بتاريخ :date. إن كان ذلك خطأً فقدّم طلب إجازة أو تصحيح بصمة.',
        ],
        'manager' => [
            'title' => 'غياب أحد موظفيك',
            'body' => 'سُجّل :employee غائباً (بدون عذر) بتاريخ :date.',
        ],
    ],
    'attendance_incomplete' => [
        'employee' => [
            'title' => 'بصمة ناقصة',
            'body' => 'يوجد في دوامك بتاريخ :date بصمة واحدة فقط. قدّم طلب تصحيح بصمة قبل :deadline.',
        ],
        'employee_no_deadline' => [
            'title' => 'بصمة ناقصة',
            'body' => 'يوجد في دوامك بتاريخ :date بصمة واحدة فقط. راجع الموارد البشرية لتصحيحها.',
        ],
    ],
    'attendance_lateness' => [
        'manager' => [
            'title' => 'تنبيه تأخير',
            'body' => 'بلغ مجموع التأخير والخروج المبكر لـ :employee :minutes دقيقة في :month (الحد: :threshold دقيقة).',
        ],
    ],
    'leave_generic' => 'إجازة',
    'leave_recorded' => [
        'employee' => [
            'title' => 'سُجّلت لك إجازة',
            'body' => 'سجّلت الموارد البشرية لك :type من :from إلى :to.',
        ],
        'manager' => [
            'title' => 'سُجّلت إجازة لأحد موظفيك',
            'body' => 'سجّلت الموارد البشرية :type لـ :requester من :from إلى :to.',
        ],
    ],
    'leave_cancelled' => [
        'hr' => [
            'title' => 'أُلغيت إجازة موافق عليها',
            'body' => 'أُلغيت :type الموافق عليها الخاصة بـ :requester (من :from إلى :to) قبل بدئها، وأُعيدت الأيام إلى الرصيد.',
        ],
    ],
    'leave_refunded' => [
        'reasons' => [
            'holiday' => 'أصبحت عطلة رسمية',
            'weekend' => 'أصبحت عطلة أسبوعية',
        ],
        'all' => [
            'title' => 'استُرجعت أيام إجازة',
            'body' => 'استُرجع :amount يوم من :type الخاصة بـ :requester (:dates) لأنها :why.',
        ],
    ],
    'leave_attachment_missing' => [
        'requester' => [
            'title' => 'يرجى رفع المستند المطلوب',
            'body' => 'طلب :type (من :from إلى :to) بانتظار المستند المطلوب (مثل التقرير الطبي). لا يمكن للموارد البشرية إعطاء الموافقة النهائية قبل رفعه.',
        ],
        'approver' => [
            'title' => 'إجازة بانتظار المستند المطلوب',
            'body' => 'طلب :type الخاص بـ :requester (من :from إلى :to) لم يُرفق به المستند المطلوب بعد. الموافقة النهائية متوقفة حتى إرفاقه.',
        ],
    ],
    'store' => [
        'ready_for_handover' => [
            'title' => 'طلب مواد جاهز للتسليم',
            'body' => 'تمت الموافقة على طلب المواد الخاص بـ :requester وهو جاهز للتسليم.',
        ],
        'handover_recorded' => [
            'title' => 'تم تسليمك عهدة',
            'body' => 'سُجّل محضر التسليم :number وأصبحت المواد بعهدتك.',
        ],
        'stock_below_minimum' => [
            'title' => 'انخفاض المخزون',
            'body' => 'رصيد :item أصبح :current (الحد الأدنى :minimum).',
        ],
        'custody_import_summary' => [
            'title' => 'عهد مستوردة باسمك',
            'body' => 'سُجّلت :count عهدة باسمك من ملف المخزن: :items. يمكنك الاعتراض حتى :until.',
        ],
        'import_applied' => [
            'title' => 'تم تطبيق الاستيراد',
            'body' => 'تم تطبيق ملف :file.',
        ],
        'import_failed' => [
            'title' => 'تعذّر تطبيق الاستيراد',
            'body' => 'تعذّر تطبيق ملف :file. راجع الأخطاء في المعاينة.',
        ],
    ],
    'custody' => [
        'count_due' => [
            'title' => 'موعد جرد العهدة',
            'body' => 'يجب جرد العهدة المشتركة لـ :department (الموعد :due، خلال 3 أيام عمل).',
        ],
        'count_reminder' => [
            'title' => 'تذكير: جرد العهدة',
            'body' => 'لم يُقدَّم جرد عهدة :department (الموعد :due) بعد.',
        ],
        'count_overdue' => [
            'title' => 'تأخر جرد العهدة',
            'body' => 'لم يُقدَّم جرد عهدة :department (الموعد :due) خلال 3 أيام عمل.',
        ],
        'terminated_with_custody' => [
            'title' => 'موظف منتهية خدمته لديه عهدة',
            'body' => 'انتهت خدمة :employee ولا تزال لديه :count عهدة مفتوحة.',
        ],
    ],
    'fault_report' => [
        'submitted' => [
            'title' => 'بلاغ عطل جديد',
            'body' => 'أبلغ :reporter عن عطل: :item.',
        ],
        'status_changed' => [
            'title' => 'تحديث بلاغ العطل',
            'body' => 'أصبحت حالة بلاغ العطل ":item": :status.',
            'body_with_note' => 'أصبحت حالة بلاغ العطل ":item": :status. ملاحظة: :note',
        ],
    ],
    'circular' => [
        'published' => [
            'title' => 'تعميم جديد',
            'body' => 'التعميم :number: :title',
            'body_ack' => 'التعميم :number: :title. يرجى قراءته وتأكيد الاطلاع.',
        ],
        'withdrawn' => [
            'title' => 'سحب تعميم',
            'body' => 'تم سحب التعميم :number (:title).',
        ],
        'ack_reminder' => [
            'title' => 'تذكير: تأكيد الاطلاع على تعميم',
            'body' => 'يرجى تأكيد الاطلاع على التعميم :number: :title.',
        ],
    ],
    'contract_renewal' => [
        'seat_waiting' => [
            'title' => 'قرارات تجديد بانتظارك',
            'body' => ':count ملف(ات) تجديد عقد بانتظار قرارك.',
        ],
        'decision_seat_vacant' => [
            'title' => 'قرار تجديد متأخر: منصب صاحب القرار شاغر',
            'body' => 'كان قرار تجديد عقد :employee (ينتهي :ends_on) مستحقًا في :due، لكن المنصب المخوّل بالقرار شاغر. يبقى الملف معلقًا حتى شغل المنصب.',
        ],
        'recommended' => [
            'title' => 'تجديد عقد: مطلوب القرار',
            'body' => 'توصي الموارد البشرية بـ":recommendation" بشأن :employee (ينتهي العقد :ends_on). يرجى القرار قبل :due.',
        ],
        'remind_inform' => [
            'title' => 'تذكير: إبلاغ الموظف',
            'body' => 'لم يُبلَّغ :employee بعد بقرار تجديد العقد (:decision).',
        ],
        'inform_overdue' => [
            'title' => 'قرار التجديد لم يُبلَّغ بعد',
            'body' => 'لم تُبلغ الموارد البشرية :employee بقرار التجديد (:decision) ضمن المهلة.',
        ],
        'opened' => [
            'title' => 'عقد قارب على الانتهاء',
            'body' => 'ينتهي عقد :employee في :ends_on. مطلوب توصية الموارد البشرية، وتقرر الإدارة قبل :due.',
        ],
        'remind_hr' => [
            'title' => 'تذكير: توصية تجديد عقد',
            'body' => 'ملف تجديد عقد :employee (ينتهي :ends_on) ما زال بانتظار توصية الموارد البشرية.',
        ],
        'remind_administration' => [
            'title' => 'متأخر: قرار تجديد عقد',
            'body' => 'كان قرار تجديد عقد :employee (ينتهي :ends_on) مستحقاً في :due.',
        ],
        'decided' => [
            'title' => 'صدر قرار تجديد العقد',
            'body' => 'قررت الإدارة: :decision بشأن :employee. يرجى إبلاغ الموظف.',
        ],
        'informed' => [
            'title' => 'عقدك',
            'body' => 'القرار بشأن عقدك المنتهي في :ends_on: :decision.',
        ],
    ],
    'issue' => [
        'status_changed' => [
            'title' => 'تحديث مشكلة',
            'body' => 'أصبحت حالة المشكلة :number ":title": :status.',
            'body_with_note' => 'أصبحت حالة المشكلة :number ":title": :status. ملاحظة: :note',
        ],
    ],

    // G-30: a push endpoint on an internal host is refused.
    'push_endpoint_internal' => 'يجب أن يكون عنوان الإشعارات عنوان خدمة إشعارات عامة (بلا عنوان IP أو خادم داخلي أو منفذ مخصص).',
    // #18: schedule overrides waiting for a second person, delegations, thank-you letters awaiting approval.
    'schedule_override' => [
        'pending_create' => ['title' => 'دوام استثنائي بانتظار الموافقة', 'body' => 'الدوام الاستثنائي الجديد «:name» بانتظار موافقتك.'],
        'pending_changes' => ['title' => 'تعديل دوام استثنائي بانتظار الموافقة', 'body' => 'تعديل على الدوام الاستثنائي «:name» بانتظار موافقتك.'],
        'pending_deletion' => ['title' => 'حذف دوام استثنائي بانتظار الموافقة', 'body' => 'حذف الدوام الاستثنائي «:name» بانتظار موافقتك.'],
        'approved' => ['title' => 'تمت الموافقة على الدوام الاستثنائي', 'body' => 'تمت الموافقة على طلبك بخصوص الدوام الاستثنائي «:name».'],
        'rejected' => [
            'title' => 'رُفض طلب الدوام الاستثنائي',
            'body' => 'رُفض طلبك بخصوص الدوام الاستثنائي «:name».',
            'body_with_note' => 'رُفض طلبك بخصوص الدوام الاستثنائي «:name»: :note',
        ],
        'withdrawn' => ['title' => 'سُحب طلب الدوام الاستثنائي', 'body' => 'سُحب طلبك بخصوص الدوام الاستثنائي «:name».'],
    ],
    'delegation' => [
        'created_to_you' => ['title' => 'فُوّضت إليك الموافقات', 'body' => 'فوّض :delegator إليك موافقاته من :from إلى :to.'],
        'created_for_you' => ['title' => 'فُوّضت موافقاتك', 'body' => 'فُوّضت موافقاتك إلى :delegate من :from إلى :to.'],
        'revoked_to_you' => ['title' => 'انتهى التفويض', 'body' => 'أُلغي تفويض موافقات :delegator إليك (من :from إلى :to).'],
        'revoked_for_you' => ['title' => 'أُلغي تفويض موافقاتك', 'body' => 'أُلغي تفويض موافقاتك إلى :delegate (من :from إلى :to).'],
    ],
    'thank_you' => [
        'awaiting_approval' => ['title' => 'كتاب شكر بانتظار الموافقة', 'body' => 'كتاب شكر للموظف :employee بانتظار موافقتك.'],
    ],
    'leave_year_end_due' => [
        'title' => 'اختر مصير رصيد إجازتك لسنة :year',
        'body' => 'يمكنك الآن اختيار ترحيل الأيام المتبقية للسنة القادمة أو أخذها مكافأة، حتى :date. إذا لم تختر تُحسب مكافأة.',
    ],
    'leave_year_end_last_call' => [
        'title' => 'تذكير أخير: رصيد إجازتك لسنة :year',
        'body' => 'لم تختر بعد بين ترحيل الأيام المتبقية أو أخذها مكافأة. الاختيار متاح حتى :date، وبعدها تُحسب مكافأة.',
    ],
    'leave_payout_approved' => [
        'title' => 'تمت الموافقة على مكافأة الإجازة',
        'body' => 'وافقت الموارد البشرية على مكافأة :days يوم من :type لسنة :year.',
        'body_note' => 'وافقت الموارد البشرية على مكافأة :days يوم من :type لسنة :year. ملاحظة: :note',
    ],
    'leave_payout_rejected' => [
        'title' => 'رُفضت مكافأة الإجازة ورُحّلت الأيام',
        'body' => 'رُفضت مكافأة :days يوم من :type لسنة :year، ورُحّلت الأيام إلى رصيدك في السنة التالية.',
        'body_note' => 'رُفضت مكافأة :days يوم من :type لسنة :year، ورُحّلت الأيام إلى رصيدك في السنة التالية. السبب: :note',
    ],
];
