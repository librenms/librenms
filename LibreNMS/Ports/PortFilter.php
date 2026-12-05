<?php

namespace LibreNMS\Ports;

use App\Facades\LibrenmsConfig;

final readonly class PortFilter
{
    /** The global settings keep their version 1 names. */
    private const array GLOBAL_EXCLUDE = [
        'ifDescr' => ['bad_if', 'bad_if_regexp'],
        'ifName' => ['bad_ifname_regexp'],
        'ifAlias' => ['bad_ifalias_regexp'],
        'ifType' => ['bad_iftype'],
        'ifOperStatus' => ['bad_ifoperstatus'],
    ];

    /** Enumerated values keep their case. */
    private const array CASE_SENSITIVE = ['ifType', 'ifOperStatus'];

    private bool $excludeEmptyDescription;

    /** @var array<string, list<string>> */
    private array $included;

    /** @var array<string, list<string>> */
    private array $excluded;

    public function __construct(?string $os)
    {
        $this->excludeEmptyDescription = (bool) LibrenmsConfig::getOsSetting($os, 'ports.exclude.empty_ifDescr', ! LibrenmsConfig::get('empty_ifdescr', false));
        // An OS include replaces the global one, OS excludes add to the global ones.
        $this->included = self::patterns((array) LibrenmsConfig::getOsSetting($os, 'ports.include', ['ifDescr' => LibrenmsConfig::get('good_if', [])]));
        $exclude = (array) LibrenmsConfig::getOsSetting($os, 'ports.exclude', []);
        foreach (self::GLOBAL_EXCLUDE as $field => $keys) {
            foreach ($keys as $key) {
                $exclude[$field] = [...(array) LibrenmsConfig::get($key, []), ...(array) ($exclude[$field] ?? [])];
            }
        }
        unset($exclude['empty_ifDescr']);
        $this->excluded = self::patterns($exclude);
    }

    /** @param array<string, mixed> $port */
    public function accepts(array $port): bool
    {
        if (($port['ifDescr'] ?? '') === '' && ($this->excludeEmptyDescription || ($port['ifName'] ?? '') === '' && ($port['ifAlias'] ?? '') === '')) {
            return false;
        }

        return self::matches($this->included, $port) || ! self::matches($this->excluded, $port);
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
                $patterns[$field][] = preg_match('#^/.+/[a-zA-Z]*$#', $value) ? $value . $flags : '/' . preg_quote($value, '/') . "/$flags";
            }
        }

        return $patterns;
    }

    /**
     * @param  array<string, list<string>>  $patterns
     * @param  array<string, mixed>  $port
     */
    private static function matches(array $patterns, array $port): bool
    {
        foreach ($patterns as $field => $fieldPatterns) {
            foreach ($fieldPatterns as $pattern) {
                if (preg_match($pattern, (string) ($port[$field] ?? ''))) {
                    return true;
                }
            }
        }

        return false;
    }
}
