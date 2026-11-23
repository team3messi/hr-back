<?php

declare(strict_types=1);

// Store-workbook import (docs/STORE_IMPORT_PLAN.md): upload errors, row messages, notifications.
return [
    'import_expired' => 'انتهت صلاحية المعاينة (30 دقيقة). ارفع الملف من جديد.',
    'import_not_ready' => 'المعاينة غير جاهزة بعد.',

    'file' => [
        'not_xlsx' => 'الملف ليس مصنف Excel صالحاً (.xlsx).',
        'too_large_unpacked' => 'محتوى الملف أكبر من المسموح.',
        'too_many_rows' => 'عدد الصفوف في إحدى الأوراق أكثر من الحد المسموح (:max).',
        'no_sheets' => 'لم يُعثر على ورقة ":items" أو ":handovers" في الملف.',
        'missing_header' => 'الورقة ":sheet" بلا صف عناوين.',
        'missing_column' => 'الورقة ":sheet" ينقصها العمود ":column".',
        'not_stored' => 'تعذّر حفظ الملف.',
        'not_readable' => 'تعذّرت قراءة الملف.',
        'too_many_sheets' => 'عدد الأوراق في الملف أكثر من المسموح (:max).',
    ],

    'choices' => [
        'unknown_row' => 'لا يوجد هذا الصف في الاستيراد.',
        'not_applicable' => 'هذا الاختيار لا ينطبق على هذا الصف.',
        'exactly_one' => 'اختر خياراً واحداً لكل صف.',
    ],

    'fields' => [
        'name' => 'اسم المادة', 'quantity' => 'الكمية', 'notes' => 'ملاحظات', 'opened_on' => 'تاريخ الإدخال',
        'category' => 'الفئة', 'unit' => 'الوحدة', 'kind' => 'النوع', 'track_serials' => 'تتبع الأرقام التسلسلية',
        'min_stock' => 'الحد الأدنى', 'recipient' => 'اسم المستلم', 'department' => 'القسم', 'date' => 'تاريخ التسليم',
        'employee_number' => 'الرقم الوظيفي', 'handover_number' => 'رقم التسليم', 'value' => 'القيمة',
        'room' => 'اسم الغرفة / او القسم', 'responsible' => 'اسم مسؤول الغرفة', 'condition' => 'الحالة', 'serial' => 'الرقم التسلسلي',
        'table' => 'جدول المواد',
    ],

    'rows' => [
        // Errors.
        'missing_name' => 'اسم المادة فارغ.',
        'formula_without_value' => 'الخلية ":field" معادلة بلا قيمة محسوبة.',
        'ambiguous_item' => 'يوجد أكثر من مادة باسم ":name".',
        'unknown_item' => 'لا توجد مادة باسم ":name" في المخزن ولا في ورقة رصيد المواد.',
        'item_row_invalid' => 'صف المادة (:row) في ورقة رصيد المواد فيه خطأ أو يحتاج اختياراً.',
        'quantity_invalid' => 'قيمة ":field" ليست رقماً صالحاً.',
        'quantity_whole' => 'المواد المحسوبة بـ:unit تقبل أعداداً صحيحة فقط.',
        'date_missing' => 'تاريخ التسليم فارغ.',
        'date_invalid' => 'قيمة ":field" ليست تاريخاً صالحاً.',
        'future_date' => 'قيمة ":field" تاريخ في المستقبل.',
        'before_opening' => 'التاريخ قبل أول رصيد للمادة (:date).',
        'unknown_unit' => 'الوحدة ":unit" غير معروفة.',
        'unknown_kind' => 'النوع ":kind" غير معروف (مستردة أو مستهلكة).',
        'invalid_yes_no' => 'قيمة ":field" يجب أن تكون نعم أو لا.',
        'serials_returnable_only' => 'يمكن تتبع الأرقام التسلسلية للمواد المستردة فقط.',
        'serials_need_screen' => 'رصيد المواد ذات الأرقام التسلسلية يُدخل من الشاشة.',
        'serial_tracked' => 'مادة ذات أرقام تسلسلية: سجّل تسليمها من الشاشة.',
        'below_zero' => 'الكمية أكبر من الرصيد المتاح في ذلك التاريخ (:available).',
        'unsafe_text' => 'قيمة ":field" تبدأ بحرف معادلة (= + - @).',
        'department_without_receiver' => 'لا يوجد متابع عهدة أو مدير فعّال لقسم ":department".',
        'self_handover' => 'لا يمكنك تسجيل تسليم لنفسك.',
        'invalid_choice' => 'الاختيار غير صالح.',
        'form_labels_missing' => 'الورقة لا تطابق الاستمارة: لم يُعثر على: :field.',
        'room_without_responsible' => 'لا يوجد مسؤول فعّال للغرفة ":room".',
        'registration_not_returnable' => 'المادة ":name" ليست مستردة: لا تُسجل في غرفة.',
        'condition_missing' => 'الحالة فارغة.',
        'condition_invalid' => 'الحالة ":condition" غير مفهومة (جديد / مستعمل / تالف).',
        'condition_split_mismatch' => 'مجموع الكميات في الحالة لا يساوي العدد (:available).',
        // Choices needed.
        'room_unknown' => 'لا توجد غرفة فعّالة باسم ":room": اختر الغرفة.',
        'room_department_only' => '":room" اسم قسم لا غرفة: اختر الغرفة.',
        'room_ambiguous' => 'أكثر من غرفة باسم ":room": اختر الغرفة.',
        'ambiguous_name' => 'يوجد أكثر من موظف باسم ":name": اختر المستلم.',
        'folded_suggestion' => 'لا تطابق تام لـ":name": أكّد الاقتراح أو اختر المستلم.',
        'no_match' => 'لا يوجد موظف مطابق لـ":name": اختر المستلم.',
        'unknown_department' => 'لا يوجد قسم باسم ":department": اختر القسم.',
        'no_recipient' => 'المستلم والقسم فارغان: اختر المستلم.',
        'duplicate_row' => 'صف مكرر (الصفوف :rows): تخطَّ أحدها.',
        // Warnings.
        'department_mismatch' => 'الموظف ليس من قسم ":department": تُسجل العهدة باسم الموظف.',
        'terminated_employee' => 'الموظف :name منتهية خدمته: تُضاف العهدة إلى إخلاء طرفه.',
        'existing_quantity_ignored' => 'المادة موجودة: لا تتغير كميتها بالاستيراد.',
        'detail_locked' => 'لا يمكن تغيير ":field" لمادة لها حركات أو أرقام تسلسلية.',
        'responsible_mismatch' => 'مسؤول الغرفة في النظام :responsible: الاسم في الاستمارة للعلم فقط.',
        'count_date_invalid' => 'تاريخ الجرد غير صالح (للعلم فقط).',
        // Information.
        'new_item' => 'مادة جديدة ":name" ستُضاف إلى الكتالوج (مستردة، بلا رصيد).',
        'condition_split' => 'الحالة المختلطة تُقسم إلى :rows أسطر.',
        'new_category' => 'فئة جديدة ":category" ستُنشأ.',
        'consumable_no_custody' => 'مادة مستهلكة: يُسجل التسليم ويُنقص الرصيد بلا عهدة.',
        'existing_item' => 'المادة موجودة: لم يُختر تحديث التفاصيل.',
        'existing_item_quantity' => 'المادة موجودة: الاستيراد لا يغيّر رصيدها.',
        'no_changes' => 'لا تغيير في تفاصيل المادة.',
        'numbered_handover' => 'تسليم مسجل مسبقاً (:number).',
        'skipped_by_choice' => 'تم تخطي الصف.',
        'needs_choice' => 'الصف يحتاج اختياراً.',
    ],

    'notifications' => [
        'preview_ready_title' => 'معاينة الاستيراد جاهزة',
        'preview_ready_body' => 'معاينة ملف :file جاهزة للمراجعة خلال 30 دقيقة.',
    ],
];
