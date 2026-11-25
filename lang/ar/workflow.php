<?php

return [
    'delegation_revoked_terminated' => 'غادر الموظف الذي منح هذا التفويض الشركة.',
    'delegate_self' => 'لا يمكنك تعيين نفسك مفوَّضاً عن مدير آخر.',
    'no_active_chain' => 'لا يوجد مسار موافقات فعّال لهذا النوع من الطلبات.',
    'already_submitted' => 'تم تقديم هذا الطلب للموافقة مسبقاً.',
    'no_eligible_approver' => 'لا يوجد من يمكنه الموافقة على هذا الطلب: لا يمكن لمقدّم الطلب الموافقة على طلبه.',
    'step_not_pending' => 'هذه الخطوة لم تعد بانتظار قرار.',
    'cannot_decide' => 'لا يمكنك اتخاذ قرار في هذه الخطوة.',
    'reason_required' => 'يجب ذكر سبب الرفض.',
    'not_cancellable' => 'لم يعد بالإمكان إلغاء هذا الطلب.',
    'not_withdrawable' => 'لم يعد بالإمكان سحب هذا الطلب: تم البتّ فيه.',
    'requester_inactive' => 'لا يمكن تقديم طلبات لموظف انتهت خدمته.',
    'not_completable' => 'لا يمكن إتمام إلا الطلبات الموافق عليها.',
    'escalate_after_reminder' => 'يجب أن يكون التصعيد بعد التذكير (عدد أيام عمل أكبر).',
    'delegator_not_manager' => 'التفويض متاح لرؤساء الأقسام فقط.',
    'delegation_overlap' => 'لدى هذا المدير تفويض آخر في هذه التواريخ.',
    'delegation_not_revocable' => 'هذا التفويض ملغى مسبقاً أو انتهت مدته.',
    // V29: chains never contain a CEO or Deputy CEO step.
    'chain_role_not_allowed' => 'لا يمكن أن تتضمن سلسلة الموافقات خطوة للرئيس التنفيذي أو نائبه: الموافقات للموارد البشرية.',
    'delegate_executive' => 'لا يمكن تعيين المدير التنفيذي أو نائبه مفوَّضاً في الموافقات.',
    'conflicting_type_filters' => 'مرشحا نوع الطلب يحددان أنواعًا مختلفة.',
    // The approvals inbox summary line (title), per request type.
    'inbox' => [
        'leave_one_day' => ':type: يوم واحد، من :from إلى :to',
        'leave_days' => ':type: :days أيام، من :from إلى :to',
        'leave_hours' => ':type: :duration ساعة، :date',
        'one_item' => 'مادة واحدة',
        'items' => ':count مواد',
        'correction' => ':date: تصحيح بصمة',
    ],
];
