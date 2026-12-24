<?php

namespace LibreNMS\Ports;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use Illuminate\Support\Facades\Log;

final readonly class PortFilter
{
    private const array FIELDS = ['ifDescr', 'ifName', 'ifAlias', 'ifType', 'ifOperStatus'];

    /** Enumerated values keep their case. */
    private const array CASE_SENSITIVE = ['ifType', 'ifOperStatus'];

    /** Skip new ports without a value for the port association mode */
    public bool $excludeUnmappable;

    private bool $excludeEmptyDescription;

    /** @var array<string, list<string>> */
    private array $included;

    /** @var array<string, list<string>> */
    private array $excluded;

    public function __construct(?string $os)
    {
        $this->excludeUnmappable = (bool) LibrenmsConfig::getOsSetting($os, 'ports.exclude.unmappable', LibrenmsConfig::get('ports.exclude.unmappable', false));
        $this->excludeEmptyDescription = (bool) LibrenmsConfig::getOsSetting($os, 'ports.exclude.empty_ifDescr', LibrenmsConfig::get('ports.exclude.empty_ifDescr', true));
        // An OS include list replaces the global one, an OS exclude list adds to it.
        $include = [];
        $exclude = [];
        foreach (self::FIELDS as $field) {
            $include[$field] = LibrenmsConfig::getOsSetting($os, "ports.include.$field", LibrenmsConfig::get("ports.include.$field", []));
            $exclude[$field] = [
                ...array_values((array) LibrenmsConfig::get("ports.exclude.$field", [])),
                ...array_values((array) LibrenmsConfig::getOsSetting($os, "ports.exclude.$field", [])),
            ];
        }
        $this->included = self::patterns($include);
        $this->excluded = self::patterns($exclude);
    }

    /**
     * @param  Port|array<string, mixed>  $port
     */
    public function accepts(Port|array $port): bool
    {
        $attributes = $port instanceof Port ? $port->getAttributes() : $port;
        if ((string) ($attributes['ifDescr'] ?? '') === '') {
            if ((string) ($attributes['ifAlias'] ?? '') === '' && (string) ($attributes['ifName'] ?? '') === '') {
                Log::debug('ignored: empty ifDescr, ifAlias and ifName');

                return false;
            }
            if ($this->excludeEmptyDescription) {
                Log::debug('ignored: empty ifDescr');

                return false;
            }
        }

        if (self::firstMatch($this->included, $attributes) !== null) {
            return true;
        }

        $excluded = self::firstMatch($this->excluded, $attributes);
        if ($excluded !== null) {
            [$field, $pattern] = $excluded;
            Log::debug("ignored by $field: " . ($attributes[$field] ?? '') . " (matched: $pattern)");

            return false;
        }

        return true;
    }

    /**
     * Values written as /regex/ are patterns, any other value matches as a substring.
     *
     * @param  array<array-key, mixed>  $settings
     * @return array<string, list<string>>
     */
    private static function patterns(array $settings): array
    {
        $patterns = [];
        foreach ($settings as $field => $values) {
            $flags = in_array($field, self::CASE_SENSITIVE, true) ? '' : 'i';
            foreach (array_unique(array_map(strval(...), (array) $values)) as $value) {
                if ($value === '') {
                    continue;
                }
                $pattern = preg_match('#^/.+/[a-zA-Z]*$#s', $value) ? $value . $flags : null;
                if ($pattern === null || @preg_match($pattern, '') === false) {
                    $pattern = '/' . preg_quote($value, '/') . "/$flags";
                }
                $patterns[$field][] = $pattern;
            }
        }

        return $patterns;
    }

    /**
     * @param  array<string, list<string>>  $patterns
     * @param  array<string, mixed>  $port
     * @return array{string, string}|null
     */
    private static function firstMatch(array $patterns, array $port): ?array
    {
        foreach ($patterns as $field => $fieldPatterns) {
            foreach ($fieldPatterns as $pattern) {
                if (preg_match($pattern, (string) ($port[$field] ?? ''))) {
                    return [$field, $pattern];
                }
            }
        }

        return null;
    }
}
