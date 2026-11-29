<?php

declare(strict_types=1);

return [
    'end_of_service' => 'أُلغي لانتهاء الخدمة.',
    'not_complete' => 'لا يمكن إعادة إصدار الشهادة قبل اكتمال براءة الذمة.',
    'already_complete' => 'براءة الذمة مكتملة وصدرت شهادتها.',
    'items_pending' => 'لا يمكن إصدار براءة الذمة ما دام هناك بند معلّق.',
    'custody_item_by_custody_flows' => 'بنود العهد تُغلق فقط بإرجاع العهدة أو شطبها.',
    'item_by_reassignment' => 'يُغلق هذا البند عند تعيين شخص آخر أو إعادة إسناد التقييم.',
    'item_not_pending' => 'هذا البند ليس معلّقاً.',
    'certificate' => [
        'title' => 'براءة ذمة',
        'body' => 'تشهد إدارة الشركة بأن الموظف :name (الرقم الوظيفي :number)، المنتهية خدمته بتاريخ :date، قد أخلى ذمته من جميع العهد والالتزامات تجاه الشركة.',
        'issued_on' => 'تاريخ الإصدار',
        'supersedes' => 'تحل هذه الشهادة محل الشهادة الصادرة بتاريخ :date.',
    ],
    'notifications' => [
        'clearance_reminder' => ['title' => 'براءة ذمة غير مكتملة', 'body' => 'براءة ذمة الموظف :employee ما زالت غير مكتملة.'],
        'clearance_opened' => ['title' => 'فُتحت براءة ذمة', 'body' => 'فُتحت براءة ذمة للموظف :employee.'],
        'clearance_completed' => ['title' => 'اكتملت براءة ذمة', 'body' => 'اكتملت براءة ذمة الموظف :employee وصدرت شهادتها.'],
    ],
];
