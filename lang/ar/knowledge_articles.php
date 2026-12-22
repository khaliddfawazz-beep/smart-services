<?php

return [
    'singular' => 'مقالة معرفية',
    'plural' => 'المقالات المعرفية',
    'navigation' => 'المعرفة',
    'fields' => [
        'title' => 'العنوان',
        'category' => 'التصنيف',
        'content' => 'المحتوى',
        'source_note' => 'المصدر (للتوثيق فقط)',
        'content_counter' => ':count من :max حرف للمقالة',
        'is_published' => 'منشور',
        'ai_sync_status' => 'حالة مزامنة الذكاء الاصطناعي',
        'sync_status' => 'حالة المزامنة',
        'store_name' => 'اسم المخزن',
        'last_synced_at' => 'آخر مزامنة',
        'updated_at' => 'آخر تحديث',
    ],
    'published' => 'منشور',
    'unpublished' => 'غير منشور',
    'sync_status' => [
        'not_synced' => 'غير متزامن',
    ],
    'validation' => [
        'title_too_long' => 'يجب ألا يتجاوز العنوان :max حرفاً.',
        'article_too_long' => 'يجب ألا يتجاوز طول المقالة كاملة :max حرفاً.',
    ],
];