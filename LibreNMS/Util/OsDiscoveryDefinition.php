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

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

class OsDiscoveryDefinition
{
    public static function isValidFragmentName(string $name): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]*(?:\/[a-z0-9][a-z0-9_-]*)*$/', $name) === 1;
    }

    public static function fragmentPath(string $fragment, ?string $directory = null): ?string
    {
        if (! self::isValidFragmentName($fragment)) {
            return null;
        }

        return self::directory($directory) . "/shared/$fragment.yaml";
    }

    /**
     * List all shared discovery fragments as fragment name => full file path.
     *
     * @return array<string, string>
     */
    public static function listSharedFragments(?string $directory = null): array
    {
        $sharedDir = self::directory($directory) . '/shared';
        if (! is_dir($sharedDir)) {
            return [];
        }

        $fragments = [];
        foreach (File::allFiles($sharedDir) as $file) {
            if ($file->getExtension() === 'yaml') {
                $name = Str::beforeLast(str_replace('\\', '/', $file->getRelativePathname()), '.yaml');
                $fragments[$name] = $file->getPathname();
            }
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
        return self::extractIncludes(self::parseFile(self::directory($directory) . "/$os.yaml"));
    }

    /**
     * Return all OS names whose discovery definition includes the given shared fragment.
     *
     * @return list<string>
     */
    public static function osIncluding(string $fragment, ?string $directory = null): array
    {
        $osList = [];

        foreach (glob(self::directory($directory) . '/*.yaml') ?: [] as $file) {
            $contents = file_get_contents($file);
            if ($contents === false || ! str_contains($contents, 'include')) {
                continue;
            }

            $parsed = Yaml::parse($contents);
            if (is_array($parsed) && in_array($fragment, self::extractIncludes($parsed), true)) {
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
        $dir = self::directory($directory);
        $local = self::parseFile("$dir/$os.yaml");
        if ($local === []) {
            return [];
        }

        $includes = self::extractIncludes($local);
        unset($local['include']);

        if ($includes === []) {
            return $local;
        }

        $definition = [];
        foreach ($includes as $fragment) {
            $fragmentFile = self::fragmentPath($fragment, $dir);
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
     * Sensor `options` are pushed onto each file's own items before merging so they never leak across files.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $override): array
    {
        $base = self::normalizeSensorOptions($base);
        $override = self::normalizeSensorOptions($override);

        if (empty($override['modules'])) {
            return $base;
        }

        if (empty($base['modules'])) {
            return $override;
        }

        foreach ($override['modules'] as $module => $section) {
            if (! isset($base['modules'][$module])) {
                $base['modules'][$module] = $section;
            } elseif ($module === 'os') {
                $base['modules']['os'] = array_merge($base['modules']['os'], $section);
            } elseif ($module === 'sensors') {
                foreach ($section as $class => $sensorSection) {
                    $base['modules']['sensors'][$class] = isset($base['modules']['sensors'][$class])
                        ? self::mergeSection($base['modules']['sensors'][$class], $sensorSection)
                        : $sensorSection;
                }
            } else {
                $base['modules'][$module] = self::mergeSection($base['modules'][$module], $section);
            }
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private static function mergeSection(array $base, array $override): array
    {
        if (isset($base['data'], $override['data'])) {
            $override['data'] = self::concatUnique($base['data'], $override['data']);
        }

        if (isset($base['additional_oids'], $override['additional_oids'])) {
            $oids = isset($base['additional_oids']['oids'], $override['additional_oids']['oids'])
                ? ['oids' => self::concatUnique((array) $base['additional_oids']['oids'], (array) $override['additional_oids']['oids'])]
                : [];
            $override['additional_oids'] = array_merge($base['additional_oids'], $override['additional_oids'], $oids);
        }

        return array_merge($base, $override);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private static function normalizeSensorOptions(array $definition): array
    {
        foreach ($definition['modules']['sensors'] ?? [] as $class => $section) {
            if ($class === 'additional_oids' || empty($section['options'])) {
                continue;
            }

            $options = $section['options'];
            $defaults = $class === 'state'
                ? Arr::only($options, ['skip_value_lt', 'skip_value_gt'])
                : Arr::only($options, ['divisor', 'multiplier', 'skip_value_lt', 'skip_value_gt']);

            $section['data'] = array_map(function (array $item) use ($defaults, $options): array {
                $item += $defaults;

                if (isset($options['skip_values'])) {
                    $item['skip_values'] = isset($item['skip_values'])
                        ? array_values(array_replace((array) $options['skip_values'], (array) $item['skip_values']))
                        : $options['skip_values'];
                }

                return $item;
            }, $section['data'] ?? []);

            unset($section['options']);
            $definition['modules']['sensors'][$class] = $section;
        }

        return $definition;
    }

    /**
     * @param  array<int|string, mixed>  $base
     * @param  array<int|string, mixed>  $override
     * @return list<mixed>
     */
    private static function concatUnique(array $base, array $override): array
    {
        $unique = [];
        foreach ([...$base, ...$override] as $entry) {
            $unique[serialize($entry)] ??= $entry;
        }

        return array_values($unique);
    }

    private static function directory(?string $directory): string
    {
        return $directory ?? resource_path('definitions/os_discovery');
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseFile(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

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
