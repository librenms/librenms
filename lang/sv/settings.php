<?php

declare(strict_types=1);

return [
    'title' => 'Inställningar',
    'readonly' => 'Angiven i config.php. Ta bort den från config.php för att aktivera det här fältet.',
    'groups' => [
        'alerting' => 'Larmhantering',
        'api' => 'API',
        'apps' => 'Applikationer',
        'auth' => 'Autentisering',
        'authorization' => 'Auktorisering',
        'external' => 'Externt',
        'global' => 'Globalt',
        'os' => 'OS',
        'discovery' => 'Upptäckt',
        'graphing' => 'Grafer',
        'poller' => 'Poller',
        'system' => 'System',
        'webui' => 'Webbgränssnitt',
    ],
    'sections' => [
        'alerting' => [
            'general' => [
                'name' => 'Allmänna larminställningar',
            ],
            'email' => [
                'name' => 'E-postalternativ',
            ],
            'rules' => [
                'name' => 'Standardinställningar för larmregler',
            ],
            'scheduled-maintenance' => [
                'name' => 'Schemalagt underhåll',
            ],
        ],
        'api' => [
            'cors' => [
                'name' => 'CORS',
            ],
            'v1' => [
                'name' => 'API v1 (beta)',
            ],
        ],
        'apps' => [
            'powerdns-recursor' => [
                'name' => 'PowerDNS Recursor',
            ],
            'oslv_monitor' => [
                'name' => 'OSLV Monitor',
            ],
            'sneck' => [
                'name' => 'Sneck',
            ],
            'ssl-certificates' => [
                'name' => 'SSL-certifikat',
            ],
        ],
        'auth' => [
            'general' => [
                'name' => 'Allmänna autentiseringsinställningar',
            ],
            'ad' => [
                'name' => 'Inställningar för Active Directory',
            ],
            'ldap' => [
                'name' => 'LDAP-inställningar',
            ],
            'radius' => [
                'name' => 'RADIUS-inställningar',
            ],
            'socialite' => [
                'name' => 'Socialite-inställningar',
            ],
            'http' => [
                'name' => 'Inställningar för HTTP-autentisering',
            ],
            'sso' => [
                'name' => 'Enkel inloggning (SSO)',
            ],
        ],
        'authorization' => [
            'device-group' => [
                'name' => 'Inställningar för enhetsgrupper',
            ],
        ],
        'discovery' => [
            'general' => [
                'name' => 'Allmänna upptäcktsinställningar',
            ],
            'route' => [
                'name' => 'Upptäcktsmodul för rutter',
            ],
            'discovery_modules' => [
                'name' => 'Upptäcktsmoduler',
            ],
            'autodiscovery' => [
                'name' => 'Nätverksupptäckt',
            ],
            'ports' => [
                'name' => 'Portmodul',
            ],
            'storage' => [
                'name' => 'Lagringsmodul',
            ],
            'processor' => [
                'name' => 'Processormodul',
            ],
            'ipmi' => [
                'name' => 'IPMI-modul',
            ],
            'sensors' => [
                'name' => 'Sensormodul',
            ],
            'virtualization' => [
                'name' => 'Virtualiseringsmodul',
            ],
        ],
        'external' => [
            'location' => [
                'name' => 'Platsinställningar',
            ],
            'graylog' => [
                'name' => 'Graylog-integration',
            ],
            'oxidized' => [
                'name' => 'Oxidized-integration',
            ],
            'mac_oui' => [
                'name' => 'Integration för MAC OUI-uppslagning',
            ],
            'peeringdb' => [
                'name' => 'PeeringDB-integration',
            ],
            'nfsen' => [
                'name' => 'NfSen-integration',
            ],
            'nvd' => [
                'name' => 'Integration för NVD CVE-matchning',
            ],
            'unix-agent' => [
                'name' => 'Integration för Unix-agent',
            ],
            'smokeping' => [
                'name' => 'SmokePing-integration',
            ],
            'snmptrapd' => [
                'name' => 'Integration för SNMP-traps',
            ],
            'rancid' => [
                'name' => 'RANCID-integration',
            ],
            'unimus' => [
                'name' => 'Unimus-integration',
            ],
        ],
        'poller' => [
            'availability' => [
                'name' => 'Enhetstillgänglighet',
            ],
            'distributed' => [
                'name' => 'Distribuerad poller',
            ],
            'graphite' => [
                'name' => 'Datalager: Graphite',
            ],
            'influxdb' => [
                'name' => 'Datalager: InfluxDB',
            ],
            'influxdbv2' => [
                'name' => 'Datalager: InfluxDBv2',
            ],
            'kafka' => [
                'name' => 'Datalager: Kafka',
            ],
            'mtu' => [
                'name' => 'MTU-kontroll',
            ],
            'opentsdb' => [
                'name' => 'Datalager: OpenTSDB',
            ],
            'ping' => [
                'name' => 'Ping',
            ],
            'prometheus' => [
                'name' => 'Datalager: Prometheus',
            ],
            'rrdtool' => [
                'name' => 'Datalager: RRDtool',
            ],
            'snmp' => [
                'name' => 'SNMP',
            ],
            'dispatcherservice' => [
                'name' => 'Dispatcher-tjänst',
            ],
            'poller_modules' => [
                'name' => 'Pollermoduler',
            ],
            'ports' => [
                'name' => 'Pollermodul för portar',
            ],
        ],
        'system' => [
            'billing' => [
                'name' => 'Fakturering',
            ],
            'cleanup' => [
                'name' => 'Rensning',
            ],
            'proxy' => [
                'name' => 'Proxy',
            ],
            'updates' => [
                'name' => 'Uppdateringar',
            ],
            'scheduledtasks' => [
                'name' => 'Schemalagda uppgifter',
            ],
            'server' => [
                'name' => 'Server',
            ],
            'reporting' => [
                'name' => 'Rapportering',
            ],
        ],
        'webui' => [
            'availability-map' => [
                'name' => 'Inställningar för tillgänglighetskarta',
            ],
            'custom-map' => [
                'name' => 'Inställningar för anpassad karta',
            ],
            'graph' => [
                'name' => 'Grafinställningar',
            ],
            'dashboard' => [
                'name' => 'Inställningar för instrumentpanel',
            ],
            'port-descr' => [
                'name' => 'Tolkning av gränssnittsbeskrivning',
            ],
            'search' => [
                'name' => 'Sökinställningar',
            ],
            'style' => [
                'name' => 'Stil',
            ],
            'device' => [
                'name' => 'Enhetsinställningar',
            ],
            'worldmap' => [
                'name' => 'Inställningar för världskarta',
            ],
            'general' => [
                'name' => 'Allmänna inställningar för webbgränssnitt',
            ],
            'front-page' => [
                'name' => 'Inställningar för startsida',
            ],
            'menu' => [
                'name' => 'Menyinställningar',
            ],
            'scheduled-maintenance' => [
                'name' => 'Schemalagt underhåll',
            ],
            'alert-map' => [
                'name' => 'Inställningar för larmkarta',
            ],
        ],
    ],
    'settings' => [
        'active_directory' => [
            'users_purge' => [
                'description' => 'Behåll inaktiva användare i',
                'help' => 'En användare tas bort efter så här många dagar utan inloggning. Ange 0 för att aldrig ta bort användare. En borttagen användare återskapas när användaren loggar in igen.',
            ],
        ],
        'addhost_alwayscheckip' => [
            'description' => 'Kontrollera duplicerade IP-adresser när enheter läggs till',
            'help' => 'Om du lägger till en värd med IP-adress kontrolleras att adressen inte redan finns. Om den finns läggs värden inte till. Om du lägger till en värd med värdnamn görs inte denna kontroll. När den här inställningen är aktiverad slås värdnamn upp och kontrollen utförs. Det förhindrar oavsiktliga dubbletter.',
        ],
        'alert_rule' => [
            'acknowledged_alerts' => [
                'description' => 'Kvitterade larm',
                'help' => 'Skicka larm när en användare kvitterar ett larm',
            ],
            'severity' => [
                'description' => 'Allvarlighetsgrad',
                'help' => 'Allvarlighetsgrad för ett larm',
            ],
            'default_operation_steps_to' => [
                'description' => 'Standardåtgärd: Steg till',
                'help' => 'Standardvärde för slutsteg vid eskalering för nya åtgärdsrader (-1 innebär ingen gräns)',
            ],
            'default_operation_start_in' => [
                'description' => 'Standardåtgärd: Starta om',
                'help' => 'Standardfördröjning innan en åtgärdsavisering skickas',
            ],
            'default_operation_step_duration' => [
                'description' => 'Standardåtgärd: Steglängd',
                'help' => 'Standardlängd för åtgärdssteg (minuter)',
            ],
            'default_operation_notifications_suppressed' => [
                'description' => 'Standardåtgärd: Undertryck aviseringar',
                'help' => 'Undertryck aviseringar som standard för nya åtgärdsrader',
            ],
            'default_max_entities' => [
                'description' => 'Standardmaxantal entiteter',
                'help' => 'Standardmaxantal entiteter för nyskapade larmregler',
            ],
            'invert_rule_match' => [
                'description' => 'Invertera regelmatchning',
                'help' => 'Larma endast om regeln inte matchar',
            ],
            'recovery_alerts' => [
                'description' => 'Återställningslarm',
                'help' => 'Avisera när ett larm återställs',
            ],
            'acknowledgement_alerts' => [
                'description' => 'Kvitteringslarm',
                'help' => 'Avisera när en användare kvitterar ett larm',
            ],
            'invert_map' => [
                'description' => 'Alla enheter utom i listan',
                'help' => 'Larma endast för enheter som inte finns med i listan',
            ],
        ],
        'alert' => [
            'ack_until_clear' => [
                'description' => 'Standardalternativ för kvittera tills larmet upphör',
                'help' => 'Kvittera som standard tills larmet upphör',
            ],
            'admins' => [
                'description' => 'Skicka larm till administratörer (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Använd en e-postlarmtransport med kontakttypen "Roll" inställd på Admin i stället.',
            ],
            'default_copy' => [
                'description' => 'Kopiera alla e-postlarm till standardkontakt (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Använd en e-postlarmtransport med kontakttypen "Angiven e-postadress" i stället.',
            ],
            'default_if_none' => [
                'description' => 'Kan inte ställas in i webbgränssnittet? (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Använd en e-postlarmtransport med kontakttypen "Angiven e-postadress" i stället.',
            ],
            'default_mail' => [
                'description' => 'Standardkontakt (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Använd en e-postlarmtransport med kontakttypen "Angiven e-postadress" i stället.',
            ],
            'default_only' => [
                'description' => 'Skicka larm endast till standardkontakt (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. När detta är aktiverat ignoreras övriga kontaktinställningar. Använd en e-postlarmtransport med kontakttypen "Angiven e-postadress" i stället.',
            ],
            'disable' => [
                'description' => 'Inaktivera larmhantering',
                'help' => 'Generera inga larm',
            ],
            'acknowledged' => [
                'description' => 'Skicka kvitterade larm',
                'help' => 'Avisera när en användare kvitterar ett larm',
            ],
            'fixed-contacts' => [
                'description' => 'Inaktivera kontaktändringar för aktiva larm',
                'help' => 'Om aktiverad gäller inte ändringar i sysContact eller användares e-postadresser medan ett larm är aktivt. Påverkar inte e-postlarmtransporter – de använder alltid aktuella kontakter.',
            ],
            'globals' => [
                'description' => 'Skicka larm till användare med global läsbehörighet (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Inkluderar även administratörer. Använd e-postlarmtransporter med kontakttypen "Roll" inställd på Global Read och Admin i stället.',
            ],
            'scheduled_maintenance_default_behavior' => [
                'description' => 'Standardbeteende för schemalagt underhåll',
                'help' => 'Standardbeteende för schemalagt underhåll',
                'options' => [
                    1 => 'Hoppa över larm',
                    2 => 'Tysta larm',
                    3 => 'Kör larm',
                ],
            ],
            'syscontact' => [
                'description' => 'Skicka larm till sysContact (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Använd en e-postlarmtransport med kontakttypen "Enhetens sysContact" i stället.',
            ],
            'transports' => [
                'mail' => [
                    'description' => 'Aktivera e-postlarm (utfasad)',
                    'help' => 'Påverkar inte e-postlarmtransporter. Skickar ett extra e-postmeddelande till de utfasade kontakterna i Allmänna larminställningar. Använd e-postlarmtransporter och välj mottagare med kontakttyp i stället.',
                ],
            ],
            'tolerance_window' => [
                'description' => 'Toleransfönster för cron',
                'help' => 'Toleransfönster i sekunder',
            ],
            'users' => [
                'description' => 'Skicka larm till vanliga användare (utfasad)',
                'help' => 'Påverkar inte e-postlarmtransporter. Skickar till användare med åtkomst till enheten, porten eller fakturan. Använd en e-postlarmtransport med kontakttypen "Ägare" i stället.',
            ],
        ],
        'alert_log_purge' => [
            'description' => 'Larmloggposter äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'discovery_on_reboot' => [
            'description' => 'Upptäckt vid omstart',
            'help' => 'Kör en upptäckt på en omstartad enhet',
        ],
        'allow_duplicate_sysName' => [
            'description' => 'Tillåt duplicerat sysName',
            'help' => 'Som standard läggs inte en enhet med duplicerat sysName till. Detta förhindrar flera poster för samma enhet med flera gränssnitt.',
        ],
        'allow_unauth_graphs' => [
            'description' => 'Tillåt oautentiserad grafåtkomst',
            'help' => 'Tillåt vem som helst att visa grafer utan att logga in',
        ],
        'allow_unauth_graphs_cidr' => [
            'description' => 'Tillåt grafåtkomst för angivna nätverk',
            'help' => 'Tillåt oautentiserad grafåtkomst för angivna nätverk (gäller inte när oautentiserad grafåtkomst är aktiverad)',
        ],
        'api' => [
            'cors' => [
                'allowheaders' => [
                    'description' => 'Tillåtna HTTP-huvuden',
                    'help' => 'Anger svarshuvudet Access-Control-Allow-Headers',
                ],
                'allowcredentials' => [
                    'description' => 'Tillåt inloggningsuppgifter',
                    'help' => 'Anger huvudet Access-Control-Allow-Credentials',
                ],
                'allowmethods' => [
                    'description' => 'Tillåtna metoder',
                    'help' => 'Matchar förfrågningsmetoden.',
                ],
                'enabled' => [
                    'description' => 'Aktivera CORS-stöd för API:et',
                    'help' => 'Låter dig läsa in API-resurser från en webbklient',
                ],
                'exposeheaders' => [
                    'description' => 'Exponerade HTTP-huvuden',
                    'help' => 'Anger svarshuvudet Access-Control-Expose-Headers',
                ],
                'maxage' => [
                    'description' => 'Maxålder',
                    'help' => 'Anger svarshuvudet Access-Control-Max-Age',
                ],
                'origin' => [
                    'description' => 'Tillåtna ursprung (Request Origins)',
                    'help' => 'Matchar begärans ursprung. Jokertecken kan användas, t.ex. *.example.com',
                ],
            ],
            'v1' => [
                'enabled' => [
                    'description' => 'Aktivera v1-API (beta)',
                    'help' => 'Aktivera det nya REST API v1. När detta är inaktiverat returnerar alla /api/v1-slutpunkter 404 och webbgränssnittet döljer hantering av v1-tokens.',
                ],
            ],
        ],
        'apps' => [
            'powerdns-recursor' => [
                'api-key' => [
                    'description' => 'API-nyckel för PowerDNS Recursor',
                    'help' => 'API-nyckel för PowerDNS Recursor-applikationen vid direktanslutning',
                ],
                'https' => [
                    'description' => 'Använd HTTPS för PowerDNS Recursor?',
                    'help' => 'Använd HTTPS i stället för HTTP för PowerDNS Recursor-applikationen vid direktanslutning',
                ],
                'port' => [
                    'description' => 'Port för PowerDNS Recursor',
                    'help' => 'TCP-port att använda för PowerDNS Recursor-applikationen vid direktanslutning',
                ],
            ],
            'oslv_monitor' => [
                'seen_age' => [
                    'description' => 'Ålderströskel för senast sedd',
                    'help' => 'Ålder i sekunder innan poster betraktas som inaktuella',
                ],
                'linux_pg_memory_stats' => [
                    'description' => 'Minnesstatistik för Linux-sidor',
                    'help' => 'Aktivera insamling av minnesstatistik för Linux-sidor',
                ],
                'misc_linux_memory_stats' => [
                    'description' => 'Övrig Linux-minnesstatistik',
                    'help' => 'Aktivera insamling av övrig Linux-minnesstatistik',
                ],
                'zswap_size' => [
                    'description' => 'Storleksstatistik för ZSwap',
                    'help' => 'Aktivera insamling av storleksstatistik för ZSwap',
                ],
                'zswap_activity' => [
                    'description' => 'Aktivitetsstatistik för ZSwap',
                    'help' => 'Aktivera insamling av aktivitetsstatistik för ZSwap',
                ],
                'workingset_stats' => [
                    'description' => 'Arbetsmängdsstatistik',
                    'help' => 'Aktivera insamling av statistik för arbetsmängd (working set)',
                ],
                'thp_activity' => [
                    'description' => 'Aktivitetsstatistik för THP',
                    'help' => 'Aktivera insamling av aktivitetsstatistik för Transparent Huge Pages',
                ],
            ],
            'sneck' => [
                'polling_time_diff' => [
                    'description' => 'Tidsskillnad för polling',
                    'help' => 'Aktivera spårning av tidsskillnad för polling i Sneck',
                ],
            ],
        ],
        'astext' => [
            'description' => 'Nyckel för att lagra cache med beskrivningar av autonoma system',
        ],
        'auth' => [
            'allow_get_login' => [
                'description' => 'Tillåt GET-inloggning (osäkert)',
                'help' => 'Tillåt inloggning med användarnamn och lösenord i URL:ens GET-parametrar. Användbart för visningsskärmar där interaktiv inloggning inte är möjlig. Detta är osäkert: loggar visar lösenordet och inloggningar saknar anropsgräns, vilket öppnar för brute force-attacker.',
            ],
            'socialite' => [
                'redirect' => [
                    'description' => 'Omdirigera inloggningssida',
                    'help' => 'Inloggningssidan omdirigerar omedelbart till den först definierade leverantören.<br><br>TIPS: Lägg till ?redirect=0 i URL:en för att förhindra detta.',
                ],
                'register' => [
                    'description' => 'Tillåt registrering via leverantör',
                ],
                'configs' => [
                    'description' => 'Leverantörskonfigurationer',
                ],
                'scopes' => [
                    'description' => 'Omfattningar (scopes) att inkludera i autentiseringsbegäran',
                    'help' => 'Se https://laravel.com/docs/10.x/socialite#access-scopes',
                ],
                'default_role' => [
                    'description' => 'Standardroll',
                ],
                'claims' => [
                    'description' => 'Anspråk (claims)',
                    'help' => 'Mappa grupper till roller',
                ],
            ],
        ],
        'auth_ad_base_dn' => [
            'description' => 'Bas-DN',
            'help' => 'Grupper och användare måste ligga under detta DN. Exempel: dc=example,dc=com',
        ],
        'auth_ad_check_certificates' => [
            'description' => 'Kontrollera certifikat',
            'help' => 'Kontrollera att certifikat är giltiga. Vissa servrar använder självsignerade certifikat. Inaktivera den här inställningen för att tillåta dem.',
        ],
        'auth_ad_debug' => [
            'description' => 'Felsökning',
            'help' => 'Visa detaljerade felmeddelanden. Lämna inte detta aktiverat eftersom det kan läcka känslig data.',
        ],
        'auth_ad_domain' => [
            'description' => 'Active Directory-domän',
            'help' => 'Active Directory-domän. Exempel: example.com',
        ],
        'auth_ad_global_read' => [
            'description' => 'Global läsbehörighet',
            'help' => 'Ge global läsbehörighet till alla användare',
        ],
        'auth_ad_group' => [
            'description' => 'DN för åtkomstgrupp',
            'help' => 'Distinguished Name (DN) för en grupp som ska ge normal åtkomstnivå. Exempel: cn=groupname,ou=groups,dc=example,dc=com',
        ],
        'auth_ad_group_filter' => [
            'description' => 'LDAP-filter för grupper',
            'help' => 'Active Directory LDAP-filter för att välja grupper',
        ],
        'auth_ad_groups' => [
            'description' => 'Gruppåtkomst',
            'help' => 'Definiera grupper med åtkomst och behörighetsnivå',
        ],
        'auth_ad_require_groupmembership' => [
            'description' => 'Kräv gruppmedlemskap',
            'help' => 'Tillåt endast användare att logga in om de tillhör en definierad grupp',
        ],
        'auth_ad_timeout' => [
            'description' => 'Tidsgräns för anslutning',
            'help' => 'Om en eller flera servrar inte svarar ger en högre tidsgräns långsamma inloggningar. En för låg tidsgräns kan orsaka anslutningsfel.',
        ],
        'auth_ad_user_filter' => [
            'description' => 'LDAP-filter för användare',
            'help' => 'Active Directory LDAP-filter för att välja användare',
        ],
        'auth_ad_url' => [
            'description' => 'Active Directory-server/servrar',
            'help' => 'Ange en eller flera servrar separerade med mellanslag. Inled med ldaps:// för SSL. Exempel: ldaps://dc1.example.com ldaps://dc2.example.com',
        ],
        'auth_ldap_attr' => [
            'uid' => [
                'description' => 'Attribut att kontrollera användarnamn mot',
                'help' => 'Attribut som används för att identifiera användare utifrån användarnamn',
            ],
        ],
        'auth_ldap_binddn' => [
            'description' => 'Bind-DN (åsidosätter bind-användarnamn)',
            'help' => 'Fullständigt DN för bind-användare',
        ],
        'auth_ldap_bindpassword' => [
            'description' => 'Bind-lösenord',
            'help' => 'Lösenord för bind-användare',
        ],
        'auth_ldap_binduser' => [
            'description' => 'Bind-användarnamn',
            'help' => 'Används för att fråga LDAP-servern när ingen användare är inloggad (larm, API m.m.)',
        ],
        'auth_ad_binddn' => [
            'description' => 'Bind-DN (åsidosätter bind-användarnamn)',
            'help' => 'Fullständigt DN för bind-användare',
        ],
        'auth_ad_bindpassword' => [
            'description' => 'Bind-lösenord',
            'help' => 'Lösenord för bind-användare',
        ],
        'auth_ad_binduser' => [
            'description' => 'Bind-användarnamn',
            'help' => 'Används för att fråga AD-servern när ingen användare är inloggad (larm, API m.m.)',
        ],
        'auth_ad_starttls' => [
            'description' => 'Använd STARTTLS',
            'help' => 'Använd STARTTLS för att skydda anslutningen. Alternativ till LDAPS.',
            'options' => [
                'disabled' => 'Inaktiverad',
                'optional' => 'Valfritt',
                'required' => 'Obligatoriskt',
            ],
        ],
        'auth_ldap_cache_ttl' => [
            'description' => 'Giltighetstid för LDAP-cache',
            'help' => 'Lagrar resultat från LDAP-frågor tillfälligt. Detta ökar hastigheten, men datan kan bli inaktuell.',
        ],
        'auth_ldap_debug' => [
            'description' => 'Visa felsökning',
            'help' => 'Visar felsökningsinformation. Detta kan exponera privat data. Lämna inte inställningen aktiverad.',
        ],
        'auth_ldap_cacertfile' => [
            'description' => 'Åsidosätt systemets TLS CA-certifikat',
            'help' => 'Använd angivet CA-certifikat för LDAPS.',
        ],
        'auth_ldap_ignorecert' => [
            'description' => 'Kräv inte giltigt certifikat',
            'help' => 'Kräv inte ett giltigt TLS-certifikat för LDAPS.',
        ],
        'auth_ldap_emailattr' => [
            'description' => 'E-postattribut',
        ],
        'auth_ldap_group' => [
            'description' => 'DN för åtkomstgrupp',
            'help' => 'Distinguished Name (DN) för en grupp som ska ge normal åtkomstnivå. Exempel: cn=groupname,ou=groups,dc=example,dc=com',
        ],
        'auth_ldap_groupbase' => [
            'description' => 'Bas-DN för grupper',
            'help' => 'Distinguished Name (DN) för sökning efter grupper. Exempel: ou=group,dc=example,dc=com',
        ],
        'auth_ldap_groupmemberattr' => [
            'description' => 'Gruppmedlemsattribut',
        ],
        'auth_ldap_groupmembertype' => [
            'description' => 'Hitta gruppmedlemmar via',
            'options' => [
                'username' => 'Användarnamn',
                'fulldn' => 'Fullständigt DN (med prefix och suffix)',
                'puredn' => 'DN-sökning (sök med uid-attribut)',
            ],
        ],
        'auth_ldap_groups' => [
            'description' => 'Gruppåtkomst',
            'help' => 'Definiera grupper med åtkomst och behörighetsnivå',
        ],
        'auth_ldap_require_groupmembership' => [
            'description' => 'Verifiering av LDAP-gruppmedlemskap',
            'help' => 'Kör ldap_compare om leverantören stöder åtgärden Compare. Hoppa över den om leverantören inte gör det.',
        ],
        'auth_ldap_port' => [
            'description' => 'LDAP-port',
            'help' => 'Port att ansluta till servrar på. Använd 389 för LDAP och 636 för LDAPS.',
        ],
        'auth_ldap_prefix' => [
            'description' => 'Användarprefix',
            'help' => 'Används för att omvandla ett användarnamn till ett Distinguished Name (DN)',
        ],
        'auth_ldap_server' => [
            'description' => 'LDAP-server/servrar',
            'help' => 'Ange en eller flera servrar separerade med mellanslag. Inled med ldaps:// för SSL',
        ],
        'auth_ldap_starttls' => [
            'description' => 'Använd STARTTLS',
            'help' => 'Använd STARTTLS för att skydda anslutningen. Alternativ till LDAPS.',
            'options' => [
                'disabled' => 'Inaktiverad',
                'optional' => 'Valfritt',
                'required' => 'Obligatoriskt',
            ],
        ],
        'auth_ldap_suffix' => [
            'description' => 'Användarsuffix',
            'help' => 'Används för att omvandla ett användarnamn till ett Distinguished Name (DN)',
        ],
        'auth_ldap_timeout' => [
            'description' => 'Tidsgräns för anslutning',
            'help' => 'Om en eller flera servrar inte svarar ger en högre tidsgräns långsam åtkomst. En för låg tidsgräns kan orsaka anslutningsfel.',
        ],
        'auth_ldap_uid_attribute' => [
            'description' => 'Attribut för unikt ID',
            'help' => 'LDAP-attribut som används för att identifiera användare, måste vara numeriskt',
        ],
        'auth_ldap_userdn' => [
            'description' => 'Använd fullständigt användar-DN',
            'help' => 'Använder en användares fullständiga DN som värde på medlemsattributet i en grupp. Alternativet är member: username, byggt av prefix och suffix (till exempel member: uid=username,ou=groups,dc=domain,dc=com)',
        ],
        'auth_ldap_userlist_filter' => [
            'description' => 'Anpassat LDAP-användarfilter',
            'help' => 'Anpassat LDAP-filter för att begränsa antalet svar. Använd detta om din LDAP-katalog innehåller tusentals användare.',
        ],
        'auth_ldap_wildcard_ou' => [
            'description' => 'Jokertecken för användar-OU',
            'help' => 'Sök efter en användare efter namn i valfri OU, inte bara den OU som anges i användarsuffixet. Använd detta om dina användare ligger i olika organisationsenheter. Bind-användarnamnet, om det är angivet, använder fortfarande användarsuffixet.',
        ],
        'auth_ldap_version' => [
            'description' => 'LDAP-version',
            'help' => 'LDAP-version som används för att kommunicera med servern. Normalt måste detta vara 3.',
            'options' => [
                2 => '2',
                3 => '3',
            ],
        ],
        'auth_mechanism' => [
            'description' => 'Autentiseringsmetod (varning!)',
            'help' => 'Autentiseringsmetod. Varning: du kan förlora möjligheten att logga in. För att återställa till mysql anger du $config[\'auth_mechanism\'] = \'mysql\'; i din config.php',
            'options' => [
                'mysql' => 'MySQL (standard)',
                'active_directory' => 'Active Directory',
                'ldap' => 'LDAP',
                'radius' => 'RADIUS',
                'http-auth' => 'HTTP-autentisering',
                'ad-authorization' => 'Externt autentiserat AD',
                'ldap-authorization' => 'Externt autentiserad LDAP',
                'sso' => 'Enkel inloggning (SSO)',
            ],
        ],
        'auth_fallback_local' => [
            'description' => 'Tillåt lokala användare att logga in om den konfigurerade autentiseringen inte känner till dem',
            'help' => 'Användare skapade i LibreNMS (autentiseringstyp mysql) kan logga in med sitt LibreNMS-lösenord när den konfigurerade autentiseringen (LDAP, Active Directory, RADIUS, ...) inte känner till dem eller inte går att nå.',
        ],
        'auth_remember' => [
            'description' => 'Varaktighet för Kom ihåg mig',
            'help' => 'Antal dagar som en användare hålls inloggad när kryssrutan Kom ihåg mig markeras.',
        ],
        'authlog_purge' => [
            'description' => 'Autentiseringsloggposter äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'availablity' => [
            'threshold_ok' => [
                'description' => 'Tröskelvärde för OK tillgänglighet',
                'help' => 'Tröskelvärde för grön färg',
            ],
            'threshold_warning' => [
                'description' => 'Tröskelvärde för tillgänglighetsvarning',
                'help' => 'Tröskelvärde för orange färg',
            ],
        ],
        'bad_entity_sensor_regex' => [
            'description' => 'Regex för ogiltiga entitetssensorer',
            'help' => 'Reguljärt uttryck för att matcha felaktiga entitetssensorer. Dessa sensorer visas inte i webbgränssnittet.',
        ],
        'billing' => [
            '95th_default_agg' => [
                'description' => 'Standardaggregering för 95:e percentilen',
                'help' => 'Ange standardalternativ för aggregerad beräkning av den 95:e percentilen.',
            ],
        ],
        'enable_billing' => [
            'description' => 'Aktivera fakturering',
            'help' => 'Aktivera faktureringsmodulen. Detta låter dig övervaka portanvändning.',
        ],
        'peering_descr' => [
            'description' => 'Peering-porttyper',
            'help' => 'Portar med angivna beskrivningstyper visas under menyposten för peering-portar. Se dokumentationen för tolkning av gränssnittsbeskrivning för mer information.',
        ],
        'transit_descr' => [
            'description' => 'Transitporttyper',
            'help' => 'Portar med angivna beskrivningstyper visas under menyposten för transitportar. Se dokumentationen för tolkning av gränssnittsbeskrivning för mer information.',
        ],
        'core_descr' => [
            'description' => 'Kärnporttyper',
            'help' => 'Portar med angivna beskrivningstyper visas under menyposten för kärnportar. Se dokumentationen för tolkning av gränssnittsbeskrivning för mer information.',
        ],
        'custom_descr' => [
            'description' => 'Anpassade porttyper',
            'help' => 'Portar med angivna beskrivningstyper visas under menyposten för anpassade portar. Se dokumentationen för tolkning av gränssnittsbeskrivning för mer information.',
        ],
        'custom_map' => [
            'background_type' => [
                'description' => 'Bakgrundstyp',
                'help' => 'Standardbakgrundstyp för nya kartor. Kräver att bakgrundsdata är angiven.',
            ],
            'background_data' => [
                'color' => [
                    'description' => 'Bakgrundsfärg',
                    'help' => 'Inledande färg för kartbakgrund',
                ],
                'lat' => [
                    'description' => 'Latitud för bakgrundskarta',
                    'help' => 'Inledande latitud för geografisk bakgrundskarta',
                ],
                'lng' => [
                    'description' => 'Longitud för bakgrundskarta',
                    'help' => 'Inledande longitud för geografisk bakgrundskarta',
                ],
                'layer' => [
                    'description' => 'Kartlager för bakgrundskarta',
                    'help' => 'Inledande kartlager för geografisk bakgrundskarta',
                ],
                'zoom' => [
                    'description' => 'Zoom för bakgrundskarta',
                    'help' => 'Inledande kartzoom för geografisk bakgrundskarta',
                ],
            ],
            'edge_font_align' => [
                'description' => 'Textjustering för länkar',
                'help' => 'Standardtextjustering för länketiketter',
            ],
            'edge_font_color' => [
                'description' => 'Textfärg för länkar',
                'help' => 'Standardtextfärg för länketiketter',
            ],
            'edge_font_face' => [
                'description' => 'Teckensnitt för länkar',
                'help' => 'Standardteckensnitt för länketiketter',
            ],
            'edge_font_size' => [
                'description' => 'Textstorlek för länkar',
                'help' => 'Standardtextstorlek för länketiketter',
            ],
            'edge_seperation' => [
                'description' => 'Länkseparation',
                'help' => 'Standardlänkseparation för nya kartor',
            ],
            'height' => [
                'description' => 'Karthöjd',
                'help' => 'Standardkarthöjd för nya kartor',
            ],
            'node_align' => [
                'description' => 'Nodjustering',
                'help' => 'Standardnodjustering för nya kartor',
            ],
            'node_background' => [
                'description' => 'Nodbakgrund',
                'help' => 'Standardbakgrundsfärg för nodetiketter',
            ],
            'node_border' => [
                'description' => 'Nodram',
                'help' => 'Standardramfärg för nodetiketter',
            ],
            'node_font_color' => [
                'description' => 'Textfärg för noder',
                'help' => 'Standardtextfärg för nodetiketter',
            ],
            'node_font_face' => [
                'description' => 'Teckensnitt för noder',
                'help' => 'Standardteckensnitt för nodetiketter',
            ],
            'node_font_size' => [
                'description' => 'Textstorlek för noder',
                'help' => 'Standardtextstorlek för nodetiketter',
            ],
            'node_size' => [
                'description' => 'Nodstorlek',
                'help' => 'Standardstorlek för noder',
            ],
            'node_type' => [
                'description' => 'Visningstyp för noder',
                'help' => 'Standardvisningstyp för noder',
            ],
            'reverse_arrows' => [
                'description' => 'Vänd länkpilar',
                'help' => 'Standardpilriktning. Mot mitten (standard) eller mot ändarna',
            ],
            'width' => [
                'description' => 'Kartbredd',
                'help' => 'Standardkartbredd för nya kartor',
            ],
        ],
        'customers_descr' => [
            'description' => 'Kundporttyper',
            'help' => 'Portar med angivna beskrivningstyper visas under menyposten för kundportar. Se dokumentationen för tolkning av gränssnittsbeskrivning för mer information.',
        ],
        'base_url' => [
            'description' => 'Bas-URL',
            'help' => 'Ställ *endast* in detta om du vill *tvinga* ett visst värdnamn/en viss port. Det förhindrar att webbgränssnittet används från något annat värdnamn.',
        ],
        'disabled_sensors' => [
            'description' => 'Inaktiverade sensorer',
            'help' => 'Sensorer som inte ska pollas eller visas i webbgränssnittet.',
        ],
        'disabled_sensors_regex' => [
            'description' => 'Regex för inaktiverade sensorer',
            'help' => 'Sensorer som matchar detta reguljära uttryck pollas inte och visas inte i webbgränssnittet.',
        ],
        'discovery_modules' => [
            'arp-table' => [
                'description' => 'ARP-tabell',
            ],
            'applications' => [
                'description' => 'Applikationer',
            ],
            'bgp-peers' => [
                'description' => 'BGP-peers',
            ],
            'cisco-cef' => [
                'description' => 'Cisco CEF',
            ],
            'mac-accounting' => [
                'description' => 'MAC-redovisning',
            ],
            'cisco-otv' => [
                'description' => 'Cisco OTV',
            ],
            'cisco-qfp' => [
                'description' => 'Cisco QFP',
            ],
            'slas' => [
                'description' => 'SLA-spårning',
            ],
            'cisco-pw' => [
                'description' => 'Cisco PW',
            ],
            'discovery-arp' => [
                'description' => 'ARP-upptäckt',
            ],
            'discovery-protocols' => [
                'description' => 'Upptäcktsprotokoll',
            ],
            'entity-physical' => [
                'description' => 'Fysiska entiteter',
            ],
            'entity-state' => [
                'description' => 'Entitetstillstånd',
            ],
            'fdb-table' => [
                'description' => 'FDB-tabell',
            ],
            'hr-device' => [
                'description' => 'HR-enhet',
            ],
            'packages' => [
                'description' => 'Paket',
                'help' => 'Samlar in installerade programpaket från Unix-agenten eller via SNMP från HOST-RESOURCES-MIB (hrSWInstalledTable). Unix-agenten har företräde när den är aktiverad.',
            ],
            'ipv4-addresses' => [
                'description' => 'IPv4-adresser',
            ],
            'ipv6-addresses' => [
                'description' => 'IPv6-adresser',
            ],
            'isis' => [
                'description' => 'ISIS',
            ],
            'junose-atm-vp' => [
                'description' => 'Junose ATM VP',
            ],
            'loadbalancers' => [
                'description' => 'Lastbalanserare',
            ],
            'mef' => [
                'description' => 'MEF',
            ],
            'mempools' => [
                'description' => 'Minnespooler',
            ],
            'mpls' => [
                'description' => 'MPLS',
            ],
            'ntp' => [
                'description' => 'NTP',
            ],
            'os' => [
                'description' => 'OS',
            ],
            'ports' => [
                'description' => 'Portar',
            ],
            'ports-stack' => [
                'description' => 'Portstack',
            ],
            'ports-poe' => [
                'description' => 'PoE',
            ],
            'processors' => [
                'description' => 'Processorer',
            ],
            'qos' => [
                'description' => 'QoS',
            ],
            'route' => [
                'description' => 'Rutter',
            ],
            'sensors' => [
                'description' => 'Sensorer',
            ],
            'services' => [
                'description' => 'Tjänster',
            ],
            'storage' => [
                'description' => 'Lagring',
            ],
            'stp' => [
                'description' => 'STP',
            ],
            'ucd-diskio' => [
                'description' => 'UCD DiskIO',
            ],
            'vlans' => [
                'description' => 'VLAN',
            ],
            'vminfo' => [
                'description' => 'Hypervisor VM-info',
            ],
            'vrf' => [
                'description' => 'VRF',
            ],
            'wireless' => [
                'description' => 'Trådlöst',
            ],
            'xdsl' => [
                'description' => 'xDSL',
            ],
            'printer-supplies' => [
                'description' => 'Förbrukningsmaterial för skrivare',
            ],
            'ospfv3' => [
                'description' => 'OSPFv3',
            ],
            'transceivers' => [
                'description' => 'Transceivrar',
            ],
            'ipv6-nd' => [
                'description' => 'IPv6-grannupptäckt',
            ],
        ],
        'distributed_poller' => [
            'description' => 'Aktivera distribuerad polling (kräver ytterligare konfiguration)',
            'help' => 'Aktivera distribuerad polling i hela systemet. Detta är för lastdelning, inte för fjärrpolling. För att aktivera det måste du läsa dokumentationen: https://docs.librenms.org/Extensions/Distributed-Poller/',
        ],
        'default_poller_group' => [
            'description' => 'Standardpollergrupp',
            'help' => 'Standardpollergrupp för alla pollers när config.php inte anger någon',
        ],
        'device_traffic_iftype' => [
            'description' => 'Gränssnittstyper för enhetstrafik',
            'help' => 'Gränssnittstyper som ska exkluderas från enhetsgrafer.',
        ],
        'distributed_poller_memcached_host' => [
            'description' => 'Memcached-värd',
            'help' => 'Värdnamn eller IP-adress för Memcached-servern. Detta krävs för låsning i poller_wrapper.py och daily.sh.',
        ],
        'distributed_poller_memcached_port' => [
            'description' => 'Memcached-port',
            'help' => 'Port för Memcached-servern. Standard är 11211',
        ],
        'email_auto_tls' => [
            'description' => 'Stöd för automatisk TLS',
            'help' => 'Försöker med TLS först och faller sedan tillbaka på en okrypterad anslutning',
        ],
        'email_smtp_verifypeer' => [
            'description' => 'Verifiera peer-certifikat',
            'help' => 'Verifiera inte peer-certifikatet för TLS-anslutningar till SMTP-servern',
        ],
        'email_smtp_allowselfsigned' => [
            'description' => 'Tillåt självsignerat certifikat',
            'help' => 'Tillåt självsignerat certifikat för TLS-anslutningar till SMTP-servern',
        ],
        'email_attach_graphs' => [
            'description' => 'Bifoga grafbilder',
            'help' => 'Genererar en graf när ett larm uppstår och bäddar in den i e-postmeddelandet. Alternativet Inkludera grafer i en e-postlarmtransport åsidosätter detta.',
        ],
        'email_backend' => [
            'description' => 'Hur e-post ska levereras',
            'help' => 'Backend för e-postleverans. Kan vara mail, sendmail eller SMTP.',
            'options' => [
                'mail' => 'mail',
                'sendmail' => 'sendmail',
                'smtp' => 'SMTP',
            ],
        ],
        'email_from' => [
            'description' => 'Avsändaradress',
            'help' => 'E-postadress som används som avsändaradress',
        ],
        'email_html' => [
            'description' => 'Använd HTML-e-post',
            'help' => 'Skicka e-post i HTML-format',
        ],
        'email_smtp_auth' => [
            'description' => 'SMTP-autentisering',
            'help' => 'Aktivera detta om din SMTP-server kräver autentisering',
        ],
        'email_smtp_host' => [
            'description' => 'SMTP-server',
            'help' => 'IP-adress eller DNS-namn för SMTP-servern som e-post ska levereras till',
        ],
        'email_smtp_password' => [
            'description' => 'Lösenord för SMTP-autentisering',
        ],
        'email_smtp_port' => [
            'description' => 'SMTP-port',
        ],
        'email_smtp_secure' => [
            'description' => 'Kryptering',
            'options' => [
                '' => 'Inaktiverad',
                'tls' => 'TLS',
                'ssl' => 'SSL',
            ],
        ],
        'email_smtp_timeout' => [
            'description' => 'Tidsgräns för SMTP',
        ],
        'email_smtp_username' => [
            'description' => 'Användarnamn för SMTP-autentisering',
        ],
        'email_user' => [
            'description' => 'Avsändarnamn',
            'help' => 'Namn som används som del av avsändaradressen',
        ],
        'enable_clear_discovery' => [
            'description' => 'Aktivera rensning av upptäckt',
            'help' => 'Låter dig rensa datum och tid för senaste upptäckt på en enhet. Detta tvingar fram en ny upptäckt av enheten.',
        ],
        'enable_inventory' => [
            'description' => 'Aktivera inventarier',
            'help' => 'Aktiverar inventariesidan som visar enheternas hårdvaruinventarier.',
        ],
        'enable_lazy_load' => [
            'description' => 'Aktivera fördröjd inläsning',
            'help' => 'Fördröjd inläsning gör sidor snabbare genom att bara läsa in den data som sidan behöver för stunden. Inaktivera inställningen om du får problem med den.',
        ],
        'enable_libvirt' => [
            'description' => 'Aktivera Libvirt',
            'help' => 'Aktiverar Libvirt-sidan som visar enheters virtuella maskiner.',
        ],
        'enable_pseudowires' => [
            'description' => 'Aktivera pseudowires',
            'help' => 'Aktiverar pseudowires-sidan som visar enheters pseudowires.',
        ],
        'enable_syslog' => [
            'description' => 'Aktivera syslog',
            'help' => 'Visar syslog i webbgränssnittet.',
        ],
        'eventlog_purge' => [
            'description' => 'Händelseloggposter äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'favicon' => [
            'description' => 'Favicon',
            'help' => 'Åsidosätter standardikonen (favicon).',
        ],
        'front_page' => [
            'description' => 'Startsida',
            'help' => 'Ange en anpassad startsida. Det här är sidan du ser direkt efter inloggning. Om du till exempel skapar `resources/views/overview/custom/foobar.blade.php` anger du `front_page` till `foobar`.',
        ],
        'front_page_down_box_limit' => [
            'description' => 'Gräns för nere-enheter',
            'help' => 'Antal enheter att visa i rutan för nere-enheter på startsidan',
        ],
        'front_page_settings' => [
            'top' => [
                'devices' => [
                    'description' => 'Toppenheter',
                    'help' => 'Antal toppenheter att visa på startsidan',
                ],
                'ports' => [
                    'description' => 'Topp-portar',
                    'help' => 'Antal topp-portar att visa på startsidan',
                ],
            ],
        ],
        'fping_options' => [
            'count' => [
                'description' => 'fping-antal',
                'help' => 'Antal pingpaket att skicka vid kontroll via ICMP om en värd är uppe eller nere',
            ],
            'interval' => [
                'description' => 'fping-intervall',
                'help' => 'Antal millisekunder att vänta mellan pingar',
            ],
            'timeout' => [
                'description' => 'Tidsgräns för fping',
                'help' => 'Antal millisekunder att vänta på ett svar',
            ],
        ],
        'geoloc' => [
            'api_key' => [
                'description' => 'API-nyckel för kartmotor',
                'help' => 'API-nyckel för geokodning (krävs för att fungera)',
            ],
            'dns' => [
                'description' => 'Använd DNS-platspost (LOC)',
                'help' => 'Använd LOC-post från DNS-server för att hämta geografiska koordinater för värdnamn',
            ],
            'engine' => [
                'description' => 'Kartmotor',
                'options' => [
                    'google' => 'Google Maps',
                    'openstreetmap' => 'OpenStreetMap',
                    'mapquest' => 'MapQuest',
                    'bing' => 'Bing Maps',
                    'esri' => 'ESRI ArcGIS',
                ],
            ],
            'latlng' => [
                'description' => 'Försök att geokoda platser',
                'help' => 'Försök slå upp latitud och longitud via geokodnings-API under polling',
            ],
            'layer' => [
                'description' => 'Inledande kartlager',
                'help' => 'Inledande kartlager att visa. *Alla lager är inte tillgängliga för alla kartmotorer.',
                'options' => [
                    'Streets' => 'Gator',
                    'Sattelite' => 'Satellit',
                    'Topography' => 'Topografi',
                ],
            ],
        ],
        'graphite' => [
            'enable' => [
                'description' => 'Aktivera',
                'help' => 'Exporterar mätvärden till Graphite',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'IP-adressen eller värdnamnet för Graphite-servern att skicka data till',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Porten som används för att ansluta till Graphite-servern',
            ],
            'prefix' => [
                'description' => 'Prefix (valfritt)',
                'help' => 'Lägger till prefixet i början av alla mätvärden. Prefixet måste vara alfanumeriskt och avgränsat med punkter.',
            ],
        ],
        'graphing' => [
            'availability' => [
                'description' => 'Varaktighet',
                'help' => 'Beräkna enhetstillgänglighet för angivna tidsintervall. (Tidsintervallen anges i sekunder)',
            ],
            'availability_consider_maintenance' => [
                'description' => 'Schemalagt underhåll påverkar inte tillgängligheten',
                'help' => 'Skapar inte driftstopp och sänker inte tillgängligheten för enheter i underhållsläge.',
            ],
        ],
        'graph_stat_percentile_disable' => [
            'description' => 'Inaktivera percentil globalt för statistikgrafer',
            'help' => 'Döljer percentilvärden och percentillinjer på grafer som visar dem',
        ],
        'graphs' => [
            'row' => [
                'normal' => [
                    'options' => [
                        'sixhour' => '6 timmar',
                        'day' => '24 timmar',
                        'twoday' => '48 timmar',
                        'week' => '1 vecka',
                        'twoweek' => '2 veckor',
                        'month' => '1 månad',
                        'twomonth' => '2 månader',
                        'year' => '1 år',
                        'twoyear' => '2 år',
                    ],
                ],
            ],
            'port_speed_zoom' => [
                'description' => 'Zooma portgrafer till porthastighet',
                'help' => 'Zooma portgrafer så att maxvärdet alltid är porthastigheten. När inställningen är inaktiverad zoomas portgrafer till trafiken.',
            ],
            'split_axis' => [
                'description' => 'Dela motsatta serier över noll',
                'help' => 'Rita motsatta serier (till exempel In/Ut eller Läs/Skriv) över och under nollaxeln i stället för att lägga dem ovanpå varandra över noll',
            ],
        ],
        'graylog' => [
            'base_uri' => [
                'description' => 'Bas-URI',
                'help' => 'Åsidosätt bas-URI om du har ändrat standardvärdet i Graylog.',
            ],
            'device-page' => [
                'loglevel' => [
                    'description' => 'Loggnivå på enhetsöversikt',
                    'help' => 'Anger den högsta loggnivån som visas på enhetens översiktssida.',
                ],
                'rowCount' => [
                    'description' => 'Antal rader på enhetsöversikt',
                    'help' => 'Anger antalet rader som visas på enhetens översiktssida.',
                ],
            ],
            'password' => [
                'description' => 'Lösenord',
                'help' => 'Lösenord för åtkomst till API:et för Graylog.',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Porten som används för att ansluta till API:et för Graylog. Om ingen anges används 80 för HTTP och 443 för HTTPS.',
            ],
            'server' => [
                'description' => 'Server',
                'help' => 'IP-adressen eller värdnamnet för API-slutpunkten hos Graylog.',
            ],
            'timezone' => [
                'description' => 'Visningstidszon',
                'help' => 'Graylog lagrar tider i GMT. Den här inställningen ändrar tidszonen vid visning. Värdet måste vara en giltig PHP-tidszon.',
            ],
            'username' => [
                'description' => 'Användarnamn',
                'help' => 'Användarnamn för åtkomst till API:et för Graylog.',
            ],
            'version' => [
                'description' => 'Version',
                'help' => 'Används för att skapa base_uri för API:et i Graylog. Om du har ändrat API-URI från standardvärdet sätter du detta till other och anger din base_uri.',
            ],
            'query' => [
                'field' => [
                    'description' => 'Frågefält för API',
                    'help' => 'Ändrar standardfältet vid frågor mot API:et för Graylog.',
                ],
            ],
            'match-any-address' => [
                'description' => 'Matcha valfri adress',
                'help' => 'Matcha valfri adress på en enhet mot källan i ett loggmeddelande från Graylog. Som standard används endast primäradressen.',
            ],
        ],
        'html' => [
            'device' => [
                'primary_link' => [
                    'description' => 'Primär länk i rullgardinsmeny',
                    'help' => 'Anger den primära länken i enhetens rullgardinsmeny',
                ],
            ],
        ],
        'http_auth_header' => [
            'description' => 'Fältnamn som innehåller användarnamn',
            'help' => 'Kan vara en miljövariabel (ENV) eller ett HTTP-huvud såsom REMOTE_USER, PHP_AUTH_USER eller en anpassad variant',
        ],
        'http_auth_guest' => [
            'description' => 'Gästanvändare för HTTP-autentisering',
            'help' => 'Om inställd tillåts alla HTTP-användare att autentisera och okända användare tilldelas angivet lokalt användarnamn',
        ],
        'http_proxy' => [
            'description' => 'HTTP-proxy',
            'help' => 'Ställ in detta som reserv om miljövariabeln http_proxy inte är tillgänglig.',
        ],
        'https_proxy' => [
            'description' => 'HTTPS-proxy',
            'help' => 'Ställ in detta som reserv om miljövariabeln https_proxy inte är tillgänglig.',
        ],
        'icmp_check' => [
            'description' => 'ICMP-kontroll',
            'help' => 'Lägg till pollingsmetoden ICMP på nya enheter. Enheter pingas för att kontrollera om de är uppe eller nere. Befintliga enheter ändras inte – redigera ICMP på respektive enhets pollingssida. Om du inaktiverar detta kan polling misslyckas med att slutföras i tid.',
        ],
        'ignore_bsd_os_drives' => [
            'description' => 'FreeBSD-enheter att ignorera',
            'help' => 'Dölj lagring på FreeBSD-enheter vars beskrivning matchar minst ett av dessa reguljära uttryck',
        ],
        'ignore_junos_os_drives' => [
            'description' => 'JunOS-enheter att ignorera',
            'help' => 'Dölj lagring på JunOS-enheter vars beskrivning matchar minst ett av dessa reguljära uttryck',
        ],
        'ignore_mount' => [
            'description' => 'Monteringspunkter att ignorera',
            'help' => 'Övervaka inte diskanvändning för dessa monteringspunkter',
        ],
        'ignore_mount_network' => [
            'description' => 'Ignorera nätverksmonteringspunkter',
            'help' => 'Övervaka inte diskanvändning för nätverksmonteringspunkter',
        ],
        'ignore_mount_optical' => [
            'description' => 'Ignorera optiska enheter',
            'help' => 'Övervaka inte diskanvändning för optiska enheter',
        ],
        'ignore_mount_removable' => [
            'description' => 'Ignorera flyttbara enheter',
            'help' => 'Övervaka inte diskanvändning för flyttbara enheter',
        ],
        'ignore_mount_regexp' => [
            'description' => 'Monteringspunkter som matchar regex att ignorera',
            'help' => 'Övervaka inte diskanvändning för monteringspunkter som matchar minst ett av dessa reguljära uttryck',
        ],
        'ignore_mount_string' => [
            'description' => 'Monteringspunkter som innehåller sträng att ignorera',
            'help' => 'Övervaka inte diskanvändning för monteringspunkter som innehåller minst en av dessa strängar',
        ],
        'ignore_mount_type' => [
            'description' => 'Monteringspunktstyper att ignorera',
            'help' => 'Övervaka inte diskanvändning för monteringspunkter med någon av dessa lagringstyper, till exempel hrStorageNetworkDisk',
        ],
        'influxdb' => [
            'db' => [
                'description' => 'Databas',
                'help' => 'Namn på InfluxDB-databasen för lagring av mätvärden',
            ],
            'enable' => [
                'description' => 'Aktivera',
                'help' => 'Exporterar mätvärden till InfluxDB',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'IP-adressen eller värdnamnet för InfluxDB-servern att skicka data till',
            ],
            'password' => [
                'description' => 'Lösenord',
                'help' => 'Lösenord för att ansluta till InfluxDB, om det krävs',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Porten som används för att ansluta till InfluxDB-servern',
            ],
            'precision' => [
                'description' => 'Tidsstämpelprecision',
                'help' => 'Matcha UDP-lyssnarens precision eller låt InfluxDB tidsstämpla varje batch.',
                'options' => [
                    's' => 'Sekunder',
                    'n' => 'Nanosekunder',
                    'server' => 'Serverns mottagningstid (äldre läge)',
                ],
            ],
            'timeout' => [
                'description' => 'Tidsgräns',
                'help' => 'Hur länge InfluxDB-servern ska väntas in; 0 innebär standardtidsgräns',
            ],
            'transport' => [
                'description' => 'Transport',
                'help' => 'Transportprotokoll som används för att ansluta till InfluxDB-servern',
                'options' => [
                    'http' => 'HTTP',
                    'https' => 'HTTPS',
                    'udp' => 'UDP',
                ],
            ],
            'username' => [
                'description' => 'Användarnamn',
                'help' => 'Användarnamn för att ansluta till InfluxDB, om det krävs',
            ],
            'batch_size' => [
                'description' => 'Batchstorlek',
                'help' => 'Antal mätvärden som skickas i en enda batch. 0 inaktiverar batchning.',
            ],
            'measurements' => [
                'description' => 'Mätningar',
                'help' => 'Lista över mätningar att skicka till InfluxDB, lämna tomt för att skicka alla',
            ],
            'verifySSL' => [
                'description' => 'Verifiera SSL',
                'help' => 'Verifiera att SSL-certifikatet är giltigt och betrott',
            ],
            'debug' => [
                'description' => 'Felsökning',
                'help' => 'Aktivera eller inaktivera utförlig utdata i CLI',
            ],
        ],
        'influxdbv2' => [
            'bucket' => [
                'description' => 'Bucket',
                'help' => 'Namn på den bucket i InfluxDB som mätvärden ska lagras i',
            ],
            'enable' => [
                'description' => 'Aktivera',
                'help' => 'Exporterar mätvärden till InfluxDB via API:et för InfluxDBv2',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'IP-adressen eller värdnamnet för InfluxDB-servern att skicka data till',
            ],
            'token' => [
                'description' => 'Token',
                'help' => 'Token för att ansluta till InfluxDB, om det krävs',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Porten som används för att ansluta till InfluxDB-servern',
            ],
            'transport' => [
                'description' => 'Transport',
                'help' => 'Transportprotokoll som används för att ansluta till InfluxDB-servern',
                'options' => [
                    'http' => 'HTTP',
                    'https' => 'HTTPS',
                ],
            ],
            'organization' => [
                'description' => 'Organisation',
                'help' => 'Organisationen som innehåller bucketen på InfluxDB-servern',
            ],
            'allow_redirects' => [
                'description' => 'Tillåt omdirigeringar',
                'help' => 'Tillåt omdirigeringar från InfluxDB-servern',
            ],
            'debug' => [
                'description' => 'Felsökning',
                'help' => 'Aktivera eller inaktivera utförlig utdata i CLI',
            ],
            'log_file' => [
                'description' => 'Loggfil',
                'help' => 'Ange en annan loggfil vid behov för felsökning',
            ],
            'groups-exclude' => [
                'description' => 'Exkluderade enhetsgrupper',
                'help' => 'Enhetsgrupper som ska exkluderas från data som skickas till InfluxDBv2',
            ],
            'timeout' => [
                'description' => 'Tidsgräns',
                'help' => 'Tidsgräns i sekunder',
            ],
            'verify' => [
                'description' => 'Verifiera',
                'help' => 'Verifiera certifikatet',
            ],
            'batch_size' => [
                'description' => 'Batchstorlek',
                'help' => 'Hur många mätvärden som ska paketeras innan de skickas',
            ],
            'max_retry' => [
                'description' => 'Max antal återförsök',
                'help' => 'Hur många gånger ett återförsök ska göras',
            ],
        ],
        'kafka' => [
            'enable' => [
                'description' => 'Aktivera',
                'help' => 'Exporterar mätvärden till Kafka med hjälp av idealo/php-rdkafka-ffi',
            ],
            'groups-exclude' => [
                'description' => 'Exkluderade enhetsgrupp-ID:n',
                'help' => 'ID:n för enhetsgrupper som ska exkluderas från data som skickas till Kafka',
            ],
            'measurement-exclude' => [
                'description' => 'Exkluderade mätningar',
                'help' => 'Upptäcktsmoduler som ska exkluderas från data som skickas till Kafka',
            ],
            'debug' => [
                'description' => 'Felsökning',
                'help' => 'Aktivera detaljerade loggar om den interna datalagringsprocessen för Kafka',
            ],
            'security' => [
                'debug' => [
                    'description' => 'Säkerhetsfelsökning',
                    'help' => 'Visa mer detaljerad information om säkerhetskommunikationen med Kafka-brokers',
                ],
            ],
            'broker' => [
                'list' => [
                    'description' => 'Lista över Kafka-brokerservrar i formatet host!:port',
                    'help' => 'Lista över Kafka-brokers i formatet host!:port. https://github.com/confluentinc/librdkafka/blob/master/CONFIGURATION.md',
                ],
            ],
            'idempotence' => [
                'description' => 'Idempotens',
                'help' => 'När detta är aktiverat producerar producenten varje meddelande exakt en gång och i ursprunglig ordning',
            ],
            'topic' => [
                'description' => 'Topic',
                'help' => 'Kategorierna som används för att organisera meddelanden',
            ],
            'ssl' => [
                'enable' => [
                    'description' => 'Aktivera SSL',
                    'help' => 'Aktivera SSL-stöd i Kafka',
                ],
                'protocol' => [
                    'description' => 'SSL-protokoll',
                    'help' => 'Protokoll som används för att kommunicera med brokers',
                ],
                'ca' => [
                    'location' => [
                        'description' => 'Plats för SSL-certifikatutfärdare (CA)',
                        'help' => 'Fil- eller katalogsökväg till CA-certifikat för verifiering av brokerns nyckel.',
                    ],
                ],
                'certificate' => [
                    'location' => [
                        'description' => 'Plats för SSL-certifikat',
                        'help' => 'Sökväg till klientens publika nyckel (PEM) som används för autentisering.',
                    ],
                ],
                'key' => [
                    'location' => [
                        'description' => 'Plats för SSL-certifikatnyckel',
                        'help' => 'Sökväg till klientens privata nyckel (PEM) som används för autentisering.',
                    ],
                    'password' => [
                        'description' => 'Lösenord för SSL-certifikatnyckel',
                        'help' => 'Lösenfras för privat nyckel (används tillsammans med kafka.ssl.key.location).',
                    ],
                ],
                'keystore' => [
                    'location' => [
                        'description' => 'Plats för SSL keystore-certifikat',
                        'help' => 'Sökväg till klientens nyckellager (PKCS#12) som används för autentisering.',
                    ],
                    'password' => [
                        'description' => 'Lösenord för SSL keystore-nyckel',
                        'help' => 'Lösenord för klientens nyckellager (PKCS#12).',
                    ],
                ],
            ],
            'flush' => [
                'timeout' => [
                    'description' => 'Tidsgräns för Kafka-tömning (flush)',
                    'help' => 'Tid som Kafka väntar på att tömma meddelanden i kön',
                ],
            ],
            'buffer' => [
                'max' => [
                    'message' => [
                        'description' => 'Maximalt antal meddelanden i Kafka-bufferten i pollerns minne',
                        'help' => 'Maximalt antal tillåtna meddelanden i Kafka-bufferten i pollerns minne',
                    ],
                ],
            ],
            'batch' => [
                'max' => [
                    'message' => [
                        'description' => 'Maximalt antal meddelanden i Kafka-batch per anrop till Kafka-servrar',
                        'help' => 'Maximalt antal meddelanden i Kafka-batch per anrop till Kafka-servrar',
                    ],
                ],
            ],
            'linger' => [
                'ms' => [
                    'description' => 'Väntetid i ms för Kafka att samla meddelanden i pollerns minne innan batchen skickas',
                    'help' => 'Väntetid i ms för Kafka att samla meddelanden i pollerns minne innan batchen skickas',
                ],
            ],
            'request' => [
                'required' => [
                    'acks' => [
                        'description' => 'Krävda bekräftelser (acks) för Kafka-begäran',
                        'help' => 'Krävda bekräftelser (acks) för Kafka-begäran',
                    ],
                ],
            ],
        ],
        'int_core' => [
            'description' => 'Aktivera menyn Kärnportar',
            'help' => 'Aktivera menyn för kärnportar i webbgränssnittet',
        ],
        'int_customers' => [
            'description' => 'Aktivera menyn Kundportar',
            'help' => 'Aktivera menyn för kundportar i webbgränssnittet',
        ],
        'int_peering' => [
            'description' => 'Aktivera menyn Peering-portar',
            'help' => 'Aktivera menyn för peering-portar i webbgränssnittet',
        ],
        'int_transit' => [
            'description' => 'Aktivera menyn Transitportar',
            'help' => 'Aktivera menyn för transitportar i webbgränssnittet',
        ],
        'int_l2tp' => [
            'description' => 'Aktivera menyn L2TP-portar',
            'help' => 'Aktivera menyn för L2TP-portar i webbgränssnittet',
        ],
        'ipmi' => [
            'type' => [
                'description' => 'IPMI-typ',
                'help' => 'Typ av IPMI att använda; kan vara `lan`, `lanplus`, `open`, `sol`, `raw` eller `shell`',
            ],
        ],
        'ipmi_unit' => [
            'description' => 'IPMI-enhet',
            'help' => 'IPMI-enhetstyper som kan upptäckas.',
        ],
        'libvirt_protocols' => [
            'description' => 'Libvirt-protokoll',
            'help' => 'Protokoll som används för Libvirt-anslutningar.',
        ],
        'libvirt_username' => [
            'description' => 'Libvirt-användarnamn',
            'help' => 'Användarnamn som används för Libvirt-anslutningar.',
        ],
        'location_map' => [
            'description' => 'Specifik platsmappning',
            'help' => 'Mappa ett sysLocation-värde till ett annat värde.',
        ],
        'location_map_regex' => [
            'description' => 'Specifik platsmappning med regex',
            'help' => 'Mappa ett sysLocation-värde till ett annat värde med regex.',
        ],
        'location_map_regex_sub' => [
            'description' => 'Specifik platsmappning med regex-ersättning',
            'help' => 'Ersätt sysLocation-värdet med hjälp av regex-substitution.',
        ],
        'login_message' => [
            'description' => 'Inloggningsmeddelande',
            'help' => 'Visas på inloggningssidan',
        ],
        'mac_oui' => [
            'enabled' => [
                'description' => 'Aktivera MAC OUI-uppslagning',
                'help' => 'Aktivera tillverkaruppslagning (OUI) för MAC-adresser. daily.sh laddar ner datan.',
            ],
        ],
        'mono_font' => [
            'description' => 'Teckensnitt med fast breddsteg',
        ],
        'mtr' => [
            'description' => 'Sökväg till mtr',
        ],
        'mtu_options' => [
            'bytes' => [
                'description' => 'Paketstorlek för MTU-test',
                'help' => 'Storlek på paket för MTU-test i byte (lämna tomt för att inaktivera MTU-tester)',
            ],
            'fragmentation' => [
                'description' => 'Fragmentering vid MTU-test',
                'help' => 'Hur MTU-testet hanterar paket som kräver fragmentering. Se konfigurationsdokumentationen.',
            ],
        ],
        'mydomain' => [
            'description' => 'Primär domän',
            'help' => 'Den här domänen används för automatisk nätverksupptäckt och andra processer. Den läggs till efter okvalificerade värdnamn.',
        ],
        'network_map_show_on_worldmap' => [
            'description' => 'Visa nätverkslänkar på kartan',
            'help' => 'Visa nätverkslänkar mellan platser på världskartan (i Weathermap-stil)',
        ],
        'network_map_worldmap_show_disabled_alerts' => [
            'description' => 'Visa enheter med inaktiverade larm',
            'help' => 'Visa enheter på nätverkskartan som har larm inaktiverade',
        ],
        'network_map_worldmap_link_type' => [
            'description' => 'Källa för nätverkskarta',
            'help' => 'Välj datakälla för länkarna på nätverkskartan',
        ],
        'nfsen_enable' => [
            'description' => 'Aktivera NfSen',
            'help' => 'Aktivera integration med NfSen',
        ],
        'nfsen_rrds' => [
            'description' => 'RRD-kataloger för NfSen',
            'help' => 'Det här värdet anger var dina RRD-filer för NfSen finns.',
        ],
        'nfsen_subdirlayout' => [
            'description' => 'Ange underkataloglayout för NfSen',
            'help' => 'Detta måste matcha underkataloglayouten som du ställt in i NfSen. Standardvärdet är 1.',
        ],
        'nfsen_last_max' => [
            'description' => 'Senaste max',
        ],
        'nfsen_top_max' => [
            'description' => 'Topp max',
            'help' => 'Maximalt topN-värde för statistik',
        ],
        'nfsen_top_N' => [
            'description' => 'Topp N',
        ],
        'nfsen_top_default' => [
            'description' => 'Standardvärde för Topp N',
        ],
        'nfsen_stats_default' => [
            'description' => 'Standardstatistik',
        ],
        'nfsen_order_default' => [
            'description' => 'Standardordning',
        ],
        'nfsen_last_default' => [
            'description' => 'Standardvärde för Senaste',
        ],
        'nfsen_lasts' => [
            'description' => 'Standardalternativ för Senaste',
        ],
        'nfsen_base' => [
            'description' => 'Baskatalog för NfSen',
            'help' => 'Används för att hitta enhetsspecifika grafer',
        ],
        'nfsen_split_char' => [
            'description' => 'Avgränsartecken',
            'help' => 'Tecknet som ersätter punkterna `.` i enhetens värdnamn. Vanligtvis `_`.',
        ],
        'nfsen_suffix' => [
            'description' => 'Filnamnssuffix',
            'help' => 'NfSen begränsar enhetsnamn till 21 tecken. Fullständiga domännamn för enheter får ofta inte plats, så detta suffix tas vanligtvis bort.',
        ],
        'no_proxy' => [
            'description' => 'Proxyundantag',
            'help' => 'Ställ in detta som reserv om miljövariabeln no_proxy inte är tillgänglig. Kommaseparerad lista över IP-adresser, värdar eller domäner att ignorera.',
        ],
        'nvd' => [
            'enabled' => [
                'description' => 'Aktivera CVE-matchning',
                'help' => 'Skanna enheter dagligen mot kända sårbarheter i NIST National Vulnerability Database (NVD) och visa resultaten. Endast enheter med ett OS som stöds och en upptäckt version matchas.',
            ],
            'api_key' => [
                'description' => 'NVD API-nyckel',
                'help' => 'Valfritt men starkt rekommenderat. Skanningar går mycket långsammare utan nyckel. Begär en kostnadsfri nyckel på https://nvd.nist.gov/developers/request-an-api-key',
            ],
            'base_url' => [
                'description' => 'Bas-URL för NVD API',
                'help' => 'Ändra endast detta om du når NVD API via en proxy eller spegelserver.',
            ],
        ],
        'opentsdb' => [
            'enable' => [
                'description' => 'Aktivera',
                'help' => 'Exporterar mätvärden till OpenTSDB',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'IP-adressen eller värdnamnet för OpenTSDB-servern att skicka data till',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Porten som används för att ansluta till OpenTSDB-servern',
            ],
        ],
        'overview_show_sysDescr' => [
            'description' => 'Visa sysDescr på enhetsöversikt',
            'help' => 'Visa sysDescr på enhetens översiktssida',
        ],
        'own_hostname' => [
            'description' => 'Värdnamn för LibreNMS',
            'help' => 'Ange det värdnamn eller den IP-adress som LibreNMS-servern har lagts till med',
        ],
        'oxidized' => [
            'default_group' => [
                'description' => 'Ange standardgruppen som returneras',
            ],
            'ignore_groups' => [
                'description' => 'Säkerhetskopiera inte dessa Oxidized-grupper',
                'help' => 'Grupper (inställda med variabelmappning) som inte skickas till Oxidized',
            ],
            'enabled' => [
                'description' => 'Aktivera stöd för Oxidized',
            ],
            'features' => [
                'versioning' => [
                    'description' => 'Aktivera åtkomst till konfigurationsversionering',
                    'help' => 'Aktivera konfigurationsversionering i Oxidized (kräver git-backend)',
                ],
            ],
            'group_support' => [
                'description' => 'Aktivera returnering av grupper till Oxidized',
            ],
            'ignore_os' => [
                'description' => 'Säkerhetskopiera inte dessa OS',
                'help' => 'Säkerhetskopiera inte listade OS med Oxidized. OS-namnet måste matcha OS-namnet i LibreNMS, som är med gemener utan mellanslag. Endast befintliga OS-namn tillåts.',
            ],
            'ignore_types' => [
                'description' => 'Säkerhetskopiera inte dessa enhetstyper',
                'help' => 'Säkerhetskopiera inte listade enhetstyper med Oxidized. Tillåter endast befintliga typer.',
            ],
            'reload_nodes' => [
                'description' => 'Ladda om nodlistan i Oxidized varje gång en enhet läggs till',
            ],
            'maps' => [
                'description' => 'Variabelmappning',
                'help' => 'Används för att ställa in grupp- eller andra variabler eller mappa avvikande OS-namn.',
            ],
            'url' => [
                'description' => 'URL till ditt API för Oxidized',
                'help' => 'API-URL för Oxidized (till exempel: http://127.0.0.1:8888)',
            ],
        ],
        'page_refresh' => [
            'description' => 'Siduppdatering',
            'help' => 'Hur ofta sidan ska uppdateras, i sekunder. Ange 0 för att inaktivera uppdatering.',
        ],
        'password' => [
            'min_length' => [
                'description' => 'Minsta lösenordslängd',
                'help' => 'Lösenord som är kortare än denna längd avvisas',
            ],
            'uncompromised' => [
                'description' => 'Kräv att lösenordet inte är läckt',
                'help' => 'Kontrollerar lösenordet mot databasen HaveIBeenPwned med k-anonymitet',
            ],
        ],
        'peeringdb' => [
            'api_key' => [
                'description' => 'API-nyckel för PeeringDB',
                'help' => 'Autentiserar förfrågningar mot PeeringDB. Utan nyckel samlas bara dina egna knutpunkter (exchanges) in, inte peers vid dem. Se https://docs.peeringdb.com/howto/api_keys/',
            ],
            'enabled' => [
                'description' => 'Aktivera PeeringDB-uppslagning',
                'help' => 'Aktivera uppslagning mot PeeringDB. daily.sh laddar ner datan.',
            ],
        ],
        'percentile_value' => [
            'description' => 'Percentilvärde',
            'help' => 'Percentilvärde som används för trafikgrafer. 0 innebär inaktiverad.',
        ],
        'permission' => [
            'device_group' => [
                'allow_dynamic' => [
                    'description' => 'Aktivera användaråtkomst via dynamiska enhetsgrupper',
                ],
            ],
        ],
        'ping' => [
            'description' => 'Sökväg till ping',
        ],
        'poller_modules' => [
            'unix-agent' => [
                'description' => 'Unix-agent',
            ],
            'packages' => [
                'description' => 'Paket',
                'help' => 'Samlar in installerade programpaket via SNMP från HOST-RESOURCES-MIB (hrSWInstalledTable). Unix-agenten har företräde när den är aktiverad.',
            ],
            'os' => [
                'description' => 'OS',
            ],
            'qos' => [
                'description' => 'QoS',
            ],
            'sensors' => [
                'description' => 'Sensorer',
            ],
            'processors' => [
                'description' => 'Processorer',
            ],
            'mempools' => [
                'description' => 'Minnespooler',
            ],
            'storage' => [
                'description' => 'Lagring',
            ],
            'netstats' => [
                'description' => 'Netstats',
            ],
            'fdb-table' => [
                'description' => 'FDB-tabeller',
            ],
            'hr-mib' => [
                'description' => 'HR-MIB',
            ],
            'ucd-mib' => [
                'description' => 'UCD-MIB',
            ],
            'ip-system-stats' => [
                'description' => 'IP-systemstatistik',
            ],
            'ports' => [
                'description' => 'Portar',
            ],
            'ports-stack' => [
                'description' => 'Portstack',
            ],
            'bgp-peers' => [
                'description' => 'BGP-peers',
            ],
            'vlans' => [
                'description' => 'VLAN',
            ],
            'junose-atm-vp' => [
                'description' => 'JunOS ATM VP',
            ],
            'ucd-diskio' => [
                'description' => 'UCD DiskIO',
            ],
            'wireless' => [
                'description' => 'Trådlöst',
            ],
            'ospf' => [
                'description' => 'OSPF',
            ],
            'ospfv3' => [
                'description' => 'OSPFv3',
            ],
            'isis' => [
                'description' => 'ISIS',
            ],
            'cisco-ipsec-flow-monitor' => [
                'description' => 'Cisco IPSec-flödesövervakning',
            ],
            'cisco-remote-access-monitor' => [
                'description' => 'Cisco fjärråtkomstövervakning',
            ],
            'cisco-cef' => [
                'description' => 'Cisco CEF',
            ],
            'slas' => [
                'description' => 'SLA-spårning',
            ],
            'mac-accounting' => [
                'description' => 'Cisco MAC-redovisning',
            ],
            'cipsec-tunnels' => [
                'description' => 'CIPSec-tunnlar',
            ],
            'cisco-ace-loadbalancer' => [
                'description' => 'Cisco ACE Loadbalancer',
            ],
            'cisco-ace-serverfarms' => [
                'description' => 'Cisco ACE Serverfarms',
            ],
            'cisco-otv' => [
                'description' => 'Cisco OTV',
            ],
            'cisco-qfp' => [
                'description' => 'Cisco QFP',
            ],
            'cisco-vpdn' => [
                'description' => 'Cisco VPDN',
            ],
            'nac' => [
                'description' => 'NAC',
            ],
            'netscaler-vsvr' => [
                'description' => 'Netscaler VSVR',
            ],
            'aruba-controller' => [
                'description' => 'Aruba Controller',
            ],
            'availability' => [
                'description' => 'Tillgänglighet',
            ],
            'mtu' => [
                'description' => 'MTU',
            ],
            'entity-physical' => [
                'description' => 'Fysiska entiteter',
            ],
            'entity-state' => [
                'description' => 'Entitetstillstånd',
            ],
            'applications' => [
                'description' => 'Applikationer',
            ],
            'stp' => [
                'description' => 'STP',
            ],
            'vminfo' => [
                'description' => 'Hypervisor VM-info',
            ],
            'vrf' => [
                'description' => 'VRF',
            ],
            'ntp' => [
                'description' => 'NTP',
            ],
            'loadbalancers' => [
                'description' => 'Lastbalanserare',
            ],
            'mef' => [
                'description' => 'MEF',
            ],
            'mpls' => [
                'description' => 'MPLS',
            ],
            'xdsl' => [
                'description' => 'xDSL',
            ],
            'ports-poe' => [
                'description' => 'PoE',
                'help' => 'Power over Ethernet-mätvärden och status för varje port',
            ],
            'ports-ethernet-stats' => [
                'description' => 'Ethernetstatistik',
                'help' => 'Ethernetstatistik för varje port (EtherLike-MIB), såsom FCS-fel och kollisioner',
            ],
            'printer-supplies' => [
                'description' => 'Förbrukningsmaterial för skrivare',
            ],
            'port-security' => [
                'description' => 'Portsäkerhet',
            ],
            'arp-table' => [
                'description' => 'ARP-tabell',
            ],
            'ipv6-nd' => [
                'description' => 'IPv6-grannupptäckt',
            ],
            'customoid' => [
                'description' => 'Anpassade OID:er',
            ],
            'transceivers' => [
                'description' => 'Transceivrar',
            ],
        ],
        'ports' => [
            'default_group' => [
                'description' => 'Standardportgrupp',
                'help' => 'Nyupptäckta portar tilldelas den här portgruppen.',
            ],
            'description_parser' => [
                'description' => 'Tolk för portbeskrivning',
                'help' => 'Fil i includes/ som tolkar portbeskrivningar.',
            ],
            'exclude' => [
                'empty_ifDescr' => [
                    'description' => 'Exkludera tom ifDescr',
                    'help' => 'Hoppa över portar med tom IF-MIB:!:ifDescr. Portar utan ifDescr, ifName och ifAlias hoppas alltid över.',
                ],
                'ifDescr' => [
                    'description' => 'Exkludera efter ifDescr',
                    'help' => 'Hoppa över portar vars IF-MIB:!:ifDescr matchar. Delsträngar eller /regex/-mönster. Skiftlägesokänsligt.',
                ],
                'ifName' => [
                    'description' => 'Exkludera efter ifName',
                    'help' => 'Hoppa över portar vars IF-MIB:!:ifName matchar. Delsträngar eller /regex/-mönster. Skiftlägesokänsligt.',
                ],
                'ifAlias' => [
                    'description' => 'Exkludera efter ifAlias',
                    'help' => 'Hoppa över portar vars IF-MIB:!:ifAlias matchar. Delsträngar eller /regex/-mönster. Skiftlägesokänsligt.',
                ],
                'ifType' => [
                    'description' => 'Exkludera efter ifType',
                    'help' => 'Hoppa över portar vars IF-MIB:!:ifType matchar. Delsträngar eller /regex/-mönster. Skiftlägeskänsligt.',
                ],
                'ifOperStatus' => [
                    'description' => 'Exkludera efter ifOperStatus',
                    'help' => 'Hoppa över portar vars IF-MIB:!:ifOperStatus matchar. Delsträngar eller /regex/-mönster. Skiftlägeskänsligt.',
                ],
                'unmappable' => [
                    'description' => 'Exkludera okopplingsbara portar',
                    'help' => 'Hoppa över nya portar som saknar värde för portkopplingsläget.',
                ],
            ],
            'include' => [
                'ifDescr' => [
                    'description' => 'Inkludera efter ifDescr',
                    'help' => 'Behåll portar vars IF-MIB:!:ifDescr matchar, även när en exkluderingsinställning matchar dem. Delsträngar eller /regex/-mönster. Skiftlägesokänsligt.',
                ],
                'ifName' => [
                    'description' => 'Inkludera efter ifName',
                    'help' => 'Behåll portar vars IF-MIB:!:ifName matchar, även när en exkluderingsinställning matchar dem. Delsträngar eller /regex/-mönster. Skiftlägesokänsligt.',
                ],
                'ifAlias' => [
                    'description' => 'Inkludera efter ifAlias',
                    'help' => 'Behåll portar vars IF-MIB:!:ifAlias matchar, även när en exkluderingsinställning matchar dem. Delsträngar eller /regex/-mönster. Skiftlägesokänsligt.',
                ],
                'ifType' => [
                    'description' => 'Inkludera efter ifType',
                    'help' => 'Behåll portar vars IF-MIB:!:ifType matchar, även när en exkluderingsinställning matchar dem. Delsträngar eller /regex/-mönster. Skiftlägeskänsligt.',
                ],
                'ifOperStatus' => [
                    'description' => 'Inkludera efter ifOperStatus',
                    'help' => 'Behåll portar vars IF-MIB:!:ifOperStatus matchar, även när en exkluderingsinställning matchar dem. Delsträngar eller /regex/-mönster. Skiftlägeskänsligt.',
                ],
            ],
            'label' => [
                'rewrite' => [
                    'description' => 'Skriv om ifDescr',
                    'help' => 'Skriv om ifDescr för att ta bort gränssnittstyp och nummer. Till exempel blir GigabitEthernet0/1 till GigabitEthernet.',
                ],
                'rewrite_regexp' => [
                    'description' => 'Regex för omskrivning av ifDescr',
                    'help' => 'Ersätt de delar av ifDescr som matchar dessa reguljära uttryck med angiven text. Matchningen är skiftlägesokänslig.',
                ],
            ],
            'rrd_tune' => [
                'description' => 'Justera alla RRD-portfiler till maxvärden',
                'help' => 'Ställ in maxvärdet i varje ports RRD-filer till porthastigheten, vilket tar bort omöjliga spikar i grafer.',
            ],
            'selected_polling' => [
                'description' => 'Selektiv portpolling',
                'help' => 'Polla endast portar som är uppe och aktiverade',
            ],
            'version' => [
                'description' => 'Version av portmodulen',
                'help' => 'Välj vilken implementation som används för portupptäckt och polling.',
                'options' => [
                    1 => 'Original (standard)',
                    2 => 'Version 2 (experimentell)',
                ],
            ],
        ],
        'ports_fdb_purge' => [
            'description' => 'Port-FDB-poster äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'ports_ipv4_neighbours' => [
            'description' => 'Uppslagsmetod för IPv4-grannar på port',
            'help' => 'Metod för att slå upp IPv4-grannar när du visar portdetaljer. ARP använder ARP-tabellen för att hitta enheter med matchande IP- och MAC-adresser. Subnät hittar enheter med IP-adresser i samma subnät.',
        ],
        'ports_nac_purge' => [
            'description' => 'Port-NAC-poster äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'ports_page_default' => [
            'description' => 'Standardflik för portar',
            'help' => 'Standardflik som öppnas när du visar portar på enhetssidan',
        ],
        'ports_purge' => [
            'description' => 'Rensa borttagna portar',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'networks_purge' => [
            'description' => 'Rensa oanvända nätverk',
            'help' => 'Ta bort nätverk som inte längre har några IP-adresser',
        ],
        'processor' => [
            'default_perc_warn' => [
                'description' => 'Standardvarningsgräns för processorprocent',
                'help' => 'Standardprocentandel processoranvändning innan en varning utlöses.',
            ],
        ],
        'prometheus' => [
            'enable' => [
                'description' => 'Aktivera',
                'help' => 'Exporterar mätvärden till Prometheus Push Gateway',
            ],
            'url' => [
                'description' => 'URL',
                'help' => 'URL till Prometheus Push Gateway att skicka data till',
            ],
            'job' => [
                'description' => 'Jobb',
                'help' => 'Jobbetikett för exporterade mätvärden',
            ],
            'attach_sysname' => [
                'description' => 'Bifoga enhetens sysName',
                'help' => 'Bifoga sysName-information till data som skickas till Prometheus.',
            ],
            'prefix' => [
                'description' => 'Prefix',
                'help' => 'Valfri text som läggs till före exporterade mätvärdesnamn',
            ],
            'user' => [
                'description' => 'Användarnamn',
                'help' => 'Användarnamn för grundläggande autentisering mot Prometheus Push Gateway. Används endast när ett lösenord också är angivet.',
            ],
            'password' => [
                'description' => 'Lösenord',
                'help' => 'Lösenord för grundläggande autentisering mot Prometheus Push Gateway. Används endast när ett användarnamn också är angivet.',
            ],
        ],
        'public_status' => [
            'description' => 'Visa status offentligt',
            'help' => 'Visar status för vissa enheter på inloggningssidan utan autentisering.',
        ],
        'routes_max_number' => [
            'description' => 'Max antal tillåtna rutter vid upptäckt',
            'help' => 'Inga rutter upptäcks om routningstabellen är större än detta antal',
        ],
        'nets' => [
            'description' => 'Nätverk för automatisk upptäckt',
            'help' => 'Nätverk där enheter upptäcks automatiskt.',
        ],
        'autodiscovery' => [
            'bgp' => [
                'description' => 'Aktivera BGP-grannupptäckt',
                'help' => 'Lägg till länkar och grannar baserat på BGP-peers',
            ],
            'cdp_exclude' => [
                'platform_regexp' => [
                    'description' => 'Regex för CDP-exkludering av plattform',
                    'help' => 'Lägg inte till enheter som hittats av CDP om sysName matchar detta reguljära uttryck',
                ],
            ],
            'nets-exclude' => [
                'description' => 'Nätverk/IP-adresser att ignorera',
                'help' => 'Nätverk och IP-adresser som inte upptäcks automatiskt. Exkluderar även IP-adresser från nätverk för automatisk upptäckt.',
            ],
            'ospf' => [
                'description' => 'Aktivera OSPF-grannupptäckt',
                'help' => 'Lägg till länkar och grannar baserat på OSPF-peers',
            ],
            'ospfv3' => [
                'description' => 'Aktivera OSPFv3-grannupptäckt',
                'help' => 'Lägg till länkar och grannar baserat på OSPFv3-peers',
            ],
            'xdp' => [
                'description' => 'Aktivera xDP-upptäcktsprotokoll',
                'help' => 'Använd LLDP, CDP och andra protokoll för att upptäcka nätverkstopologi och grannar samt lägga till dem i LibreNMS',
            ],
            'xdp_exclude' => [
                'sysname_regexp' => [
                    'description' => 'Regex för xDP-exkludering av sysName',
                    'help' => 'Lägg inte till enheter om sysName matchar detta reguljära uttryck',
                ],
                'sysdesc_regexp' => [
                    'description' => 'Regex för xDP-exkludering av sysDescr',
                    'help' => 'Lägg inte till enheter om sysDescr matchar detta reguljära uttryck',
                ],
            ],
        ],
        'radius' => [
            'default_roles' => [
                'description' => 'Standardroller för användare',
                'help' => 'Anger roller för användaren om inte RADIUS skickar attribut som anger roller',
            ],
            'enforce_roles' => [
                'description' => 'Framtvinga roller vid inloggning',
                'help' => 'Om aktiverad sätts rollerna från attributet Filter-ID eller radius.default_roles vid varje inloggning. Om inaktiverad sätts rollerna när användaren skapas och ändras aldrig därefter.',
            ],
        ],
        'rancid_configs' => [
            'description' => 'RANCID-konfigurationer',
            'help' => 'Katalog för RANCID-konfigurationer, används för att visa konfigurationsdiffar på enhetssidor',
        ],
        'rancid_repo_type' => [
            'description' => 'Arkivtyp för RANCID',
            'help' => 'Typ av arkiv som används av RANCID, används för att visa konfigurationsdiffar på enhetssidor',
        ],
        'rancid_ignorecomments' => [
            'description' => 'Ignorera kommentarer i RANCID',
            'help' => 'Ignorera kommentarer vid jämförelse av RANCID-konfigurationer, används för att visa konfigurationsdiffar på enhetssidor',
        ],
        'reporting' => [
            'error' => [
                'description' => 'Skicka felrapporter',
                'help' => 'Skickar vissa fel till LibreNMS för analys och åtgärd',
            ],
            'usage' => [
                'description' => 'Skicka användningsrapporter',
                'help' => 'Rapporterar användning och versioner till LibreNMS. Öppna sidan Om för att ta bort anonym statistik. Du kan se statistik på https://stats.librenms.org',
            ],
            'dump_errors' => [
                'description' => 'Dumpa felsökningsfel (kommer att förstöra din installation)',
                'help' => 'Dumpar fel som normalt är dolda så att en utvecklare kan hitta och åtgärda problemen.',
            ],
            'throttle' => [
                'description' => 'Gräns för undantagsloggning',
                'help' => 'Maximalt antal gånger samma undantagstyp loggas per minut. Utan den här gränsen kan ett fel i vanlig kod översvämma loggen. Ange 0 för att inaktivera gränsen.',
            ],
        ],
        'route_purge' => [
            'description' => 'Ruttposter äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'rrd' => [
            'backend' => [
                'description' => 'Lagringsbackend för RRD',
                'help' => 'rrdtool kör rrdtool-kommandon. php-rrd skriver och ritar grafer med tillägget php-rrd, vilket är snabbare, och använder rrdtool för att lista filer och kontrollera om de finns när rrdcached är inställt. Båda skickar kommandon till rrdcached när det är inställt.',
            ],
            'heartbeat' => [
                'description' => 'Ändra RRD heartbeat-värdet (standard 600)',
            ],
            'step' => [
                'description' => 'Ändra RRD-stegintervallet (standard 300) (varning!)',
                'help' => 'Varning! Om du ändrar detta utan att justera RRD-filerna och ändra ditt pollingsschema slutar grafer att fungera. Se dokumentationen för mer information.',
            ],
        ],
        'rrd_dir' => [
            'description' => 'Plats för RRD-filer',
            'help' => 'Plats för RRD-filer. Standard är rrd i katalogen för LibreNMS. En ändring av den här inställningen flyttar inte befintliga RRD-filer.',
        ],
        'rrd_purge' => [
            'description' => 'RRD-filer äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'rrd_rra' => [
            'description' => 'RRD-formatinställningar',
            'help' => 'Du kan inte ändra dessa värden utan att ta bort dina befintliga RRD-filer. Du kan öka eller minska storleken på varje RRA av prestandaskäl.',
        ],
        'rrdcached' => [
            'description' => 'Aktivera rrdcached (socket)',
            'help' => 'Ange platsen för rrdcached-socketen för att aktivera rrdcached. Kan vara en Unix- eller nätverkssocket (unix:/run/rrdcached.sock eller localhost:42217).',
        ],
        'rrdtool_version' => [
            'description' => 'Anger versionen av RRDtool på din server',
            'help' => 'Version 1.5.5 och senare stöder alla funktioner som krävs. Ange inte en högre version än din installerade version.',
        ],
        'schedule_type' => [
            'alerting' => [
                'description' => 'Larmhantering',
                'help' => 'Schemaläggningsmetod för larmuppgifter. Legacy använder cron om crontab-posten finns och dispatcher-tjänsten om det äldre konfigurationsalternativet service_billing_enabled är true.',
                'options' => [
                    'legacy' => 'Legacy (obegränsad)',
                    'cron' => 'Cron (alerts.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
            'billing' => [
                'description' => 'Fakturering',
                'help' => 'Schemaläggningsmetod för faktureringsuppgifter. Legacy använder cron om crontab-posten finns och dispatcher-tjänsten om det äldre konfigurationsalternativet service_billing_enabled är true.',
                'options' => [
                    'legacy' => 'Legacy (obegränsad)',
                    'cron' => 'Cron (poll-billing.php och billing-calculate.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
            'discovery' => [
                'description' => 'Upptäckt',
                'help' => 'Schemaläggningsmetod för upptäcktsuppgifter. Legacy använder cron om crontab-posten finns och dispatcher-tjänsten om det äldre konfigurationsalternativet service_discovery_enabled är true.',
                'options' => [
                    'legacy' => 'Legacy (obegränsad)',
                    'cron' => 'Cron (lnms device:discover)',
                    'dispatcher' => 'Dispatcher Service',
                    'worker' => 'Köarbetare (experimentell)',
                ],
            ],
            'ping' => [
                'description' => 'Fast Ping',
                'help' => 'Schemaläggningsmetod för Fast Ping. Legacy använder cron om crontab-posten finns och dispatcher-tjänsten om det äldre konfigurationsalternativet service_ping_enabled är true.',
                'options' => [
                    'legacy' => 'Legacy (obegränsad)',
                    'disabled' => 'Inaktiverad (pingar endast under polling)',
                    'cron' => 'Cron (ping.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
            'poller' => [
                'description' => 'Poller',
                'help' => 'Schemaläggningsmetod för polleruppgifter. Legacy använder cron om crontab-posten finns och dispatcher-tjänsten om det äldre konfigurationsalternativet service_poller_enabled är true.',
                'options' => [
                    'legacy' => 'Legacy (obegränsad)',
                    'cron' => 'Cron (poller.php)',
                    'dispatcher' => 'Dispatcher Service',
                    'worker' => 'Köarbetare (experimentell)',
                ],
            ],
            'services' => [
                'description' => 'Tjänster',
                'help' => 'Schemaläggningsmetod för tjänsteuppgifter. Legacy använder cron om crontab-posten finns och dispatcher-tjänsten om det äldre konfigurationsalternativet service_services_enabled är true.',
                'options' => [
                    'legacy' => 'Legacy (obegränsad)',
                    'cron' => 'Cron (check-services.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
        ],
        'sensors' => [
            'guess_limits' => [
                'description' => 'Gissa sensorgränser',
                'help' => 'Om aktiverad gissas sensorgränserna utifrån sensortyp och värde. Detta är inte alltid exakt och kan ge felaktiga gränser.',
            ],
        ],
        'service_master_timeout' => [
            'description' => 'Tidsgräns för huvud-dispatcher',
            'help' => 'Tiden innan huvudlåset löper ut. Om huvudnoden slutar fungera tar en annan nod över efter den här tiden. Om utskick av arbete tar längre tid än tidsgränsen får du flera huvudnoder.',
        ],
        'service_ping_frequency' => [
            'description' => 'Pingfrekvens',
            'help' => 'Hur ofta Fast Ping ska köras på alla enheter.',
        ],
        'service_poller_workers' => [
            'description' => 'Pollerarbetare',
            'help' => 'Antal pollerarbetare som ska startas. Angivet värde blir standard för alla noder.',
        ],
        'service_poller_frequency' => [
            'description' => 'Pollerfrekvens (varning!)',
            'help' => 'Hur ofta enheter ska pollas. Angivet värde blir standard för alla noder. Varning! Detta bör normalt lämnas tomt/null för att matcha RRD-stegintervallet, annars kan grafer sluta fungera. Se dokumentationen för mer information.',
        ],
        'service_poller_down_retry' => [
            'description' => 'Återförsök vid nere-enhet',
            'help' => 'Väntetid före nytt försök när en enhet är nere vid ett pollingsförsök. Angivet värde blir standard för alla noder.',
        ],
        'service_discovery_workers' => [
            'description' => 'Upptäcktsarbetare',
            'help' => 'Antal upptäcktsarbetare som ska köras. Ett för högt värde kan orsaka överbelastning. Angivet värde blir standard för alla noder.',
        ],
        'service_discovery_frequency' => [
            'description' => 'Upptäcktsfrekvens',
            'help' => 'Hur ofta enhetsupptäckt ska köras. Angivet värde blir standard för alla noder. Standard är 4 gånger per dygn.',
        ],
        'service_services_workers' => [
            'description' => 'Tjänstearbetare',
            'help' => 'Antal tjänstearbetare. Angivet värde blir standard för alla noder.',
        ],
        'service_services_frequency' => [
            'description' => 'Tjänstefrekvens',
            'help' => 'Hur ofta tjänster ska köras. Detta måste matcha pollerfrekvensen. Angivet värde blir standard för alla noder.',
        ],
        'service_billing_frequency' => [
            'description' => 'Faktureringsfrekvens',
            'help' => 'Hur ofta faktureringsdata ska samlas in. Angivet värde blir standard för alla noder.',
        ],
        'service_billing_calculate_frequency' => [
            'description' => 'Beräkningsfrekvens för fakturering',
            'help' => 'Hur ofta fakturaanvändning ska beräknas. Angivet värde blir standard för alla noder.',
        ],
        'service_alerting_frequency' => [
            'description' => 'Larmfrekvens',
            'help' => 'Hur ofta larmregler ska kontrolleras. Data uppdateras endast med pollerfrekvensen. Angivet värde blir standard för alla noder.',
        ],
        'service_update_enabled' => [
            'description' => 'Dagligt underhåll aktiverat',
            'help' => 'Kör underhållsskriptet daily.sh och starta om dispatcher-tjänsten efteråt. Angivet värde blir standard för alla noder.',
        ],
        'service_update_frequency' => [
            'description' => 'Underhållsfrekvens',
            'help' => 'Hur ofta dagligt underhåll ska köras. Standard är 1 dag. Ändra inte detta. Angivet värde blir standard för alla noder.',
        ],
        'service_loglevel' => [
            'description' => 'Loggnivå',
            'help' => 'Loggnivå för dispatcher-tjänsten. Angivet värde blir standard för alla noder.',
        ],
        'service_watchdog_enabled' => [
            'description' => 'Watchdog aktiverad',
            'help' => 'Watchdog övervakar loggfilen och startar om tjänsten om loggfilen inte uppdateras. Angivet värde blir standard för alla noder.',
        ],
        'service_watchdog_log' => [
            'description' => 'Loggfil att övervaka',
            'help' => 'Standard är loggfilen för LibreNMS. Angivet värde blir standard för alla noder.',
        ],
        'service_health_file' => [
            'description' => 'Hälsofil för tjänst',
            'help' => 'Sökväg till hälsofil för att säkerställa att dispatcher-tjänsten körs',
        ],
        'shorthost_target_length' => [
            'description' => 'Maxlängd för förkortat värdnamn',
            'help' => 'Kortar ner värdnamnet till denna maxlängd, men behåller fullständiga subdomändelar',
        ],
        'show_locations' => [
            'description' => 'Visa platser i navigering',
            'help' => 'Visa platser i navigeringsfältet',
        ],
        'show_locations_dropdown' => [
            'description' => 'Visa platser i rullgardinsmeny',
            'help' => 'Visa platser i rullgardinsmenyn',
        ],
        'show_services' => [
            'description' => 'Visa tjänster i navigering',
            'help' => 'Visa tjänster i navigeringsfältet',
        ],
        'site_style' => [
            'description' => 'Standardtema',
            'options' => [
                'device' => 'Enhet',
                'blue' => 'Blått',
                'dark' => 'Mörkt',
                'light' => 'Ljust',
                'mono' => 'Mono',
            ],
        ],
        'snmp' => [
            'backend' => [
                'description' => 'Pollingsbackend för SNMP',
                'help' => 'Net-SNMP kör externa snmp*-kommandon. Php-Snmp använder modulen php-snmp från och med PHP 8.6 för högre prestanda.',
            ],
            'transports' => [
                'description' => 'Transport (prioritet)',
                'help' => 'Välj aktiverade transporter och ordna dem i den följd de ska provas.',
            ],
            'default_credentials' => [
                'description' => 'Standarduppgifter (prioritet)',
                'help' => 'Välj förvalda SNMP-inloggningsuppgifter och ordna dem i den följd de ska provas vid enhetsupptäckt och tillägg.',
            ],
            'max_oid' => [
                'description' => 'Max antal OID:er',
                'help' => 'Maximalt antal OID:er per fråga. Kan åsidosättas på OS- och enhetsnivå.',
            ],
            'max_repeaters' => [
                'description' => 'Max Repeaters',
                'help' => 'Ange antal repeaters att använda vid SNMP-bulkförfrågningar',
            ],
            'oids' => [
                'no_bulk' => [
                    'description' => 'Inaktivera SNMP-bulk för OID:er',
                    'help' => 'Inaktivera SNMP-bulk för vissa OID:er. Normalt ska detta ställas in på ett OS i stället. Formatet är MIB::OID.',
                ],
                'unordered' => [
                    'description' => 'Tillåt SNMP-svar i fel ordning för OID:er',
                    'help' => 'Ignorera oordnade OID:er i SNMP-svar för vissa OID:er. Oordnade OID:er kan orsaka en OID-loop under en snmpwalk. Normalt ska detta ställas in på ett OS i stället. Formatet är MIB::OID.',
                ],
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Ange vilken TCP-/UDP-port som ska användas för SNMP',
            ],
            'timeout' => [
                'description' => 'Tidsgräns',
                'help' => 'SNMP-tidsgräns i sekunder',
            ],
            'retries' => [
                'description' => 'Återförsök',
                'help' => 'Hur många gånger frågan ska försökas igen',
            ],
        ],
        'snmptraps' => [
            'eventlog' => [
                'description' => 'Skapa händelselogg för SNMP-traps',
                'help' => 'Oberoende av vilken åtgärd som är kopplad till SNMP-trapen',
            ],
            'eventlog_detailed' => [
                'description' => 'Aktivera detaljerade loggar',
                'help' => 'Lägg till alla OID:er som togs emot med SNMP-trapen i händelseloggen',
            ],
        ],
        'ssl_certificates' => [
            'auto_discover' => [
                'description' => 'Upptäck SSL-certifikat automatiskt',
                'help' => 'Upptäck SSL-certifikat automatiskt',
            ],
            'skip_hosts' => [
                'description' => 'Hoppa över värdar',
                'help' => 'Hoppa över värdar vid upptäckt av SSL-certifikat',
            ],
            'days_until_expiry_warning' => [
                'description' => 'Varning (dagar)',
                'help' => 'Antal dagar före certifikatets utgångsdatum för att utlösa en varning',
            ],
            'days_until_expiry_danger' => [
                'description' => 'Kritisk (dagar)',
                'help' => 'Antal dagar före certifikatets utgångsdatum för att utlösa ett kritiskt larm',
            ],
        ],
        'sso' => [
            'create_users' => [
                'description' => 'Skapa användare',
                'help' => 'Skapa nya användare vid inloggning.',
            ],
            'descr_attr' => [
                'description' => 'Attribut för användarbeskrivning',
                'help' => 'Attributet som innehåller en beskrivning av användaren.',
            ],
            'email_attr' => [
                'description' => 'E-postattribut',
                'help' => 'Attributet som innehåller användarens e-postadress.',
            ],
            'group_attr' => [
                'description' => 'Gruppattribut',
                'help' => 'Attributet som innehåller gruppinformation när mappning används.',
            ],
            'group_delimiter' => [
                'description' => 'Gruppavgränsare',
                'help' => 'Avgränsaren som används för gruppinformation när mappningsstrategin för grupper används.',
            ],
            'group_filter' => [
                'description' => 'Regex för gruppfilter',
                'help' => 'Används för att filtrera gruppinformation när mappningsstrategin för grupper används.',
            ],
            'group_level_map' => [
                'description' => 'Gruppnivåmappning',
                'help' => 'Mappning från grupp till roll.',
            ],
            'group_strategy' => [
                'description' => 'Gruppstrategi',
                'help' => 'Metoden för gruppmappning.',
            ],
            'level_attr' => [
                'description' => 'Nivåattribut',
                'help' => 'Attributet som används när attributstrategin för grupper används.',
            ],
            'mode' => [
                'description' => 'Läge',
                'help' => 'Använd miljövariabler eller HTTP-huvuden.',
            ],
            'realname_attr' => [
                'description' => 'Attribut för fullständigt namn',
                'help' => 'Attributet som innehåller användarens riktiga namn.',
            ],
            'static_level' => [
                'description' => 'Statisk nivå',
                'help' => 'Om statiskt läge används, det rollnivåvärde som gäller för alla med åtkomst.',
            ],
            'trusted_proxies' => [
                'description' => 'Betrodda proxyservrar',
                'help' => 'En lista över betrodda proxyservrar.',
            ],
            'update_users' => [
                'description' => 'Uppdatera användare',
                'help' => 'Uppdatera användare vid inloggning.',
            ],
            'user_attr' => [
                'description' => 'Användarattribut',
                'help' => 'Attributet som innehåller användarnamnet.',
            ],
        ],
        'storage_perc_warn' => [
            'description' => 'Standardvarningsgräns för lagringsprocent',
            'help' => 'Standardprocentandel lagringsanvändning innan en varning utlöses. 0 inaktiverar varningen.',
        ],
        'syslog_filter' => [
            'description' => 'Filtrera syslog-meddelanden som innehåller',
        ],
        'syslog_purge' => [
            'description' => 'Syslog-poster äldre än',
            'help' => 'Rensning utförs av daily.sh',
        ],
        'title_image' => [
            'description' => 'Titelbild',
            'help' => 'Åsidosätter standardtitelbilden. En SVG-fil från samma server bäddas in och kan använda currentColor för att matcha det aktuella temat.',
        ],
        'twofactor' => [
            'description' => 'Tvåfaktorsautentisering',
            'help' => 'Tillåt användare att aktivera och använda tidsbaserade (TOTP) eller räknarbaserade (HOTP) engångslösenord (OTP)',
        ],
        'twofactor_lock' => [
            'description' => 'Spärrtid för tvåfaktorsautentisering (sekunder)',
            'help' => 'Spärrtid i sekunder efter 3 misslyckade tvåfaktorsförsök i rad. Användaren uppmanas att vänta så här länge. Ange 0 för permanent kontolåsning med ett meddelande om att kontakta administratören.',
        ],
        'unimus' => [
            'api_version' => [
                'description' => 'API-version för Unimus',
            ],
            'enabled' => [
                'description' => 'Aktivera stöd för Unimus',
                'help' => 'Visa säkerhetskopior av enhetskonfiguration från Unimus på enhetens Konfig-flik',
            ],
            'token' => [
                'description' => 'API-token för Unimus',
                'help' => 'API-token skapad i Unimus (grundläggande/skrivskyddad åtkomst räcker)',
            ],
            'url' => [
                'description' => 'URL till Unimus',
                'help' => 'Bas-URL för din Unimus-server, till exempel: http://unimus.example.com:8085',
            ],
        ],
        'unix-agent' => [
            'connection-timeout' => [
                'description' => 'Anslutningstidsgräns för Unix-agent',
            ],
            'port' => [
                'description' => 'Standardport för Unix-agent',
                'help' => 'Standardport för Unix-agenten (check_mk)',
            ],
            'read-timeout' => [
                'description' => 'Lästidsgräns för Unix-agent',
            ],
        ],
        'update' => [
            'description' => 'Aktivera uppdateringar i ./daily.sh',
        ],
        'update_channel' => [
            'description' => 'Uppdateringskanal',
            'options' => [
                'master' => 'Daglig',
                'release' => 'Månatlig',
            ],
        ],
        'update_on_days' => [
            'description' => 'Kör endast uppdateringar dessa dagar',
            'help' => 'Om angiven kör daily.sh koduppdateringar endast när dagens veckodag matchar något av dessa engelska värden: monday–sunday eller mon–sun. Lämna tomt för att tillåta uppdateringar varje dag.',
        ],
        'uptime_warning' => [
            'description' => 'Visa enhet som varning om drifttid understiger (sekunder)',
            'help' => 'Visar en enhet som varning om drifttiden är lägre än detta värde. Status på anpassade kartor använder också den här inställningen. 0 inaktiverar varningen. Standard är 24h.',
        ],
        'web_mouseover' => [
            'description' => 'Aktivera hovringsgrafer',
            'help' => 'Aktiverar förhandsgranskningsgrafer vid muspekning i webbgränssnittet',
        ],
        'webui' => [
            'scheduled_maintenance_default_behavior' => [
                'description' => 'Standardbeteende',
                'help' => 'Standardalternativet för fältet Beteende vid hantering av schemalagt underhåll.',
            ],
            'alert_map_compact' => [
                'description' => 'Kompakt vy för larmkarta',
                'help' => 'Vy för larmkarta med små indikatorer',
            ],
            'alert_map_sort_status' => [
                'description' => 'Sortera efter status',
                'help' => 'Sortera larm efter status',
            ],
            'alert_map_use_device_groups' => [
                'description' => 'Använd filter för enhetsgrupper',
                'help' => 'Aktivera användning av filter för enhetsgrupper',
            ],
            'alert_map_box_size' => [
                'description' => 'Bredd på larmruta',
                'help' => 'Rutbredd i pixlar för rutorna i fullständig vy',
            ],
            'availability_map_box_size' => [
                'description' => 'Bredd på tillgänglighetsruta',
                'help' => 'Rutbredd i pixlar för rutorna i fullständig vy',
            ],
            'availability_map_compact' => [
                'description' => 'Kompakt vy för tillgänglighetskarta',
                'help' => 'Vy för tillgänglighetskarta med små indikatorer',
            ],
            'availability_map_sort_status' => [
                'description' => 'Sortera efter status',
                'help' => 'Sortera enheter och tjänster efter status',
            ],
            'availability_map_use_device_groups' => [
                'description' => 'Använd filter för enhetsgrupper',
                'help' => 'Aktivera användning av filter för enhetsgrupper',
            ],
            'custom_css' => [
                'description' => 'Anpassad CSS',
                'help' => 'Lägg till anpassad CSS i webbgränssnittet',
            ],
            'default_dashboard_id' => [
                'description' => 'Standardinstrumentpanel',
                'help' => 'Globalt standardvärde för dashboard_id för alla användare som inte har valt en egen standardinstrumentpanel',
            ],
            'dynamic_graphs' => [
                'description' => 'Aktivera dynamiska grafer',
                'help' => 'Aktivera dynamiska grafer. Dynamiska grafer stöder zoomning och panorering.',
            ],
            'global_search_result_limit' => [
                'description' => 'Ange maxgräns för sökresultat',
                'help' => 'Gräns för globala sökresultat',
            ],
            'global_search' => [
                'arp' => [
                    'description' => 'Global sökning i ARP',
                    'help' => 'Sök i enheternas ARP-cacher för att hitta var enheter är anslutna',
                ],
                'fdb' => [
                    'description' => 'Global sökning i FDB-poster',
                    'help' => 'Sök i enheternas vidarebefordringstabeller (FDB) för att hitta var enheter är anslutna',
                ],
                'eventlogs' => [
                    'description' => 'Global sökning i händelseloggar',
                    'help' => 'Hitta matchande händelseloggar i de globala sökresultaten',
                ],
                'health' => [
                    'description' => 'Global sökning i hälsosensorer',
                    'help' => 'Hitta matchande hälsosensorer i de globala sökresultaten',
                ],
                'ports' => [
                    'description' => 'Global sökning i portar',
                    'help' => 'Hitta matchande portar i de globala sökresultaten',
                ],
                'routing' => [
                    'description' => 'Global sökning i routningspeers',
                    'help' => 'Hitta matchande routningspeers i de globala sökresultaten',
                ],
            ],
            'graph_type' => [
                'description' => 'Ange graftyp',
                'help' => 'Ange standardgraftyp',
                'options' => [
                    'png' => 'PNG',
                    'svg' => 'SVG',
                ],
            ],
            'min_graph_height' => [
                'description' => 'Ange minsta grafhöjd',
                'help' => 'Minsta grafhöjd (standard: 300)',
            ],
        ],
        'device_display_default' => [
            'description' => 'Standardmall för enheters visningsnamn',
            'help' => 'Anger standardvisningsnamn för alla enheter. Du kan åsidosätta detta per enhet. Värdnamn/IP visar det värdnamn eller den IP-adress enheten lades till med. sysName visar sysName från SNMP. Värdnamn eller sysName visar värdnamnet, eller sysName om värdnamnet är en IP-adress.',
            'options' => [
                'hostname' => 'Värdnamn / IP',
                'sysName_fallback' => 'Värdnamn, reserv till sysName för IP-adresser',
                'sysName' => 'sysName',
                'ip' => 'IP (från värdnamnets IP eller upplöst)',
            ],
        ],
        'device_location_map_open' => [
            'description' => 'Platskarta öppen',
            'help' => 'Platskartan visas som standard',
        ],
        'device_location_map_show_devices' => [
            'description' => 'Visa enheter på platskartan',
            'help' => 'Visa alla enheter på platskartan när den är synlig',
        ],
        'device_location_map_show_device_dependencies' => [
            'description' => 'Visa enhetsberoenden på platskartan',
            'help' => 'Visa länkar mellan enheter på platskartan baserat på överordnade beroenden',
        ],
        'device_stats_avg_factor' => [
            'description' => 'Medelvärdesfaktor',
            'help' => 'Ett glidande medelvärde beräknas med en exponentiellt vägd funktion för glidande medelvärde. Den här faktorn styr hur mycket det aktuella värdet påverkar medelvärdet. Värden närmare 1 gör att medelvärdet ändras snabbare.',
        ],
        'smokeping' => [
            'integration' => [
                'description' => 'Aktivera',
                'help' => 'Aktivera SmokePing-integration',
            ],
            'dir' => [
                'description' => 'Sökväg till RRD-filer',
                'help' => 'Fullständig sökväg till RRD-filer för SmokePing',
            ],
            'pings' => [
                'description' => 'Pingar',
                'help' => 'Antal pingar konfigurerade i SmokePing',
            ],
            'url' => [
                'description' => 'URL till SmokePing',
                'help' => 'Fullständig URL till webbgränssnittet för SmokePing',
            ],
        ],
    ],
    'twofactor' => [
        'description' => 'Aktivera tvåfaktorsautentisering',
        'help' => 'Aktiverar den inbyggda tvåfaktorsautentiseringen. Du måste konfigurera varje konto för att aktivera den.',
    ],
    'units' => [
        'days' => 'dagar',
        'ms' => 'ms',
        'seconds' => 'sekunder',
        'percent' => '%',
    ],
    'validate' => [
        'boolean' => ':value är inte ett giltigt booleskt värde',
        'color' => ':value är inte en giltig hex-färgkod',
        'email' => ':value är inte en giltig e-postadress',
        'float' => ':value är inte ett flyttal',
        'integer' => ':value är inte ett heltal',
        'password' => 'Lösenordet är felaktigt',
        'select' => ':value är inte ett tillåtet värde',
        'text' => ':value är inte tillåtet',
        'array' => 'Ogiltigt format',
        'directory' => ':value är inte en giltig katalog',
    ],
];
