<?php

use App\Facades\LibrenmsConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

return new class extends Migration
{
    public ?string $configPhpPath = null;

    private const string APPEND_SENTINEL = '__librenms_v1_append_sentinel__';

    private const array V1_GLOBAL_DEFAULTS = [
        'bad_if' => [
            'voip-null', 'virtual-', 'unrouted', 'eobc', 'lp0', '-atm', 'faith0',
            'container', 'async', 'plip', '-physical', 'bluetooth', 'isatap',
            'ras', 'qos', 'span rp', 'span sp', 'sslvpn', 'pppoe-', 'irtual',
        ],
        'bad_if_regexp' => ['/^ng[0-9]+$/', '/^sl[0-9]/'],
        'bad_ifname_regexp' => [],
        'bad_ifalias_regexp' => [],
        'bad_iftype' => [
            'voiceEncap', 'voiceFXO', 'voiceFXS', 'voiceOverAtm', 'voiceOverFrameRelay',
            'voiceOverIp', 'ds0', 'ds1', 'ds3', 'sonet', 'atmSubInterface', 'aal5', 'mpls',
        ],
        'bad_ifoperstatus' => ['notPresent'],
        'good_if' => [],
        'empty_ifdescr' => false,
        'ignore_unmapable_port' => false,
        'default_port_group' => 0,
        'port_descr_parser' => 'includes/port-descr-parser.inc.php',
        'rewrite_if' => [],
        'rewrite_if_regexp' => ['/^cpu interface/' => 'Mgmt'],
        'polling.selected_ports' => false,
        'rrdtool_tune' => false,
    ];

    private const array GLOBAL_ARRAY_KEYS = [
        'bad_if',
        'bad_if_regexp',
        'bad_ifname_regexp',
        'bad_ifalias_regexp',
        'bad_iftype',
        'bad_ifoperstatus',
        'good_if',
        'rewrite_if',
        'rewrite_if_regexp',
    ];

    private const array OS_ARRAY_KEYS = [
        'bad_if',
        'bad_if_regexp',
        'bad_ifname_regexp',
        'bad_ifalias_regexp',
        'bad_iftype',
        'bad_ifoperstatus',
        'good_if',
        'bad_ifXEntry',
    ];

    private const array OS_KEYS = [
        ...self::OS_ARRAY_KEYS,
        'empty_ifdescr',
        'ignore_unmapable_port',
        'polling.selected_ports',
        'ifname',
        'ifalias',
        'ifindex',
    ];

    private const string GLOBAL_CHILD_PATTERN = '/^(bad_if|bad_if_regexp|bad_ifname_regexp|bad_ifalias_regexp|bad_iftype|bad_ifoperstatus|good_if|rewrite_if|rewrite_if_regexp)\.(.+)$/';

    private const string OS_KEY_PATTERN = '/^os\.([^.]+)\.(bad_if|bad_if_regexp|bad_ifname_regexp|bad_ifalias_regexp|bad_iftype|bad_ifoperstatus|good_if|empty_ifdescr|ignore_unmapable_port|bad_ifXEntry|polling\.selected_ports|ifname|ifalias|ifindex)(?:\.(.+))?$/';

    /** @var array<string, array<string, mixed>> */
    private array $osYamls = [];

    private bool $changed = false;

    public function up(): void
    {
        $globalKeys = array_keys(self::V1_GLOBAL_DEFAULTS);
        $query = DB::table('config')
            ->whereIn('config_name', $globalKeys)
            ->orWhere('config_name', 'like', 'os.%');
        foreach (self::GLOBAL_ARRAY_KEYS as $arrayKey) {
            $query->orWhere('config_name', 'like', "$arrayKey.%");
        }
        $rawRows = $query->orderBy('config_id')->pluck('config_value', 'config_name')->all();

        $global = [];
        $byOs = [];
        $toDelete = [];

        foreach ($rawRows as $name => $rawValue) {
            $keyName = (string) $name;
            if (in_array($keyName, $globalKeys, true)) {
                $toDelete[] = $keyName;
                $decoded = $this->decode($rawValue);
                if ($decoded !== null) {
                    $global[$keyName] = $decoded;
                }
            } elseif (preg_match(self::GLOBAL_CHILD_PATTERN, $keyName, $matches)) {
                $toDelete[] = $keyName;
                $decoded = $this->decode($rawValue);
                if ($decoded !== null) {
                    $global[$matches[1]] = is_array($global[$matches[1]] ?? null) ? $global[$matches[1]] : [];
                    $global[$matches[1]][$matches[2]] = $decoded;
                }
            } elseif (preg_match(self::OS_KEY_PATTERN, $keyName, $matches)) {
                $hasChild = isset($matches[3]);
                if ($hasChild && ! in_array($matches[2], self::OS_ARRAY_KEYS, true)) {
                    continue;
                }
                $toDelete[] = $keyName;
                $decoded = $this->decode($rawValue);
                if ($decoded !== null) {
                    if ($hasChild) {
                        $byOs[$matches[1]][$matches[2]] = is_array($byOs[$matches[1]][$matches[2]] ?? null) ? $byOs[$matches[1]][$matches[2]] : [];
                        $byOs[$matches[1]][$matches[2]][$matches[3]] = $decoded;
                    } else {
                        $byOs[$matches[1]][$matches[2]] = $decoded;
                    }
                }
            }
        }

        $this->mergeConfigPhp($global, $byOs);

        if ($global === [] && $byOs === [] && $toDelete === []) {
            return;
        }

        $this->migrateScope($global, '', self::V1_GLOBAL_DEFAULTS);

        foreach ($byOs as $os => $osRows) {
            $this->migrateScope($osRows, "os.$os.", $this->osV1Defaults($os), isOs: true);
        }

        if ($toDelete !== []) {
            DB::table('config')->whereIn('config_name', $toDelete)->delete();
            $this->changed = true;
        }

        if ($this->changed) {
            LibrenmsConfig::invalidateCache();
        }
    }

    /**
     * Evaluate legacy port keys in config.php so appends (`[]=`), replacements (`=`),
     * and removals (`array_diff`) convert once into database settings.
     *
     * @param  array<string, mixed>  $global
     * @param  array<string, array<string, mixed>>  $byOs
     */
    private function mergeConfigPhp(array &$global, array &$byOs): void
    {
        $file = $this->configPhpPath ?? base_path('config.php');
        if (! is_file($file)) {
            return;
        }

        $seed = ['install_dir' => base_path()];
        foreach (self::V1_GLOBAL_DEFAULTS as $key => $value) {
            Arr::set($seed, $key, $value);
        }
        foreach ($global as $key => $value) {
            Arr::set($seed, $key, $value);
        }

        $osMap = $this->makeOsTracker($byOs);
        $config = $seed;
        $config['os'] = $osMap;

        (static function (array &$config, string $file): void {
            @include $file;
        })($config, $file);

        foreach (array_keys(self::V1_GLOBAL_DEFAULTS) as $key) {
            if (! Arr::has($config, $key)) {
                if (in_array($key, self::GLOBAL_ARRAY_KEYS, true)) {
                    $global[$key] = [];
                }
            } elseif (Arr::get($config, $key) !== Arr::get($seed, $key)) {
                $global[$key] = Arr::get($config, $key);
            }
        }

        $osEntries = $config['os'] instanceof ArrayAccess ? $osMap->entries : (is_array($config['os'] ?? null) ? $config['os'] : []);

        foreach ($osEntries as $os => $entry) {
            $osName = (string) $os;
            $osConfig = is_array($entry) ? $entry : (is_object($entry) && isset($entry->data) && is_array($entry->data) ? $entry->data : []);

            foreach (self::OS_KEYS as $key) {
                if (! Arr::has($osConfig, $key)) {
                    continue;
                }

                $value = Arr::get($osConfig, $key);
                if (is_array($value) && in_array(self::APPEND_SENTINEL, $value, true)) {
                    $appended = array_values(array_filter($value, fn ($item): bool => $item !== self::APPEND_SENTINEL));
                    if ($appended === []) {
                        continue;
                    }
                    $osDefaults = $this->osV1Defaults($osName);
                    $byOs[$osName][$key] = [...(array) ($osDefaults[$key] ?? []), ...$appended];
                } elseif (! array_key_exists($key, $byOs[$osName] ?? []) || $value !== $byOs[$osName][$key]) {
                    $byOs[$osName][$key] = $value;
                }
            }
        }
    }

    /**
     * Track per-OS writes in config.php and tag `[]=` appends on OS array keys with a sentinel
     * so we can tell an append apart from a full replacement without preloading all OS YAMLs.
     *
     * @param  array<string, array<string, mixed>>  $dbByOs
     * @return ArrayAccess<string, mixed>&object{entries: array<string, mixed>}
     */
    private function makeOsTracker(array $dbByOs): ArrayAccess
    {
        $sentinel = self::APPEND_SENTINEL;
        $arrayKeys = self::OS_ARRAY_KEYS;

        $makeBag = (static fn (array $initial = []): ArrayAccess => new class($initial, $sentinel, $arrayKeys) implements ArrayAccess
        {
            /**
             * @param  array<string, mixed>  $data
             * @param  list<string>  $arrayKeys
             */
            public function __construct(
                public array $data,
                private readonly string $sentinel,
                private readonly array $arrayKeys,
            ) {}

            public function offsetExists(mixed $offset): bool
            {
                return array_key_exists((string) $offset, $this->data);
            }

            public function &offsetGet(mixed $offset): mixed
            {
                $key = (string) $offset;
                if (! array_key_exists($key, $this->data)) {
                    $this->data[$key] = in_array($key, $this->arrayKeys, true) ? [$this->sentinel] : [];
                }

                return $this->data[$key];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->data[(string) $offset] = $value;
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->data[(string) $offset]);
            }
        });

        $initialEntries = [];
        foreach ($dbByOs as $os => $rows) {
            $bagData = [];
            foreach ($rows as $key => $value) {
                Arr::set($bagData, $key, $value);
            }
            $initialEntries[$os] = $makeBag($bagData);
        }

        return new class($initialEntries, $makeBag) implements ArrayAccess
        {
            /**
             * @param  array<string, mixed>  $entries
             * @param  Closure(array<string, mixed>=): ArrayAccess<string, mixed>  $factory
             */
            public function __construct(
                public array $entries,
                private readonly Closure $factory,
            ) {}

            public function offsetExists(mixed $offset): bool
            {
                return array_key_exists((string) $offset, $this->entries);
            }

            public function &offsetGet(mixed $offset): mixed
            {
                $key = (string) $offset;
                if (! array_key_exists($key, $this->entries)) {
                    $this->entries[$key] = ($this->factory)();
                }

                return $this->entries[$key];
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->entries[(string) $offset] = $value;
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->entries[(string) $offset]);
            }
        };
    }

    /**
     * Load v1-shaped defaults for one OS lazily from its built-in YAML `ports:` block.
     *
     * @return array<string, mixed>
     */
    private function osV1Defaults(string $os): array
    {
        if (! array_key_exists($os, $this->osYamls)) {
            $yamlPath = resource_path("definitions/os_detection/$os.yaml");
            $ports = [];
            if (is_file($yamlPath)) {
                try {
                    $parsed = Yaml::parseFile($yamlPath);
                    if (is_array($parsed) && is_array($parsed['ports'] ?? null)) {
                        $ports = $parsed['ports'];
                    }
                } catch (ParseException) {
                    $ports = [];
                }
            }

            $defaults = [];
            $ifDescr = array_map(strval(...), (array) Arr::get($ports, 'exclude.ifDescr', []));
            $substrings = array_values(array_filter($ifDescr, fn (string $v): bool => ! $this->isRegex($v)));
            $regexes = array_values(array_filter($ifDescr, $this->isRegex(...)));
            if ($substrings !== []) {
                $defaults['bad_if'] = $substrings;
            }
            if ($regexes !== []) {
                $defaults['bad_if_regexp'] = $regexes;
            }
            foreach ([
                'exclude.ifName' => 'bad_ifname_regexp',
                'exclude.ifAlias' => 'bad_ifalias_regexp',
                'exclude.ifType' => 'bad_iftype',
                'exclude.ifOperStatus' => 'bad_ifoperstatus',
                'include.ifDescr' => 'good_if',
                'ifXTable.broken_hardware' => 'bad_ifXEntry',
            ] as $new => $old) {
                if (Arr::has($ports, $new)) {
                    $defaults[$old] = Arr::get($ports, $new);
                }
            }
            if (Arr::has($ports, 'exclude.empty_ifDescr')) {
                $defaults['empty_ifdescr'] = ! (bool) Arr::get($ports, 'exclude.empty_ifDescr');
            }
            if (Arr::has($ports, 'exclude.unmappable')) {
                $defaults['ignore_unmapable_port'] = (bool) Arr::get($ports, 'exclude.unmappable');
            }
            if (Arr::has($ports, 'selected_polling')) {
                $defaults['polling.selected_ports'] = (bool) Arr::get($ports, 'selected_polling');
            }
            if (Arr::has($ports, 'label.source')) {
                $labelSource = Arr::get($ports, 'label.source');
                $defaults['label_source'] = $labelSource;
                if ($labelSource === 'ifName') {
                    $defaults['ifname'] = true;
                } elseif ($labelSource === 'ifAlias') {
                    $defaults['ifalias'] = true;
                } elseif ($labelSource === ['ifDescr', 'ifIndex']) {
                    $defaults['ifindex'] = true;
                }
            }

            $this->osYamls[$os] = $defaults;
        }

        return $this->osYamls[$os];
    }

    /**
     * @param  array<string, mixed>  $rows
     * @param  array<string, mixed>  $v1Defaults
     */
    private function migrateScope(array $rows, string $prefix, array $v1Defaults, bool $isOs = false): void
    {
        if (array_key_exists('bad_if', $rows) || array_key_exists('bad_if_regexp', $rows)) {
            $defaultSubstrings = array_map(strval(...), (array) ($v1Defaults['bad_if'] ?? []));
            $defaultRegexes = array_map(strval(...), (array) ($v1Defaults['bad_if_regexp'] ?? []));
            $default = array_values(array_unique([...$defaultSubstrings, ...$defaultRegexes]));

            $substrings = array_key_exists('bad_if', $rows) ? $this->convertSubstrings($rows['bad_if']) : $defaultSubstrings;
            $regexes = array_key_exists('bad_if_regexp', $rows) ? $this->convertRegexes($rows['bad_if_regexp']) : $defaultRegexes;

            $this->writeIfChanged("{$prefix}ports.exclude.ifDescr", array_values(array_unique([...$substrings, ...$regexes])), $default);
        }

        foreach ([
            'bad_ifname_regexp' => 'ports.exclude.ifName',
            'bad_ifalias_regexp' => 'ports.exclude.ifAlias',
        ] as $old => $new) {
            if (array_key_exists($old, $rows)) {
                $default = array_map(strval(...), (array) ($v1Defaults[$old] ?? []));
                $this->writeIfChanged("$prefix$new", $this->convertRegexes($rows[$old]), $default);
            }
        }

        foreach ([
            'bad_iftype' => 'ports.exclude.ifType',
            'bad_ifoperstatus' => 'ports.exclude.ifOperStatus',
        ] as $old => $new) {
            if (array_key_exists($old, $rows)) {
                $default = array_map(strval(...), (array) ($v1Defaults[$old] ?? []));
                $this->writeIfChanged("$prefix$new", $this->convertSubstrings($rows[$old]), $default);
            }
        }

        if (array_key_exists('good_if', $rows)) {
            $default = array_key_exists('good_if', $v1Defaults) ? array_map(strval(...), (array) $v1Defaults['good_if']) : null;
            $this->writeIfChanged("{$prefix}ports.include.ifDescr", $this->convertSubstrings($rows['good_if']), $default);
        }

        if (array_key_exists('empty_ifdescr', $rows)) {
            $default = array_key_exists('empty_ifdescr', $v1Defaults) ? ! (bool) $v1Defaults['empty_ifdescr'] : null;
            $this->writeIfChanged("{$prefix}ports.exclude.empty_ifDescr", ! (bool) $rows['empty_ifdescr'], $default);
        }

        if (array_key_exists('ignore_unmapable_port', $rows)) {
            $default = array_key_exists('ignore_unmapable_port', $v1Defaults) ? (bool) $v1Defaults['ignore_unmapable_port'] : null;
            $this->writeIfChanged("{$prefix}ports.exclude.unmappable", (bool) $rows['ignore_unmapable_port'], $default);
        }

        if (array_key_exists('polling.selected_ports', $rows)) {
            $default = array_key_exists('polling.selected_ports', $v1Defaults) ? (bool) $v1Defaults['polling.selected_ports'] : null;
            $this->writeIfChanged("{$prefix}ports.selected_polling", (bool) $rows['polling.selected_ports'], $default);
        }

        if ($isOs) {
            if (array_key_exists('bad_ifXEntry', $rows)) {
                $default = array_map(strval(...), (array) ($v1Defaults['bad_ifXEntry'] ?? []));
                $value = array_values(array_unique(array_map(strval(...), (array) $rows['bad_ifXEntry'])));
                $this->writeIfChanged("{$prefix}ports.ifXTable.broken_hardware", $value, $default);
            }

            if (array_key_exists('ifname', $rows) || array_key_exists('ifalias', $rows) || array_key_exists('ifindex', $rows)) {
                $ifname = array_key_exists('ifname', $rows) ? (bool) $rows['ifname'] : (bool) ($v1Defaults['ifname'] ?? false);
                $ifalias = array_key_exists('ifalias', $rows) ? (bool) $rows['ifalias'] : (bool) ($v1Defaults['ifalias'] ?? false);
                $ifindex = array_key_exists('ifindex', $rows) ? (bool) $rows['ifindex'] : (bool) ($v1Defaults['ifindex'] ?? false);

                if ($ifname) {
                    $source = 'ifName';
                } elseif ($ifalias) {
                    $source = 'ifAlias';
                } elseif ($ifindex) {
                    $source = ['ifDescr', 'ifIndex'];
                } else {
                    $source = 'ifDescr';
                }

                $this->writeIfChanged("{$prefix}ports.label.source", $source, $v1Defaults['label_source'] ?? 'ifDescr');
            }

            return;
        }

        if (array_key_exists('rrdtool_tune', $rows)) {
            $this->writeIfChanged('ports.rrd_tune', (bool) $rows['rrdtool_tune'], $v1Defaults['rrdtool_tune']);
        }

        if (array_key_exists('default_port_group', $rows)) {
            $this->writeIfChanged('ports.default_group', (int) $rows['default_port_group'], $v1Defaults['default_port_group']);
        }

        if (array_key_exists('port_descr_parser', $rows)) {
            $this->writeIfChanged('ports.description_parser', (string) $rows['port_descr_parser'], $v1Defaults['port_descr_parser']);
        }

        if (array_key_exists('rewrite_if', $rows)) {
            $this->writeIfChanged('ports.label.rewrite', (array) $rows['rewrite_if'], $v1Defaults['rewrite_if']);
        }

        if (array_key_exists('rewrite_if_regexp', $rows)) {
            $this->writeIfChanged('ports.label.rewrite_regexp', (array) $rows['rewrite_if_regexp'], $v1Defaults['rewrite_if_regexp']);
        }
    }

    private function writeIfChanged(string $setting, mixed $value, mixed $default): void
    {
        if ($value === $default || DB::table('config')->where('config_name', $setting)->exists()) {
            return;
        }

        DB::table('config')->insert([
            'config_name' => $setting,
            'config_value' => json_encode($value, JSON_UNESCAPED_SLASHES),
        ]);
        $this->changed = true;
    }

    private function decode(mixed $rawValue): mixed
    {
        $decoded = json_decode((string) $rawValue, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * @return list<string>
     */
    private function convertSubstrings(mixed $values): array
    {
        return array_values(array_unique(array_map(
            fn ($v): string => $this->escapeRegexLookalike((string) $v),
            (array) $values
        )));
    }

    /**
     * @return list<string>
     */
    private function convertRegexes(mixed $values): array
    {
        return array_values(array_unique(array_map(
            fn ($v): string => $this->normalizeRegex((string) $v),
            (array) $values
        )));
    }

    private function isRegex(string $value): bool
    {
        return (bool) preg_match('#^/.+/[a-zA-Z]*$#s', $value);
    }

    private function escapeRegexLookalike(string $value): string
    {
        return $this->isRegex($value) ? '/' . preg_quote($value, '/') . '/' : $value;
    }

    private function normalizeRegex(string $pattern): string
    {
        if ($this->isRegex($pattern) || strlen($pattern) < 3) {
            return $pattern;
        }

        $open = $pattern[0];
        $close = match ($open) {
            '(' => ')',
            '{' => '}',
            '[' => ']',
            '<' => '>',
            default => $open,
        };

        $end = strrpos($pattern, $close);
        if ($end === false || $end < 2) {
            return $pattern;
        }

        $flags = substr($pattern, $end + 1);
        if (! preg_match('/^[a-zA-Z]*$/', $flags)) {
            return $pattern;
        }

        $body = substr($pattern, 1, $end - 1);
        $escaped = preg_replace_callback('/\\\\.|\//s', fn (array $m): string => $m[0] === '/' ? '\\/' : $m[0], $body);
        $rewritten = "/$escaped/$flags";

        return @preg_match($rewritten, '') !== false ? $rewritten : $pattern;
    }
};
