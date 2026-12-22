<?php

return [
    'singular' => 'Knowledge Article',
    'plural' => 'Knowledge Articles',
    'navigation' => 'Knowledge',
    'fields' => [
        'title' => 'Title',
        'category' => 'Category',
        'content' => 'Content',
        'source_note' => 'Source (documentation only)',
        'content_counter' => ':count of :max article characters',
        'is_published' => 'Published',
        'ai_sync_status' => 'AI Sync Status',
        'sync_status' => 'Sync Status',
        'store_name' => 'Store Name',
        'last_synced_at' => 'Last Synced At',
        'updated_at' => 'Updated At',
    ],
    'published' => 'Published',
    'unpublished' => 'Unpublished',
    'sync_status' => [
        'not_synced' => 'Not synced',
    ],
    'validation' => [
        'title_too_long' => 'The title may not be greater than :max characters.',
        'article_too_long' => 'The complete article may not be greater than :max characters.',
    ],
];