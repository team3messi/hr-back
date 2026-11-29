<?php

declare(strict_types=1);

return [
    'handover_to_self' => 'لا يمكنك تسليم المواد لنفسك: يجب أن يقوم بذلك أمين مخزن آخر (أو الموارد البشرية).',
    'units' => [
        'piece' => 'قطعة', 'box' => 'علبة', 'pack' => 'رزمة', 'ream' => 'رزمة ورق',
        'set' => 'طقم', 'kg' => 'كغم', 'litre' => 'لتر', 'metre' => 'متر',
    ],
    'request_statuses' => [
        'pending' => 'قيد الانتظار',
        'approved' => 'موافق عليه',
        'rejected' => 'مرفوض',
        'cancelled' => 'ملغى',
        'partially_handed_over' => 'سُلّم جزئياً',
        'handed_over' => 'سُلّم',
        'closed' => 'مغلق',
    ],

    // Quantities and stock
    'quantity_invalid' => 'أدخل كمية بثلاث مراتب عشرية كحد أقصى.',
    'quantity_whole' => 'المواد المحسوبة بـ:unit تقبل أعداداً صحيحة فقط.',
    'quantity_positive' => 'يجب أن تكون الكمية أكبر من صفر.',
    'insufficient_stock' => 'المخزون غير كافٍ من :item (المتوفر: :available).',
    'locked_after_movements' => 'لا يمكن تغيير هذا بعد وجود حركات مخزنية للمادة.',
    'serials_returnable_only' => 'يمكن تتبع الأرقام التسلسلية للمواد المستردة فقط.',
    'serials_count_mismatch' => 'أدخل رقماً تسلسلياً لكل وحدة.',
    'serials_exist' => 'هذه الأرقام التسلسلية موجودة مسبقاً: :serials.',
    'units_count_mismatch' => 'اختر وحدة واحدة لكل كمية.',
    'initial_stock_reason' => 'الكمية الأولية عند إضافة المادة',
    'units_not_tracked' => 'هذه المادة لا تُتتبع بالأرقام التسلسلية.',
    'unit_not_of_item' => 'هذه الوحدة لا تعود لهذه المادة.',
    'unit_wrong_status' => 'الوحدة :serial غير متاحة لهذه العملية.',
    'item_inactive' => 'هذه المادة غير متاحة.',
    'item_twice' => 'يمكن ذكر كل مادة مرة واحدة فقط.',

    // Requests
    'shared_not_allowed' => 'يطلب العهدة المشتركة للقسم مديره فقط.',
    'request_not_pending' => 'هذا الطلب لم يعد قيد الانتظار.',
    'requester_inactive' => 'لم يعد مقدم الطلب على رأس العمل: لا يمكن تسليم ما تبقى من هذا الطلب.',
    'cancelled_terminated' => 'أُغلق تلقائياً: تم إنهاء خدمة مقدم الطلب.',
    'request_not_ready' => 'هذا الطلب غير جاهز للتسليم.',
    'request_not_closable' => 'يمكن إغلاق الطلب الموافق عليه أو المسلّم جزئياً فقط.',
    'line_not_of_request' => 'هذا البند لا يعود لهذا الطلب.',
    'cannot_raise' => 'يمكن تخفيض الكميات فقط (المطلوب: :requested).',
    'more_than_remaining' => 'أكثر مما تبقى للتسليم (:remaining).',
    'lines_required' => 'أضف بنداً واحداً على الأقل.',

    // Handovers
    'recipient_invalid' => 'الجهة المستلمة غير معروفة.',
    'receiver_required' => 'اختر المستلم: ليس للقسم مدير فعّال.',
    'receiver_not_in_department' => 'يجب أن يكون المستلم من القسم.',
    'not_receiver' => 'يؤكد الاستلام الموظف المستلم فقط.',
    'already_acknowledged' => 'تم تأكيد استلام هذا المحضر مسبقاً.',
    'import_already_applied' => 'تم تطبيق هذا الاستيراد مسبقاً.',
    'import_invalid' => 'يحتوي الاستيراد على أخطاء.',
    'room_not_of_department' => 'اختر غرفة فعّالة تابعة للقسم المستلم.',
    'import_uploader_forbidden' => 'لم يعد بإمكان رافع الملف تطبيق الاستيراد.',
];
