<?php

/**
 * FileCategorizer.php
 *
 * Categorizes files in LibreNMS
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Util;

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

class FileCategorizer extends Categorizer
{
    private const string TESTS_REGEX = '#^tests/(snmpsim|data)/(([0-9a-z\-]+)(_[0-9a-z\-]+)?)(_[0-9a-z\-]+)?\.(json|snmprec)$#';
    private const string SHARED_DISCOVERY_REGEX = '#^resources/definitions/os_discovery/shared/(.+)\.yaml$#';

    private readonly string $discoveryDir;

    public function __construct($items = [], ?string $discoveryDir = null)
    {
        parent::__construct($items);
        $this->discoveryDir = $discoveryDir ?? 'resources/definitions/os_discovery';

        if (getenv('CIHELPER_DEBUG')) {
            $this->setSkippable(fn ($item): bool => in_array($item, [
                '.github/workflows/test.yml',
                'LibreNMS/Util/CiHelper.php',
                'LibreNMS/Util/FileCategorizer.php',
                'app/Console/Commands/DevCheckCommand.php',
                'tests/Unit/CiHelperTest.php',
            ]));
        }

        $this->addCategory('php', fn ($item) => Str::endsWith($item, '.php') ? $item : false);
        $this->addCategory('docs', fn ($item) => (Str::startsWith($item, 'doc/') || $item == 'mkdocs.yml') ? $item : false);
        $this->addCategory('python', fn ($item) => Str::endsWith($item, '.py') ? $item : false);
        $this->addCategory('bash', fn ($item) => Str::endsWith($item, '.sh') ? $item : false);
        $this->addCategory('svg', fn ($item) => Str::endsWith($item, '.svg') ? $item : false);
        $this->addCategory('resources', fn ($item) => (str_starts_with((string) $item, 'resources/') && ! str_starts_with((string) $item, 'resources/definitions/os_')) ? $item : false);
        $this->addCategory('full-checks', fn ($item) => in_array($item, ['composer.lock', '.github/workflows/test.yml']) ? $item : false);
        $this->addCategory('os-files', function ($item): array|false {
            if (($os_name = $this->osFromFile($item)) !== null) {
                return ['os' => $os_name, 'file' => $item];
            }

            return false;
        });
    }

    public function categorize()
    {
        // This can't be a normal addCategory() function since it returns multiple results
        $this->osFromMibs();
        $this->resolveSharedDiscoveryFiles($this->items);
        parent::categorize();

        // split out os
        $this->categorized['os'] = array_values(array_unique(array_column($this->categorized['os-files'], 'os')));
        $this->categorized['os-files'] = array_values(array_unique(array_column($this->categorized['os-files'], 'file')));

        // If we have more than 4 (arbitrary number) of OS' then blank them out
        // Unit tests may take longer to run in a loop so fall back to all.
        if (count($this->categorized['os']) > 4) {
            $this->categorized['full-checks'] = [true];
        } else {
            $this->categorized['full-checks'] = array_values(array_unique($this->categorized['full-checks']));
        }

        return $this->categorized;
    }

    /**
     * Resolve shared discovery fragments to every OS that includes them so changes
     * to a fragment test all affected OS definitions.
     *
     * @param  array<int, string>  $files
     */
    private function resolveSharedDiscoveryFiles(array $files): void
    {
        $fragmentFiles = [];
        foreach ($files as $file) {
            if (preg_match(self::SHARED_DISCOVERY_REGEX, (string) $file, $matches)) {
                $fragmentFiles[$matches[1]] = $file;
            }
        }

        foreach ($fragmentFiles as $fragment => $file) {
            $osList = OsDiscoveryDefinition::osIncluding([$fragment], $this->discoveryDir);
            if ($osList === []) {
                $this->categorized['full-checks'][] = $file;
                continue;
            }

            foreach ($osList as $os) {
                $this->categorized['os-files'][] = ['os' => $os, 'file' => $file];
            }
        }
    }

    private function validateOs(string|array|null $os): string|array|null
    {
        return file_exists("resources/definitions/os_detection/$os.yaml") ? $os : null;
    }

    private function osFromMibs(): void
    {
        $mibs = [];

        foreach ($this->items as $file) {
            if (Str::startsWith($file, 'mibs/')) {
                $mibs[] = basename($file, '.mib');
            }
        }

        if (empty($mibs)) {
            return;
        }

        $grep = new Process(
            [
                'grep',
                '--fixed-strings',
                '--recursive',
                '--files-with-matches',
                '--file=-',
                '--',
                'resources/definitions/os_',
                'includes/discovery/',
                'includes/polling/',
                'LibreNMS/OS/',
            ],
            null,
            null,
            implode("\n", $mibs)
        );

        $grep->run();

        $matchedFiles = array_values(array_filter(explode("\n", trim($grep->getOutput()))));
        foreach ($matchedFiles as $item) {
            if (($os_name = $this->osFromFile($item)) !== null) {
                $this->categorized['os-files'][] = ['os' => $os_name, 'file' => $item];
            }
        }
        $this->resolveSharedDiscoveryFiles($matchedFiles);
    }

    private function osFromFile($file): string|array|null
    {
        if (Str::startsWith($file, 'resources/definitions/os_')) {
            if (preg_match(self::SHARED_DISCOVERY_REGEX, (string) $file)) {
                return null;
            }

            return basename((string) $file, '.yaml');
        }
        if (Str::startsWith($file, ['includes/polling', 'includes/discovery'])) {
            return $this->validateOs(basename($file, '.inc.php'));
        }
        if (preg_match('#LibreNMS/OS/[^/]+.php#', (string) $file)) {
            return $this->osFromClass(basename((string) $file, '.php'));
        }
        if (preg_match(self::TESTS_REGEX, (string) $file, $matches)) {
            if ($this->validateOs($matches[3])) {
                return $matches[3];
            }
            if ($this->validateOs($matches[2])) {
                return $matches[2];
            }
        }

        return null;
    }

    /**
     * convert class name to os name
     *
     * @return string|null
     */
    private function osFromClass(string $class): string|array|null
    {
        preg_match_all('/[A-Z][a-z0-9]*/', $class, $segments);
        $osname = implode('-', array_map(strtolower(...), $segments[0]));
        $osname = preg_replace(
            ['/^zero-/', '/^one-/', '/^two-/', '/^three-/', '/^four-/', '/^five-/', '/^six-/', '/^seven-/', '/^eight-/', '/^nine-/'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $osname
        );

        if ($os = $this->validateOs($osname)) {
            return $os;
        }

        return $this->validateOs(str_replace('-', '_', $osname));
    }
}
