<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | as the size rules. Feel free to tweak each of these messages here.
    |
    */

    // Librenms specific
    'alpha_space' => 'The :attribute can contain only letters, numbers, underscores, and spaces.',
    'ip_or_hostname' => 'The :attribute must be a valid IP address, network, or hostname.',
    'is_regex' => 'The :attribute is not a valid regular expression.',
    'array_keys_not_empty' => 'The :attribute contains empty array keys.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom' => [
        'attribute-name' => [

        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap our attribute placeholder
    | with something more reader friendly such as "E-Mail Address" instead
    | of "email". This simply helps us make our message more expressive.
    |
    */

    'attributes' => [],

    'results' => [
        'autofix' => 'Attempt to automatically fix',
        'fix' => 'Fix',
        'fixed' => 'The fix completed. Refresh to run the validations again.',
        'fetch_failed' => 'Failed to fetch validation results',
        'backend_failed' => 'Failed to load data from the backend. Run ./validate.php on the console to check.',
        'invalid_fixer' => 'Invalid Fixer',
        'show_all' => 'Show all',
        'show_less' => 'Show less',
        'validate' => 'Validate',
        'validating' => 'Validating',
        'skipped' => 'Skipped',
        'run' => 'Run',
    ],
    'validations' => [
        // Display names for validation groups
        'groups' => [
            'configuration' => 'Configuration',
            'database' => 'Database',
            'dependencies' => 'Dependencies',
            'disk' => 'Disk',
            'distributedpoller' => 'Distributed Poller',
            'mail' => 'Mail',
            'php' => 'PHP',
            'poller' => 'Poller',
            'programs' => 'Programs',
            'python' => 'Python',
            'rrd' => 'RRD',
            'scheduler' => 'Scheduler',
            'smokeping' => 'SmokePing',
            'snmp' => 'SNMP',
            'system' => 'System',
            'updates' => 'Updates',
            'user' => 'User',
            'webserver' => 'Web Server',
        ],
        'rrd' => [
            'CheckRrdVersion' => [
                'fail' => 'The rrdtool version :installed_version is too old. The minimum supported version is 1.5.5.',
                'fail_config' => 'The rrdtool_version :config_version that you specified is too old. The minimum supported version is 1.5.5.',
                'fix' => 'Either comment out or delete $config[\'rrdtool_version\'] = \':version\'; from your config.php file',
                'ok' => 'rrdtool version ok',
            ],
            'CheckRrdBackend' => [
                'fail_extension' => 'The rrd.backend setting is php-rrd, but the php-rrd extension is not loaded.',
                'fix_backend' => 'lnms config:set rrd.backend rrdtool',
                'ok' => 'RRD backend configuration ok',
            ],
            'CheckRrdcachedConnectivity' => [
                'fail_socket' => ':socket does not exist. The rrdcached connectivity test failed.',
                'fail_socket_connect' => 'Cannot connect to rrdcached socket :socket as user :user: :error',
                'fix_socket_connect' => 'Make sure rrdcached is running and the group :group can read and write the socket: rrdcached options "-s :group -m 0660" before -l (SOCKGROUP and SOCKMODE on Debian and Ubuntu)',
                'fail_port' => 'Cannot connect to rrdcached server :server on port :port',
                'ok' => 'Connected to rrdcached',
            ],
            'CheckRrdDirPermissions' => [
                'fail_root' => 'Your RRD directory is owned by root. Change the owner to a non-root user.',
                'fail_mode' => 'Your RRD directory is not set to 0775.',
                'ok' => 'rrd_dir is writable',
            ],
            'CheckRrdStep' => [
                'fail' => 'Some RRD files have the incorrect step. :bad/:total',
                'fail_bad_files' => 'Errors reading RRD files. :bad/:total',
                'list_bad_step_title' => 'RRD files with incorrect step',
                'list_bad_files_title' => 'Error running rrdinfo on files',
                'list_bad_step_item' => ':file: the step is :step, but it must be :target',
                'ok' => 'All :total RRD files have the correct step.',
                'timeout' => 'The RRD file check took too long and was skipped. Run :command to check and fix all rrd files.',
            ],
        ],
        'configuration' => [
            'CheckAuthLevels' => [
                'warn' => 'User roles are set with legacy level numbers. They still work, but please switch to roles. Users keep the same access.',
                'warn_unknown_level' => 'User roles are set with legacy level numbers, but some are not 1, 5 or 10 and can not be switched to roles. Change or remove them, then validate again.',
                'list' => 'Settings',
                'fix_config_php' => 'Add these lines to the end of config.php:',
                'fix_attribute' => 'Set sso.roles_attr to an attribute that contains role names (such as admin) instead of a level number. Your identity provider needs to send it.',
            ],
            'CheckDeprecatedOsDefinitions' => [
                'fail' => 'Local OS definition YAML files use removed port settings that are no longer read.',
                'list' => 'Files',
                'fix' => 'Update these OS definition files to use the ports.* settings (https://docs.librenms.org/Developing/os/Settings/#ignoring-interfaces):',
                'replace' => 'Replace :old with :new',
                'remove' => 'Remove :old (no longer used)',
            ],
            'CheckDeprecatedScripts' => [
                'warn' => 'Deprecated scripts are scheduled to run. These scripts will be removed in the next release.',
                'list' => 'Entries',
                'fix' => 'Replace :script with :command',
            ],
            'CheckLegacyTransports' => [
                'warn' => 'Local alert transports use the legacy deliverAlert() array interface. Support for it will be removed in a future release.',
                'list' => 'Transports',
                'fix' => 'Implement LibreNMS\Interfaces\Alert\AlertTransport and replace deliverAlert(array $alert_data) with deliver(AlertData $alert_data). See https://docs.librenms.org/Alerting/Creating-Transport/',
            ],
            'CheckDeprecatedSettings' => [
                'warn' => 'Deprecated settings are configured and no longer have any effect.',
                'list' => 'Settings',
                'step_rename' => 'Rename :old to :new:',
                'step_device_display' => 'Remove :setting. device_display_default (Global Settings > Web UI > Device Settings) has already replaced it:',
                'mail' => 'Switch from the old email alerting to Mail alert transports. The Contact Type of each transport sets who it emails.',
                'mail_transports' => 'In Alerts > Alert Transports, make sure you have a Mail transport for each of these Contact Types:',
                'mail_operations' => 'In Alerts > Operations, add those transports to the operations your alert rules use.',
                'mail_remove' => 'Remove the old settings:',
                'mail_unused' => 'Remove the old email alerting settings. They are not sending any emails:',
                'remove_config_php' => 'Remove :setting from config.php',
            ],
            'CheckRemovedSettings' => [
                'warn' => 'Removed settings are configured. Their values were migrated, so these old settings are unused and should be removed.',
                'list' => 'Settings',
                'step' => 'Remove :old. :new has already replaced it:',
                'remove_config_php' => 'Remove :setting from config.php',
            ],
        ],
        'scheduler' => [
            'legacy_timer' => 'Scheduler is using the old librenms-scheduler.timer. Migrate to librenms-scheduler.service so long-running tasks do not block the scheduler or get killed early.',
            'not_running' => 'Scheduler is not running',
        ],
        'smokeping' => [
            'smokepingdir_absolutepath_rrdcached' => 'Smokeping data directory must sit within the librenms rrd_dir where using rrdcached.  See https://docs.librenms.org/Extensions/Smokeping/#share-rrdcached-with-librenms for instructions on how to fix.',
        ],
        'snmp' => [
            'backend_ok' => 'SNMP backend configuration ok',
            'fail_extension' => 'The snmp.backend setting is phpsnmp, but the php-snmp extension is not loaded or you are not running PHP >= 8.6.',
            'fix_backend' => 'lnms config:set snmp.backend netsnmp',
            'fix_netsnmp' => 'Update net-snmp to version :required or newer.',
            'netsnmp_old' => 'net-snmp :version is older than :required. Text values may be read incorrectly, and a future version of LibreNMS will require net-snmp :required or newer.',
        ],
        'database' => [
            'CheckDatabaseConnected' => [
                'fail' => 'Unable to connect to database',
                'fail_connect' => 'Unable to connect to the database. Check that the database server runs and that the connection information is correct. Check DB_HOST, DB_PORT, and DB_NAME in the environment or in :env_file.',
                'fail_access' => 'The database is connected, but the user has no permission to access it. Run the SQL query to grant permissions. Change localhost to the local hostname if the database is remote.',
                'fail_auth' => 'The database credentials are incorrect. Check DB_USERNAME and DB_PASSWORD in the environment or in :env_file.',
                'ok' => 'Database Connected',
            ],
            'CheckDatabaseTableNamesCase' => [
                'fail' => 'You have lower_case_table_names set to 1 or true in mysql config.',
                'fix' => 'Set lower_case_table_names=0 in your mysql config file in the [mysqld] section.',
                'ok' => 'lower_case_table_names is enabled',
            ],
            'CheckDatabaseServerVersion' => [
                'fail' => ':server version :min is the minimum supported version as of :date.',
                'fix' => 'Update :server to a supported version, :suggested suggested.',
                'ok' => 'SQL Server meets minimum requirements',
            ],
            'CheckMysqlEngine' => [
                'fail' => 'Some tables do not use the recommended InnoDB engine. This can cause problems.',
                'tables' => 'Tables',
                'ok' => 'MySQL engine is optimal',
            ],
            'CheckSqlServerTime' => [
                'fail' => "Time between this server and the mysql database is off\n Mysql time :mysql_time\n PHP time :php_time",
                'ok' => 'MySQL and PHP time match',
            ],
            'CheckSchemaVersion' => [
                'fail_outdated' => 'Your database is out of date!',
                'fail_legacy_outdated' => 'Your database schema (:current) is older than the latest (:latest).',
                'fix_legacy_outdated' => 'Manually run ./daily.sh, and check for any errors.',
                'warn_extra_migrations' => 'Your database schema has extra migrations (:migrations). If you just switched from the daily release to the stable release, your database is between releases. The next release resolves this.',
                'warn_legacy_newer' => 'Your database schema (:current) is newer than expected (:latest). If you just switched from the daily release to the stable release, your database is between releases. The next release resolves this.',
                'ok' => 'Database Schema is current',
            ],
            'CheckSchemaCollation' => [
                'ok' => 'Database and column collations are correct',
            ],
        ],
        'distributedpoller' => [
            'CheckDistributedPollerEnabled' => [
                'ok' => 'Distributed Polling setting is enabled globally',
                'not_enabled' => 'You have not enabled distributed_poller',
                'not_enabled_globally' => 'You have not enabled distributed_poller globally',
            ],
            'CheckMemcached' => [
                'not_configured_host' => 'You have not configured distributed_poller_memcached_host',
                'not_configured_port' => 'You have not configured distributed_poller_memcached_port',
                'could_not_connect' => 'Could not connect to memcached server',
                'ok' => 'Connection to memcached is ok',
            ],
            'CheckRrdcached' => [
                'fail' => 'You have not enabled rrdcached',
            ],
        ],
        'poller' => [
            'CheckActivePoller' => [
                'fail' => 'The poller is not running. No poller ran in the last :interval seconds.',
                'both_fail' => 'The Dispatcher Service and the Python Wrapper were both active recently. This can cause double polling.',
                'ok' => 'Active pollers found',
            ],
            'CheckDispatcherService' => [
                'fail' => 'No active dispatcher nodes found',
                'ok' => 'Dispatcher Service is enabled',
                'nodes_down' => 'Some dispatcher nodes did not check in recently',
                'not_detected' => 'Dispatcher Service not detected',
                'warn' => 'The Dispatcher Service was used, but not recently',
            ],
            'CheckLegacySensorIncludes' => [
                'warn' => 'Legacy sensor include files are deprecated and support for them will be removed.',
                'fix' => 'Convert them to YAML sensor discovery, or to sensor code in the PHP class of the OS when YAML is not possible, then delete them. See https://docs.librenms.org/Developing/os/Health-Information/',
            ],
            'CheckLocking' => [
                'fail' => 'Caching server issue: :message',
                'ok' => 'Locks are functional',
            ],
            'CheckPythonWrapper' => [
                'fail' => 'No active python wrapper pollers found',
                'no_pollers' => 'No python wrapper pollers found',
                'cron_unread' => 'Could not read cron files',
                'ok' => 'Python poller wrapper is polling',
                'nodes_down' => 'Some poller nodes did not check in recently',
                'not_detected' => 'Python wrapper cron entry is not present',
            ],
            'CheckQueuePolling' => [
                'dispatch_stopped' => 'Polling work was last dispatched :time, check that the scheduler and the queue workers are running',
                'not_dispatched' => 'Polling work has not been dispatched in the last hour, check that the scheduler and the queue workers are running',
                'ok' => 'Polling work is being dispatched to the queue workers',
                'overdue' => 'Some devices have not been polled in over twice the polling interval',
                'overdue_fix' => 'Check Overdue Devices on the Pollers > Queues page, it shows whether a poll job is holding up each device',
            ],
            'CheckQueueWorkers' => [
                'behind' => 'Some queues are not keeping up, add workers or worker nodes for them',
                'nodes_down' => 'Some queue worker nodes did not check in recently',
                'not_running' => 'Queue workers are not running on any node, polling work is not being processed',
                'ok' => 'Queue workers are working all polling queues',
                'queue_driver' => 'Queue workers need a queue, the :driver queue driver runs jobs right away',
                'unavailable' => 'Could not read the queue worker status: :message',
                'unworked' => 'No queue workers for some queues, check the poller groups of each worker node',
            ],
            'CheckRedis' => [
                'bad_driver' => ':driver is in use for locking. Set CACHE_STORE=redis.',
                'ok' => 'Redis is functional (connection: :connection)',
                'unavailable' => 'Redis is unavailable (connection: :connection)',
            ],
            'CheckSchedules' => [
                'dispatcher_poll_fast' => 'Dispatcher service is set to poll faster than the RRD step.  This will cause unnecessary load on the server if you are not saving to other time series databases becuase the RRD fill cannot store data at the granularity of polling.',
                'dispatcher_poll_slow' => 'Dispatcher service is set to poll slower than the RRD step.  This can cause errors with graphs because the RRD file is expecting data more frequently. It is recommneded to set service_poller_frequency to null so polling frequency will match the RRD step.',
                'no_errors' => 'No errors found with polling frequencies.',
            ],
        ],
    ],
];
