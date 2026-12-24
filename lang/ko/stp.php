<?php

declare(strict_types=1);

return [
    'stp_info' => 'STP 인스턴스 정보',
    'stp_ports' => 'STP 포트',
    'vlan' => 'VLAN',
    'root_bridge' => '루트 브리지',
    'bridge_address' => '브리지 주소 (MAC)',
    'protocol' => '프로토콜 사양',
    'priority' => '우선순위',
    'last_topology_change' => '토폴로지 변경 후 경과 시간',
    'topology_changes' => '토폴로지 변경 횟수',
    'designated_root' => '지정 루트 (MAC)',
    'root_cost' => '루트 코스트',
    'root_port' => '루트 포트',
    'max_age' => 'Max age (초)',
    'hello_time' => 'Hello time (초)',
    'hold_time' => 'Hold time (초)',
    'forward_delay' => 'Forward delay (초)',
    'bridge_max_age' => '브리지 max age (초)',
    'bridge_hello_time' => '브리지 hello time (초)',
    'bridge_forward_delay' => '브리지 forward delay (초)',

    // additional strings used in views
    'yes' => '예',
    'no' => '아니요',

    'port' => '포트',
    'state' => '상태',
    'enable' => '활성화',
    'path_cost' => '경로 코스트',
    'designated_root_short' => '지정 루트',
    'designated_cost' => '지정 코스트',
    'designated_bridge' => '지정 브리지',
    'designated_port' => '지정 포트',
    'forward_transitions' => 'Forward 전환 횟수',
];
