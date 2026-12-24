<?php

declare(strict_types=1);

return [
    'affects_availability' => 'Påverkar tillgänglighet',
    'methods' => [
        'snmp' => 'SNMP',
        'icmp' => 'ICMP',
        'ipmi' => 'IPMI',
        'proxmox-api' => 'Proxmox API',
        'unix-agent' => 'Unix-agent',
        'unknown' => 'Okänd',
    ],
    'method_settings' => [
        'icmp' => [
            'ip_version' => 'IP-version',
        ],
        'ipmi' => [
            'hostname' => 'Värdnamn',
            'port' => 'Port',
            'ciphersuite' => 'Chiffersvit',
            'timeout' => 'Tidsgräns',
            'type' => 'Gränssnitt',
        ],
        'proxmox-api' => [
            'hostname' => 'Värdnamn',
            'port' => 'Port',
            'timeout' => 'Tidsgräns',
            'verify_ssl' => 'Verifiera TLS-certifikat',
        ],
        'snmp' => [
            'version' => 'SNMP-version',
            'transport' => 'SNMP-transport',
            'port' => 'SNMP-portnummer',
            'retries' => 'SNMP-återförsök',
            'timeout' => 'SNMP-tidsgräns',
            'max_repeaters' => 'SNMP max repeaters',
            'max_oid' => 'SNMP max OID',
            'bulk' => 'SNMP-bulkförfrågningar',
            'context' => 'SNMP-kontext',
            'port_association_mode' => 'Portkopplingsläge',
        ],
        'unix-agent' => [
            'use_localhost' => 'Använd localhost',
            'port' => 'Unix-agentport',
            'timeout' => 'Tidsgräns för Unix-agent',
        ],
    ],
    'secret_types' => [
        'snmp-community' => 'SNMP v1/v2c Community',
        'snmp-v3' => 'SNMP v3',
        'ipmi' => 'IPMI',
        'proxmox-api' => 'Proxmox API',
        'unknown' => 'Okänd',
    ],
    'unknown_type' => 'Okänd (:type)',
    'unknown_secret_type' => 'Den här versionen av LibreNMS känner inte till hemlighetstypen :type; endast beskrivningen kan redigeras.',
    'unknown_methods' => 'Okända pollingsmetoder',
    'unknown_methods_help' => 'Den här versionen av LibreNMS känner inte till dessa pollingsmetoder, så de används inte.',
    'method_added' => 'Pollingsmetod tillagd.',
    'method_updated' => 'Pollingsmetod uppdaterad.',
    'method_removed' => 'Pollingsmetod borttagen.',
    'method_exists' => 'Den här pollingsmetoden är redan konfigurerad för enheten.',
    'select_credential' => 'Välj befintlig inloggningsuppgift',
    'credential_type_mismatch' => 'Den här typen av hemlighet kan inte användas med vald pollingsmetod och dess inställningar, till exempel en community med SNMP v3.',
    'snmp_version_secret_mismatch' => 'SNMP :version kräver en hemlighet av typen :type.',
    'reachability_failed' => 'Kunde inte ansluta till :hostname med :method.',
    'reachability_check_failed' => 'Nåbarhetskontroll misslyckades',
    'validation_failed' => 'Validering misslyckades',
    'settings' => [
        'settings' => [
            'poller_groups' => [
                'description' => 'Tilldelade grupper',
                'help' => 'Den här noden behandlar endast enheter i dessa pollergrupper.',
            ],
            'poller_enabled' => [
                'description' => 'Poller aktiverad',
                'help' => 'Aktivera pollerarbetare på den här noden.',
            ],
            'poller_workers' => [
                'description' => 'Pollerarbetare',
                'help' => 'Antal pollerarbetare som ska startas på den här noden.',
            ],
            'poller_frequency' => [
                'description' => 'Pollerfrekvens (varning!)',
                'help' => 'Hur ofta enheter ska pollas på den här noden. Varning! Om du ändrar detta utan att justera RRD-filerna slutar grafer att fungera. Se dokumentationen för mer information.',
            ],
            'poller_down_retry' => [
                'description' => 'Återförsök vid nere-enhet',
                'help' => 'Väntetid före nytt försök när en enhet är nere vid ett pollingsförsök på den här noden.',
            ],
            'discovery_enabled' => [
                'description' => 'Upptäckt aktiverad',
                'help' => 'Aktivera upptäcktsarbetare på den här noden.',
            ],
            'discovery_workers' => [
                'description' => 'Upptäcktsarbetare',
                'help' => 'Antal upptäcktsarbetare som ska köras på den här noden. Ett för högt värde kan orsaka överbelastning.',
            ],
            'discovery_frequency' => [
                'description' => 'Upptäcktsfrekvens',
                'help' => 'Hur ofta enhetsupptäckt ska köras på den här noden. Standard är 4 gånger per dygn.',
            ],
            'services_enabled' => [
                'description' => 'Tjänster aktiverade',
                'help' => 'Aktivera tjänstearbetare på den här noden.',
            ],
            'services_workers' => [
                'description' => 'Tjänstearbetare',
                'help' => 'Antal tjänstearbetare på den här noden.',
            ],
            'services_frequency' => [
                'description' => 'Tjänstefrekvens',
                'help' => 'Hur ofta tjänster ska köras på den här noden. Detta måste matcha pollerfrekvensen.',
            ],
            'billing_enabled' => [
                'description' => 'Fakturering aktiverad',
                'help' => 'Aktivera faktureringsarbetare på den här noden.',
            ],
            'billing_frequency' => [
                'description' => 'Faktureringsfrekvens',
                'help' => 'Hur ofta faktureringsdata ska samlas in på den här noden.',
            ],
            'billing_calculate_frequency' => [
                'description' => 'Beräkningsfrekvens för fakturering',
                'help' => 'Hur ofta fakturaanvändning ska beräknas på den här noden.',
            ],
            'alerting_enabled' => [
                'description' => 'Larmhantering aktiverad',
                'help' => 'Aktivera larmarbetaren på den här noden.',
            ],
            'alerting_frequency' => [
                'description' => 'Larmfrekvens',
                'help' => 'Hur ofta larmregler ska kontrolleras på den här noden. Data uppdateras endast med pollerfrekvensen.',
            ],
            'ping_enabled' => [
                'description' => 'Snabb ping aktiverad',
                'help' => 'Fast Ping pingar enheter för att kontrollera om de är uppe eller nere',
            ],
            'ping_frequency' => [
                'description' => 'Pingfrekvens',
                'help' => 'Hur ofta ping ska kontrolleras på den här noden. Varning! Om du ändrar detta måste du göra ytterligare ändringar. Se dokumentationen för Fast Ping.',
            ],
            'update_enabled' => [
                'description' => 'Dagligt underhåll aktiverat',
                'help' => 'Kör underhållsskriptet daily.sh och starta om dispatcher-tjänsten efteråt.',
            ],
            'update_frequency' => [
                'description' => 'Underhållsfrekvens',
                'help' => 'Hur ofta dagligt underhåll ska köras på den här noden. Standard är 1 dag. Ändra inte detta.',
            ],
            'loglevel' => [
                'description' => 'Loggnivå',
                'help' => 'Loggnivå för dispatcher-tjänsten.',
            ],
            'watchdog_enabled' => [
                'description' => 'Watchdog aktiverad',
                'help' => 'Watchdog övervakar loggfilen och startar om tjänsten om loggfilen inte uppdateras',
            ],
            'watchdog_log' => [
                'description' => 'Loggfil att övervaka',
                'help' => 'Standard är loggfilen för LibreNMS.',
            ],
        ],
        'units' => [
            'seconds' => 'Sekunder',
            'workers' => 'Arbetare',
        ],
    ],
];
