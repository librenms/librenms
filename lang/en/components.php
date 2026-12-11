<?php

declare(strict_types=1);

return [
    'selectable-table' => [
        'selected' => ':count selected',
        'select_page' => 'Select all rows on this page',
        'page_selected' => 'All :count rows on this page are selected.',
        'select_all_matching' => 'Select all :count matching rows',
        'all_matching_selected' => 'All :count matching rows are selected.',
        'per_page' => 'Rows per page',
        'no_rows' => 'No matching rows',
    ],

    'notification-subscription-status' => [
        'no-support' => 'This browser does not support notifications',
        'no-transport' => 'To enable browser notifications, an alert transport must reference this user',
        'enabled' => 'Notifications enabled for this browser',
        'disabled' => 'Notifications disabled for this browser',
        'enable' => 'Enable',
        'disable' => 'Disable',
    ],

    'maintenance-mode' => [
        'button' => [
            'maintenance_mode' => 'Maintenance Mode',
            'device_under_maintenance' => 'Device under Maintenance',
        ],
        'titles' => [
            'device_maintenance' => 'Device Maintenance',
            'end_maintenance' => 'End Maintenance',
        ],
        'confirm' => [
            'end_prompt' => 'Are you sure you want to end maintenance for this device?',
        ],
        'form' => [
            'notes_label' => 'Notes:',
            'notes_placeholder' => 'Maintenance notes',
            'duration_label' => 'Duration:',
            'behavior_label' => 'Behavior:',
            'start_maintenance' => 'Start Maintenance',
            'end_maintenance' => 'End Maintenance',
        ],
        'errors' => [
            'enable' => 'Failed to set this device into maintenance mode',
            'disable' => 'Failed to disable maintenance mode',
        ],
    ],
];
