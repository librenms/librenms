<?php

declare(strict_types=1);

return [
    'maintenance' => [
        'maintenance' => 'Underhåll',
        'behavior' => [
            'options' => [
                'skip_alerts' => 'Hoppa över larm',
                'mute_alerts' => 'Tysta larm',
                'run_alerts' => 'Kör larm',
            ],
            'tooltip' => '- Hoppa över larm: Inga nya larm skapas och befintliga larm avslutas inte.
        - Tysta larm: Larm skapas och avslutas som vanligt, men alla användaraviseringar som e-post undertrycks.
        - Kör larm: Larm körs som vanligt och användare aviseras. Det här alternativet gör underhållet enbart kosmetiskt.',
        ],
        'title' => 'Titel',
    ],
];
