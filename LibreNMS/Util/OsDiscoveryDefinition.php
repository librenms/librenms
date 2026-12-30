<?php

/**
 * OsDiscoveryDefinition.php
 *
 * Load an OS discovery definition, merging any shared fragments it includes.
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

use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

class OsDiscoveryDefinition
{
    public const string SHARED_DIR = 'shared';

    private const string FRAGMENT_NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]*(?:\/[a-z0-9][a-z0-9_-]*)*$/';

    /**
     * Check whether a shared fragment name is valid and cannot escape the shared directory.
     */
    public static function isValidFragmentName(string $name): bool
    {
        return preg_match(self::FRAGMENT_NAME_PATTERN, $name) === 1;
    }

    /**
     * Resolve the path to a shared discovery fragment, or null if the name is invalid.
     */
    public static function fragmentPath(string $fragment, ?string $directory = null): ?string
    {
        if (! self::isValidFragmentName($fragment)) {
            return null;
        }

        $directory ??= resource_path('definitions/os_discovery');

        return "$directory/" . self::SHARED_DIR . "/$fragment.yaml";
    }

    /**
     * List all shared discovery fragments as fragment name => full file path.
     *
     * @return array<string, string>
     */
    public static function listSharedFragments(?string $directory = null): array
    {
        $directory ??= resource_path('definitions/os_discovery');
        $sharedDir = "$directory/" . self::SHARED_DIR;

        if (! is_dir($sharedDir)) {
            return [];
        }

        $fragments = [];
        $prefix = rtrim($sharedDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sharedDir));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'yaml') {
                continue;
            }

            $fullPath = $file->getPathname();
            $relative = substr($fullPath, strlen($prefix));
            $name = str_replace(DIRECTORY_SEPARATOR, '/', substr($relative, 0, -5));
            $fragments[$name] = $fullPath;
        }

        ksort($fragments);

        return $fragments;
    }

    /**
     * List the shared fragment names included by an OS discovery definition.
     *
     * @return list<string>
     */
    public static function includes(string $os, ?string $directory = null): array
    {
        $directory ??= resource_path('definitions/os_discovery');
        $file = "$directory/$os.yaml";
        if (! is_file($file)) {
            return [];
        }

        return self::extractIncludes(self::parseFile($file));
    }

    /**
     * Return all OS names whose discovery definition includes any of the given shared fragments.
     *
     * @param  list<string>  $fragments
     * @return list<string>
     */
    public static function osIncluding(array $fragments, ?string $directory = null): array
    {
        if ($fragments === []) {
            return [];
        }

        $directory ??= resource_path('definitions/os_discovery');
        $osList = [];

        foreach (glob("$directory/*.yaml") ?: [] as $file) {
            $contents = file_get_contents($file);
            if ($contents === false || ! str_contains($contents, 'include')) {
                continue;
            }

            $parsed = Yaml::parse($contents);
            if (! is_array($parsed)) {
                continue;
            }

            if (array_intersect($fragments, self::extractIncludes($parsed)) !== []) {
                $osList[] = basename($file, '.yaml');
            }
        }

        sort($osList);

        return $osList;
    }

    /**
     * Load the discovery definition for an OS, merging any shared fragments listed under `include`.
     * Included fragments are merged in listed order, followed by the OS definition itself.
     *
     * @return array<string, mixed>
     */
    public static function load(string $os, ?string $directory = null): array
    {
        $directory ??= resource_path('definitions/os_discovery');
        $file = "$directory/$os.yaml";
        if (! is_file($file)) {
            return [];
        }

        $local = self::parseFile($file);
        $includes = self::extractIncludes($local);
        unset($local['include']);

        if ($includes === []) {
            return $local;
        }

        $definition = [];
        foreach ($includes as $fragment) {
            $fragmentFile = self::fragmentPath($fragment, $directory);
            if ($fragmentFile === null || ! is_file($fragmentFile)) {
                Log::warning("OS discovery definition '$os' includes unknown fragment '$fragment'");
                continue;
            }

            $fragmentData = self::parseFile($fragmentFile);
            unset($fragmentData['include']);

            $definition = self::merge($definition, $fragmentData);
        }

        return self::merge($definition, $local);
    }

    /**
     * Merge two discovery definitions with `$override` taking precedence.
     * Per-section sensor `options` are normalized onto items before merging so options do not leak across files.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        $base = self::normalizeSensorOptions($base);
        $override = self::normalizeSensorOptions($override);

        if ($override === []) {
            return $base;
        }

        if ($base === []) {
            return $override;
        }

        if (! isset($override['modules']) || ! is_array($override['modules'])) {
            return $base;
        }

        if (! isset($base['modules']) || ! is_array($base['modules'])) {
            return $override;
        }

        foreach ($override['modules'] as $module => $moduleOverride) {
            if (! isset($base['modules'][$module]) || ! is_array($base['modules'][$module]) || ! is_array($moduleOverride)) {
                $base['modules'][$module] = $moduleOverride;
                continue;
            }

            if ($module === 'os') {
                $base['modules']['os'] = array_merge($base['modules']['os'], $moduleOverride);
                continue;
            }

            if ($module === 'sensors') {
                foreach ($moduleOverride as $class => $sectionOverride) {
                    if (! isset($base['modules']['sensors'][$class]) || ! is_array($base['modules']['sensors'][$class]) || ! is_array($sectionOverride)) {
                        $base['modules']['sensors'][$class] = $sectionOverride;
                        continue;
                    }

                    $base['modules']['sensors'][$class] = self::mergeSection($base['modules']['sensors'][$class], $sectionOverride);
                }
                continue;
            }

            $base['modules'][$module] = self::mergeSection($base['modules'][$module], $moduleOverride);
        }

        return $base;
    }

    /**
     * Merge a module or sensor-class section: concatenate `data` (base first, override appended),
     * merge and deduplicate `additional_oids.oids`, and let `$override` win on scalar keys.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function mergeSection(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if ($key === 'data' && is_array($value) && isset($base['data']) && is_array($base['data'])) {
                $base['data'] = self::concatUnique($base['data'], $value);
                continue;
            }

            if ($key === 'additional_oids' && is_array($value) && isset($base['additional_oids']) && is_array($base['additional_oids'])) {
                $base['additional_oids'] = self::mergeAdditionalOids($base['additional_oids'], $value);
                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function mergeAdditionalOids(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if ($key === 'oids' && isset($base['oids'])) {
                $base['oids'] = self::concatUnique((array) $base['oids'], (array) $value);
                continue;
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * Push per-section `options` onto each item in that section's `data` before combining definitions
     * so one file's options cannot alter another file's sensors.
     *
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private static function normalizeSensorOptions(array $definition): array
    {
        if (! isset($definition['modules']['sensors']) || ! is_array($definition['modules']['sensors'])) {
            return $definition;
        }

        foreach ($definition['modules']['sensors'] as $class => &$section) {
            if ($class === 'additional_oids' || ! is_array($section) || ! isset($section['options']) || ! is_array($section['options'])) {
                continue;
            }

            $options = $section['options'];
            if (isset($section['data']) && is_array($section['data'])) {
                foreach ($section['data'] as &$item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $scalarKeys = $class === 'state'
                        ? ['skip_value_lt', 'skip_value_gt']
                        : ['divisor', 'multiplier', 'skip_value_lt', 'skip_value_gt'];

                    foreach ($scalarKeys as $optionKey) {
                        if (array_key_exists($optionKey, $options) && ! array_key_exists($optionKey, $item)) {
                            $item[$optionKey] = $options[$optionKey];
                        }
                    }

                    if (array_key_exists('skip_values', $options)) {
                        $item['skip_values'] = array_key_exists('skip_values', $item)
                            ? array_values(array_replace((array) $options['skip_values'], (array) $item['skip_values']))
                            : $options['skip_values'];
                    }
                }
                unset($item);
            }

            unset($section['options']);
        }
        unset($section);

        return $definition;
    }

    /**
     * Concatenate two lists preserving order (`$base` first, then `$override`), removing exact duplicates.
     *
     * @param  array<int|string, mixed>  $base
     * @param  array<int|string, mixed>  $override
     * @return list<mixed>
     */
    private static function concatUnique(array $base, array $override): array
    {
        $result = [];
        $seen = [];

        foreach ([...$base, ...$override] as $entry) {
            $key = serialize($entry);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseFile(string $file): array
    {
        $parsed = Yaml::parseFile($file);

        return is_array($parsed) ? $parsed : [];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private static function extractIncludes(array $definition): array
    {
        if (! isset($definition['include']) || ! is_array($definition['include'])) {
            return [];
        }

        return array_values(array_filter($definition['include'], is_string(...)));
    }
}
