<?php

declare(strict_types=1);

return [
    'database_connect' => [
        'title' => 'Fel vid anslutning till databasen',
    ],
    'database_inconsistent' => [
        'title' => 'Inkonsekvent databas',
        'header' => 'Inkonsekvenser upptäcktes i databasen vid ett databasfel. Åtgärda dem för att fortsätta.',
    ],
    'dusk_unsafe' => [
        'title' => 'Det är osäkert att köra Dusk i produktion',
        'message' => 'Kör ":command" för att ta bort Dusk. Om du är utvecklare ställer du in rätt APP_ENV.',
    ],
    'file_write_failed' => [
        'title' => 'Fel: Kunde inte skriva till filen',
        'message' => 'Det gick inte att skriva till filen (:file). Kontrollera behörigheter och SELinux/AppArmor.',
    ],
    'host_exists' => [
        'hostname_exists' => 'Enheten :hostname finns redan',
        'ip_exists' => 'Kan inte lägga till :hostname eftersom enheten :existing redan använder IP-adressen :ip',
        'sysname_exists' => 'Enheten :hostname finns redan på grund av duplicerat sysName: :sysname',
    ],
    'host_name_empty' => 'Värdnamnet är tomt',
    'missing_secret' => 'Inloggningsuppgifter krävs för att lägga till en enhet med :method utan kontroll, och det finns inga förvalda inloggningsuppgifter.',
    'invalid_auth_mechanism' => [
        'title' => 'Ogiltig autentiseringsmekanism',
        'message' => 'Ingen giltig autentiseringsmekanism är konfigurerad. Kontrollera inställningen auth_mechanism.',
    ],
    'host_unreachable' => [
        'unpingable' => 'Kunde inte pinga :hostname (:ip)',
        'unsnmpable' => 'Kunde inte ansluta till :hostname. Kontrollera SNMP-uppgifterna och SNMP-nåbarheten.',
        'unresolvable' => 'Värdnamnet kunde inte lösas till en IP-adress',
        'no_reply_secret' => 'SNMP :version: Inget svar med inloggningsuppgiften ":secret"',
    ],
    'ldap_missing' => [
        'title' => 'PHP-stöd för LDAP saknas',
        'message' => 'PHP saknar stöd för LDAP. Installera eller aktivera PHP-tillägget för LDAP.',
    ],
    'maximum_execution_time_exceeded' => [
        'title' => 'Maximal exekveringstid på :seconds sekund har överskridits|Maximal exekveringstid på :seconds sekunder har överskridits',
        'message' => 'Sidladdningen överskred den maximala exekveringstid som konfigurerats i PHP. Öka max_execution_time i din php.ini eller uppgradera serverns hårdvara.',
    ],
    'unserializable_route_cache' => [
        'title' => 'Fel orsakat av PHP-versionskonflikt',
        'message' => 'Den PHP-version som webbservern kör (:web_version) matchar inte CLI-versionen (:cli_version)',
    ],
    'snmp_version_unsupported' => [
        'message' => 'SNMP-versionen ":snmpver" stöds inte; måste vara v1, v2c eller v3',
    ],
];
