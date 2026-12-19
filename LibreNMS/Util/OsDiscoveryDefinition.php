<?php

/**
 * OsDiscoveryDefinition.php
 *
 * Load an OS discovery definition, including any definitions it imports.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 */

namespace LibreNMS\Util;

use App\Facades\LibrenmsConfig;
use Symfony\Component\Yaml\Yaml;

class OsDiscoveryDefinition
{
    /**
     * List the OS followed by every OS it imports, nearest first.
     * Stops at an import loop or an OS that has no definition.
     *
     * @return list<string>
     */
    public static function importChain(string $os): array
    {
        $chain = [$os];

        while (($import = LibrenmsConfig::getOsSetting(end($chain), 'import'))
            && is_string($import)
            && ! in_array($import, $chain, true)
            && LibrenmsConfig::has("os.$import")) {
            $chain[] = $import;
        }

        return $chain;
    }

    /**
     * Load the discovery definition for the OS, merged over the definitions of the OS it imports.
     * Settings of the importing OS take precedence.
     *
     * @return array<string, mixed>
     */
    public static function load(string $os, ?string $directory = null): array
    {
        $directory ??= resource_path('definitions/os_discovery');
        $definition = [];

        foreach (array_reverse(self::importChain($os)) as $name) {
            $file = "$directory/$name.yaml";
            if (is_file($file)) {
                $definition = self::merge($definition, Yaml::parseFile($file) ?? []);
            }
        }

        return $definition;
    }

    /**
     * Merge two definitions, the override taking precedence.
     * Maps merge key by key and lists are combined, see mergeLists().
     * The override replaces single values.
     *
     * @param  array<array-key, mixed>  $base
     * @param  array<array-key, mixed>  $override
     * @return array<array-key, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        if ($override === []) {
            return $base;
        }

        if ($base === []) {
            return $override;
        }

        if (array_is_list($base) && array_is_list($override)) {
            return self::mergeLists($base, $override);
        }

        if (array_is_list($base) || array_is_list($override)) {
            return $override;
        }

        foreach ($override as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null)
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /**
     * Combine two lists: the override entries first, so they win where the first match is used,
     * then the base entries the override does not replace. Entries are the same when they
     * identify the same sensor (see entryKey()) or are identical.
     *
     * @param  list<mixed>  $base
     * @param  list<mixed>  $override
     * @return list<mixed>
     */
    private static function mergeLists(array $base, array $override): array
    {
        $overrideKeys = array_map(self::entryKey(...), $override);
        $remaining = array_filter($base, fn ($entry): bool => ! in_array(self::entryKey($entry), $overrideKeys, true));

        return [...$override, ...$remaining];
    }

    /**
     * Identify a list entry. An entry with a num_oid is identified by the num_oid together with
     * its index and state_name, because several sensors can share one num_oid.
     */
    private static function entryKey(mixed $entry): string
    {
        if (is_array($entry) && isset($entry['num_oid']) && is_string($entry['num_oid'])) {
            return 'sensor:' . serialize([
                $entry['num_oid'],
                $entry['index'] ?? null,
                $entry['state_name'] ?? null,
            ]);
        }

        return 'entry:' . serialize($entry);
    }
}
