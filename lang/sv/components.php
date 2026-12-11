<?php

declare(strict_types=1);

return [
    'notification-subscription-status' => [
        'no-support' => 'Den här webbläsaren stöder inte aviseringar',
        'no-transport' => 'För att aktivera webbläsaraviseringar måste det finnas en varningstransport som hänvisar till denna användare',
        'enabled' => 'Aviseringar har aktiverats för den här webbläsaren',
        'disabled' => 'Aviseringar har inaktiverats för den här webbläsaren',
        'enable' => 'Aktivera',
        'disable' => 'Inaktivera',
    ],
    'maintenance-mode' => [
        'button' => [
            'maintenance_mode' => 'Underhållsläge',
            'device_under_maintenance' => 'Enhet under underhåll',
        ],
        'titles' => [
            'device_maintenance' => 'Underhåll av enheten',
            'end_maintenance' => 'Avsluta underhåll',
        ],
        'confirm' => [
            'end_prompt' => 'Är du säker på att du vill avsluta underhållet för den här enheten?',
        ],
        'form' => [
            'notes_label' => 'Anmärkningar:',
            'notes_placeholder' => 'Underhållsanteckningar',
            'duration_label' => 'Varaktighet:',
            'behavior_label' => 'Beteende:',
            'start_maintenance' => 'Starta underhåll',
            'end_maintenance' => 'Avsluta underhåll',
        ],
        'errors' => [
            'enable' => 'Ett fel uppstod när enheten sattes i underhållsläge',
            'disable' => 'Ett fel uppstod när underhållsläget inaktiverades',
        ],
    ],
];
