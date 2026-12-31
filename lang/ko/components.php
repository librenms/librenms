<?php

declare(strict_types=1);

return [
    'notification-subscription-status' => [
        'no-support' => '이 브라우저는 알림을 지원하지 않습니다',
        'no-transport' => '브라우저 알림을 사용하려면 이 사용자를 참조하는 경보 트랜스포트가 있어야 합니다',
        'enabled' => '이 브라우저에서 알림이 활성화되었습니다',
        'disabled' => '이 브라우저에서 알림이 비활성화되었습니다',
        'enable' => '활성화',
        'disable' => '비활성화',
    ],

    'maintenance-mode' => [
        'button' => [
            'maintenance_mode' => '유지보수 모드',
            'device_under_maintenance' => '유지보수 중인 장비',
        ],
        'titles' => [
            'device_maintenance' => '장비 유지보수',
            'end_maintenance' => '유지보수 종료',
        ],
        'confirm' => [
            'end_prompt' => '이 장비의 유지보수를 종료하시겠습니까?',
        ],
        'form' => [
            'notes_label' => '메모:',
            'notes_placeholder' => '유지보수 메모',
            'duration_label' => '기간:',
            'behavior_label' => '동작:',
            'start_maintenance' => '유지보수 시작',
            'end_maintenance' => '유지보수 종료',
        ],
        'errors' => [
            'enable' => '이 장비를 유지보수 모드로 설정하는 중 오류가 발생했습니다',
            'disable' => '유지보수 모드를 해제하는 중 오류가 발생했습니다',
        ],
    ],
];
