<?php

return [
    'base_url' => env('DIFY_BASE_URL', 'https://api.dify.ai/v1'),
    'triage_app_key' => env('DIFY_TRIAGE_APP_KEY'),
    'answer_app_key' => env('DIFY_ANSWER_APP_KEY'),
    'knowledge_key' => env('DIFY_KNOWLEDGE_KEY'),
    'dataset_id' => env('DIFY_DATASET_ID'),
    'timeouts' => [
        'connect' => 5,
        'retrieve' => 8,
        'triage_workflow' => 15,
        'answer_workflow' => 25,
        'document_write' => 15,
        'document_status' => 8,
    ],
    'knowledge_document' => [
        'separator' => '=====',
        'max_length' => 3000,
        'overlap' => 1,
    ],
    'capture_path' => storage_path('app/dify-capture'),
];
