<?php

/*
 * Resource groups selectable when creating a resource-scoped API token.
 *
 * Each group lists the Policy ability targets used by the `can:ability,Model`
 * (or bare `can:gate`) middleware already applied to routes in routes/api.php
 * and routes/api-v1.php. LibreNMS\Util\ApiTokenPermissions resolves a route's
 * resource by reading that same middleware, so adding a new API route only
 * requires updating this file if it should be reachable by resource-scoped
 * tokens -- no route changes are needed.
 *
 * A route gated by `can:` whose target is not listed in any group here is
 * denied to resource-scoped tokens (fail closed) until it is added below.
 */

return [
    'devices' => [
        'label' => 'Devices',
        'gates' => [
            \App\Models\Device::class,
            \App\Models\DeviceGroup::class,
            \App\Models\Component::class,
        ],
    ],

    'ports' => [
        'label' => 'Ports',
        'gates' => [
            \App\Models\Port::class,
            \App\Models\PortGroup::class,
            \App\Models\PortsNac::class,
            \App\Models\Link::class,
        ],
    ],

    'alerts' => [
        'label' => 'Alerts',
        'gates' => [
            \App\Models\Alert::class,
            \App\Models\AlertLog::class,
            \App\Models\AlertRule::class,
            \App\Models\AlertTemplate::class,
        ],
    ],

    'bills' => [
        'label' => 'Bills',
        'gates' => [
            \App\Models\Bill::class,
        ],
    ],

    'locations' => [
        'label' => 'Locations',
        'gates' => [
            \App\Models\Location::class,
        ],
    ],

    'inventory' => [
        'label' => 'Inventory',
        'gates' => [
            \App\Models\Sensor::class,
        ],
    ],

    'routing' => [
        'label' => 'Routing / BGP',
        'gates' => [
            \App\Models\BgpPeer::class,
            \App\Models\Route::class,
        ],
    ],

    'vlans' => [
        'label' => 'VLANs',
        'gates' => [
            \App\Models\Vlan::class,
        ],
    ],

    'vrfs' => [
        'label' => 'VRFs',
        'gates' => [
            \App\Models\Vrf::class,
        ],
    ],

    'logs' => [
        'label' => 'Logs',
        'gates' => [
            \App\Models\Eventlog::class,
            \App\Models\Syslog::class,
            \App\Models\AuthLog::class,
        ],
    ],

    'system' => [
        'label' => 'System / Pollers',
        'gates' => [
            \App\Models\Poller::class,
            \App\Models\PollerGroup::class,
            \App\Models\Service::class,
            'oxidized.search',
        ],
    ],
];
