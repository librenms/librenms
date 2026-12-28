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

    private const array LEGACY_GLOBAL_DEFAULTS = [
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

    private const array OS_ARRAY_KEYS = [
        'bad_if', 'bad_if_regexp', 'bad_ifname_regexp', 'bad_ifalias_regexp',
        'bad_iftype', 'bad_ifoperstatus', 'good_if', 'bad_ifXEntry',
    ];

    private const array OS_KEYS = [
        ...self::OS_ARRAY_KEYS,
        'empty_ifdescr', 'ignore_unmapable_port', 'polling.selected_ports',
        'ifname', 'ifalias', 'ifindex',
    ];

    private const array REGEX_KEYS = [
        'bad_ifname_regexp' => 'ports.exclude.ifName',
        'bad_ifalias_regexp' => 'ports.exclude.ifAlias',
    ];

    private const array SUBSTRING_KEYS = [
        'bad_iftype' => 'ports.exclude.ifType',
        'bad_ifoperstatus' => 'ports.exclude.ifOperStatus',
    ];

    private const array BOOL_KEYS = [
        'ignore_unmapable_port' => 'ports.exclude.unmappable',
        'polling.selected_ports' => 'ports.selected_polling',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $osYamls = [];

    private bool $changed = false;

    public function up(): void
    {
        [$global, $byOs, $toDelete] = $this->loadDatabaseConfig();
        $this->mergeConfigPhp($global, $byOs);

        if ($global === [] && $byOs === [] && $toDelete === []) {
            return;
        }

        $this->migrateScope($global, '', self::LEGACY_GLOBAL_DEFAULTS);
        foreach ($byOs as $os => $osRows) {
            $this->migrateScope($osRows, "os.$os.", $this->legacyOsDefaults($os), isOs: true);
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
     * Evaluate legacy port keys in config.php so appends, replacements, and removals convert once into DB settings.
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
        foreach ([...self::LEGACY_GLOBAL_DEFAULTS, ...$global] as $key => $value) {
            Arr::set($seed, $key, $value);
        }

        /** @var array<string, array<string, mixed>> $osSeeds */
        $osSeeds = [];
        $osMap = $this->makeOsTracker($byOs, $osSeeds);
        $config = $seed;
        $config['os'] = $osMap;

        (static function (array &$config, string $file): void {
            try {
                @include $file;
            } catch (Throwable) {
            }
        })($config, $file);

        foreach (self::LEGACY_GLOBAL_DEFAULTS as $key => $default) {
            if (! Arr::has($config, $key)) {
                if (is_array($default)) {
                    $global[$key] = [];
                }
            } elseif (Arr::get($config, $key) !== Arr::get($seed, $key)) {
                $global[$key] = Arr::get($config, $key);
            }
        }

        $osEntries = $config['os'] instanceof ArrayAccess
            ? $osMap->data
            : (is_array($config['os'] ?? null) ? $config['os'] : []);

        foreach ($osEntries as $os => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $osName = (string) $os;
            $osSeed = $osSeeds[$osName] ?? $this->seedOsConfig($osName, $byOs[$osName] ?? []);
            $this->mergeOsConfigPhp($osName, $entry, $osSeed, $byOs);
        }
    }

    /**
     * @return array{array<string, mixed>, array<string, array<string, mixed>>, list<string>}
     */
    private function loadDatabaseConfig(): array
    {
        $query = DB::table('config')
            ->whereIn('config_name', array_keys(self::LEGACY_GLOBAL_DEFAULTS))
            ->orWhere('config_name', 'like', 'os.%');
        foreach (self::LEGACY_GLOBAL_DEFAULTS as $key => $default) {
            if (is_array($default)) {
                $query->orWhere('config_name', 'like', "$key.%");
            }
        }

        $global = [];
        $byOs = [];
        $toDelete = [];

        foreach ($query->orderBy('config_id')->pluck('config_value', 'config_name')->all() as $name => $rawValue) {
            $keyName = (string) $name;
            $parsed = $this->parseLegacyKey($keyName);
            if ($parsed === null) {
                continue;
            }

            [$os, $key, $child] = $parsed;
            $toDelete[] = $keyName;

            $decoded = $this->decode($rawValue);
            if ($decoded === null) {
                continue;
            }

            if ($os === null) {
                $this->assignConfigValue($global, $key, $child, $decoded, self::LEGACY_GLOBAL_DEFAULTS);
            } else {
                $byOs[$os] ??= [];
                $defaults = $child !== null ? $this->legacyOsDefaults($os) : [];
                $this->assignConfigValue($byOs[$os], $key, $child, $decoded, $defaults);
            }
        }

        return [$global, $byOs, $toDelete];
    }

    /**
     * Parse a config_name into [os|null, legacyKey, childKey|null], or null if not a legacy port key.
     *
     * @return array{?string, string, ?string}|null
     */
    private function parseLegacyKey(string $name): ?array
    {
        if (str_starts_with($name, 'os.')) {
            $parts = explode('.', $name, 3);
            if (count($parts) < 3 || $parts[1] === '') {
                return null;
            }
            [$_, $os, $rest] = $parts;
            $allowed = self::OS_KEYS;
            $arrayKeys = self::OS_ARRAY_KEYS;
        } else {
            $os = null;
            $rest = $name;
            $allowed = array_keys(self::LEGACY_GLOBAL_DEFAULTS);
            $arrayKeys = array_keys(array_filter(self::LEGACY_GLOBAL_DEFAULTS, is_array(...)));
        }

        if (in_array($rest, $allowed, true)) {
            return [$os, $rest, null];
        }

        if (str_contains($rest, '.')) {
            [$key, $child] = explode('.', $rest, 2);
            if ($child !== '' && in_array($key, $arrayKeys, true)) {
                return [$os, $key, $child];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $defaults
     */
    private function assignConfigValue(array &$target, string $key, ?string $child, mixed $value, array $defaults): void
    {
        if ($child === null) {
            $target[$key] = $value;

            return;
        }

        if (! array_key_exists($key, $target)) {
            $target[$key] = is_array($defaults[$key] ?? null) ? $defaults[$key] : [];
        } elseif (! is_array($target[$key])) {
            $target[$key] = [];
        }

        $target[$key][$child] = $value;
    }

    /**
     * @param  array<string, mixed>  $osConfig
     * @param  array<string, mixed>  $osSeed
     * @param  array<string, array<string, mixed>>  $byOs
     */
    private function mergeOsConfigPhp(string $os, array $osConfig, array $osSeed, array &$byOs): void
    {
        foreach (self::OS_KEYS as $key) {
            if (! Arr::has($osConfig, $key)) {
                if (Arr::has($osSeed, $key)) {
                    $byOs[$os][$key] = in_array($key, self::OS_ARRAY_KEYS, true) ? [] : false;
                }
            } elseif (! Arr::has($osSeed, $key) || Arr::get($osConfig, $key) !== Arr::get($osSeed, $key)) {
                $byOs[$os][$key] = Arr::get($osConfig, $key);
            }
        }
    }

    /**
     * Lazily seed each accessed OS with its legacy YAML defaults plus DB overrides as a plain array
     * so appends, array_diff, array_merge, isset, ?? and unset all see the previous runtime state.
     *
     * @param  array<string, array<string, mixed>>  $dbByOs
     * @param  array<string, array<string, mixed>>  $osSeeds
     * @return ArrayAccess<string, mixed>&object{data: array<string, mixed>}
     */
    private function makeOsTracker(array $dbByOs, array &$osSeeds): ArrayAccess
    {
        $seedFor = function (string $os) use ($dbByOs, &$osSeeds): array {
            return $osSeeds[$os] = $this->seedOsConfig($os, $dbByOs[$os] ?? []);
        };
        $hasOs = fn (string $os): bool => array_key_exists($os, $dbByOs) || is_file($this->osYamlPath($os));

        return new class($seedFor, $hasOs) implements ArrayAccess
        {
            /** @var array<string, mixed> */
            public array $data = [];

            /**
             * @param  Closure(string): array<string, mixed>  $seedFor
             * @param  Closure(string): bool  $hasOs
             */
            public function __construct(
                private readonly Closure $seedFor,
                private readonly Closure $hasOs,
            ) {}

            public function offsetExists(mixed $offset): bool
            {
                $key = (string) $offset;
                if (! array_key_exists($key, $this->data) && ($this->hasOs)($key)) {
                    $this->data[$key] = ($this->seedFor)($key);
                }

                return array_key_exists($key, $this->data);
            }

            public function &offsetGet(mixed $offset): mixed
            {
                $key = (string) $offset;
                if (! array_key_exists($key, $this->data)) {
                    $this->data[$key] = ($this->seedFor)($key);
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
        };
    }

    /**
     * @param  array<string, mixed>  $dbRows
     * @return array<string, mixed>
     */
    private function seedOsConfig(string $os, array $dbRows): array
    {
        $data = [];
        foreach ([...$this->legacyOsDefaults($os), ...$dbRows] as $key => $value) {
            if ($key === 'label_source') {
                continue;
            }
            Arr::set($data, $key, $value);
        }

        return $data;
    }

    /**
     * Load legacy-shaped defaults for one OS lazily from its built-in YAML `ports:` block.
     *
     * @return array<string, mixed>
     */
    private function legacyOsDefaults(string $os): array
    {
        if (array_key_exists($os, $this->osYamls)) {
            return $this->osYamls[$os];
        }

        $tree = ['ports' => $this->readOsYamlPorts($os)];
        $defaults = [];

        $ifDescr = $this->toStringList(Arr::get($tree, 'ports.exclude.ifDescr', []));
        $substrings = array_values(array_filter($ifDescr, fn (string $v): bool => ! $this->isRegex($v)));
        $regexes = array_values(array_filter($ifDescr, $this->isRegex(...)));
        if ($substrings !== []) {
            $defaults['bad_if'] = $substrings;
        }
        if ($regexes !== []) {
            $defaults['bad_if_regexp'] = $regexes;
        }

        foreach ([
            ...self::REGEX_KEYS,
            ...self::SUBSTRING_KEYS,
            'good_if' => 'ports.include.ifDescr',
            'bad_ifXEntry' => 'ports.ifXTable.broken_hardware',
        ] as $old => $new) {
            if (Arr::has($tree, $new)) {
                $defaults[$old] = Arr::get($tree, $new);
            }
        }

        foreach (self::BOOL_KEYS as $old => $new) {
            if (Arr::has($tree, $new)) {
                $defaults[$old] = (bool) Arr::get($tree, $new);
            }
        }

        if (Arr::has($tree, 'ports.exclude.empty_ifDescr')) {
            $defaults['empty_ifdescr'] = ! (bool) Arr::get($tree, 'ports.exclude.empty_ifDescr');
        }

        if (Arr::has($tree, 'ports.label.source')) {
            $labelSource = Arr::get($tree, 'ports.label.source');
            $defaults['label_source'] = $labelSource;
            $legacyFlag = match ($labelSource) {
                'ifName' => 'ifname',
                'ifAlias' => 'ifalias',
                ['ifDescr', 'ifIndex'] => 'ifindex',
                default => null,
            };
            if ($legacyFlag !== null) {
                $defaults[$legacyFlag] = true;
            }
        }

        return $this->osYamls[$os] = $defaults;
    }

    /**
     * @return array<string, mixed>
     */
    private function readOsYamlPorts(string $os): array
    {
        $yamlPath = $this->osYamlPath($os);
        if (! is_file($yamlPath)) {
            return [];
        }

        try {
            $parsed = Yaml::parseFile($yamlPath);
        } catch (ParseException) {
            return [];
        }

        return is_array($parsed) && is_array($parsed['ports'] ?? null) ? $parsed['ports'] : [];
    }

    private function osYamlPath(string $os): string
    {
        return resource_path("definitions/os_detection/$os.yaml");
    }

    /**
     * @param  array<string, mixed>  $rows
     * @param  array<string, mixed>  $legacyDefaults
     */
    private function migrateScope(array $rows, string $prefix, array $legacyDefaults, bool $isOs = false): void
    {
        if (array_key_exists('bad_if', $rows) || array_key_exists('bad_if_regexp', $rows)) {
            $defaultSubstrings = $this->toStringList($legacyDefaults['bad_if'] ?? []);
            $defaultRegexes = $this->toStringList($legacyDefaults['bad_if_regexp'] ?? []);
            $default = array_values(array_unique([...$defaultSubstrings, ...$defaultRegexes]));

            $substrings = array_key_exists('bad_if', $rows) ? $this->convertSubstrings($rows['bad_if']) : $defaultSubstrings;
            $regexes = array_key_exists('bad_if_regexp', $rows) ? $this->convertRegexes($rows['bad_if_regexp']) : $defaultRegexes;

            $this->writeIfChanged("{$prefix}ports.exclude.ifDescr", array_values(array_unique([...$substrings, ...$regexes])), $default);
        }

        foreach (self::REGEX_KEYS as $old => $new) {
            if (array_key_exists($old, $rows)) {
                $this->writeIfChanged("$prefix$new", $this->convertRegexes($rows[$old]), $this->toStringList($legacyDefaults[$old] ?? []));
            }
        }

        foreach (self::SUBSTRING_KEYS as $old => $new) {
            if (array_key_exists($old, $rows)) {
                $this->writeIfChanged("$prefix$new", $this->convertSubstrings($rows[$old]), $this->toStringList($legacyDefaults[$old] ?? []));
            }
        }

        if (array_key_exists('good_if', $rows)) {
            $default = array_key_exists('good_if', $legacyDefaults) ? $this->toStringList($legacyDefaults['good_if']) : null;
            $this->writeIfChanged("{$prefix}ports.include.ifDescr", $this->convertSubstrings($rows['good_if']), $default);
        }

        if (array_key_exists('empty_ifdescr', $rows)) {
            $default = array_key_exists('empty_ifdescr', $legacyDefaults) ? ! (bool) $legacyDefaults['empty_ifdescr'] : null;
            $this->writeIfChanged("{$prefix}ports.exclude.empty_ifDescr", ! (bool) $rows['empty_ifdescr'], $default);
        }

        foreach (self::BOOL_KEYS as $old => $new) {
            if (array_key_exists($old, $rows)) {
                $default = array_key_exists($old, $legacyDefaults) ? (bool) $legacyDefaults[$old] : null;
                $this->writeIfChanged("$prefix$new", (bool) $rows[$old], $default);
            }
        }

        if ($isOs) {
            $this->migrateOsSettings($rows, $prefix, $legacyDefaults);
        } else {
            $this->migrateGlobalSettings($rows, $legacyDefaults);
        }
    }

    /**
     * @param  array<string, mixed>  $rows
     * @param  array<string, mixed>  $legacyDefaults
     */
    private function migrateOsSettings(array $rows, string $prefix, array $legacyDefaults): void
    {
        if (array_key_exists('bad_ifXEntry', $rows)) {
            $value = array_values(array_unique($this->toStringList($rows['bad_ifXEntry'])));
            $this->writeIfChanged("{$prefix}ports.ifXTable.broken_hardware", $value, $this->toStringList($legacyDefaults['bad_ifXEntry'] ?? []));
        }

        if (array_key_exists('ifname', $rows) || array_key_exists('ifalias', $rows) || array_key_exists('ifindex', $rows)) {
            $this->writeIfChanged(
                "{$prefix}ports.label.source",
                $this->resolveLabelSource($rows, $legacyDefaults),
                $legacyDefaults['label_source'] ?? 'ifDescr',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $rows
     * @param  array<string, mixed>  $legacyDefaults
     */
    private function migrateGlobalSettings(array $rows, array $legacyDefaults): void
    {
        $map = [
            'rrdtool_tune' => ['ports.rrd_tune', fn (mixed $v): bool => filter_var($v, FILTER_VALIDATE_BOOLEAN)],
            'default_port_group' => ['ports.default_group', intval(...)],
            'port_descr_parser' => ['ports.description_parser', strval(...)],
            'rewrite_if' => ['ports.label.rewrite', fn (mixed $v): array => (array) $v],
            'rewrite_if_regexp' => ['ports.label.rewrite_regexp', fn (mixed $v): array => (array) $v],
        ];

        foreach ($map as $old => [$new, $cast]) {
            if (array_key_exists($old, $rows)) {
                $this->writeIfChanged($new, $cast($rows[$old]), $legacyDefaults[$old]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $rows
     * @param  array<string, mixed>  $legacyDefaults
     * @return string|list<string>
     */
    private function resolveLabelSource(array $rows, array $legacyDefaults): string|array
    {
        $enabled = fn (string $key): bool => array_key_exists($key, $rows)
            ? (bool) $rows[$key]
            : (bool) ($legacyDefaults[$key] ?? false);

        if ($enabled('ifname')) {
            return 'ifName';
        }
        if ($enabled('ifalias')) {
            return 'ifAlias';
        }
        if ($enabled('ifindex')) {
            return ['ifDescr', 'ifIndex'];
        }

        return 'ifDescr';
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
    private function toStringList(mixed $values): array
    {
        return array_values(array_map(strval(...), (array) $values));
    }

    /**
     * @return list<string>
     */
    private function convertSubstrings(mixed $values): array
    {
        return array_values(array_unique(array_map(
            $this->escapeRegexLookalike(...),
            $this->toStringList($values),
        )));
    }

    /**
     * @return list<string>
     */
    private function convertRegexes(mixed $values): array
    {
        return array_values(array_unique(array_map(
            $this->normalizeRegex(...),
            $this->toStringList($values),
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
