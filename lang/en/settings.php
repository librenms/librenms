<?php

declare(strict_types=1);

return [
    'title' => 'Settings',
    'readonly' => 'Set in config.php. Remove it from config.php to enable this field.',
    'groups' => [
        'alerting' => 'Alerting',
        'api' => 'API',
        'apps' => 'Applications',
        'auth' => 'Authentication',
        'authorization' => 'Authorization',
        'external' => 'External',
        'global' => 'Global',
        'os' => 'OS',
        'discovery' => 'Discovery',
        'graphing' => 'Graphing',
        'poller' => 'Poller',
        'system' => 'System',
        'webui' => 'Web UI',
    ],
    'sections' => [
        'alerting' => [
            'general' => ['name' => 'General Alert Settings'],
            'email' => ['name' => 'Email Options'],
            'rules' => ['name' => 'Alert Rule Default Settings'],
            'scheduled-maintenance' => ['name' => 'Scheduled Maintenance'],
        ],
        'api' => [
            'cors' => ['name' => 'CORS'],
            'v1' => ['name' => 'API v1 (Beta)'],
        ],
        'apps' => [
            'powerdns-recursor' => ['name' => 'PowerDNS Recursor'],
            'oslv_monitor' => ['name' => 'OSLV Monitor'],
            'sneck' => ['name' => 'Sneck'],
            'ssl-certificates' => ['name' => 'SSL Certificates'],
        ],
        'auth' => [
            'general' => ['name' => 'General Authentication Settings'],
            'ad' => ['name' => 'Active Directory Settings'],
            'ldap' => ['name' => 'LDAP Settings'],
            'radius' => ['name' => 'Radius Settings'],
            'socialite' => ['name' => 'Socialite Settings'],
            'http' => ['name' => 'HTTP Auth Settings'],
            'sso' => ['name' => 'Single Sign-on'],
        ],
        'authorization' => [
            'device-group' => ['name' => 'Device Group Settings'],
        ],
        'discovery' => [
            'general' => ['name' => 'General Discovery Settings'],
            'route' => ['name' => 'Routes Discovery Module'],
            'discovery_modules' => ['name' => 'Discovery Modules'],
            'autodiscovery' => ['name' => 'Network Discovery'],
            'ports' => ['name' => 'Ports Module'],
            'storage' => ['name' => 'Storage Module'],
            'processor' => ['name' => 'Processor Module'],
            'ipmi' => ['name' => 'IPMI Module'],
            'sensors' => ['name' => 'Sensors Module'],
            'virtualization' => ['name' => 'Virtualization Module'],
        ],
        'external' => [
            'location' => ['name' => 'Location Settings'],
            'graylog' => ['name' => 'Graylog Integration'],
            'oxidized' => ['name' => 'Oxidized Integration'],
            'mac_oui' => ['name' => 'Mac OUI Lookup Integration'],
            'peeringdb' => ['name' => 'PeeringDB Integration'],
            'nfsen' => ['name' => 'NfSen Integration'],
            'nvd' => ['name' => 'NVD CVE Matching Integration'],
            'unix-agent' => ['name' => 'Unix-Agent Integration'],
            'smokeping' => ['name' => 'SmokePing Integration'],
            'snmptrapd' => ['name' => 'SNMP Traps Integration'],
            'rancid' => ['name' => 'RANCID Integration'],
            'unimus' => ['name' => 'Unimus Integration'],
        ],
        'poller' => [
            'availability' => ['name' => 'Device Availability'],
            'distributed' => ['name' => 'Distributed Poller'],
            'graphite' => ['name' => 'Datastore: Graphite'],
            'influxdb' => ['name' => 'Datastore: InfluxDB'],
            'influxdbv2' => ['name' => 'Datastore: InfluxDBv2'],
            'kafka' => ['name' => 'Datastore: Kafka'],
            'mtu' => ['name' => 'MTU Check'],
            'opentsdb' => ['name' => 'Datastore: OpenTSDB'],
            'ping' => ['name' => 'Ping'],
            'prometheus' => ['name' => 'Datastore: Prometheus'],
            'rrdtool' => ['name' => 'Datastore: RRDTool'],
            'snmp' => ['name' => 'SNMP'],
            'dispatcherservice' => ['name' => 'Dispatcher Service'],
            'poller_modules' => ['name' => 'Poller Modules'],
            'ports' => ['name' => 'Ports Poller Module'],
        ],
        'system' => [
            'billing' => ['name' => 'Billing'],
            'cleanup' => ['name' => 'Cleanup'],
            'proxy' => ['name' => 'Proxy'],
            'updates' => ['name' => 'Updates'],
            'scheduledtasks' => ['name' => 'Scheduled Tasks'],
            'server' => ['name' => 'Server'],
            'reporting' => ['name' => 'Reporting'],
        ],
        'webui' => [
            'availability-map' => ['name' => 'Availability Map Settings'],
            'custom-map' => ['name' => 'Custom Map Settings'],
            'graph' => ['name' => 'Graph Settings'],
            'dashboard' => ['name' => 'Dashboard Settings'],
            'port-descr' => ['name' => 'Interface Description Parsing'],
            'search' => ['name' => 'Search Settings'],
            'style' => ['name' => 'Style'],
            'device' => ['name' => 'Device Settings'],
            'worldmap' => ['name' => 'World Map Settings'],
            'general' => ['name' => 'General Web UI Settings'],
            'front-page' => ['name' => 'Front Page Settings'],
            'menu' => ['name' => 'Menu Settings'],
            'scheduled-maintenance' => ['name' => 'Scheduled Maintenance'],
            'alert-map' => ['name' => 'Alert Map Settings'],
        ],
    ],
    'settings' => [
        'active_directory' => [
            'users_purge' => [
                'description' => 'Keep inactive users for',
                'help' => 'A user is deleted after this many days without a login. Set 0 to never delete users. A deleted user is recreated when that user logs in again.',
            ],
        ],
        'addhost_alwayscheckip' => [
            'description' => 'Check for duplicate IP when adding devices',
            'help' => 'If you add a host by IP address, the IP is checked to make sure that it is not already present. If the IP is present, the host is not added. If you add a host by hostname, this check is not made. If this setting is enabled, hostnames are resolved and the check is made. This helps to prevent accidental duplicate hosts.',
        ],
        'alert_rule' => [
            'acknowledged_alerts' => [
                'description' => 'Acknowledged Alerts',
                'help' => 'Send alerts when a user acknowledges an alert',
            ],
            'severity' => [
                'description' => 'Severity',
                'help' => 'Severity for an Alert',
            ],
            'default_operation_steps_to' => [
                'description' => 'Default operation: Steps to',
                'help' => 'Default escalation end step for created operation rows (-1 means no limit)',
            ],
            'default_operation_start_in' => [
                'description' => 'Default operation: Start in',
                'help' => 'Default delay before an operation notification is sent',
            ],
            'default_operation_step_duration' => [
                'description' => 'Default operation: Step duration',
                'help' => 'Default operation step duration (minutes)',
            ],
            'default_operation_notifications_suppressed' => [
                'description' => 'Default operation: Suppress notifications',
                'help' => 'Suppress notifications by default for created operation rows',
            ],
            'default_max_entities' => [
                'description' => 'Default max entities',
                'help' => 'Default max entities for created alert rules',
            ],
            'invert_rule_match' => [
                'description' => 'Invert Rule Match',
                'help' => 'Alert only if the rule does not match',
            ],
            'recovery_alerts' => [
                'description' => 'Recovery Alerts',
                'help' => 'Notify when an alert recovers',
            ],
            'acknowledgement_alerts' => [
                'description' => 'Acknowledgement Alerts',
                'help' => 'Notify when a user acknowledges an alert',
            ],
            'invert_map' => [
                'description' => 'All devices except in list',
                'help' => 'Alert only for devices that are not in the list',
            ],
        ],
        'alert' => [
            'ack_until_clear' => [
                'description' => 'Default acknowledge until alert clears option',
                'help' => 'Default acknowledge until alert clears',
            ],
            'admins' => [
                'description' => 'Issue alerts to admins (deprecated)',
                'help' => 'Does not affect Mail alert transports. Use a Mail alert transport with Contact Type "Role" set to Admin instead.',
            ],
            'default_copy' => [
                'description' => 'Copy all email alerts to default contact (deprecated)',
                'help' => 'Does not affect Mail alert transports. Use a Mail alert transport with Contact Type "Specified Email" instead.',
            ],
            'default_if_none' => [
                'description' => 'cannot set in webui? (deprecated)',
                'help' => 'Does not affect Mail alert transports. Use a Mail alert transport with Contact Type "Specified Email" instead.',
            ],
            'default_mail' => [
                'description' => 'Default contact (deprecated)',
                'help' => 'Does not affect Mail alert transports. Use a Mail alert transport with Contact Type "Specified Email" instead.',
            ],
            'default_only' => [
                'description' => 'Send alerts to default contact only (deprecated)',
                'help' => 'Does not affect Mail alert transports. When enabled, the other contact settings are ignored. Use a Mail alert transport with Contact Type "Specified Email" instead.',
            ],
            'disable' => [
                'description' => 'Disable alerting',
                'help' => 'Do not generate any alerts',
            ],
            'acknowledged' => [
                'description' => 'Send acknowledged alerts',
                'help' => 'Notify when a user acknowledges an alert',
            ],
            'fixed-contacts' => [
                'description' => 'Disable contact changes for active alerts',
                'help' => 'If enabled, changes to sysContact or user emails do not apply while an alert is active. Does not affect Mail alert transports, they always use the current contacts.',
            ],
            'globals' => [
                'description' => 'Issue alerts to read only users (deprecated)',
                'help' => 'Does not affect Mail alert transports. Also includes admins. Use Mail alert transports with Contact Type "Role" set to Global Read and Admin instead.',
            ],
            'scheduled_maintenance_default_behavior' => [
                'description' => 'Default behavior for scheduled maintenance',
                'help' => 'Default behavior for scheduled maintenance',
                'options' => [
                    '1' => 'Skip alerts',
                    '2' => 'Mute alerts',
                    '3' => 'Run alerts',
                ],
            ],
            'syscontact' => [
                'description' => 'Issue alerts to sysContact (deprecated)',
                'help' => 'Does not affect Mail alert transports. Use a Mail alert transport with Contact Type "Device sysContact" instead.',
            ],
            'transports' => [
                'mail' => [
                    'description' => 'Enable email alerting (deprecated)',
                    'help' => 'Does not affect Mail alert transports. Sends an extra email to the deprecated contacts in General Alert Settings. Use Mail alert transports and choose the recipients with Contact Type instead.',
                ],
            ],
            'tolerance_window' => [
                'description' => 'Tolerance window for cron',
                'help' => 'Tolerance window in seconds',
            ],
            'users' => [
                'description' => 'Issue alerts to normal users (deprecated)',
                'help' => 'Does not affect Mail alert transports. Sends to users with access to the device, port or bill. Use a Mail alert transport with Contact Type "Owner(s)" instead.',
            ],
        ],
        'alert_log_purge' => [
            'description' => 'Alert log entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'discovery_on_reboot' => [
            'description' => 'Discovery on Reboot',
            'help' => 'Do a Discovery on a rebooted Device',
        ],
        'allow_duplicate_sysName' => [
            'description' => 'Allow Duplicate sysName',
            'help' => 'By default, a device with a duplicate sysName is not added. This prevents multiple entries for one device with multiple interfaces.',
        ],
        'allow_unauth_graphs' => [
            'description' => 'Allow unauthenticated graph access',
            'help' => 'Allow anyone to access graphs without a login',
        ],
        'allow_unauth_graphs_cidr' => [
            'description' => 'Allow the given networks graph access',
            'help' => 'Allow the given networks unauthenticated graph access (does not apply when unauthenticated graphs is enabled)',
        ],
        'api' => [
            'cors' => [
                'allowheaders' => [
                    'description' => 'Allow Headers',
                    'help' => 'Sets the Access-Control-Allow-Headers response header',
                ],
                'allowcredentials' => [
                    'description' => 'Allow Credentials',
                    'help' => 'Sets the Access-Control-Allow-Credentials header',
                ],
                'allowmethods' => [
                    'description' => 'Allowed Methods',
                    'help' => 'Matches the request method.',
                ],
                'enabled' => [
                    'description' => 'Enable CORS support for the API',
                    'help' => 'Allows you to load api resources from a web client',
                ],
                'exposeheaders' => [
                    'description' => 'Expose Headers',
                    'help' => 'Sets the Access-Control-Expose-Headers response header',
                ],
                'maxage' => [
                    'description' => 'Max Age',
                    'help' => 'Sets the Access-Control-Max-Age response header',
                ],
                'origin' => [
                    'description' => 'Allow Request Origins',
                    'help' => 'Matches the request origin. Wildcards can be used, eg. *.mydomain.com',
                ],
            ],
            'v1' => [
                'enabled' => [
                    'description' => 'Enable the v1 API (Beta)',
                    'help' => 'Opt in to the new v1 REST API. When disabled, all /api/v1 endpoints return 404 and the web UI hides v1 token management.',
                ],
            ],
        ],
        'apps' => [
            'powerdns-recursor' => [
                'api-key' => [
                    'description' => 'API key for PowerDNS Recursor',
                    'help' => 'API key for the PowerDNS Recursor app when connecting directly',
                ],
                'https' => [
                    'description' => 'PowerDNS Recursor use HTTPS?',
                    'help' => 'Use HTTPS instead of HTTP for the PowerDNS Recursor app when connecting directly',
                ],
                'port' => [
                    'description' => 'PowerDNS Recursor port',
                    'help' => 'TCP port to use for the PowerDNS Recursor app when connecting directly',
                ],
            ],
            'oslv_monitor' => [
                'seen_age' => [
                    'description' => 'Seen age threshold',
                    'help' => 'Age in seconds before items are treated as stale',
                ],
                'linux_pg_memory_stats' => [
                    'description' => 'Linux page memory stats',
                    'help' => 'Enable Linux page memory statistics collection',
                ],
                'misc_linux_memory_stats' => [
                    'description' => 'Misc Linux memory stats',
                    'help' => 'Enable miscellaneous Linux memory statistics collection',
                ],
                'zswap_size' => [
                    'description' => 'ZSwap size stats',
                    'help' => 'Enable ZSwap size statistics collection',
                ],
                'zswap_activity' => [
                    'description' => 'ZSwap activity stats',
                    'help' => 'Enable ZSwap activity statistics collection',
                ],
                'workingset_stats' => [
                    'description' => 'Working set stats',
                    'help' => 'Enable working set statistics collection',
                ],
                'thp_activity' => [
                    'description' => 'THP activity stats',
                    'help' => 'Enable Transparent Huge Pages activity statistics collection',
                ],
            ],
            'sneck' => [
                'polling_time_diff' => [
                    'description' => 'Polling time difference',
                    'help' => 'Enable polling time difference tracking for Sneck',
                ],
            ],
        ],
        'astext' => [
            'description' => 'Key to hold cache of autonomous systems descriptions',
        ],
        'auth' => [
            'allow_get_login' => [
                'description' => 'Allow get login (Insecure)',
                'help' => 'Allow login with username and password variables in the URL get request. This is useful for display systems where you cannot log in interactively. This is insecure. Logs show the password, and logins have no rate limit. This can open you up to brute force attacks.',
            ],
            'socialite' => [
                'redirect' => [
                    'description' => 'Redirect Login page',
                    'help' => 'The login page redirects immediately to the first defined provider.<br><br>TIP: To prevent this, add ?redirect=0 to the URL.',
                ],
                'register' => [
                    'description' => 'Allow registration via provider',
                ],
                'configs' => [
                    'description' => 'Provider configs',
                ],
                'scopes' => [
                    'description' => 'Scopes to include in the authentication request',
                    'help' => 'See https://laravel.com/docs/10.x/socialite#access-scopes',
                ],
                'default_role' => [
                    'description' => 'Default Role',
                ],
                'claims' => [
                    'description' => 'Claims',
                    'help' => 'Map groups to Roles',
                ],
            ],
        ],
        'auth_ad_base_dn' => [
            'description' => 'Base DN',
            'help' => 'Groups and users must be under this DN. Example: dc=example,dc=com',
        ],
        'auth_ad_check_certificates' => [
            'description' => 'Check certificate',
            'help' => 'Check that certificates are valid. Some servers use self-signed certificates. Disable this setting to allow them.',
        ],
        'auth_ad_debug' => [
            'description' => 'Debug',
            'help' => 'Show detailed error messages. Do not leave this enabled, because it can leak data.',
        ],
        'auth_ad_domain' => [
            'description' => 'Active Directory Domain',
            'help' => 'Active Directory Domain Example: example.com',
        ],
        'auth_ad_global_read' => [
            'description' => 'Global Read',
            'help' => 'Allow global-read access to all users',
        ],
        'auth_ad_group' => [
            'description' => 'Access group DN',
            'help' => 'Distinguished name for a group to give normal level access. Example: cn=groupname,ou=groups,dc=example,dc=com',
        ],
        'auth_ad_group_filter' => [
            'description' => 'Group LDAP filter',
            'help' => 'Active Directory LDAP filter for selecting groups',
        ],
        'auth_ad_groups' => [
            'description' => 'Group access',
            'help' => 'Define groups that have access and level',
        ],
        'auth_ad_require_groupmembership' => [
            'description' => 'Require group membership',
            'help' => 'Only allow users to log in if they are part of a defined group',
        ],
        'auth_ad_timeout' => [
            'description' => 'Connection timeout',
            'help' => 'If one or more servers do not respond, a higher timeout causes slow logins. A timeout that is too low can cause connection failures.',
        ],
        'auth_ad_user_filter' => [
            'description' => 'User LDAP filter',
            'help' => 'Active Directory LDAP filter for selecting users',
        ],
        'auth_ad_url' => [
            'description' => 'Active Directory Server(s)',
            'help' => 'Set server(s), space separated. Prefix with ldaps:// for ssl. Example: ldaps://dc1.example.com ldaps://dc2.example.com',
        ],
        'auth_ldap_attr' => [
            'uid' => [
                'description' => 'Attribute to check username against',
                'help' => 'Attribute used to identify users by username',
            ],
        ],
        'auth_ldap_binddn' => [
            'description' => 'Bind DN (overrides bind username)',
            'help' => 'Full DN of bind user',
        ],
        'auth_ldap_bindpassword' => [
            'description' => 'Bind password',
            'help' => 'Password for bind user',
        ],
        'auth_ldap_binduser' => [
            'description' => 'Bind username',
            'help' => 'Used to query the LDAP server when no user is logged in (alerts, API, etc)',
        ],
        'auth_ad_binddn' => [
            'description' => 'Bind DN (overrides bind username)',
            'help' => 'Full DN of bind user',
        ],
        'auth_ad_bindpassword' => [
            'description' => 'Bind password',
            'help' => 'Password for bind user',
        ],
        'auth_ad_binduser' => [
            'description' => 'Bind username',
            'help' => 'Used to query the AD server when no user is logged in (alerts, API, etc)',
        ],
        'auth_ad_starttls' => [
            'description' => 'Use STARTTLS',
            'help' => 'Use STARTTLS to secure the connection.  Alternative to LDAPS.',
            'options' => [
                'disabled' => 'Disabled',
                'optional' => 'Optional',
                'required' => 'Required',
            ],
        ],
        'auth_ldap_cache_ttl' => [
            'description' => 'LDAP cache expiration',
            'help' => 'Temporarily stores LDAP query results. This improves speed, but the data can be stale.',
        ],
        'auth_ldap_debug' => [
            'description' => 'Show debug',
            'help' => 'Shows debug information. This can expose private data. Do not leave it enabled.',
        ],
        'auth_ldap_cacertfile' => [
            'description' => 'Override system TLS CA Cert',
            'help' => 'Use supplied CA Cert for LDAPS.',
        ],
        'auth_ldap_ignorecert' => [
            'description' => 'Do not require valid Cert',
            'help' => 'Do not require a valid TLS Cert for LDAPS.',
        ],
        'auth_ldap_emailattr' => [
            'description' => 'Mail attribute',
        ],
        'auth_ldap_group' => [
            'description' => 'Access group DN',
            'help' => 'Distinguished name for a group to give normal level access. Example: cn=groupname,ou=groups,dc=example,dc=com',
        ],
        'auth_ldap_groupbase' => [
            'description' => 'Group base DN',
            'help' => 'Distinguished name to search for groups Example: ou=group,dc=example,dc=com',
        ],
        'auth_ldap_groupmemberattr' => [
            'description' => 'Group member attribute',
        ],
        'auth_ldap_groupmembertype' => [
            'description' => 'Find group members by',
            'options' => [
                'username' => 'Username',
                'fulldn' => 'Full DN (using prefix and suffix)',
                'puredn' => 'DN Search (search using uid attribute)',
            ],
        ],
        'auth_ldap_groups' => [
            'description' => 'Group access',
            'help' => 'Define groups that have access and level',
        ],
        'auth_ldap_require_groupmembership' => [
            'description' => 'LDAP Group membership verification',
            'help' => 'Run ldap_compare if the provider supports the Compare action. Skip it if the provider does not.',
        ],
        'auth_ldap_port' => [
            'description' => 'LDAP port',
            'help' => 'Port to connect to servers on. Use 389 for LDAP and 636 for LDAPS.',
        ],
        'auth_ldap_prefix' => [
            'description' => 'User prefix',
            'help' => 'Used to turn a username into a distinguished name',
        ],
        'auth_ldap_server' => [
            'description' => 'LDAP Server(s)',
            'help' => 'Set server(s), space separated. Prefix with ldaps:// for ssl',
        ],
        'auth_ldap_starttls' => [
            'description' => 'Use STARTTLS',
            'help' => 'Use STARTTLS to secure the connection.  Alternative to LDAPS.',
            'options' => [
                'disabled' => 'Disabled',
                'optional' => 'Optional',
                'required' => 'Required',
            ],
        ],
        'auth_ldap_suffix' => [
            'description' => 'User suffix',
            'help' => 'Used to turn a username into a distinguished name',
        ],
        'auth_ldap_timeout' => [
            'description' => 'Connection timeout',
            'help' => 'If one or more servers do not respond, a higher timeout causes slow access. A timeout that is too low can cause connection failures.',
        ],
        'auth_ldap_uid_attribute' => [
            'description' => 'Unique ID attribute',
            'help' => 'LDAP attribute to use to identify users, must be numeric',
        ],
        'auth_ldap_userdn' => [
            'description' => 'Use full user DN',
            'help' => "Uses a user's full DN as the value of the member attribute in a group. The alternative is member: username, built from the prefix and suffix. (for example, member: uid=username,ou=groups,dc=domain,dc=com)",
        ],
        'auth_ldap_userlist_filter' => [
            'description' => 'Custom LDAP User filter',
            'help' => 'Custom LDAP filter to limit the number of responses. Use it if your LDAP directory has thousands of users.',
        ],
        'auth_ldap_wildcard_ou' => [
            'description' => 'Wildcard user OU',
            'help' => 'Search for a user by name in any OU, not only the OU in the user suffix. Use this if your users are in different OUs. The bind username, if set, still uses the user suffix.',
        ],
        'auth_ldap_version' => [
            'description' => 'LDAP version',
            'help' => 'LDAP version to use to talk to the server. Usually this must be 3.',
            'options' => [
                '2' => '2',
                '3' => '3',
            ],
        ],
        'auth_mechanism' => [
            'description' => 'Authorization Method (Caution!)',
            'help' => "Authorization method. Caution: you can lose the ability to log in. To set it back to mysql, set \$config['auth_mechanism'] = 'mysql'; in your config.php",
            'options' => [
                'mysql' => 'MySQL (default)',
                'active_directory' => 'Active Directory',
                'ldap' => 'LDAP',
                'radius' => 'Radius',
                'http-auth' => 'HTTP Authentication',
                'ad-authorization' => 'Externally authenticated AD',
                'ldap-authorization' => 'Externally authenticated LDAP',
                'sso' => 'Single Sign On',
            ],
        ],
        'auth_fallback_local' => [
            'description' => 'Allow local users to log in if the configured authentication does not know them',
            'help' => 'Users created in LibreNMS (auth type mysql) can log in with their LibreNMS password when the configured authentication (LDAP, Active Directory, RADIUS, ...) does not know them or cannot be reached.',
        ],
        'auth_remember' => [
            'description' => 'Remember me duration',
            'help' => 'Number of days to keep a user logged in when the user selects the remember me checkbox.',
        ],
        'authlog_purge' => [
            'description' => 'Auth log entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'availablity' => [
            'threshold_ok' => [
                'description' => 'Availability Ok Threshold',
                'help' => 'Threshold for green color',
            ],
            'threshold_warning' => [
                'description' => 'Availability Warning Threshold',
                'help' => 'Threshold for orange color',
            ],
        ],
        'bad_entity_sensor_regex' => [
            'description' => 'Bad Entity Sensor Regex',
            'help' => 'Regex to match bad entity sensors. These sensors are not displayed in the web interface.',
        ],
        'billing' => [
            '95th_default_agg' => [
                'description' => 'Default 95th Percentile Aggregation',
                'help' => 'Set default option for 95th percentile calculation as aggregate.',
            ],
        ],
        'enable_billing' => [
            'description' => 'Enable Billing',
            'help' => 'Enable the billing module. This lets you monitor port usage.',
        ],
        'peering_descr' => [
            'description' => 'Peering Port Types',
            'help' => 'Ports of the listed description type(s) are shown under the peering ports menu entry. For more information, see the Interface Description Parsing documentation.',
        ],
        'transit_descr' => [
            'description' => 'Transit Port Types',
            'help' => 'Ports of the listed description type(s) are shown under the transit ports menu entry. For more information, see the Interface Description Parsing documentation.',
        ],
        'core_descr' => [
            'description' => 'Core Port Types',
            'help' => 'Ports of the listed description type(s) are shown under the core ports menu entry. For more information, see the Interface Description Parsing documentation.',
        ],
        'custom_descr' => [
            'description' => 'Custom Port Types',
            'help' => 'Ports of the listed description type(s) are shown under the custom ports menu entry. For more information, see the Interface Description Parsing documentation.',
        ],
        'custom_map' => [
            'background_type' => [
                'description' => 'Background Type',
                'help' => 'Default background type for new maps. Requires background data set.',
            ],
            'background_data' => [
                'color' => [
                    'description' => 'Background Color',
                    'help' => 'Initial color for map background',
                ],
                'lat' => [
                    'description' => 'Background Map Latitude',
                    'help' => 'Initial latitude for background geo map',
                ],
                'lng' => [
                    'description' => 'Background Map Longitude',
                    'help' => 'Initial longitude for background geo map',
                ],
                'layer' => [
                    'description' => 'Background Map Layer',
                    'help' => 'Initial map layer for background geo map',
                ],
                'zoom' => [
                    'description' => 'Background Map Zoom',
                    'help' => 'Initial map zoom for background geo map',
                ],
            ],
            'edge_font_align' => [
                'description' => 'Edge Text Alignment',
                'help' => 'Default text alignment for edge labels',
            ],
            'edge_font_color' => [
                'description' => 'Edge Text Color',
                'help' => 'Default font color for edge labels',
            ],
            'edge_font_face' => [
                'description' => 'Edge Font',
                'help' => 'Default font face for edge labels',
            ],
            'edge_font_size' => [
                'description' => 'Edge Text Size',
                'help' => 'Default font size for edge labels',
            ],
            'edge_seperation' => [
                'description' => 'Edge Separation',
                'help' => 'Default edge separation for new maps',
            ],
            'height' => [
                'description' => 'Map Height',
                'help' => 'Default map height for new maps',
            ],
            'node_align' => [
                'description' => 'Node Alignment',
                'help' => 'Default node alignment for new maps',
            ],
            'node_background' => [
                'description' => 'Node Background',
                'help' => 'Default background color for node labels',
            ],
            'node_border' => [
                'description' => 'Node Border',
                'help' => 'Default border color for node labels',
            ],
            'node_font_color' => [
                'description' => 'Node Text Color',
                'help' => 'Default font color for node labels',
            ],
            'node_font_face' => [
                'description' => 'Node Font',
                'help' => 'Default font for node labels',
            ],
            'node_font_size' => [
                'description' => 'Node Text Size',
                'help' => 'Default font size for node labels',
            ],
            'node_size' => [
                'description' => 'Node Size',
                'help' => 'Default size for nodes',
            ],
            'node_type' => [
                'description' => 'Node Display Type',
                'help' => 'Default display type for nodes',
            ],
            'reverse_arrows' => [
                'description' => 'Reverse Edge Arrows',
                'help' => 'Default arrow direction. Towards center (default) or towards ends',
            ],
            'width' => [
                'description' => 'Map Width',
                'help' => 'Default map width for new maps',
            ],
        ],
        'customers_descr' => [
            'description' => 'Customer Port Types',
            'help' => 'Ports of the listed description type(s) are shown under the customers ports menu entry. For more information, see the Interface Description Parsing documentation.',
        ],
        'base_url' => [
            'description' => 'Base URL',
            'help' => 'Set this *only* if you want to *force* a particular hostname/port. It prevents use of the web interface from any other hostname.',
        ],
        'disabled_sensors' => [
            'description' => 'Disabled Sensors',
            'help' => 'Sensors that must not be polled or displayed in the web interface.',
        ],
        'disabled_sensors_regex' => [
            'description' => 'Disabled Sensors Regex',
            'help' => 'Sensors that match this regex are not polled or displayed in the web interface.',
        ],
        'discovery_modules' => [
            'arp-table' => [
                'description' => 'ARP Table',
            ],
            'applications' => [
                'description' => 'Applications',
            ],
            'bgp-peers' => [
                'description' => 'BGP Peers',
            ],
            'cisco-cef' => [
                'description' => 'Cisco CEF',
            ],
            'mac-accounting' => [
                'description' => 'MAC Accounting',
            ],
            'cisco-otv' => [
                'description' => 'Cisco OTV',
            ],
            'cisco-qfp' => [
                'description' => 'Cisco QFP',
            ],
            'slas' => [
                'description' => 'Service Level Agreement Tracking',
            ],
            'cisco-pw' => [
                'description' => 'Cisco PW',
            ],
            'discovery-arp' => [
                'description' => 'Discovery ARP',
            ],
            'discovery-protocols' => [
                'description' => 'Discovery Protocols',
            ],
            'entity-physical' => [
                'description' => 'Entity Physical',
            ],
            'entity-state' => [
                'description' => 'Entity State',
            ],
            'fdb-table' => [
                'description' => 'FDB Table',
            ],
            'hr-device' => [
                'description' => 'HR Device',
            ],
            'packages' => [
                'description' => 'Packages',
                'help' => 'Collects installed software packages from the Unix agent or via SNMP from the HOST-RESOURCES-MIB (hrSWInstalledTable). The Unix agent takes precedence when enabled.',
            ],
            'ipv4-addresses' => [
                'description' => 'IPv4 Addresses',
            ],
            'ipv6-addresses' => [
                'description' => 'IPv6 Addresses',
            ],
            'isis' => [
                'description' => 'ISIS',
            ],
            'junose-atm-vp' => [
                'description' => 'Junose ATM VP',
            ],
            'loadbalancers' => [
                'description' => 'Loadbalancers',
            ],
            'mef' => [
                'description' => 'MEF',
            ],
            'mempools' => [
                'description' => 'Mempools',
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
                'description' => 'Ports',
            ],
            'ports-stack' => [
                'description' => 'Ports Stack',
            ],
            'ports-poe' => [
                'description' => 'PoE',
            ],
            'processors' => [
                'description' => 'Processors',
            ],

            'qos' => [
                'description' => 'QoS',
            ],

            'route' => [
                'description' => 'Route',
            ],

            'sensors' => [
                'description' => 'Sensors',
            ],

            'services' => [
                'description' => 'Services',
            ],
            'storage' => [
                'description' => 'Storage',
            ],

            'stp' => [
                'description' => 'STP',
            ],
            'ucd-diskio' => [
                'description' => 'UCD DiskIO',
            ],
            'vlans' => [
                'description' => 'VLANs',
            ],
            'vminfo' => [
                'description' => 'Hypervisor VM Info',
            ],
            'vrf' => [
                'description' => 'VRF',
            ],
            'wireless' => [
                'description' => 'Wireless',
            ],
            'xdsl' => [
                'description' => 'xDSL',
            ],
            'printer-supplies' => [
                'description' => 'Printer Supplies',
            ],
            'ospfv3' => [
                'description' => 'OSPFv3',
            ],
            'transceivers' => [
                'description' => 'Transceivers',
            ],
            'ipv6-nd' => [
                'description' => 'IPv6 Neighbor Discovery',
            ],
        ],
        'distributed_poller' => [
            'description' => 'Enable Distributed Polling (requires additional setup)',
            'help' => 'Enable distributed polling system wide. This is for load sharing, not for remote polling. To enable it, you must read the documentation: https://docs.librenms.org/Extensions/Distributed-Poller/',
        ],
        'default_poller_group' => [
            'description' => 'Default Poller Group',
            'help' => 'The default poller group for all pollers when config.php sets none',
        ],
        'device_traffic_iftype' => [
            'description' => 'Device Traffic Interface Types',
            'help' => 'Interface types to exclude from device graphs.',
        ],
        'distributed_poller_memcached_host' => [
            'description' => 'Memcached host',
            'help' => 'The hostname or ip for the memcached server. This is required for poller_wrapper.py and daily.sh locking.',
        ],
        'distributed_poller_memcached_port' => [
            'description' => 'Memcached port',
            'help' => 'The port for the memcached server. Default is 11211',
        ],
        'email_auto_tls' => [
            'description' => 'Auto TLS support',
            'help' => 'Tries TLS first, then falls back to an unencrypted connection',
        ],
        'email_smtp_verifypeer' => [
            'description' => 'Verify peer certificate',
            'help' => 'Do not verify the peer certificate for TLS connections to the SMTP server',
        ],
        'email_smtp_allowselfsigned' => [
            'description' => 'Allow self-signed certificate',
            'help' => 'Allow a self-signed certificate for TLS connections to the SMTP server',
        ],
        'email_attach_graphs' => [
            'description' => 'Attach graph images',
            'help' => 'Generates a graph when an alert occurs and embeds it in the email. The Include Graphs option of a Mail alert transport overrides this.',
        ],
        'email_backend' => [
            'description' => 'How to deliver mail',
            'help' => 'The backend for email delivery. It can be mail, sendmail, or SMTP.',
            'options' => [
                'mail' => 'mail',
                'sendmail' => 'sendmail',
                'smtp' => 'SMTP',
            ],
        ],
        'email_from' => [
            'description' => 'From email address',
            'help' => 'Email address used as the from address',
        ],
        'email_html' => [
            'description' => 'Use HTML emails',
            'help' => 'Send HTML emails',
        ],
        'email_smtp_auth' => [
            'description' => 'SMTP authentication',
            'help' => 'Enable this if your SMTP server requires authentication',
        ],
        'email_smtp_host' => [
            'description' => 'SMTP Server',
            'help' => 'IP or DNS name of the SMTP server to deliver mail to',
        ],
        'email_smtp_password' => [
            'description' => 'SMTP Auth password',
        ],
        'email_smtp_port' => [
            'description' => 'SMTP port setting',
        ],
        'email_smtp_secure' => [
            'description' => 'Encryption',
            'options' => [
                '' => 'Disabled',
                'tls' => 'TLS',
                'ssl' => 'SSL',
            ],
        ],
        'email_smtp_timeout' => [
            'description' => 'SMTP timeout setting',
        ],
        'email_smtp_username' => [
            'description' => 'SMTP Auth username',
        ],
        'email_user' => [
            'description' => 'From name',
            'help' => 'Name used as part of the from address',
        ],
        'enable_clear_discovery' => [
            'description' => 'Enable Clear Discovery',
            'help' => 'Lets you clear the discovery date and time for a device. This forces a rediscovery of the device.',
        ],
        'enable_inventory' => [
            'description' => 'Enable Inventory',
            'help' => 'Enables the inventory page, which shows the hardware inventory of devices.',
        ],
        'enable_lazy_load' => [
            'description' => 'Enable Lazy Loading',
            'help' => 'Lazy loading speeds up pages. It loads only the data that the page needs at the time. Disable this setting if you have problems with it.',
        ],
        'enable_libvirt' => [
            'description' => 'Enable Libvirt',
            'help' => 'Enables the libvirt page, which shows the virtual machines of devices.',
        ],
        'enable_pseudowires' => [
            'description' => 'Enable Pseudowires',
            'help' => 'Enables the pseudowires page, which shows the pseudowires of devices.',
        ],
        'enable_syslog' => [
            'description' => 'Enable Syslog',
            'help' => 'Shows syslog in the web interface.',
        ],
        'eventlog_purge' => [
            'description' => 'Event log entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'favicon' => [
            'description' => 'Favicon',
            'help' => 'Overrides the default favicon.',
        ],
        'front_page' => [
            'description' => 'Front Page',
            'help' => 'Set a custom front page. This is the page you see when you first log in. For example, if you create `resources/views/overview/custom/foobar.blade.php`, set `front_page` to `foobar`.',
        ],
        'front_page_down_box_limit' => [
            'description' => 'Down Devices Limit',
            'help' => 'Number of devices to show in the down box on the front page',
        ],
        'front_page_settings' => [
            'top' => [
                'devices' => [
                    'description' => 'Top Devices',
                    'help' => 'Number of top devices to show on the front page',
                ],
                'ports' => [
                    'description' => 'Top Ports',
                    'help' => 'Number of top ports to show on the front page',
                ],
            ],
        ],
        'fping_options' => [
            'count' => [
                'description' => 'fping count',
                'help' => 'The number of pings to send when checking if a host is up or down via icmp',
            ],
            'interval' => [
                'description' => 'fping interval',
                'help' => 'The number of milliseconds to wait between pings',
            ],
            'timeout' => [
                'description' => 'fping timeout',
                'help' => 'The number of milliseconds to wait for an echo response',
            ],
        ],
        'geoloc' => [
            'api_key' => [
                'description' => 'Mapping Engine API Key',
                'help' => 'Geocoding API Key (Required to function)',
            ],
            'dns' => [
                'description' => 'Use DNS Location Record',
                'help' => 'Use LOC Record from DNS Server to get geographic coordinates for Hostname',
            ],
            'engine' => [
                'description' => 'Mapping Engine',
                'options' => [
                    'google' => 'Google Maps',
                    'openstreetmap' => 'OpenStreetMap',
                    'mapquest' => 'MapQuest',
                    'bing' => 'Bing Maps',
                    'esri' => 'ESRI ArcGIS',
                ],
            ],
            'latlng' => [
                'description' => 'Attempt to Geocode Locations',
                'help' => 'Try to lookup latitude and longitude via geocoding API during polling',
            ],
            'layer' => [
                'description' => 'Initial Map Layer',
                'help' => 'Initial map layer to display. *Not all layers are available for all mapping engines.',
                'options' => [
                    'Streets' => 'Streets',
                    'Sattelite' => 'Satellite',
                    'Topography' => 'Topography',
                ],
            ],
        ],
        'graphite' => [
            'enable' => [
                'description' => 'Enable',
                'help' => 'Exports metrics to Graphite',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'The IP or hostname of the Graphite server to send data to',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'The port to use to connect to the Graphite server',
            ],
            'prefix' => [
                'description' => 'Prefix (Optional)',
                'help' => 'Adds the prefix to the start of all metrics. The prefix must be alphanumeric and separated by dots.',
            ],
        ],
        'graphing' => [
            'availability' => [
                'description' => 'Duration',
                'help' => 'Calculate Device Availability for listed durations. (Durations are defined in seconds)',
            ],
            'availability_consider_maintenance' => [
                'description' => 'Scheduled maintenance does not affect availability',
                'help' => 'Does not create outages or decrease availability for devices in maintenance mode.',
            ],
        ],
        'graph_stat_percentile_disable' => [
            'description' => 'Disable Percentile for stats graphs globally',
            'help' => 'Hides the percentile values and lines on graphs that show them',
        ],
        'graphs' => [
            'row' => [
                'normal' => [
                    'options' => [
                        'sixhour' => '6 Hours',
                        'day' => '24 Hours',
                        'twoday' => '48 Hours',
                        'week' => '1 Week',
                        'twoweek' => '2 Weeks',
                        'month' => '1 Month',
                        'twomonth' => '2 Months',
                        'year' => '1 Year',
                        'twoyear' => '2 Years',
                    ],
                ],
            ],
            'port_speed_zoom' => [
                'description' => 'Zoom port graphs to port speed',
                'help' => 'Zoom port graphs so that the maximum is always the port speed. When disabled, port graphs zoom to traffic.',
            ],
            'split_axis' => [
                'description' => 'Split opposing series across zero',
                'help' => 'Draw opposing series (such as In/Out or Read/Write) above and below the zero axis instead of overlaying them above zero',
            ],
        ],
        'graylog' => [
            'base_uri' => [
                'description' => 'Base URI',
                'help' => 'Override the base URI if you changed the Graylog default.',
            ],
            'device-page' => [
                'loglevel' => [
                    'description' => 'Device Overview Log Level',
                    'help' => 'Sets the maximum log level shown on the device overview page.',
                ],
                'rowCount' => [
                    'description' => 'Device Overview Row Count',
                    'help' => 'Sets the number of rows shown on the device overview page.',
                ],
            ],
            'password' => [
                'description' => 'Password',
                'help' => 'Password for accessing Graylog API.',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'The port used to access the Graylog API. If you give none, the port is 80 for HTTP and 443 for HTTPS.',
            ],
            'server' => [
                'description' => 'Server',
                'help' => 'The IP or hostname of the Graylog server API endpoint.',
            ],
            'timezone' => [
                'description' => 'Display Timezone',
                'help' => 'Graylog stores times in GMT. This setting changes the displayed timezone. The value must be a valid PHP timezone.',
            ],
            'username' => [
                'description' => 'Username',
                'help' => 'Username for accessing the Graylog API.',
            ],
            'version' => [
                'description' => 'Version',
                'help' => 'This is used to create the base_uri for the Graylog API. If you changed the API URI from the default, set this to other and specify your base_uri.',
            ],
            'query' => [
                'field' => [
                    'description' => 'Query api field',
                    'help' => 'Changes the default field to query graylog API.',
                ],
            ],
            'match-any-address' => [
                'description' => 'Match any address',
                'help' => 'Match any address of a device to the source of a Graylog log message. By default, only the primary address is used.',
            ],
        ],
        'html' => [
            'device' => [
                'primary_link' => [
                    'description' => 'Primary Dropdown Link',
                    'help' => 'Sets the primary link in the device dropdown menu',
                ],
            ],
        ],
        'http_auth_header' => [
            'description' => 'Field name containing username',
            'help' => 'Can be an ENV or HTTP header field such as REMOTE_USER, PHP_AUTH_USER, or a custom variant',
        ],
        'http_auth_guest' => [
            'description' => 'Http Auth guest user',
            'help' => 'If set, allows all HTTP users to authenticate and assigns unknown users to the given local username',
        ],
        'http_proxy' => [
            'description' => 'HTTP Proxy',
            'help' => 'Set this as a fallback if http_proxy environment variable is not available.',
        ],
        'https_proxy' => [
            'description' => 'HTTPS Proxy',
            'help' => 'Set this as a fallback if https_proxy environment variable is not available.',
        ],
        'icmp_check' => [
            'description' => 'ICMP Check',
            'help' => 'Add the ICMP polling method to new devices. Devices are pinged to check if they are up or down. Existing devices are not changed, edit ICMP on the Polling page of each device. If you disable this, polling can fail to complete in time.',
        ],
        'ignore_bsd_os_drives' => [
            'description' => 'FreeBSD Drives to be ignored',
            'help' => 'Hide storage on FreeBSD devices whose description matches at least one of these regular expressions',
        ],
        'ignore_junos_os_drives' => [
            'description' => 'JunOS Drives to be ignored',
            'help' => 'Hide storage on JunOS devices whose description matches at least one of these regular expressions',
        ],
        'ignore_mount' => [
            'description' => 'Mountpoints to be ignored',
            'help' => 'Do not monitor disk usage of these mountpoints',
        ],
        'ignore_mount_network' => [
            'description' => 'Ignore Network Mountpoints',
            'help' => 'Do not monitor disk usage of network mountpoints',
        ],
        'ignore_mount_optical' => [
            'description' => 'Ignore Optical Drives',
            'help' => 'Do not monitor disk usage of optical drives',
        ],
        'ignore_mount_removable' => [
            'description' => 'Ignore Removable Drives',
            'help' => 'Do not monitor disk usage of removable devices',
        ],
        'ignore_mount_regexp' => [
            'description' => 'Mountpoints matching Regex to be ignored',
            'help' => 'Do not monitor disk usage of mountpoints that match at least one of these regular expressions',
        ],
        'ignore_mount_string' => [
            'description' => 'Mountpoints containing String to be ignored',
            'help' => 'Do not monitor disk usage of mountpoints that contain at least one of these strings',
        ],
        'ignore_mount_type' => [
            'description' => 'Mountpoint Types to be ignored',
            'help' => 'Do not monitor disk usage of mountpoints with one of these storage types, for example hrStorageNetworkDisk',
        ],
        'influxdb' => [
            'db' => [
                'description' => 'Database',
                'help' => 'Name of the InfluxDB database to store metrics',
            ],
            'enable' => [
                'description' => 'Enable',
                'help' => 'Exports metrics to InfluxDB',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'The IP or hostname of the InfluxDB server to send data to',
            ],
            'password' => [
                'description' => 'Password',
                'help' => 'Password to connect to InfluxDB, if required',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'The port to use to connect to the InfluxDB server',
            ],
            'precision' => [
                'description' => 'Timestamp precision',
                'help' => 'Match the UDP listener precision or let InfluxDB timestamp each batch.',
                'options' => [
                    's' => 'Seconds',
                    'n' => 'Nanoseconds',
                    'server' => 'Server receipt time (legacy)',
                ],
            ],
            'timeout' => [
                'description' => 'Timeout',
                'help' => 'How long to wait for InfluxDB server, 0 means default timeout',
            ],
            'transport' => [
                'description' => 'Transport',
                'help' => 'The transport to use to connect to the InfluxDB server',
                'options' => [
                    'http' => 'HTTP',
                    'https' => 'HTTPS',
                    'udp' => 'UDP',
                ],
            ],
            'username' => [
                'description' => 'Username',
                'help' => 'Username to connect to InfluxDB, if required',
            ],
            'batch_size' => [
                'description' => 'Batch Size',
                'help' => 'Number of metrics to send in a single batch. 0 disables batches.',
            ],
            'measurements' => [
                'description' => 'Measurements',
                'help' => 'List of measurements to send to InfluxDB, leave empty to send all',
            ],
            'verifySSL' => [
                'description' => 'Verify SSL',
                'help' => 'Verify the SSL certificate is valid and trusted',
            ],
            'debug' => [
                'description' => 'Debug',
                'help' => 'To enable or disable verbose output to CLI',
            ],
        ],
        'influxdbv2' => [
            'bucket' => [
                'description' => 'Bucket',
                'help' => 'Name of the InfluxDB Bucket to store metrics',
            ],
            'enable' => [
                'description' => 'Enable',
                'help' => 'Exports metrics to InfluxDB using the InfluxDBv2 API',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'The IP or hostname of the InfluxDB server to send data to',
            ],
            'token' => [
                'description' => 'Token',
                'help' => 'Token to connect to InfluxDB, if required',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'The port to use to connect to the InfluxDB server',
            ],
            'transport' => [
                'description' => 'Transport',
                'help' => 'The transport to use to connect to the InfluxDB server',
                'options' => [
                    'http' => 'HTTP',
                    'https' => 'HTTPS',
                ],
            ],
            'organization' => [
                'description' => 'Organization',
                'help' => 'The organization that contains the bucket on the InfluxDB server',
            ],
            'allow_redirects' => [
                'description' => 'Allow Redirects',
                'help' => 'To allow redirect from the InfluxDB server',
            ],
            'debug' => [
                'description' => 'Debug',
                'help' => 'To enable or disable verbose output to CLI',
            ],
            'log_file' => [
                'description' => 'Log file',
                'help' => 'Define another log file if wanted for the debug',
            ],
            'groups-exclude' => [
                'description' => 'Excluded device groups',
                'help' => 'Device groups to exclude from the data sent to InfluxDBv2',
            ],
            'timeout' => [
                'description' => 'Timeout',
                'help' => 'Timeout in seconds',
            ],
            'verify' => [
                'description' => 'Verify',
                'help' => 'Verify the certificate',
            ],
            'batch_size' => [
                'description' => 'Batch size',
                'help' => 'How many metrics to bundle before they are sent',
            ],
            'max_retry' => [
                'description' => 'Max retry',
                'help' => 'How many times to retry',
            ],
        ],
        'kafka' => [
            'enable' => [
                'description' => 'Enable',
                'help' => 'Exports metrics to Kafka using the idealo/php-rdkafka-ffi',
            ],
            'groups-exclude' => [
                'description' => 'Excluded device groups id',
                'help' => 'Device group IDs to exclude from the data sent to Kafka',
            ],
            'measurement-exclude' => [
                'description' => 'Excluded measurements',
                'help' => 'Discovery modules to exclude from the data sent to Kafka',
            ],
            'debug' => [
                'description' => 'Debug',
                'help' => 'Enable detailed logs about internal kafka store process',
            ],
            'security' => [
                'debug' => [
                    'description' => 'Security Debug',
                    'help' => 'Show more detailed information about security communication with Kafka brokers',
                ],
            ],
            'broker' => [
                'list' => [
                    'description' => 'List of Kafka broker servers in the format host!:port',
                    'help' => 'List of kafka brokers in format of host!:port. https://github.com/confluentinc/librdkafka/blob/master/CONFIGURATION.md',
                ],
            ],
            'idempotence' => [
                'description' => 'Idempotence',
                'help' => 'When enabled, the producer produces each message exactly once and in the original order',
            ],
            'topic' => [
                'description' => 'Topic',
                'help' => 'The categories used to organize messages',
            ],
            'ssl' => [
                'enable' => [
                    'description' => 'SSL Enable',
                    'help' => 'Enable SSL support in Kafka',
                ],
                'protocol' => [
                    'description' => 'SSL Protocol',
                    'help' => 'Protocol used to communicate with brokers',
                ],
                'ca' => [
                    'location' => [
                        'description' => 'SSL Certificate Authority Location',
                        'help' => "File or directory path to CA certificate(s) for verifying the broker's key.",
                    ],
                ],
                'certificate' => [
                    'location' => [
                        'description' => 'SSL Certificate Location',
                        'help' => "Path to client's public key (PEM) used for authentication.",
                    ],
                ],
                'key' => [
                    'location' => [
                        'description' => 'SSL Certificate Key Location',
                        'help' => "Path to client's private key (PEM) used for authentication.",
                    ],
                    'password' => [
                        'description' => 'SSL Certificate Key Password',
                        'help' => 'Private key passphrase (to be used with kafka.ssl.key.location).',
                    ],
                ],
                'keystore' => [
                    'location' => [
                        'description' => 'SSL Keystore Certificate Location',
                        'help' => "Path to client's keystore (PKCS#12) used for authentication.",
                    ],
                    'password' => [
                        'description' => 'SSL Keystore Key Password',
                        'help' => "Client's keystore (PKCS#12) password.",
                    ],
                ],
            ],
            'flush' => [
                'timeout' => [
                    'description' => 'Kafka Flush Timeout',
                    'help' => 'Time that Kafka waits to flush messages in the queue',
                ],
            ],
            'buffer' => [
                'max' => [
                    'message' => [
                        'description' => 'Kafka buffer maximum number of messages held in poller memory',
                        'help' => 'Kafka buffer maximum number of allowed messages held in poller memory',
                    ],
                ],
            ],
            'batch' => [
                'max' => [
                    'message' => [
                        'description' => 'Kafka batch maximum number of messages sent each call to kafka servers',
                        'help' => 'Kafka batch maximum number of messages sent each call to kafka servers',
                    ],
                ],
            ],
            'linger' => [
                'ms' => [
                    'description' => 'Kafka wait time in ms to accumulate messages in poller memory before the batch is sent',
                    'help' => 'Kafka wait time in ms to accumulate messages in poller memory before the batch is sent',
                ],
            ],
            'request' => [
                'required' => [
                    'acks' => [
                        'description' => 'Kafka request required acks',
                        'help' => 'Kafka request required acks',
                    ],
                ],
            ],
        ],
        'int_core' => [
            'description' => 'Enable Core Ports menu',
            'help' => 'Enable core ports menu in the web interface',
        ],
        'int_customers' => [
            'description' => 'Enable Customers Ports menu',
            'help' => 'Enable customers ports menu in the web interface',
        ],
        'int_peering' => [
            'description' => 'Enable Peering Ports menu',
            'help' => 'Enable peering ports menu in the web interface',
        ],
        'int_transit' => [
            'description' => 'Enable Transit Ports menu',
            'help' => 'Enable transit ports menu in the web interface',
        ],
        'int_l2tp' => [
            'description' => 'Enable L2TP Ports menu',
            'help' => 'Enable L2TP ports menu in the web interface',
        ],
        'ipmi' => [
            'type' => [
                'description' => 'IPMI Type',
                'help' => 'Type of IPMI to use, can be `lan`, `lanplus`, `open`, `sol`, `raw` or `shell`',
            ],
        ],
        'ipmi_unit' => [
            'description' => 'IPMI Unit',
            'help' => 'IPMI unit types that can be discovered.',
        ],
        'libvirt_protocols' => [
            'description' => 'Libvirt Protocols',
            'help' => 'Protocols to use for libvirt connections.',
        ],
        'libvirt_username' => [
            'description' => 'Libvirt Username',
            'help' => 'Username to use for libvirt connections.',
        ],
        'location_map' => [
            'description' => 'Specific Location Map',
            'help' => 'Map a sysLocation value to another value.',
        ],
        'location_map_regex' => [
            'description' => 'Specific Location Map using regex',
            'help' => 'Map a sysLocation value to another value using regex.',
        ],
        'location_map_regex_sub' => [
            'description' => 'Specific Location Map using regex substitution',
            'help' => 'Substitute the sysLocation value using regex substitution.',
        ],
        'login_message' => [
            'description' => 'Logon Message',
            'help' => 'Displayed on the login page',
        ],
        'mac_oui' => [
            'enabled' => [
                'description' => 'Enable MAC OUI lookup',
                'help' => 'Enable MAC address vendor (OUI) lookup. daily.sh downloads the data.',
            ],
        ],
        'mono_font' => [
            'description' => 'Monospaced Font',
        ],
        'mtr' => [
            'description' => 'Path to mtr',
        ],
        'mtu_options' => [
            'bytes' => [
                'description' => 'MTU test packet size',
                'help' => 'Size of packets for MTU test in bytes (blank to disable MTU tests)',
            ],
            'fragmentation' => [
                'description' => 'MTU test fragmentation',
                'help' => 'How the MTU test handles packets that need fragmentation. See the Configuration documentation.',
            ],
        ],
        'mydomain' => [
            'description' => 'Primary Domain',
            'help' => 'This domain is used for network auto-discovery and other processes. It is appended to unqualified hostnames.',
        ],
        'network_map_show_on_worldmap' => [
            'description' => 'Display network links on the map',
            'help' => 'Show the network links between locations on the world map (weathermap style)',
        ],
        'network_map_worldmap_show_disabled_alerts' => [
            'description' => 'Show devices with alerts disabled',
            'help' => 'Show devices on the network map that have alerts disabled',
        ],
        'network_map_worldmap_link_type' => [
            'description' => 'Network map source',
            'help' => 'Choose the source of data for the network map links',
        ],
        'nfsen_enable' => [
            'description' => 'Enable NfSen',
            'help' => 'Enable Integration with NfSen',
        ],
        'nfsen_rrds' => [
            'description' => 'NfSen RRD Directories',
            'help' => 'This value specifies where your NFSen RRD files are located.',
        ],
        'nfsen_subdirlayout' => [
            'description' => 'Set NfSen subdir layout',
            'help' => 'This must match the subdir layout that you set in NfSen. The default is 1.',
        ],
        'nfsen_last_max' => [
            'description' => 'Last Max',
        ],
        'nfsen_top_max' => [
            'description' => 'Top Max',
            'help' => 'Max topN value for stats',
        ],
        'nfsen_top_N' => [
            'description' => 'Top N',
        ],
        'nfsen_top_default' => [
            'description' => 'Default Top N',
        ],
        'nfsen_stats_default' => [
            'description' => 'Default Stat',
        ],
        'nfsen_order_default' => [
            'description' => 'Default Order',
        ],
        'nfsen_last_default' => [
            'description' => 'Default Last',
        ],
        'nfsen_lasts' => [
            'description' => 'Default Last Options',
        ],
        'nfsen_base' => [
            'description' => 'NFSen Base Directory',
            'help' => 'Used to locate device specific graphs',
        ],
        'nfsen_split_char' => [
            'description' => 'Split Char',
            'help' => 'The character that replaces the full stops `.` in the device hostname. Usually `_`.',
        ],
        'nfsen_suffix' => [
            'description' => 'File name suffix',
            'help' => 'NfSen limits device names to 21 characters. Full domain names for devices often do not fit, so this suffix is usually removed.',
        ],
        'no_proxy' => [
            'description' => 'Proxy Exceptions',
            'help' => 'Set this as a fallback if the no_proxy environment variable is not available. Comma separated list of IPs, hosts, or domains to ignore.',
        ],
        'nvd' => [
            'enabled' => [
                'description' => 'Enable CVE matching',
                'help' => 'Scan devices daily for known vulnerabilities in the NIST National Vulnerability Database (NVD) and show the results. Only devices with a supported OS and a discovered version are matched.',
            ],
            'api_key' => [
                'description' => 'NVD API key',
                'help' => 'Optional but strongly recommended. Scans are much slower without a key. Request a free key at https://nvd.nist.gov/developers/request-an-api-key',
            ],
            'base_url' => [
                'description' => 'NVD API base URL',
                'help' => 'Only change this if you access the NVD API through a proxy or mirror.',
            ],
        ],
        'opentsdb' => [
            'enable' => [
                'description' => 'Enable',
                'help' => 'Exports metrics to OpenTSDB',
            ],
            'host' => [
                'description' => 'Server',
                'help' => 'The IP or hostname of the OpenTSDB server to send data to',
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'The port to use to connect to the OpenTSDB server',
            ],
        ],
        'overview_show_sysDescr' => [
            'description' => 'Show sysDescr on device overview',
            'help' => 'Show the sysDescr on the device overview page',
        ],
        'own_hostname' => [
            'description' => 'LibreNMS hostname',
            'help' => 'Set this to the hostname or IP that the LibreNMS server is added as',
        ],
        'oxidized' => [
            'default_group' => [
                'description' => 'Set the default group returned',
            ],
            'ignore_groups' => [
                'description' => 'Do not backup these Oxidized groups',
                'help' => 'Groups (set with Variable Mapping) that are not sent to Oxidized',
            ],
            'enabled' => [
                'description' => 'Enable Oxidized support',
            ],
            'features' => [
                'versioning' => [
                    'description' => 'Enable config versioning access',
                    'help' => 'Enable Oxidized config versioning (requires git backend)',
                ],
            ],
            'group_support' => [
                'description' => 'Enable the return of groups to Oxidized',
            ],
            'ignore_os' => [
                'description' => 'Do not backup these OS',
                'help' => 'Do not backup the listed OS with Oxidized. The OS must match the LibreNMS OS name, which is lowercase with no spaces. Only existing OS names are allowed.',
            ],
            'ignore_types' => [
                'description' => 'Do not backup these device types',
                'help' => 'Do not backup the listed device types with Oxidized. Only allows existing types.',
            ],
            'reload_nodes' => [
                'description' => 'Reload Oxidized nodes list, each time a device is added',
            ],
            'maps' => [
                'description' => 'Variable Mapping',
                'help' => 'Used to set group or other variables or map OS names that differ.',
            ],
            'url' => [
                'description' => 'URL to your Oxidized API',
                'help' => 'Oxidized API url (For example: http://127.0.0.1:8888)',
            ],
        ],
        'page_refresh' => [
            'description' => 'Page Refresh',
            'help' => 'How often to refresh the page, in seconds. Set to 0 to disable the refresh.',
        ],
        'password' => [
            'min_length' => [
                'description' => 'Minimum password length',
                'help' => 'Passwords shorter than this length are rejected',
            ],
            'uncompromised' => [
                'description' => 'Require password to be uncompromised',
                'help' => 'Checks the password against the HaveIBeenPwned database with k-anonymity',
            ],
        ],
        'peeringdb' => [
            'api_key' => [
                'description' => 'PeeringDB API Key',
                'help' => 'Authenticates PeeringDB requests. Without a key only your own exchanges are collected, not the peers at them. See https://docs.peeringdb.com/howto/api_keys/',
            ],
            'enabled' => [
                'description' => 'Enable PeeringDB lookup',
                'help' => 'Enable PeeringDB lookup. daily.sh downloads the data.',
            ],
        ],
        'percentile_value' => [
            'description' => 'Percentile Value',
            'help' => 'The percentile value to use for traffic graphs. 0 means disabled.',
        ],
        'permission' => [
            'device_group' => [
                'allow_dynamic' => [
                    'description' => 'Enable user access via dynamic Device Groups',
                ],
            ],
        ],
        'ping' => [
            'description' => 'Path to ping',
        ],
        'poller_modules' => [
            'unix-agent' => [
                'description' => 'Unix Agent',
            ],
            'packages' => [
                'description' => 'Packages',
                'help' => 'Collects installed software packages via SNMP from the HOST-RESOURCES-MIB (hrSWInstalledTable). The unix agent takes precedence when enabled.',
            ],
            'os' => [
                'description' => 'OS',
            ],
            'qos' => [
                'description' => 'QoS',
            ],
            'sensors' => [
                'description' => 'Sensors',
            ],
            'processors' => [
                'description' => 'Processors',
            ],
            'mempools' => [
                'description' => 'Mempools',
            ],
            'storage' => [
                'description' => 'Storage',
            ],
            'netstats' => [
                'description' => 'Netstats',
            ],
            'fdb-table' => [
                'description' => 'FDB Tables',
            ],
            'hr-mib' => [
                'description' => 'HR Mib',
            ],
            'ucd-mib' => [
                'description' => 'Ucd Mib',
            ],
            'ip-system-stats' => [
                'description' => 'IP System Statistics',
            ],
            'ports' => [
                'description' => 'Ports',
            ],
            'ports-stack' => [
                'description' => 'Ports Stack',
            ],
            'bgp-peers' => [
                'description' => 'BGP Peers',
            ],
            'vlans' => [
                'description' => 'VLANs',
            ],
            'junose-atm-vp' => [
                'description' => 'JunOS ATM VP',
            ],
            'ucd-diskio' => [
                'description' => 'UCD DiskIO',
            ],
            'wireless' => [
                'description' => 'Wireless',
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
                'description' => 'Cisco IPSec flow Monitor',
            ],
            'cisco-remote-access-monitor' => [
                'description' => 'Cisco remote access Monitor',
            ],
            'cisco-cef' => [
                'description' => 'Cisco CEF',
            ],
            'slas' => [
                'description' => 'Service Level Agreement Tracking',
            ],
            'mac-accounting' => [
                'description' => 'Cisco MAC Accounting',
            ],
            'cipsec-tunnels' => [
                'description' => 'Cipsec Tunnels',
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
                'description' => 'Availability',
            ],
            'mtu' => [
                'description' => 'MTU',
            ],
            'entity-physical' => [
                'description' => 'Entity Physical',
            ],
            'entity-state' => [
                'description' => 'Entity State',
            ],
            'applications' => [
                'description' => 'Applications',
            ],
            'stp' => [
                'description' => 'STP',
            ],
            'vminfo' => [
                'description' => 'Hypervisor VM Info',
            ],
            'vrf' => [
                'description' => 'VRF',
            ],
            'ntp' => [
                'description' => 'NTP',
            ],
            'loadbalancers' => [
                'description' => 'Loadbalancers',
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
                'help' => 'Power over Ethernet readings and status for each port',
            ],
            'ports-ethernet-stats' => [
                'description' => 'Ethernet Statistics',
                'help' => 'Ethernet statistics of each port (EtherLike-MIB), such as FCS errors and collisions',
            ],
            'printer-supplies' => [
                'description' => 'Printer Supplies',
            ],
            'port-security' => [
                'description' => 'Port Security',
            ],
            'arp-table' => [
                'description' => 'ARP Table',
            ],
            'ipv6-nd' => [
                'description' => 'IPv6 Neighbor Discovery',
            ],
            'customoid' => [
                'description' => 'Custom OIDs',
            ],
            'transceivers' => [
                'description' => 'Transceivers',
            ],
        ],
        'ports' => [
            'default_group' => [
                'description' => 'Default Port Group',
                'help' => 'Newly discovered ports are assigned to this port group.',
            ],
            'description_parser' => [
                'description' => 'Port Description Parser',
                'help' => 'File in includes/ that parses port descriptions.',
            ],
            'exclude' => [
                'empty_ifDescr' => [
                    'description' => 'Exclude Empty ifDescr',
                    'help' => 'Skip ports with an empty IF-MIB:!:ifDescr. Ports without ifDescr, ifName and ifAlias are always skipped.',
                ],
                'ifDescr' => [
                    'description' => 'Exclude by ifDescr',
                    'help' => 'Skip ports whose IF-MIB:!:ifDescr matches. Substrings, or /regex/ patterns. Case insensitive.',
                ],
                'ifName' => [
                    'description' => 'Exclude by ifName',
                    'help' => 'Skip ports whose IF-MIB:!:ifName matches. Substrings, or /regex/ patterns. Case insensitive.',
                ],
                'ifAlias' => [
                    'description' => 'Exclude by ifAlias',
                    'help' => 'Skip ports whose IF-MIB:!:ifAlias matches. Substrings, or /regex/ patterns. Case insensitive.',
                ],
                'ifType' => [
                    'description' => 'Exclude by ifType',
                    'help' => 'Skip ports whose IF-MIB:!:ifType matches. Substrings, or /regex/ patterns. Case sensitive.',
                ],
                'ifOperStatus' => [
                    'description' => 'Exclude by ifOperStatus',
                    'help' => 'Skip ports whose IF-MIB:!:ifOperStatus matches. Substrings, or /regex/ patterns. Case sensitive.',
                ],
                'unmappable' => [
                    'description' => 'Exclude Unmappable Ports',
                    'help' => 'Skip new ports without a value for the port association mode.',
                ],
            ],
            'include' => [
                'ifDescr' => [
                    'description' => 'Include by ifDescr',
                    'help' => 'Keep ports whose IF-MIB:!:ifDescr matches, even when an exclude setting matches them. Substrings, or /regex/ patterns. Case insensitive.',
                ],
                'ifName' => [
                    'description' => 'Include by ifName',
                    'help' => 'Keep ports whose IF-MIB:!:ifName matches, even when an exclude setting matches them. Substrings, or /regex/ patterns. Case insensitive.',
                ],
                'ifAlias' => [
                    'description' => 'Include by ifAlias',
                    'help' => 'Keep ports whose IF-MIB:!:ifAlias matches, even when an exclude setting matches them. Substrings, or /regex/ patterns. Case insensitive.',
                ],
                'ifType' => [
                    'description' => 'Include by ifType',
                    'help' => 'Keep ports whose IF-MIB:!:ifType matches, even when an exclude setting matches them. Substrings, or /regex/ patterns. Case sensitive.',
                ],
                'ifOperStatus' => [
                    'description' => 'Include by ifOperStatus',
                    'help' => 'Keep ports whose IF-MIB:!:ifOperStatus matches, even when an exclude setting matches them. Substrings, or /regex/ patterns. Case sensitive.',
                ],
            ],
            'label' => [
                'rewrite' => [
                    'description' => 'Rewrite ifDescr',
                    'help' => 'Rewrite ifDescr to remove the interface type and number. For example, GigabitEthernet0/1 becomes GigabitEthernet.',
                ],
                'rewrite_regexp' => [
                    'description' => 'Rewrite ifDescr Regex',
                    'help' => 'Replace the parts of ifDescr that match these regular expressions with the given text. The match ignores case.',
                ],
            ],
            'rrd_tune' => [
                'description' => 'Tune all rrd port files to use max values',
                'help' => "Set the maximum of each port's RRD files to the port speed, which removes impossible spikes from graphs.",
            ],
            'selected_polling' => [
                'description' => 'Selected Port Polling',
                'help' => 'Poll only the ports that are up and enabled',
            ],
            'version' => [
                'description' => 'Ports module version',
                'help' => 'Choose the implementation used for port discovery and polling.',
                'options' => ['1' => 'Original (default)', '2' => 'Version 2 (experimental)'],
            ],
        ],
        'ports_fdb_purge' => [
            'description' => 'Port FDB entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'ports_ipv4_neighbours' => [
            'description' => 'Port IPv4 neighbour lookup method',
            'help' => 'Method to look up IPv4 neighbors when you view port details. ARP uses the ARP table to find devices with matching IP and MAC addresses. Subnet finds devices with IP addresses in the same subnet.',
        ],
        'ports_nac_purge' => [
            'description' => 'Port NAC entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'ports_page_default' => [
            'description' => 'Default ports tab',
            'help' => 'Default tab to open when you view ports on the device page',
        ],
        'ports_purge' => [
            'description' => 'Purge ports deleted',
            'help' => 'Cleanup done by daily.sh',
        ],
        'networks_purge' => [
            'description' => 'Purge unused networks',
            'help' => 'Remove networks that no longer have any IP addresses',
        ],
        'processor' => [
            'default_perc_warn' => [
                'description' => 'Default Processor Percentage Warning',
                'help' => 'Default percentage of processor use before a warning is raised.',
            ],
        ],
        'prometheus' => [
            'enable' => [
                'description' => 'Enable',
                'help' => 'Exports metrics to Prometheus Push Gateway',
            ],
            'url' => [
                'description' => 'URL',
                'help' => 'The URL of the Prometheus Push Gateway to send data to',
            ],
            'job' => [
                'description' => 'Job',
                'help' => 'Job label for exported metrics',
            ],
            'attach_sysname' => [
                'description' => 'Attach Device sysName',
                'help' => 'Attach sysName information to the data sent to Prometheus.',
            ],
            'prefix' => [
                'description' => 'Prefix',
                'help' => 'Optional text to prepend to exported metric names',
            ],
            'user' => [
                'description' => 'Username',
                'help' => 'Username for basic authentication to the Prometheus Push Gateway. Used only when a password is also set.',
            ],
            'password' => [
                'description' => 'Password',
                'help' => 'Password for basic authentication to the Prometheus Push Gateway. Used only when a username is also set.',
            ],
        ],
        'public_status' => [
            'description' => 'Show status publicly',
            'help' => 'Shows the status of some devices on the logon page without authentication.',
        ],
        'routes_max_number' => [
            'description' => 'Max number of routes allowed for discovery',
            'help' => 'No routes are discovered if the routing table is larger than this number',
        ],
        'nets' => [
            'description' => 'Autodiscovery Networks',
            'help' => 'Networks where devices are discovered automatically.',
        ],
        'autodiscovery' => [
            'bgp' => [
                'description' => 'Enable BGP neighbor discovery',
                'help' => 'Add links and neighbors based on BGP peers',
            ],
            'cdp_exclude' => [
                'platform_regexp' => [
                    'description' => 'CDP exclude platform regex',
                    'help' => 'Do not add devices found by CDP if the sysName matches this regular expression',
                ],
            ],
            'nets-exclude' => [
                'description' => 'Networks/IPs to be ignored',
                'help' => 'Networks and IPs that are not discovered automatically. This also excludes IPs from Autodiscovery Networks.',
            ],
            'ospf' => [
                'description' => 'Enable OSPF neighbor discovery',
                'help' => 'Add links and neighbors based on OSPF peers',
            ],
            'ospfv3' => [
                'description' => 'Enable OSPFv3 neighbor discovery',
                'help' => 'Add links and neighbors based on OSPFv3 peers',
            ],
            'xdp' => [
                'description' => 'Enable xDP discovery protocols',
                'help' => 'Use LLDP, CDP, and other protocols to discover the network topology and neighbors, then add them to LibreNMS',
            ],
            'xdp_exclude' => [
                'sysname_regexp' => [
                    'description' => 'xDP exclude sysName regex',
                    'help' => 'Do not add devices if the sysName matches this regular expression',
                ],
                'sysdesc_regexp' => [
                    'description' => 'xDP exclude sysDescr regex',
                    'help' => 'Do not add devices if the sysDescr matches this regular expression',
                ],
            ],
        ],
        'radius' => [
            'default_roles' => [
                'description' => 'Default user roles',
                'help' => 'Sets the roles for the user, unless Radius sends attributes that specify roles',
            ],
            'enforce_roles' => [
                'description' => 'Enforce roles at login',
                'help' => 'If enabled, the roles are set from the Filter-ID attribute or radius.default_roles at each login. If disabled, the roles are set when the user is created and never changed.',
            ],
        ],
        'rancid_configs' => [
            'description' => 'RANCID Configs',
            'help' => 'RANCID configs directory, used to display config diffs on device pages',
        ],
        'rancid_repo_type' => [
            'description' => 'RANCID Repository Type',
            'help' => 'Type of repository used by RANCID, used to display config diffs on device pages',
        ],
        'rancid_ignorecomments' => [
            'description' => 'RANCID Ignore Comments',
            'help' => 'Ignore comments when comparing RANCID configs, used to display config diffs on device pages',
        ],
        'reporting' => [
            'error' => [
                'description' => 'Send Error Reports',
                'help' => 'Sends some errors to LibreNMS for analysis and repair',
            ],
            'usage' => [
                'description' => 'Send Usage Reports',
                'help' => 'Reports usage and versions to LibreNMS. To delete anonymous stats, visit the about page. You can view stats at https://stats.librenms.org',
            ],
            'dump_errors' => [
                'description' => 'Dump debug errors (Will break your install)',
                'help' => 'Dumps errors that are normally hidden, so that a developer can find and fix the problems.',
            ],
            'throttle' => [
                'description' => 'Exception Log Limit',
                'help' => 'Maximum number of times the same exception type is logged per minute. Without this limit, an error in common code can flood the log. Set to 0 to disable the limit.',
            ],
        ],
        'route_purge' => [
            'description' => 'Route entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'rrd' => [
            'backend' => [
                'description' => 'RRD storage backend',
                'help' => 'rrdtool runs rrdtool commands. php-rrd writes and draws graphs with the php-rrd extension, which is faster, and uses rrdtool to list files and check if they exist when rrdcached is set. Both send commands to rrdcached when it is set.',
            ],
            'heartbeat' => [
                'description' => 'Change the rrd heartbeat value (default 600)',
            ],
            'step' => [
                'description' => 'Change the rrd step value (default 300) (Warning!)',
                'help' => 'Warning! Changing this without fixing rrd files and changing your polling schedule will break graphs. See docs for more info.',
            ],
        ],
        'rrd_dir' => [
            'description' => 'RRD Location',
            'help' => 'Location of rrd files. The default is rrd inside the LibreNMS directory. A change to this setting does not move the rrd files.',
        ],
        'rrd_purge' => [
            'description' => 'RRD Files entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'rrd_rra' => [
            'description' => 'RRD Format Settings',
            'help' => 'You cannot change these values without deletion of your existing RRD files. You can increase or decrease the size of each RRA for performance reasons.',
        ],
        'rrdcached' => [
            'description' => 'Enable rrdcached (socket)',
            'help' => 'Set the location of the rrdcached socket to enable rrdcached. This can be a unix or network socket (unix:/run/rrdcached.sock or localhost:42217).',
        ],
        'rrdtool_version' => [
            'description' => 'Sets the version of rrdtool on your server',
            'help' => 'Version 1.5.5 and higher supports all required features. Do not set a version higher than your installed version.',
        ],
        'schedule_type' => [
            'alerting' => [
                'description' => 'Alerting',
                'help' => 'Alerting task schedule method. Legacy uses cron if the crontab entry exists. Legacy uses the dispatcher service if the legacy config option service_billing_enabled is true.',
                'options' => [
                    'legacy' => 'Legacy (Unrestricted)',
                    'cron' => 'Cron (alerts.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
            'billing' => [
                'description' => 'Billing',
                'help' => 'Billing task schedule method. Legacy uses cron if the crontab entry exists. Legacy uses the dispatcher service if the legacy config option service_billing_enabled is true.',
                'options' => [
                    'legacy' => 'Legacy (Unrestricted)',
                    'cron' => 'Cron (poll-billing.php and billing-calculate.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
            'discovery' => [
                'description' => 'Discovery',
                'help' => 'Discovery task schedule method. Legacy uses cron if the crontab entry exists. Legacy uses the dispatcher service if the legacy config option service_discovery_enabled is true.',
                'options' => [
                    'legacy' => 'Legacy (Unrestricted)',
                    'cron' => 'Cron (lnms device:discover)',
                    'dispatcher' => 'Dispatcher Service',
                    'worker' => 'Queue Workers (experimental)',
                ],
            ],
            'ping' => [
                'description' => 'Fast Ping',
                'help' => 'Fast ping task schedule method. Legacy uses cron if the crontab entry exists. Legacy uses the dispatcher service if the legacy config option service_ping_enabled is true.',
                'options' => [
                    'legacy' => 'Legacy (Unrestricted)',
                    'disabled' => 'Disabled (pings only during polling)',
                    'cron' => 'Cron (ping.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
            'poller' => [
                'description' => 'Poller',
                'help' => 'Poller task schedule method. Legacy uses cron if the crontab entry exists. Legacy uses the dispatcher service if the legacy config option service_poller_enabled is true.',
                'options' => [
                    'legacy' => 'Legacy (Unrestricted)',
                    'cron' => 'Cron (poller.php)',
                    'dispatcher' => 'Dispatcher Service',
                    'worker' => 'Queue Workers (experimental)',
                ],
            ],
            'services' => [
                'description' => 'Services',
                'help' => 'Services task schedule method. Legacy uses cron if the crontab entry exists. Legacy uses the dispatcher service if the legacy config option service_services_enabled is true.',
                'options' => [
                    'legacy' => 'Legacy (Unrestricted)',
                    'cron' => 'Cron (check-services.php)',
                    'dispatcher' => 'Dispatcher Service',
                ],
            ],
        ],
        'sensors' => [
            'guess_limits' => [
                'description' => 'Guess sensor limits',
                'help' => 'If enabled, the sensor limits are guessed from the sensor type and value. This is not always accurate and can produce incorrect limits.',
            ],
        ],
        'service_master_timeout' => [
            'description' => 'Master Dispatcher Timeout',
            'help' => 'The time before the master lock expires. If the master stops, another node takes over after this time. If the dispatch of work takes longer than the timeout, you get multiple masters.',
        ],
        'service_ping_frequency' => [
            'description' => 'Ping Frequency',
            'help' => 'How often to run fast ping on all devices.',
        ],
        'service_poller_workers' => [
            'description' => 'Poller Workers',
            'help' => 'Number of poller workers to spawn. Sets the default value for all nodes.',
        ],
        'service_poller_frequency' => [
            'description' => 'Poller Frequency (Warning!)',
            'help' => 'How often to poll devices. Sets the default value for all nodes. Warning! This should normally be blank/null to match the rrd step option, otherwise you may break graphs. See docs for more info.',
        ],
        'service_poller_down_retry' => [
            'description' => 'Device Down Retry',
            'help' => 'Time to wait before a retry when a device is down at the poll attempt. Sets the default value for all nodes.',
        ],
        'service_discovery_workers' => [
            'description' => 'Discovery Workers',
            'help' => 'Number of discovery workers to run. A value that is too high can cause an overload. Sets the default value for all nodes.',
        ],
        'service_discovery_frequency' => [
            'description' => 'Discovery Frequency',
            'help' => 'How often to run device discovery. Sets the default value for all nodes. The default is 4 times a day.',
        ],
        'service_services_workers' => [
            'description' => 'Services Workers',
            'help' => 'Number of services workers. Sets the default value for all nodes.',
        ],
        'service_services_frequency' => [
            'description' => 'Services Frequency',
            'help' => 'How often to run services. This must match the poller frequency. Sets the default value for all nodes.',
        ],
        'service_billing_frequency' => [
            'description' => 'Billing Frequency',
            'help' => 'How often to collect billing data. Sets the default value for all nodes.',
        ],
        'service_billing_calculate_frequency' => [
            'description' => 'Billing Calculate Frequency',
            'help' => 'How often to calculate bill usage. Sets the default value for all nodes.',
        ],
        'service_alerting_frequency' => [
            'description' => 'Alerting Frequency',
            'help' => 'How often to check alert rules. Data is updated only at the poller frequency. Sets the default value for all nodes.',
        ],
        'service_update_enabled' => [
            'description' => 'Daily Maintenance Enabled',
            'help' => 'Run daily.sh maintenance script and restart the dispatcher service afterwards. Sets the default value for all nodes.',
        ],
        'service_update_frequency' => [
            'description' => 'Maintenance Frequency',
            'help' => 'How often to run daily maintenance. The default is 1 day. Do not change this. Sets the default value for all nodes.',
        ],
        'service_loglevel' => [
            'description' => 'Log Level',
            'help' => 'Log level of the dispatch service. Sets the default value for all nodes.',
        ],
        'service_watchdog_enabled' => [
            'description' => 'Watchdog Enabled',
            'help' => 'The watchdog monitors the log file and restarts the service if the log file does not update. Sets the default value for all nodes.',
        ],
        'service_watchdog_log' => [
            'description' => 'Log File to Watch',
            'help' => 'The default is the LibreNMS log file. Sets the default value for all nodes.',
        ],
        'service_health_file' => [
            'description' => 'Service Health File',
            'help' => 'Path to health file to ensure the dispatcher service is running',
        ],
        'shorthost_target_length' => [
            'description' => 'Shortened hostname maximum length',
            'help' => 'Shrinks the hostname to this maximum length, but keeps complete subdomain parts',
        ],
        'show_locations' => [
            'description' => 'Show locations in navigation',
            'help' => 'Show the location in the navigation bar',
        ],
        'show_locations_dropdown' => [
            'description' => 'Show locations in dropdown',
            'help' => 'Show the location in the dropdown menu',
        ],
        'show_services' => [
            'description' => 'Show services in navigation',
            'help' => 'Show the services in the navigation bar',
        ],
        'site_style' => [
            'description' => 'Default Theme',
            'options' => [
                'device' => 'Device',
                'blue' => 'Blue',
                'dark' => 'Dark',
                'light' => 'Light',
                'mono' => 'Mono',
            ],
        ],
        'snmp' => [
            'backend' => [
                'description' => 'SNMP polling backend',
                'help' => 'Net-Snmp runs external snmp* commands.  Php-Snmp uses the php-snmp module starting from php 8.6 for improved performance.',
            ],
            'transports' => [
                'description' => 'Transport (priority)',
                'help' => 'Select the enabled transports and put them in the order to try.',
            ],
            'default_credentials' => [
                'description' => 'Default Credentials (priority)',
                'help' => 'Select default SNMP credentials and put them in the order to try during device discovery and addition.',
            ],
            'max_oid' => [
                'description' => 'Max OIDs',
                'help' => 'Maximum OIDs per query. You can override this at the OS and device level.',
            ],
            'max_repeaters' => [
                'description' => 'Max Repeaters',
                'help' => 'Set repeaters to use for SNMP bulk requests',
            ],
            'oids' => [
                'no_bulk' => [
                    'description' => 'Disable snmp bulk for OIDs',
                    'help' => 'Disable the snmp bulk operation for certain OIDs. Usually you must set this on an OS instead. The format is MIB::OID.',
                ],
                'unordered' => [
                    'description' => 'Allow out of order snmp responses for OIDs',
                    'help' => 'Ignore unordered OIDs in snmp responses for certain OIDs. Unordered OIDs can cause an OID loop during an snmpwalk. Usually you must set this on an OS instead. The format is MIB::OID.',
                ],
            ],
            'port' => [
                'description' => 'Port',
                'help' => 'Set the tcp/udp port to be used for SNMP',
            ],
            'timeout' => [
                'description' => 'Timeout',
                'help' => 'SNMP Timeout in seconds',
            ],
            'retries' => [
                'description' => 'Retries',
                'help' => 'How many times to retry the query',
            ],
        ],
        'snmptraps' => [
            'eventlog' => [
                'description' => 'Create eventlog for snmptraps',
                'help' => 'Independently of the action that is mapped to the trap',
            ],
            'eventlog_detailed' => [
                'description' => 'Enable detailed logs',
                'help' => 'Add all OIDs received with the trap in the eventlog',
            ],
        ],
        'ssl_certificates' => [
            'auto_discover' => [
                'description' => 'Auto Discover SSL Certificates',
                'help' => 'Auto discover SSL certificates',
            ],
            'skip_hosts' => [
                'description' => 'Skip Hosts',
                'help' => 'Skip hosts from SSL certificate discovery',
            ],
            'days_until_expiry_warning' => [
                'description' => 'Warning (days)',
                'help' => 'Number of days before certificate expiry to trigger a warning',
            ],
            'days_until_expiry_danger' => [
                'description' => 'Danger (days)',
                'help' => 'Number of days before certificate expiry to trigger a danger alert',
            ],
        ],
        'sso' => [
            'create_users' => [
                'description' => 'Create Users',
                'help' => 'Create new users at login.',
            ],
            'descr_attr' => [
                'description' => 'User Description Attribute',
                'help' => 'The attribute containing a description of the user.',
            ],
            'email_attr' => [
                'description' => 'Email Attribute',
                'help' => 'The attribute containing the email address of the user.',
            ],
            'group_attr' => [
                'description' => 'Group Attribute',
                'help' => 'The attribute containing the groups information if using mapping.',
            ],
            'group_delimiter' => [
                'description' => 'Group Delimiter',
                'help' => 'The delimiter to use for group information if using the mapping group strategy.',
            ],
            'group_filter' => [
                'description' => 'Group Filter Regexp',
                'help' => 'Used for filtering group information if using mapping group strategy.',
            ],
            'group_level_map' => [
                'description' => 'Group Level Map',
                'help' => 'Legacy group to level mapping. Use Group Role Map instead.',
            ],
            'group_role_map' => [
                'description' => 'Group Role Map',
                'help' => 'Group to role mapping, if using the map group strategy. Users get the roles of all their groups. Replaces Group Level Map.',
            ],
            'group_strategy' => [
                'description' => 'Group Strategy',
                'help' => 'The method for group mapping.',
            ],
            'level_attr' => [
                'description' => 'Level Attribute',
                'help' => 'Legacy attribute that contains a level number. Use Roles Attribute instead.',
            ],
            'mode' => [
                'description' => 'Mode',
                'help' => 'Use the environment variables or the HTTP header.',
            ],
            'realname_attr' => [
                'description' => 'Realname Attribute',
                'help' => 'The attribute containing the realname of the user.',
            ],
            'roles_attr' => [
                'description' => 'Roles Attribute',
                'help' => 'The attribute that contains role names, separated by the group delimiter, if using the attribute group strategy. Replaces Level Attribute.',
            ],
            'static_level' => [
                'description' => 'Static Level',
                'help' => 'Legacy level number for everyone with access. Use Static Roles instead.',
            ],
            'static_roles' => [
                'description' => 'Static Roles',
                'help' => 'Roles for everyone with access, if using the static group strategy or Group Role Map. Replaces Static Level.',
            ],
            'trusted_proxies' => [
                'description' => 'Trusted Proxies',
                'help' => 'A list of trusted proxies.',
            ],
            'update_users' => [
                'description' => 'Update Users',
                'help' => 'Update users at login.',
            ],
            'user_attr' => [
                'description' => 'User Attribute',
                'help' => 'The attribute containing the username.',
            ],
        ],
        'storage_perc_warn' => [
            'description' => 'Default Storage Percentage Warning',
            'help' => 'Default percentage of storage use before a warning is raised. 0 disables the warning.',
        ],
        'syslog_filter' => [
            'description' => 'Filter syslog messages containing',
        ],
        'syslog_purge' => [
            'description' => 'Syslog entries older than',
            'help' => 'Cleanup done by daily.sh',
        ],
        'title_image' => [
            'description' => 'Title Image',
            'help' => 'Overrides the default title image. An SVG from the same server is included, and the SVG can use currentColor to match the current theme.',
        ],
        'twofactor' => [
            'description' => 'Two-Factor',
            'help' => 'Allow users to activate and use Timebased (TOTP) or Counterbased (HOTP) One-Time Passwords (OTP)',
        ],
        'twofactor_lock' => [
            'description' => 'Two-Factor Throttle Time (seconds)',
            'help' => 'Lock-out time in seconds after 3 consecutive Two-Factor failures. The user is prompted to wait this long. Set to 0 for a permanent account lock-out, with a message to contact an administrator.',
        ],
        'unimus' => [
            'api_version' => [
                'description' => 'Unimus API version',
            ],
            'enabled' => [
                'description' => 'Enable Unimus support',
                'help' => 'Show device configuration backups from Unimus on the device Config tab',
            ],
            'token' => [
                'description' => 'Unimus API token',
                'help' => 'API token created in Unimus (Basic / read-only access is sufficient)',
            ],
            'url' => [
                'description' => 'Unimus URL',
                'help' => 'Base URL of your Unimus server, for example: http://unimus.example.com:8085',
            ],
        ],
        'unix-agent' => [
            'connection-timeout' => [
                'description' => 'Unix-agent connection timeout',
            ],
            'port' => [
                'description' => 'Default unix-agent port',
                'help' => 'Default port for the unix-agent (check_mk)',
            ],
            'read-timeout' => [
                'description' => 'Unix-agent read timeout',
            ],
        ],
        'update' => [
            'description' => 'Enable updates in ./daily.sh',
        ],
        'update_channel' => [
            'description' => 'Update Channel',
            'options' => [
                'master' => 'Daily',
                'release' => 'Monthly',
            ],
        ],
        'update_on_days' => [
            'description' => 'Only run updates on these days',
            'help' => 'If set, daily.sh runs code updates only when today matches one of these values: monday-sunday or mon-sun. Leave empty to allow updates every day.',
        ],
        'uptime_warning' => [
            'description' => 'Show Device as warning if Uptime below (seconds)',
            'help' => 'Shows a device as a warning if the uptime is below this value. The custom map status also uses this setting. 0 disables the warning. The default is 24h.',
        ],
        'web_mouseover' => [
            'description' => 'Enable mouseover',
            'help' => 'Enables the mouseover graphs in the web interface',
        ],
        'webui' => [
            'scheduled_maintenance_default_behavior' => [
                'description' => 'Default Behaviour',
                'help' => 'The default option for the Behavior field when you manage scheduled maintenance.',
            ],
            'alert_map_compact' => [
                'description' => 'Alert map compact view',
                'help' => 'Alert map view with small indicators',
            ],
            'alert_map_sort_status' => [
                'description' => 'Sort by status',
                'help' => 'Sort alerts by status',
            ],
            'alert_map_use_device_groups' => [
                'description' => 'Use device groups filter',
                'help' => 'Enable usage of device groups filter',
            ],
            'alert_map_box_size' => [
                'description' => 'Alert box width',
                'help' => 'Tile width in pixels for the box size in full view',
            ],
            'availability_map_box_size' => [
                'description' => 'Availability box width',
                'help' => 'Tile width in pixels for the box size in full view',
            ],
            'availability_map_compact' => [
                'description' => 'Availability map compact view',
                'help' => 'Availability map view with small indicators',
            ],
            'availability_map_sort_status' => [
                'description' => 'Sort by status',
                'help' => 'Sort devices and services by status',
            ],
            'availability_map_use_device_groups' => [
                'description' => 'Use device groups filter',
                'help' => 'Enable usage of device groups filter',
            ],
            'custom_css' => [
                'description' => 'Custom CSS',
                'help' => 'Add custom CSS to the web interface',
            ],
            'default_dashboard_id' => [
                'description' => 'Default dashboard',
                'help' => 'Global default dashboard_id for all users who do not have their own default set',
            ],
            'dynamic_graphs' => [
                'description' => 'Enable dynamic graphs',
                'help' => 'Enable dynamic graphs. Dynamic graphs support zoom and pan.',
            ],
            'global_search_result_limit' => [
                'description' => 'Set the max search result limit',
                'help' => 'Global search results limit',
            ],
            'global_search' => [
                'arp' => [
                    'description' => 'Global search ARP',
                    'help' => 'Search the ARP caches of your devices to find where devices are connected',
                ],
                'fdb' => [
                    'description' => 'Global search FDB entries',
                    'help' => 'Search the bridge forwarding tables of your devices to find where devices are connected',
                ],
                'eventlogs' => [
                    'description' => 'Global search event logs',
                    'help' => 'Find matching event logs in the global search results',
                ],
                'health' => [
                    'description' => 'Global search health',
                    'help' => 'Find matching health sensors in the global search results',
                ],
                'ports' => [
                    'description' => 'Global search ports',
                    'help' => 'Find matching ports in the global search results',
                ],
                'routing' => [
                    'description' => 'Global search route peers',
                    'help' => 'Find matching routing peers in the global search results',
                ],
            ],
            'graph_type' => [
                'description' => 'Set the graph type',
                'help' => 'Set the default graph type',
                'options' => [
                    'png' => 'PNG',
                    'svg' => 'SVG',
                ],
            ],
            'min_graph_height' => [
                'description' => 'Set the minimum graph height',
                'help' => 'Minimum Graph Height (default: 300)',
            ],
        ],
        'device_display_default' => [
            'description' => 'Default device display name template',
            'help' => 'Sets the default display name for all devices. You can override this per device. Hostname/IP shows the hostname or IP that the device was added with. sysName shows the sysName from SNMP. Hostname or sysName shows the hostname, or the sysName if the hostname is an IP.',
            'options' => [
                'hostname' => 'Hostname / IP',
                'sysName_fallback' => 'Hostname, fallback to sysName for IPs',
                'sysName' => 'sysName',
                'ip' => 'IP (from hostname IP or resolved)',
            ],
        ],
        'device_location_map_open' => [
            'description' => 'Location Map open',
            'help' => 'Location Map is shown by default',
        ],
        'device_location_map_show_devices' => [
            'description' => 'Show devices on location map',
            'help' => 'Show all devices on the location map when it is visible',
        ],
        'device_location_map_show_device_dependencies' => [
            'description' => 'Show devices dependecies on location map',
            'help' => 'Show links between devices on the location map based on parent dependencies',
        ],
        'device_stats_avg_factor' => [
            'description' => 'Averaging factor',
            'help' => 'A moving average is calculated with an exponential weighted moving average function. This factor controls how much the current value affects the average. Values closer to 1 make the average change more quickly.',
        ],
        'smokeping' => [
            'integration' => [
                'description' => 'Enable',
                'help' => 'Enable SmokePing integration',
            ],
            'dir' => [
                'description' => 'Path to RRDs',
                'help' => 'Full path to SmokePing RRDs',
            ],
            'pings' => [
                'description' => 'Pings',
                'help' => 'Number of pings configured in SmokePing',
            ],
            'url' => [
                'description' => 'URL to SmokePing',
                'help' => 'Full URL to the SmokePing GUI',
            ],
        ],
    ],
    'twofactor' => [
        'description' => 'Enable Two-Factor Auth',
        'help' => 'Enables the built-in Two-Factor authentication. You must set up each account to make it active.',
    ],
    'units' => [
        'days' => 'days',
        'ms' => 'ms',
        'seconds' => 'seconds',
        'percent' => '%',
    ],
    'validate' => [
        'boolean' => ':value is not a valid boolean',
        'color' => ':value is not a valid hex color code',
        'email' => ':value is not a valid email',
        'float' => ':value is not a float',
        'integer' => ':value is not an integer',
        'password' => 'The password is incorrect',
        'select' => ':value is not an allowed value',
        'text' => ':value is not allowed',
        'array' => 'Invalid format',
        'directory' => ':value is not a valid directory',
    ],
];
