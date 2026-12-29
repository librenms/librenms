<?php

declare(strict_types=1);

return [
    'selectable-table' => [
        'selected' => 'Valda: :count',
        'select_page' => 'Markera alla rader på den här sidan',
        'page_selected' => 'Alla :count rader på den här sidan är markerade.',
        'select_all_matching' => 'Markera alla :count matchande rader',
        'all_matching_selected' => 'Alla :count matchande rader är markerade.',
        'per_page' => 'Rader per sida',
        'no_rows' => 'Inga matchande rader',
    ],

    'notification-subscription-status' => [
        'no-support' => 'Den här webbläsaren stöder inte aviseringar',
        'no-transport' => 'För att aktivera webbläsaraviseringar måste en larmtransport hänvisa till den här användaren',
        'enabled' => 'Aviseringar är aktiverade för den här webbläsaren',
        'disabled' => 'Aviseringar är inaktiverade för den här webbläsaren',
        'enable' => 'Aktivera',
        'disable' => 'Inaktivera',
    ],

    'maintenance-mode' => [
        'button' => [
            'maintenance_mode' => 'Underhållsläge',
            'device_under_maintenance' => 'Enhet under underhåll',
        ],
        'titles' => [
            'device_maintenance' => 'Enhetsunderhåll',
            'end_maintenance' => 'Avsluta underhåll',
        ],
        'confirm' => [
            'end_prompt' => 'Är du säker på att du vill avsluta underhållet för den här enheten?',
        ],
        'form' => [
            'notes_label' => 'Anteckningar:',
            'notes_placeholder' => 'Underhållsanteckningar',
            'duration_label' => 'Varaktighet:',
            'behavior_label' => 'Beteende:',
            'start_maintenance' => 'Starta underhåll',
            'end_maintenance' => 'Avsluta underhåll',
        ],
        'errors' => [
            'enable' => 'Det gick inte att sätta enheten i underhållsläge',
            'disable' => 'Det gick inte att inaktivera underhållsläget',
        ],
    ],
];
