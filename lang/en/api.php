<?php

return [
    'errors' => [
        'validation_failed' => 'The submitted data is invalid.',
        'invalid_credentials' => 'The email or password is incorrect.',
        'unauthenticated' => 'Authentication is required.',
        'forbidden' => 'You are not allowed to perform this action.',
        'not_found' => 'The requested resource was not found.',
        'analysis_not_answered' => 'Only answered analyses can be marked as solved.',
        'analysis_already_submitted' => 'This analysis has already been submitted with a request.',
        'too_many_requests' => 'Too many requests. Please try again later.',
        'idempotency_key_reused' => 'This idempotency key was already used with a different request.',
        'server_error' => 'An unexpected error occurred.',
    ],
    'validation' => [
        'invalid_attachment' => 'The selected image upload is invalid, expired, or already used.',
        'invalid_analysis' => 'The selected analysis is invalid, expired, already used, or not available.',
    ],
];
