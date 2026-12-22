<?php

return [
    'prompt_version' => env('AI_PROMPT_VERSION', 'v1'),
    'max_input_chars' => 1500,
    'catalog_description_max_chars' => 400,
    'summary_max_chars' => 300,
    'rag' => [
        'min_score' => (float) env('AI_RAG_MIN_SCORE', 0.60),
        'top_k' => 4,
        'max_passages_to_answer' => 3,
        'max_passage_chars' => 1500,
        'max_query_chars' => 600,
        'max_steps' => 8,
        'max_step_chars' => 400,
    ],
    'analyze' => [
        'link_ttl_hours' => (int) env('AI_ANALYZE_LINK_TTL_HOURS', 24),
        'max_total_seconds' => (float) env('AI_ANALYZE_MAX_TOTAL_SECONDS', 30),
        'min_seconds_for_rag' => (float) env('AI_ANALYZE_MIN_SECONDS_FOR_RAG', 8),
        'rate_limits' => [
            'per_minute' => (int) env('AI_ANALYZE_RATE_LIMIT_PER_MINUTE', 6),
            'per_hour' => (int) env('AI_ANALYZE_RATE_LIMIT_PER_HOUR', 30),
        ],
    ],
    'safety' => [
        'terms' => [
            // Gas
            'ريحة غاز',
            'رائحة غاز',
            'تسرب غاز',
            'تسريب غاز',
            'gas leak',
            'smell of gas',

            // Fire and smoke
            'حريق',
            'حرائق',
            'دخان',
            'ريحة حريق',
            'رائحة حريق',
            'رائحة حرق',
            'ريحة شي محروق',
            'نار',
            'fire',
            'smoke',
            'burning smell',

            // Electrical danger
            'شرر',
            'شرارة',
            'ماس كهربائي',
            'تماس كهربائي',
            'صعقة',
            'صعق',
            'اسلاك مكشوفة',
            'sparks',
            'electric shock',
            'exposed wires',

            // Water and flooding
            'فيضان',
            'تسرب مياه غزير',
            'غرق',
            'flood',

            // Injury
            'إصابة',
            'مصاب',
            'اغماء',
            'إغماء',
            'injury',
            'unconscious',
        ],
    ],
];
