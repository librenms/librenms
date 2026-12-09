<?php

namespace LibreNMS\Polling\Method\Definitions;

use App\View\FieldSchema\FieldDefinition;

final class BmcDefinition extends PollingMethodDefinition
{
    public function icon(): string
    {
        return 'fa-network-wired';
    }

    public function fields(): array
    {
        return [
            'hostname' => FieldDefinition::make('hostname', 'text')
                ->placeholder('Default: IPMI host or device\'s hostname'),
        ];
    }
}
