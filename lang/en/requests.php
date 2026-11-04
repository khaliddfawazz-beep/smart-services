<?php

return [
    'fields' => [
        'id' => 'ID',
        'title' => 'Title',
        'student' => 'Student',
        'type' => 'Type',
        'priority' => 'Priority',
        'status' => 'Status',
        'current_department' => 'Current Department',
        'created_at' => 'Created At',
        'received' => 'Received',
        'submitted' => 'Submitted',
        'last_updated' => 'Last Updated',
        'redirected' => 'Redirected',
        'reason' => 'Reason',
        'note' => 'Note',
        'new_status' => 'New Status',
        'new_department' => 'New Department',
        'visibility' => 'Visibility',
    ],
    'status' => [
        'new' => 'New',
        'in_progress' => 'In Progress',
        'resolved' => 'Resolved',
        'closed' => 'Closed',
    ],
    'priority' => [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ],
    'type' => [
        'issue' => 'Issue',
        'service_request' => 'Service Request',
        'inquiry' => 'Inquiry',
        'unclassified' => 'Unclassified',
    ],
    'filters' => [
        'status' => 'Status',
        'redirected_only' => 'Redirected only',
        'priority' => 'Priority',
        'type' => 'Type',
    ],
    'actions' => [
        'change_status' => 'Change Status',
        'add_note' => 'Add Note',
        'redirect' => 'Redirect',
    ],
    'redirect' => [
        'confirm_loop' => 'Warning: this request was previously in this department and was redirected to you. Are you sure you want to send it back again?',
    ],
    'notes' => [
        'internal' => 'Internal note',
        'internal_toggle' => 'Internal note (hidden from student)',
        'visible_to_student' => 'Visible to student',
        'confirm_public' => 'I confirm this note will be visible to the student and cannot be edited later.',
    ],
    'validation' => [
        'public_note_confirmation' => 'Confirm that this note should be visible to the student before saving.',
        'category_department' => 'The category must be active and belong to the request’s current department.',
    ],
    'events' => [
        'title' => 'Request history',
        'created_at' => 'Time',
        'type' => 'Action',
        'actor' => 'By',
        'department_change' => 'From - To',
        'reason' => 'Reason / Note',
        'visibility' => 'Visibility',
        'types' => [
            'created' => 'Created',
            'redirected' => 'Redirected',
            'status_changed' => 'Status changed',
            'note' => 'Note',
        ],
    ],
];
