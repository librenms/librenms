<?php

declare(strict_types=1);

namespace LibreNMS\Polling\Method\Definitions;

use App\View\FieldSchema\FieldDefinition;

final class IcmpDefinition extends PollingMethodDefinition
{
    public function icon(): string
    {
        return 'fa-arrow-right-arrow-left';
    }

    /**
     * @return FieldDefinition[]
     */
    public function fields(): array
    {
        return [
            'ip_version' => FieldDefinition::make('ip_version', 'select')
                ->options([
                    'default' => 'Auto',
                    'match_snmp_transport' => 'Match SNMP Transport',
                    'ipv4' => 'IPv4 Only',
                    'ipv6' => 'IPv6 Only',
                ]),
        ];
    }
}
