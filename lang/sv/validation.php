<?php

declare(strict_types=1);

return [
    'alpha_space' => ':attribute får endast innehålla bokstäver, siffror, understreck och mellanslag.',
    'ip_or_hostname' => ':attribute måste vara en giltig IP-adress, ett nätverk eller ett värdnamn.',
    'is_regex' => ':attribute är inte ett giltigt reguljärt uttryck.',
    'array_keys_not_empty' => ':attribute innehåller tomma arraynycklar.',

    'custom' => [
        'attribute-name' => [],
    ],

    'attributes' => [],

    'results' => [
        'autofix' => 'Försök att åtgärda automatiskt',
        'fix' => 'Åtgärda',
        'fixed' => 'Åtgärden slutfördes. Uppdatera sidan för att köra valideringarna igen.',
        'fetch_failed' => 'Det gick inte att hämta valideringsresultat',
        'backend_failed' => 'Det gick inte att läsa in data från servern. Kör ./validate.php i konsolen för att kontrollera.',
        'invalid_fixer' => 'Ogiltig åtgärd',
        'show_all' => 'Visa alla',
        'show_less' => 'Visa färre',
        'validate' => 'Validera',
        'validating' => 'Validerar',
        'skipped' => 'Överhoppad',
        'run' => 'Kör',
    ],
    'validations' => [
        'groups' => [
            'configuration' => 'Konfiguration',
            'database' => 'Databas',
            'dependencies' => 'Beroenden',
            'disk' => 'Disk',
            'distributedpoller' => 'Distribuerad poller',
            'mail' => 'E-post',
            'php' => 'PHP',
            'poller' => 'Poller',
            'programs' => 'Program',
            'python' => 'Python',
            'rrd' => 'RRD',
            'scheduler' => 'Schemaläggare',
            'smokeping' => 'SmokePing',
            'snmp' => 'SNMP',
            'system' => 'System',
            'updates' => 'Uppdateringar',
            'user' => 'Användare',
            'webserver' => 'Webbserver',
        ],
        'rrd' => [
            'CheckRrdVersion' => [
                'fail' => 'Versionen :installed_version av RRDtool är för gammal. Lägsta version som stöds är 1.5.5.',
                'fail_config' => 'Den angivna rrdtool_version :config_version är för gammal. Lägsta version som stöds är 1.5.5.',
                'fix' => 'Kommentera bort eller ta bort $config[\'rrdtool_version\'] = \':version\'; från din config.php-fil',
                'ok' => 'RRDtool-version OK',
            ],
            'CheckRrdBackend' => [
                'fail_extension' => 'Inställningen rrd.backend är php-rrd, men tillägget php-rrd är inte inläst.',
                'fix_backend' => 'lnms config:set rrd.backend rrdtool',
                'ok' => 'RRD-backendkonfiguration OK',
            ],
            'CheckRrdcachedConnectivity' => [
                'fail_socket' => ':socket finns inte. Anslutningstestet mot rrdcached misslyckades.',
                'fail_socket_connect' => 'Kan inte ansluta till rrdcached-socketen :socket som användaren :user: :error',
                'fix_socket_connect' => 'Kontrollera att rrdcached körs och att gruppen :group har läs- och skrivrättigheter till socketen: rrdcached-flaggor "-s :group -m 0660" före -l (SOCKGROUP och SOCKMODE på Debian och Ubuntu)',
                'fail_port' => 'Kan inte ansluta till rrdcached-servern :server på port :port',
                'ok' => 'Ansluten till rrdcached',
            ],
            'CheckRrdDirPermissions' => [
                'fail_root' => 'Din RRD-katalog ägs av root. Byt ägare till en användare som inte är root.',
                'fail_mode' => 'Din RRD-katalog har inte behörigheten 0775.',
                'ok' => 'rrd_dir är skrivbar',
            ],
            'CheckRrdStep' => [
                'fail' => 'Vissa RRD-filer har fel stegintervall. :bad/:total',
                'fail_bad_files' => 'Fel vid läsning av RRD-filer. :bad/:total',
                'list_bad_step_title' => 'RRD-filer med felaktigt stegintervall',
                'list_bad_files_title' => 'Fel vid körning av rrdinfo på filer',
                'list_bad_step_item' => ':file: stegintervallet är :step, men måste vara :target',
                'ok' => 'Alla :total RRD-filer har korrekt stegintervall.',
                'timeout' => 'Kontrollen av RRD-filer tog för lång tid och hoppades över. Kör :command för att kontrollera och åtgärda alla RRD-filer.',
            ],
        ],
        'configuration' => [
            'CheckDeprecatedOsDefinitions' => [
                'fail' => 'Lokala YAML-filer för OS-definitioner använder borttagna portinställningar som inte längre läses in.',
                'list' => 'Filer',
                'fix' => 'Uppdatera dessa OS-definitionsfiler till att använda inställningarna ports.* (https://docs.librenms.org/Developing/os/Settings/#ignoring-interfaces):',
                'replace' => 'Ersätt :old med :new',
                'remove' => 'Ta bort :old (används inte längre)',
            ],
            'CheckDeprecatedScripts' => [
                'warn' => 'Utfasade skript är schemalagda att köras. Dessa skript tas bort i nästa version.',
                'list' => 'Poster',
                'fix' => 'Ersätt :script med :command',
            ],
            'CheckDeprecatedTransports' => [
                'warn' => 'Larmtransporter för tjänster som inte längre finns är konfigurerade. Stöd för dessa transporter tas bort i nästa version.',
                'list' => 'Transporter',
                'fix' => 'Ersätt dessa transporter under Larm > Larmtransporter och ta sedan bort dem:',
            ],
            'CheckDeprecatedSettings' => [
                'warn' => 'Utfasade inställningar används. De slutar fungera i nästa version.',
                'list' => 'Inställningar',
                'step_rename' => 'Byt namn på :old till :new:',
                'step_device_display' => 'Ta bort :setting. device_display_default (Globala inställningar > Webbgränssnitt > Enhetsinställningar) har redan ersatt den:',
                'mail' => 'Byt från den gamla e-postlarmfunktionen till e-postlarmtransporter. Kontakttypen på varje transport styr vilka mottagare som får e-post.',
                'mail_transports' => 'Under Larm > Larmtransporter, kontrollera att du har en e-posttransport för var och en av dessa kontakttyper:',
                'mail_operations' => 'Under Larm > Åtgärder, lägg till dessa transporter i de åtgärder som dina larmregler använder.',
                'mail_remove' => 'Ta bort de gamla inställningarna:',
                'mail_unused' => 'Ta bort de gamla inställningarna för e-postlarm. De skickar ingen e-post:',
                'remove_config_php' => 'Ta bort :setting från config.php',
            ],
            'CheckRemovedSettings' => [
                'warn' => 'Borttagna inställningar är konfigurerade. Deras värden har migrerats, så dessa gamla inställningar används inte och bör tas bort.',
                'list' => 'Inställningar',
                'step' => 'Ta bort :old. :new har redan ersatt den:',
                'remove_config_php' => 'Ta bort :setting från config.php',
            ],
        ],
        'smokeping' => [
            'smokepingdir_absolutepath_rrdcached' => 'Datakatalogen för SmokePing måste ligga inuti rrd_dir för LibreNMS när rrdcached används. Se https://docs.librenms.org/Extensions/Smokeping/#share-rrdcached-with-librenms för anvisningar om hur du åtgärdar detta.',
        ],
        'snmp' => [
            'backend_ok' => 'SNMP-backendkonfiguration OK',
            'fail_extension' => 'Inställningen snmp.backend är phpsnmp, men tillägget php-snmp är inte inläst eller så kör du inte PHP >= 8.6.',
            'fix_backend' => 'lnms config:set snmp.backend netsnmp',
            'fix_netsnmp' => 'Uppdatera net-snmp till version :required eller nyare.',
            'netsnmp_old' => 'net-snmp :version är äldre än :required. Textvärden kan läsas in felaktigt, och en framtida version av LibreNMS kommer att kräva net-snmp :required eller nyare.',
        ],
        'database' => [
            'CheckDatabaseConnected' => [
                'fail' => 'Det gick inte att ansluta till databasen',
                'fail_connect' => 'Det gick inte att ansluta till databasen. Kontrollera att databasservern körs och att anslutningsuppgifterna stämmer. Kontrollera DB_HOST, DB_PORT och DB_NAME i miljön eller i :env_file.',
                'fail_access' => 'Databasen är ansluten, men användaren saknar behörighet till den. Kör SQL-frågan för att ge behörigheter. Ändra localhost till det lokala värdnamnet om databasen ligger på en annan server.',
                'fail_auth' => 'Databasuppgifterna är felaktiga. Kontrollera DB_USERNAME och DB_PASSWORD i miljön eller i :env_file.',
                'ok' => 'Databas ansluten',
            ],
            'CheckDatabaseTableNamesCase' => [
                'fail' => 'Du har lower_case_table_names satt till 1 eller true i MySQL-konfigurationen.',
                'fix' => 'Ställ in lower_case_table_names=0 i din MySQL-konfigurationsfil i avsnittet [mysqld].',
                'ok' => 'lower_case_table_names är korrekt konfigurerat',
            ],
            'CheckDatabaseServerVersion' => [
                'fail' => ':server version :min är den lägsta version som stöds från och med :date.',
                'fix' => 'Uppdatera :server till en version som stöds, förslagsvis :suggested.',
                'ok' => 'SQL-servern uppfyller minimikraven',
            ],
            'CheckMysqlEngine' => [
                'fail' => 'Vissa tabeller använder inte den rekommenderade InnoDB-motorn. Detta kan orsaka problem.',
                'tables' => 'Tabeller',
                'ok' => 'MySQL-motorn är optimal',
            ],
            'CheckSqlServerTime' => [
                'fail' => "Tiden mellan den här servern och MySQL-databasen skiljer sig åt\n MySQL-tid :mysql_time\n PHP-tid :php_time",
                'ok' => 'MySQL- och PHP-tiden stämmer överens',
            ],
            'CheckSchemaVersion' => [
                'fail_outdated' => 'Din databas är inaktuell!',
                'fail_legacy_outdated' => 'Ditt databasschema (:current) är äldre än det senaste (:latest).',
                'fix_legacy_outdated' => 'Kör ./daily.sh manuellt och kontrollera eventuella fel.',
                'warn_extra_migrations' => 'Ditt databasschema har extra migreringar (:migrations). Om du nyligen bytte från den dagliga utgåvan till den stabila utgåvan ligger din databas mellan två utgåvor. Nästa utgåva löser detta.',
                'warn_legacy_newer' => 'Ditt databasschema (:current) är nyare än förväntat (:latest). Om du nyligen bytte från den dagliga utgåvan till den stabila utgåvan ligger din databas mellan två utgåvor. Nästa utgåva löser detta.',
                'ok' => 'Databasschemat är aktuellt',
            ],
            'CheckSchemaCollation' => [
                'ok' => 'Databas- och kolumnsorteringsordningar (collations) är korrekta',
            ],
        ],
        'distributedpoller' => [
            'CheckDistributedPollerEnabled' => [
                'ok' => 'Inställningen för distribuerad polling är aktiverad globalt',
                'not_enabled' => 'Du har inte aktiverat distributed_poller',
                'not_enabled_globally' => 'Du har inte aktiverat distributed_poller globalt',
            ],
            'CheckMemcached' => [
                'not_configured_host' => 'Du har inte konfigurerat distributed_poller_memcached_host',
                'not_configured_port' => 'Du har inte konfigurerat distributed_poller_memcached_port',
                'could_not_connect' => 'Kunde inte ansluta till Memcached-servern',
                'ok' => 'Anslutningen till Memcached är OK',
            ],
            'CheckRrdcached' => [
                'fail' => 'Du har inte aktiverat rrdcached',
            ],
        ],
        'poller' => [
            'CheckActivePoller' => [
                'fail' => 'Pollern körs inte. Ingen poller har körts under de senaste :interval sekunderna.',
                'both_fail' => 'Både Dispatcher Service och Python Wrapper var aktiva nyligen. Detta kan orsaka dubbel polling.',
                'ok' => 'Aktiva pollers hittades',
            ],
            'CheckDispatcherService' => [
                'fail' => 'Inga aktiva dispatcher-noder hittades',
                'ok' => 'Dispatcher Service är aktiverad',
                'nodes_down' => 'Vissa dispatcher-noder har inte checkat in nyligen',
                'not_detected' => 'Dispatcher Service hittades inte',
                'warn' => 'Dispatcher Service har använts, men inte nyligen',
            ],
            'CheckLegacySensorIncludes' => [
                'warn' => 'Äldre inkluderingsfiler för sensorer är utfasade och stödet för dem kommer att tas bort.',
                'fix' => 'Konvertera dem till YAML-sensorupptäckt, eller till sensorkod i PHP-klassen för operativsystemet när YAML inte är möjligt, och ta sedan bort dem. Se https://docs.librenms.org/Developing/os/Health-Information/',
            ],
            'CheckLocking' => [
                'fail' => 'Problem med cacheserver: :message',
                'ok' => 'Lås fungerar som de ska',
            ],
            'CheckPythonWrapper' => [
                'fail' => 'Inga aktiva Python wrapper-pollers hittades',
                'no_pollers' => 'Inga Python wrapper-pollers hittades',
                'cron_unread' => 'Kunde inte läsa cron-filer',
                'ok' => 'Python poller wrapper pollar',
                'nodes_down' => 'Vissa pollernoder har inte checkat in nyligen',
                'not_detected' => 'Cron-post för Python wrapper saknas',
            ],
            'CheckQueuePolling' => [
                'dispatch_stopped' => 'Pollingsjobb skickades senast ut :time – kontrollera att schemaläggaren och köarbetarna körs',
                'not_dispatched' => 'Inga pollingsjobb har skickats ut den senaste timmen – kontrollera att schemaläggaren och köarbetarna körs',
                'ok' => 'Pollingsjobb skickas ut till köarbetarna',
                'overdue' => 'Vissa enheter har inte pollats på mer än dubbla pollingsintervallet',
                'overdue_fix' => 'Kontrollera Försenade enheter på sidan Pollers > Köer för att se om ett pollingsjobb blockerar respektive enhet',
            ],
            'CheckQueueWorkers' => [
                'behind' => 'Vissa köer hinner inte med – lägg till fler arbetare eller arbetarnoder för dem',
                'nodes_down' => 'Vissa noder med köarbetare har inte checkat in nyligen',
                'not_running' => 'Inga köarbetare körs på någon nod, så pollingsjobb bearbetas inte',
                'ok' => 'Köarbetarna betar av alla pollingsköer',
                'queue_driver' => 'Köarbetare kräver en kö; ködrivrutinen :driver kör jobb direkt',
                'unavailable' => 'Kunde inte läsa status för köarbetare: :message',
                'unworked' => 'Inga köarbetare för vissa köer – kontrollera pollergrupperna på varje arbetarnod',
            ],
            'CheckRedis' => [
                'bad_driver' => ':driver används för låsning. Ställ in CACHE_STORE=redis.',
                'ok' => 'Redis fungerar',
                'unavailable' => 'Redis är inte tillgänglig',
            ],
            'CheckSchedules' => [
                'dispatcher_poll_fast' => 'Dispatcher-tjänsten är inställd på att polla snabbare än RRD-stegintervallet. Detta orsakar onödig belastning på servern om du inte sparar till andra tidsseriedatabaser, eftersom RRD-filen inte kan lagra data med högre upplösning än sitt stegintervall.',
                'dispatcher_poll_slow' => 'Dispatcher-tjänsten är inställd på att polla långsammare än RRD-stegintervallet. Detta kan orsaka fel i grafer eftersom RRD-filen förväntar sig data oftare. Det rekommenderas att sätta service_poller_frequency till null så att pollingsfrekvensen matchar RRD-stegintervallet.',
                'no_errors' => 'Inga fel hittades i pollingsfrekvenserna.',
            ],
        ],
    ],
];
