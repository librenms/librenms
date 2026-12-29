<?php

declare(strict_types=1);

return [
    'all_devices' => 'Alla enheter',
    'attributes' => [
        'hostname' => 'Värdnamn',
        'features' => 'OS-funktioner',
        'hardware' => 'Hårdvara',
        'icon' => 'Ikon',
        'ip' => 'IP',
        'location' => 'Plats',
        'os' => 'Enhetens OS',
        'serial' => 'Serienummer',
        'sysDescr' => 'sysDescr',
        'sysName' => 'sysName',
        'sysObjectID' => 'sysObjectID',
        'version' => 'OS-version',
        'type' => 'Enhetstyp',
    ],

    'never_polled' => 'Aldrig pollad',
    'awaiting_discovery' => 'Den här enheten har inte upptäckts ännu. Sidan uppdateras automatiskt när upptäckten är klar.',
    'awaiting_discovery_edit' => 'Den här enheten har inte upptäckts ännu.',
    'discovery_complete' => 'Upptäckt slutförd, klicka för att uppdatera.',
    'vm_host' => 'VM-värd',
    'scheduled_maintenance' => 'Schemalagt underhåll',
    'delete_device' => 'Ta bort enhet',
    'delete' => 'Ta bort :name',
    'confirm_delete' => 'Är du säker på att du vill ta bort enheten :name?',
    'deleted' => 'Enheten :hostname har tagits bort.',
    'please_select' => 'Välj',
    'warning_monitored' => 'Varning! Detta tar bort enheten från övervakningen.',
    'warning_data' => 'Det tar även bort historisk data om den här enheten, såsom:',
    'device_group' => 'Enhetsgrupp',
    'show_filter' => 'Visa filter',
    'show_header' => 'Visa rubrik',
    'os' => 'OS',
    'status' => 'Status',
    'status_up' => 'Uppe',
    'status_down' => 'Nere',
    'device_type' => 'Enhetstyp',
    'types' => [
        'audiovisual' => 'Audiovisuellt',
        'collaboration' => 'Samarbete',
        'environment' => 'Miljö',
        'firewall' => 'Brandvägg',
        'iot' => 'IoT',
        'loadbalancer' => 'Lastbalanserare',
        'management' => 'Hantering',
        'network' => 'Nätverk',
        'optical' => 'Optiskt',
        'power' => 'Strömförsörjning',
        'printer' => 'Skrivare',
        'security' => 'Säkerhet',
        'server' => 'Server',
        'storage' => 'Lagring',
        'surveillance' => 'Övervakning',
        'timing' => 'Tidssynkronisering',
        'voice' => 'Telefoni',
        'wireless' => 'Trådlöst',
        'workstation' => 'Arbetsstation',
    ],
    'alerts_disabled' => 'Larm inaktiverade',
    'no_availability' => 'Varning: Inga tillgänglighetskällor är aktiverade för den här enheten. Minst en pollingsmetod måste vara aktiverad och inställd på att påverka tillgängligheten, annars visas enheten ALLTID som uppe',

    'edit' => [
        'delete_device' => 'Ta bort enhet',
        'rediscover_title' => 'Schemalägg enheten för omedelbar ny upptäckt av pollern',
        'rediscover' => 'Upptäck enheten igen',

        'hostname_title' => 'Ändra värdnamnet som används för namnupplösning',
        'hostname_ip' => 'Värdnamn / IP',

        'display_title' => 'Visningsnamn för den här enheten. Håll det kort. Tillgängliga platshållare: hostname, sysName, sysName_fallback, ip (till exempel ":sysName")',
        'display_name' => 'Visningsnamn',
        'system_default' => 'Systemstandard',

        'overwrite_ip_title' => 'Använd den här IP-adressen i stället för den upplösta vid polling',
        'no_snmp_title' => 'Utan SNMP upptäcks inte dessa uppgifter – ange dem här',
        'sysName' => 'sysName',
        'hardware' => 'Hårdvara',
        'os' => 'OS',
        'overwrite_ip' => 'Skriv över IP (använd inte)',

        'description' => 'Beskrivning',
        'type' => 'Typ',
        'static_groups' => 'Statiska grupper',

        'override_sysLocation' => 'Åsidosätt sysLocation',
        'coordinates_title' => 'Ange koordinater i formatet [latitud,longitud]',

        'override_sysContact' => 'Åsidosätt sysContact',

        'depends_on' => 'Den här enheten är beroende av',
        'none' => 'Ingen',

        'poller_group' => 'Pollergrupp',
        'poller_group_general' => 'Allmänt',
        'default_poller' => '(standardpoller)',

        'disable_polling_alerting' => 'Inaktivera polling och larm',
        'disable_alerting' => 'Inaktivera larm',

        'ignore_alert_tag' => 'Ignorera larmtagg',
        'ignore_alert_tag_title' => "Tagga enheten för att ignorera larm. Larmkontroller körs fortfarande.\nLarmregler kan läsa ignoreringstaggen.\nOm taggen för att ignorera larm är aktiverad matchar larmregeln inte villkoret `devices.ignore = 0` eller `macros.device = 1`.",

        'ignore_device_status' => 'Ignorera enhetsstatus',
        'ignore_device_status_title' => 'Tagga enheten för att ignorera status. Den kommer alltid att visas som online.',

        'save' => 'Spara',

        'last_polled' => 'Senast pollad',
        'last_discovered' => 'Senast upptäckt',

        'rediscover_error' => 'Det gick inte att schemalägga enheten för ny upptäckt',
    ],

    'oxidized' => [
        'connection_error' => 'Kunde inte hämta enhetsinformationen från Oxidized',
    ],
];
