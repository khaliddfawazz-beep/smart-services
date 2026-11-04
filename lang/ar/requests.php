<?php

return [
    'fields' => [
        'id' => 'الرقم',
        'title' => 'العنوان',
        'student' => 'الطالب',
        'type' => 'النوع',
        'priority' => 'الأولوية',
        'status' => 'الحالة',
        'current_department' => 'القسم الحالي',
        'created_at' => 'تاريخ الإنشاء',
        'received' => 'تاريخ الاستلام',
        'submitted' => 'تاريخ التقديم',
        'last_updated' => 'آخر تحديث',
        'redirected' => 'معاد توجيهه',
        'reason' => 'السبب',
        'note' => 'ملاحظة',
        'new_status' => 'الحالة الجديدة',
        'new_department' => 'القسم الجديد',
        'visibility' => 'الظهور',
    ],
    'status' => [
        'new' => 'جديد',
        'in_progress' => 'قيد التنفيذ',
        'resolved' => 'تم الحل',
        'closed' => 'مغلق',
    ],
    'priority' => [
        'low' => 'منخفض',
        'medium' => 'متوسط',
        'high' => 'عالي',
    ],
    'type' => [
        'issue' => 'مشكلة',
        'service_request' => 'طلب خدمة',
        'inquiry' => 'استفسار',
        'unclassified' => 'غير مصنف',
    ],
    'filters' => [
        'status' => 'الحالة',
        'redirected_only' => 'المعاد توجيهها فقط',
        'priority' => 'الأولوية',
        'type' => 'النوع',
    ],
    'actions' => [
        'change_status' => 'تغيير الحالة',
        'add_note' => 'إضافة ملاحظة',
        'redirect' => 'إعادة التوجيه',
    ],
    'redirect' => [
        'confirm_loop' => 'تحذير: هذا الطلب كان في هذا القسم سابقاً وتم تحويله إليك. هل أنت متأكد من إعادته مرة أخرى؟',
    ],
    'notes' => [
        'internal' => 'ملاحظة داخلية',
        'internal_toggle' => 'ملاحظة داخلية (مخفية عن الطالب)',
        'visible_to_student' => 'ظاهرة للطالب',
        'confirm_public' => 'أؤكد نشر هذه الملاحظة للطالب ولا يمكن تعديلها لاحقاً.',
    ],
    'validation' => [
        'public_note_confirmation' => 'يرجى تأكيد نشر الملاحظة للطالب قبل الحفظ.',
        'category_department' => 'يجب أن يكون التصنيف نشطاً ويتبع القسم الحالي للطلب.',
    ],
    'events' => [
        'title' => 'سجل الطلب',
        'created_at' => 'الوقت',
        'type' => 'الإجراء',
        'actor' => 'بواسطة',
        'department_change' => 'من - إلى',
        'reason' => 'السبب / الملاحظة',
        'visibility' => 'الظهور',
        'types' => [
            'created' => 'إنشاء',
            'redirected' => 'إعادة توجيه',
            'status_changed' => 'تغيير الحالة',
            'note' => 'ملاحظة',
        ],
    ],
];
