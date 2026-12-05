<?php

declare(strict_types=1);

/*
 * V32: the labels dictionary (GET labels). One group per code list the API returns; every code has a clear Arabic
 * phrase. Codes containing dots (permissions, some audit actions) are nested here and served flat ("a.b").
 * A code without a phrase fails tests/Feature/Shared/LabelsDictionaryTest.
 */

return [
    // --- الحضور ---
    'correction_status' => ['pending' => 'بانتظار الموافقة', 'approved' => 'موافق عليه', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى'],
    'day_status' => ['present' => 'حاضر', 'absent' => 'غائب', 'incomplete' => 'بصمة ناقصة', 'on_leave' => 'في إجازة', 'holiday' => 'عطلة رسمية', 'weekend' => 'عطلة أسبوعية', 'not_scheduled' => 'خارج الدوام'],
    'punch_source' => ['device' => 'جهاز البصمة', 'import' => 'ملف مستورد', 'manual' => 'أدخلتها الموارد البشرية', 'correction' => 'تصحيح موافق عليه'],

    // --- التقويم ---
    'assignment_scope' => ['company' => 'الشركة كلها', 'department' => 'قسم', 'employee' => 'موظف'],
    'schedule_source' => ['override' => 'دوام خاص', 'employee' => 'دوام الموظف', 'department' => 'دوام القسم', 'company' => 'دوام الشركة'],

    // --- التعاميم ---
    'circular_scope' => ['department' => 'قسم واحد', 'department_heads' => 'رؤساء الأقسام', 'all_employees' => 'جميع الموظفين', 'departments' => 'عدة أقسام'],

    // --- براءة الذمة ---
    'clearance_item_kind' => [
        'custody_record' => 'عهدة لدى الموظف', 'item_request' => 'طلب مواد من المخزن', 'leave_request' => 'طلب إجازة',
        'administrative_need' => 'طلب إداري', 'fingerprint_correction' => 'تصحيح بصمة', 'memo' => 'مذكرة',
        'schedule_override' => 'دوام خاص', 'delegation' => 'تفويض موافقات', 'evaluation_as_evaluator' => 'تقييم مطلوب منه',
        'manual' => 'بند آخر',
    ],
    // V46: the performance indicator of an employee.
    'performance_flag' => ['low' => 'تقييم منخفض', 'repeated' => 'تقييم منخفض متكرر'],
    'count_file_format' => ['xlsx' => 'ملف إكسل', 'docx' => 'ملف وورد', 'pdf' => 'ملف بي دي إف'],
    'email_change_status' => ['applied' => 'تم تغيير البريد', 'confirmation_sent' => 'أُرسل رابط التأكيد إلى البريد الجديد'],
    'clearance_item_status' => ['pending' => 'غير مسدد', 'done' => 'مسدد', 'written_off' => 'مشطوب', 'not_applicable' => 'لا ينطبق'],
    'clearance_status' => ['open' => 'قيد الإنجاز', 'complete' => 'مكتملة', 'reopened' => 'أعيد فتحها'],

    // --- الشكاوى ---
    'complaint_access_action' => [
        'viewed' => 'فتح الشكوى', 'filed' => 'قدّم الشكوى', 'attachment_uploaded' => 'أضاف مرفقاً',
        'attachment_downloaded' => 'نزّل مرفقاً', 'message_posted' => 'كتب رسالة', 'level_raised' => 'رفع مستوى السرية',
        'forwarded' => 'أحالها', 'taken' => 'تولّاها', 'assigned' => 'كُلّف بها', 'escalated' => 'صُعّدت', 'closed' => 'أغلقها',
        'disclosed' => 'أطلع شخصاً عليها', 'access_log_viewed' => 'اطّلع على سجل الدخول', 'listed' => 'ظهرت في قائمة',
        'attachments_listed' => 'اطّلع على قائمة المرفقات', 'rerouted' => 'حُوّلت إلى مسؤول آخر',
        'delegation_granted' => 'منح تفويضاً', 'delegation_revoked' => 'سحب التفويض',
    ],
    'complaint_channel' => ['department_manager' => 'مدير القسم', 'hr' => 'الموارد البشرية', 'ceo' => 'المدير التنفيذي', 'deputy_ceo' => 'نائب المدير التنفيذي'],
    'complaint_event' => [
        'needs_attention' => 'تحتاج إلى متابعة', 'complainant_update' => 'تحديث من مقدم الشكوى', 'handler_update' => 'تحديث من المسؤول عنها',
        'closed' => 'أغلقت', 'overdue' => 'متأخرة', 'disclosed' => 'أُطلعت عليها', 'unhandled' => 'لم تُعالج بعد',
    ],
    'complaint_level' => ['normal' => 'عادية', 'confidential' => 'سرية', 'very_confidential' => 'سرية جداً', 'ceo_accused' => 'بحق المدير التنفيذي'],
    'complaint_party_type' => ['employee' => 'موظف', 'department' => 'قسم'],
    'complaint_status' => ['open' => 'مفتوحة', 'in_progress' => 'قيد المعالجة', 'closed' => 'مغلقة'],
    'forced_level_reason' => [
        'none' => 'لم يُرفع المستوى', 'complainants_manager' => 'بحق مدير مقدم الشكوى', 'complainants_department' => 'بحق قسم مقدم الشكوى',
        'administration_hr_staff' => 'بحق أحد موظفي الموارد البشرية', 'administration_hr_department' => 'بحق قسم الموارد البشرية',
        'deputy_ceo' => 'بحق نائب المدير التنفيذي', 'ceo' => 'بحق المدير التنفيذي',
    ],
    'message_audience' => ['shared' => 'يراها مقدم الشكوى', 'internal' => 'ملاحظة داخلية'],
    'viewer_role' => ['none' => 'بلا دور', 'complainant' => 'مقدم الشكوى', 'handler' => 'المسؤول عنها', 'disclosed' => 'أُطلعت عليها'],
    'complaint_access_actor' => ['system' => 'النظام', 'complainant' => 'مقدم الشكوى', 'disclosed' => 'من أُطلع عليها', 'accused' => 'المشكو بحقه', 'assigned_handler' => 'المسؤول المكلّف', 'user' => 'أحد الموظفين'],

    // --- العقود ---
    'renewal_status' => ['awaiting_recommendation' => 'بانتظار توصية الموارد البشرية', 'awaiting_decision' => 'بانتظار القرار', 'decided' => 'صدر القرار', 'informed' => 'أُبلغ الموظف', 'cancelled' => 'ملغى'],

    // --- الصادر والوارد ---
    'correspondence_direction' => ['incoming' => 'وارد', 'outgoing' => 'صادر'],
    'correspondence_status' => ['registered' => 'مسجّل', 'assigned' => 'محال', 'in_progress' => 'قيد المعالجة', 'closed' => 'مغلق'],

    // --- العهد ---
    'count_frequency' => ['monthly' => 'كل شهر', 'quarterly' => 'كل ثلاثة أشهر', 'semiannual' => 'كل ستة أشهر', 'annual' => 'كل سنة'],
    'count_status' => ['open' => 'قيد الجرد', 'completed' => 'مكتمل'],
    'custody_condition' => ['new' => 'جديد', 'used' => 'مستعمل', 'damaged' => 'تالف'],
    'custody_status' => ['open' => 'في العهدة', 'returned' => 'مُرجعة', 'written_off' => 'مشطوبة', 'transferred' => 'منقولة'],
    'holder_type' => ['employee' => 'موظف', 'department' => 'قسم'],
    'import_dispute_action' => ['close' => 'إغلاق العهدة', 'transfer' => 'نقلها إلى صاحبها الصحيح'],
    'import_dispute_status' => ['pending' => 'بانتظار القرار', 'rejected' => 'مرفوض', 'upheld' => 'مقبول'],
    'return_condition' => ['good' => 'سليمة', 'damaged' => 'تالفة'],

    // --- لوحة المتابعة ---
    'dashboard_widget_kind' => ['count' => 'عدد', 'value' => 'قيمة واحدة', 'grouped' => 'تفصيل'],
    'dashboard_group' => ['department' => 'حسب القسم', 'employment_type' => 'حسب نوع التوظيف'],

    // --- الموظفون ---
    'employee_status' => ['active' => 'على رأس العمل', 'terminated' => 'انتهت خدمته'],
    'employment_type' => ['permanent' => 'دائم', 'fixed_term' => 'عقد محدد المدة', 'part_time' => 'دوام جزئي', 'trainee' => 'متدرب'],
    'gender' => ['male' => 'ذكر', 'female' => 'أنثى'],
    'termination_request_status' => ['pending' => 'بانتظار الموافقة', 'approved' => 'موافق عليه', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى'],

    // --- التصدير ---
    'export_error' => ['forbidden' => 'غير مسموح', 'invalid_filters' => 'شروط البحث غير صحيحة', 'row_limit_exceeded' => 'عدد السطور كبير جداً', 'timeout' => 'استغرق وقتاً طويلاً', 'internal' => 'حدث خطأ'],
    'export_format' => ['xlsx' => 'ملف إكسل', 'pdf' => 'ملف بي دي إف', 'json' => 'ملف بيانات'],
    'export_list' => [
        'trainings' => 'التدريبات',
        'warnings' => 'الإنذارات',
        'memos' => 'المذكرات',
        'circulars' => 'التعاميم',
        'thank_you_letters' => 'كتب الشكر',
        'fault_reports' => 'بلاغات الأعطال',
        'administrative_needs' => 'الاحتياجات الإدارية',
        'termination_requests' => 'طلبات إنهاء الخدمة',
        'clearances' => 'إخلاءات الطرف',
        'contract_renewals' => 'تجديدات العقود',
        'evaluations' => 'التقييمات',
        'store_items' => 'مواد المخزن',
        'handovers' => 'التسليمات',
        'custody_records' => 'سجلات العهدة',
        'custody_returns' => 'إرجاعات العهدة',
        'inventory_counts' => 'عمليات الجرد',
        'holidays' => 'العطل الرسمية',
        'departments' => 'الأقسام',
        'employees' => 'الموظفون', 'attendance_daily' => 'الحضور اليومي', 'attendance_monthly' => 'الحضور الشهري',
        'leave_requests' => 'طلبات الإجازة', 'leave_balances' => 'أرصدة الإجازات', 'contracts' => 'العقود', 'requests' => 'الطلبات',
        'item_requests' => 'طلبات المواد', 'custody_employee' => 'عهد الموظف', 'custody_department' => 'عهد القسم',
        'evaluation_summaries' => 'ملخصات التقييم', 'department_reports' => 'تقارير الأقسام',
        'circular_acknowledgments' => 'الاطلاع على التعاميم', 'report_attendance_monthly' => 'تقرير الحضور الشهري',
        'report_lateness' => 'تقرير التأخير', 'report_leave_balances' => 'تقرير أرصدة الإجازات',
        'report_contracts_ending' => 'العقود القريبة من الانتهاء', 'report_custody' => 'تقرير العهد', 'report_headcount' => 'تقرير أعداد الموظفين',
        'report_requests' => 'تقرير الطلبات', 'report_evaluation_completion' => 'تقرير إنجاز التقييمات',
        'report_complaint_counts' => 'أعداد الشكاوى', 'correspondence' => 'سجل الصادر والوارد', 'store_workbook' => 'سجل المخزن',
        'room_inventory' => 'جرد الغرف', 'report_period' => 'تقرير موظف أو فريق لفترة',
    ],
    'export_status' => ['queued' => 'في الانتظار', 'running' => 'قيد التحضير', 'done' => 'جاهز', 'failed' => 'فشل', 'expired' => 'انتهت صلاحيته'],
    'export_kind' => ['report' => 'تقرير', 'list' => 'قائمة', 'workbook' => 'سجل'],

    // --- الحسابات ---
    'password_reset_request_kind' => ['reset' => 'إعادة تعيين كلمة المرور', 'first_email' => 'بريد الدخول الأول'],
    'password_reset_request_status' => ['pending' => 'بانتظار الموافقة', 'approved' => 'موافق عليه', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى'],

    // --- الإجازات ---
    'balance_mode' => ['accrual_monthly' => 'يُكتسب شهرياً', 'annual_grant' => 'يُمنح مرة في السنة', 'monthly_quota' => 'حصة شهرية', 'none' => 'بلا رصيد'],
    'day_part' => ['full' => 'يوم كامل', 'hours' => 'ساعات'],
    'leave_counting' => ['working_days' => 'أيام العمل', 'calendar_days' => 'أيام التقويم'],
    'leave_request_status' => ['pending' => 'بانتظار الموافقة', 'approved' => 'موافق عليها', 'rejected' => 'مرفوضة', 'cancelled' => 'ملغاة', 'completed' => 'تمت'],
    'leave_unit' => ['days' => 'أيام', 'minutes' => 'دقائق'],
    'ledger_kind' => [
        'opening' => 'الرصيد الافتتاحي', 'accrual' => 'اكتساب شهري', 'grant' => 'منحة سنوية', 'carry_over' => 'مُرحّل من السنة السابقة',
        'carry_over_forfeit' => 'سقط في نهاية السنة', 'adjustment' => 'تعديل من الموارد البشرية', 'correction_refund' => 'أيام أعيدت إلى الرصيد', 'payout' => 'صُرفت مكافأة',
    ],
    'year_end_choice' => ['carry_over' => 'ترحيل للسنة القادمة', 'payout' => 'مكافأة'],
    'payout_status' => ['pending' => 'بانتظار القرار', 'approved' => 'موافق عليها', 'rejected' => 'مرفوضة (رُحّلت)'],
    'balance_history_type' => ['ledger' => 'تغيير في الرصيد', 'consumed' => 'إجازة مأخوذة'],

    // --- الكتب ---
    'letter_kind' => [
        'thank_you' => 'كتاب شكر', 'warning_note' => 'لفت نظر', 'warning' => 'إنذار', 'final_warning' => 'إنذار نهائي',
        'contract_renewal' => 'كتاب تجديد العقد', 'contract_non_renewal' => 'كتاب عدم تجديد العقد',
    ],
    'thank_you_status' => ['draft' => 'مسودة', 'issued' => 'صادر', 'cancelled' => 'ملغى'],
    'warning_decision' => ['approved' => 'موافق عليه', 'rejected' => 'مرفوض'],
    'warning_level' => ['note' => 'لفت نظر', 'warning' => 'إنذار', 'final_warning' => 'إنذار نهائي'],
    'warning_source' => ['manager' => 'مدير القسم', 'hr' => 'الموارد البشرية'],
    'warning_status' => [
        'recommended' => 'أوصى به المدير', 'recorded' => 'مسجّل', 'awaiting_proposal' => 'بانتظار مقترح الموارد البشرية',
        'proposed' => 'بانتظار القرار', 'approved' => 'موافق عليه', 'rejected' => 'مرفوض', 'informed' => 'أُبلغ الموظف',
        'dismissed' => 'رُدّت التوصية', 'under_review' => 'قيد الدراسة',
    ],

    // --- المذكرات ---
    'issue_status' => ['open' => 'مفتوحة', 'in_progress' => 'قيد المعالجة', 'resolved' => 'حُلّت', 'closed' => 'مغلقة'],
    'memo_status' => ['pending' => 'بانتظار الموافقة', 'converted' => 'تحولت إلى طلب', 'rejected' => 'مرفوضة', 'cancelled' => 'ملغاة'],
    'memo_type' => ['leave' => 'إجازة', 'problem' => 'مشكلة'],

    // --- التقييم ---
    'period_type' => ['monthly' => 'شهري', 'weekly' => 'أسبوعي', 'custom' => 'فترة محددة'],
    'evaluation_status' => ['draft' => 'لم يُقدّم بعد', 'submitted' => 'مقدّم', 'acknowledged' => 'اطّلع عليه الموظف', 'excluded' => 'غير مقيّم هذا الشهر'],
    'evaluator_type' => ['administration' => 'الموارد البشرية', 'manager' => 'مدير القسم'],

    // --- التوظيف ---
    'candidate_note_kind' => ['interview' => 'ملاحظة مقابلة', 'general' => 'ملاحظة عامة'],
    'candidate_source' => ['referral' => 'بتوصية من أحد', 'advert' => 'إعلان وظيفي', 'other' => 'أخرى'],
    'candidate_stage' => ['new' => 'جديد', 'interview' => 'مقابلة', 'accepted' => 'مقبول', 'rejected' => 'غير مقبول'],
    'rejection_reason' => [
        'qualifications' => 'المؤهلات', 'experience' => 'الخبرة', 'salary_expectation' => 'الراتب المطلوب',
        'position_filled' => 'شُغلت الوظيفة', 'withdrew' => 'انسحب المرشح', 'other' => 'سبب آخر',
    ],

    // --- الطلبات ---
    'administrative_need_status' => ['pending' => 'بانتظار الموافقة', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى', 'completed' => 'أُنجز'],
    'fault_status' => ['open' => 'مفتوح', 'in_progress' => 'قيد الإصلاح', 'resolved' => 'أُصلح', 'closed_not_fault' => 'أُغلق: ليس عطلاً'],
    'feed_scope' => ['mine' => 'طلباتي', 'team' => 'فريقي', 'awaiting_me' => 'بانتظاري'],
    'feed_type' => [
        'leave_request' => 'إجازة', 'administrative_need' => 'طلب إداري', 'fingerprint_correction' => 'تصحيح بصمة',
        'item_request' => 'طلب مواد', 'memo' => 'مذكرة', 'fault_report' => 'بلاغ عطل',
    ],
    'request_history_type' => [
        'leave' => 'إجازة', 'hourly_leave' => 'إجازة زمنية', 'administrative_need' => 'طلب إداري', 'item_request' => 'طلب مواد',
        'fingerprint_correction' => 'تصحيح بصمة', 'memo' => 'مذكرة', 'fault_report' => 'بلاغ عطل',
    ],

    // --- سجل النشاط ---
    'audit_action' => [
        'created' => 'أُنشئ', 'updated' => 'عُدّل', 'deleted' => 'حُذف', 'restored' => 'استُرجع',
        'login_succeeded' => 'تسجيل دخول', 'login_failed' => 'محاولة دخول فاشلة', 'login_throttled' => 'إيقاف الدخول مؤقتاً', 'logout' => 'تسجيل خروج',
        'password_changed' => 'تغيير كلمة المرور', 'password_reset' => 'إعادة تعيين كلمة المرور', 'temporary_password_issued' => 'منح كلمة مرور مؤقتة',
        'roles_changed' => 'تغيير الأدوار', 'role_permissions_changed' => 'تغيير صلاحيات دور', 'document_downloaded' => 'تنزيل مستند', 'page_viewed' => 'الاطلاع على صفحة',
        'setting_changed' => 'تغيير إعداد', 'approval_decided' => 'البت في موافقة', 'delegation_created' => 'منح تفويض',
        'delegation_revoked' => 'سحب تفويض', 'balance_adjusted' => 'تعديل رصيد', 'leave_recorded' => 'تسجيل إجازة من الموارد البشرية',
        'leave_shortened' => 'تقصير إجازة', 'salary_viewed' => 'الاطلاع على الراتب',
        'export' => ['requested' => 'طلب تصدير', 'downloaded' => 'تنزيل ملف مصدّر', 'completed' => 'اكتمال التصدير'],
        'hr_import' => ['uploaded' => 'رفع ملف استيراد الموارد البشرية', 'applied' => 'تطبيق استيراد الموارد البشرية'],
        'store_import' => ['uploaded' => 'رفع ملف المخزن', 'choices_saved' => 'حفظ اختيارات الاستيراد', 'applied' => 'تطبيق ملف المخزن'],
        'custody_import' => ['disputed' => 'اعتراض على عهدة مستوردة', 'dispute_rejected' => 'رفض الاعتراض على العهدة', 'dispute_upheld' => 'قبول الاعتراض على العهدة'],
        'correspondence' => [
            'registered' => 'تسجيل كتاب', 'assigned' => 'إحالة كتاب', 'unassigned' => 'إلغاء إحالة كتاب',
            'status_changed' => 'تغيير حالة كتاب', 'reopened' => 'إعادة فتح كتاب', 'attachment_added' => 'إضافة مرفق إلى كتاب',
            'comment_added' => 'إضافة تعليق على كتاب',
        ],
        'candidate' => [
            'stage_changed' => 'تغيير مرحلة مرشح', 'note_added' => 'إضافة ملاحظة على مرشح', 'cv_uploaded' => 'رفع السيرة الذاتية لمرشح',
            'converted' => 'تعيين مرشح', 'purged' => 'حذف بيانات مرشح',
        ],
        'training' => ['submitted' => 'تقديم دورة تدريبية', 'approved' => 'اعتماد دورة تدريبية', 'rejected' => 'رفض دورة تدريبية', 'withdrawn' => 'سحب دورة تدريبية'],
    ],

    // --- المخزن ---
    'handover_kind' => ['store' => 'من المخزن', 'registration' => 'مسجّلة في مكانها'],
    'item_request_status' => [
        'pending' => 'بانتظار الموافقة', 'approved' => 'موافق عليه', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى',
        'partially_handed_over' => 'سُلّم جزء منه', 'handed_over' => 'سُلّم', 'closed' => 'مغلق',
    ],
    'recipient_type' => ['employee' => 'موظف', 'department' => 'قسم'],
    'stock_movement_type' => [
        'receipt' => 'استلام إلى المخزن', 'handover' => 'تسليم', 'return' => 'إرجاع إلى المخزن',
        'adjustment_in' => 'إضافة بعد الجرد', 'adjustment_out' => 'خصم بعد الجرد', 'write_off' => 'شطب',
    ],
    'hr_import_choice' => ['skip' => 'تخطي هذا الصف', 'update' => 'تحديث بيانات الموظف الموجود'],
    'hr_import_kind' => ['employees' => 'الموظفون', 'opening-balances' => 'أرصدة الإجازات الافتتاحية', 'contracts' => 'العقود الحالية'],
    'hr_import_row_status' => ['ok' => 'جاهز', 'error' => 'فيه خطأ', 'needs_choice' => 'يحتاج إلى اختيارك', 'skipped' => 'تم التخطي'],
    'hr_import_status' => ['processing' => 'قيد القراءة', 'preview_ready' => 'جاهز للمراجعة', 'applied' => 'تم التطبيق', 'failed' => 'فشل', 'expired' => 'منتهي الصلاحية'],
    'store_import_row_status' => ['ok' => 'جاهز', 'skipped' => 'مُتجاوز', 'error' => 'فيه خطأ', 'warning' => 'يحتاج مراجعة', 'needs_choice' => 'يحتاج اختيارك'],
    'store_import_sheet' => ['items' => 'المواد', 'handovers' => 'حركة التسليم'],
    'store_import_status' => ['processing' => 'قيد القراءة', 'preview_ready' => 'جاهز للمراجعة', 'applied' => 'طُبّق', 'failed' => 'فشل', 'expired' => 'انتهت صلاحيته'],
    'store_import_template' => ['store' => 'سجل المخزن', 'rooms' => 'استمارات جرد الغرف'],
    'store_import_row_kind' => ['room' => 'بيانات الغرفة', 'line' => 'سطر مادة'],
    'store_item_kind' => ['consumable' => 'مستهلكة', 'returnable' => 'مستردة'],
    'store_item_availability' => ['available' => 'متوفرة', 'out_of_stock' => 'نفدت'],
    'store_unit' => ['piece' => 'قطعة', 'box' => 'علبة', 'pack' => 'رزمة', 'ream' => 'رزمة ورق', 'set' => 'طقم', 'kg' => 'كيلوغرام', 'litre' => 'لتر', 'metre' => 'متر'],
    'store_unit_status' => ['in_stock' => 'في المخزن', 'in_custody' => 'في العهدة', 'written_off' => 'مشطوبة'],

    // --- التدريب ---
    'training_status' => ['under_review' => 'قيد التدقيق', 'approved' => 'معتمدة', 'rejected' => 'مرفوضة', 'withdrawn' => 'مسحوبة'],

    // --- الموافقات ---
    'acting_as' => ['assignee' => 'الموافق المكلّف', 'delegate' => 'الموافق المفوَّض', 'role' => 'بحسب الدور'],
    'approval_event_type' => [
        'submitted' => 'قُدّم', 'submitted_on_behalf' => 'قُدّم نيابة عن الموظف', 'assigned' => 'أُسند',
        'rerouted' => 'حُوّل إلى موافق آخر', 'reminded' => 'أُرسل تذكير', 'escalated' => 'صُعّد', 'approved' => 'تمت الموافقة',
        'rejected' => 'رُفض', 'skipped' => 'تُجووزت الخطوة', 'cancelled' => 'أُلغي', 'shortened' => 'قُصّر',
        'completed' => 'اكتمل', 'refunded' => 'أعيدت الأيام إلى الرصيد',
    ],
    'approver_kind' => ['department_manager' => 'مدير القسم', 'role' => 'دور محدد'],
    'instance_status' => ['pending' => 'قيد الإجراء', 'approved' => 'موافق عليه', 'rejected' => 'مرفوض', 'cancelled' => 'ملغى', 'completed' => 'مكتمل'],
    'request_type' => ['leave' => 'إجازة', 'administrative_need' => 'طلب إداري', 'fingerprint_correction' => 'تصحيح بصمة', 'store_item' => 'طلب مواد', 'memo' => 'مذكرة'],
    'step_status' => ['waiting' => 'لم يحن دورها', 'pending' => 'بانتظار القرار', 'approved' => 'موافق عليها', 'rejected' => 'مرفوضة', 'skipped' => 'مُتجاوزة'],

    // --- الحسابات: الأدوار والصلاحيات (حسب الوحدة) والوحدات ---
    'roles' => [
        'employee' => 'موظف', 'hr' => 'الموارد البشرية', 'ceo' => 'المدير التنفيذي', 'deputy_ceo' => 'نائب المدير التنفيذي',
        'system_admin' => 'مدير النظام', 'storekeeper' => 'أمين المخزن',
    ],
    'permissions' => [
        'employees' => [
            'view_all' => 'عرض ملفات جميع الموظفين',
            'manage' => 'إضافة الموظفين وتعديلهم وإنهاء خدمتهم',
            'view_financial' => 'عرض البيانات المالية',
        ],
        'accounts' => [
            'manage' => 'إدارة حسابات الموظفين وكلمات المرور',
        ],
        'roles' => [
            'manage' => 'إدارة الأدوار والصلاحيات',
            'grant_storekeeper' => 'منح أو سحب دور أمين المخزن',
        ],
        'organization' => [
            'manage' => 'إدارة الأقسام والمسميات الوظيفية',
        ],
        'contracts' => [
            'view_all' => 'عرض جميع العقود',
            'manage' => 'إضافة العقود وتعديلها',
            'renewals' => [
                'manage' => 'تحضير تجديد العقود',
                'decide' => 'البت في تجديد العقود',
            ],
        ],
        'documents' => [
            'view_all' => 'عرض جميع مستندات الموظفين',
            'manage' => 'رفع مستندات الموظفين وحذفها',
        ],
        'document_types' => [
            'manage' => 'إدارة أنواع المستندات',
        ],
        'schedules' => [
            'view_all' => 'عرض جميع جداول الدوام',
            'manage' => 'إدارة الجداول والاستثناءات والعطل',
        ],
        'settings' => [
            'manage' => 'تعديل إعدادات النظام',
        ],
        'audit' => [
            'view' => 'عرض سجل التدقيق',
        ],
        'leave_types' => [
            'manage' => 'إدارة أنواع الإجازات',
        ],
        'leave' => [
            'view_all' => 'عرض جميع الإجازات',
            'record_any_date' => 'تسجيل إجازة بأي تاريخ',
        ],
        'leave_balances' => [
            'manage' => 'تعديل أرصدة الإجازات',
        ],
        'approval_chains' => [
            'manage' => 'إدارة خطوات الموافقة',
        ],
        'delegations' => [
            'manage' => 'إدارة تفويض الموافقات',
        ],
        'requests' => [
            'view_all' => 'عرض جميع الطلبات',
        ],
        'fault_reports' => [
            'manage' => 'معالجة بلاغات الأعطال',
        ],
        'attendance' => [
            'view_all' => 'عرض حضور الجميع',
            'manage' => 'إدارة الحضور',
            'devices' => 'إدارة أجهزة البصمة',
        ],
        'hr_imports' => [
            'manage' => 'استيراد الموظفين والأرصدة الافتتاحية والعقود',
        ],
        'store' => [
            'manage_catalog' => 'إدارة أصناف ومواد المخزن',
            'receive_stock' => 'تسجيل إدخال المواد',
            'handover' => 'تسليم المواد وتسجيل الإرجاع',
            'adjust_stock' => 'تعديل الرصيد (مع السبب)',
            'view_all' => 'عرض كل بيانات المخزن والكميات',
            'import' => 'استيراد سجل المخزن',
        ],
        'custody' => [
            'view_all' => 'عرض كل العهد',
            'manage' => 'إدارة إرجاع ونقل العهد',
            'write_off' => 'شطب المواد والعهد',
            'import_disputes' => [
                'decide' => 'البت في الاعتراض على العهد',
            ],
        ],
        'inventory' => [
            'manage' => 'إدارة جداول الجرد ومراجعته',
            'conduct' => 'تنفيذ الجرد',
        ],
        'evaluations' => [
            'view_all' => 'عرض جميع التقييمات',
            'respond' => 'الرد على ملاحظات التقييم',
        ],
        'performance' => [
            'manage' => 'إدارة التقييم الشهري',
            'monitor' => 'متابعة سير التقييمات',
        ],
        'department_reports' => [
            'view_all' => 'عرض جميع تقارير الأقسام',
        ],
        'letters' => [
            'templates' => [
                'manage' => 'إدارة نماذج الكتب',
            ],
        ],
        'thank_you' => [
            'draft' => 'كتابة كتب الشكر',
            'approve' => 'اعتماد كتب الشكر',
        ],
        'warnings' => [
            'manage' => 'إدارة الإنذارات',
            'decide' => 'البت في الإنذارات',
        ],
        'circulars' => [
            'publish_org' => 'إرسال التعاميم إلى الشركة كلها',
            'view_all' => 'عرض جميع التعاميم',
        ],
        'memos' => [
            'view_all' => 'عرض جميع المذكرات',
        ],
        'issues' => [
            'manage' => 'معالجة المشكلات المبلّغ عنها',
        ],
        'clearance' => [
            'manage' => 'إدارة براءة الذمة',
        ],
        'correspondence' => [
            'manage' => 'إدارة الصادر والوارد',
        ],
        'recruitment' => [
            'manage' => 'إدارة المرشحين للتوظيف',
        ],
        'training' => [
            'manage' => 'إدارة الدورات التدريبية',
        ],
    ],
    'modules' => [
        'employees' => 'الموظفون', 'accounts' => 'الحسابات', 'roles' => 'الأدوار', 'organization' => 'الأقسام', 'contracts' => 'العقود',
        'documents' => 'المستندات', 'document_types' => 'أنواع المستندات', 'schedules' => 'جداول الدوام', 'settings' => 'الإعدادات',
        'audit' => 'سجل التدقيق', 'leave_types' => 'أنواع الإجازات', 'leave' => 'الإجازات', 'leave_balances' => 'أرصدة الإجازات',
        'approval_chains' => 'خطوات الموافقة', 'delegations' => 'التفويضات', 'requests' => 'الطلبات', 'fault_reports' => 'بلاغات الأعطال',
        'attendance' => 'الحضور', 'store' => 'المخزن', 'custody' => 'العهد', 'inventory' => 'الجرد', 'evaluations' => 'التقييمات',
        'performance' => 'الأداء', 'department_reports' => 'تقارير الأقسام', 'letters' => 'الكتب', 'thank_you' => 'كتب الشكر',
        'warnings' => 'الإنذارات', 'circulars' => 'التعاميم', 'memos' => 'المذكرات', 'issues' => 'المشكلات المبلّغ عنها', 'clearance' => 'براءة الذمة',
        'correspondence' => 'الصادر والوارد', 'recruitment' => 'التوظيف', 'training' => 'التدريب', 'hr_imports' => 'استيراد الموارد البشرية',
    ],
];
