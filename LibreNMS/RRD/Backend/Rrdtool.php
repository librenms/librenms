<?php

/**
 * Rrdtool.php
 *
 * -Description-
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
 * @copyright  2026 Steven Wilton
 * @author     Steven Wilton <swilton@fluentit.au>
 */

namespace LibreNMS\RRD\Backend;

use LibreNMS\Exceptions\RrdCachedConnectionException;
use LibreNMS\Exceptions\RrdException;
use LibreNMS\Exceptions\RrdFileExistsException;
use LibreNMS\Exceptions\RrdGraphException;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\Exceptions\RrdSourceException;
use LibreNMS\Exceptions\RrdUnknownException;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdPath;
use LibreNMS\RRD\RrdProcess;
use LibreNMS\Util\Debug;
use Log;

/**
 * Pipes commands to an rrdtool process, rrdtool forwards them to rrdcached when it is configured.
 * The process runs in the rrd directory, so file names are given relative to it.
 */
class Rrdtool implements RrdBackendInterface
{
    /**
     * @param  string|null  $rrdcached  rrdcached address the rrdtool process forwards commands to
     * @param  RrdProcess|null  $process  the rrdtool process, started on first use when not given
     * @param  string  $version  rrdtool version
     */
    public function __construct(
        protected readonly ?string $rrdcached,
        private ?RrdProcess $process = null,
        private readonly string $version = '1.7.0',
    ) {
    }

    /**
     * Source files that can't be read are skipped. librrd checks them locally, so with a remote
     * rrdcached they are only used when it shares storage with this host.
     *
     * @throws RrdException
     */
    public function create(RrdPath $rrd, RrdDefinition $definition): void
    {
        try {
            try {
                $this->createFile($rrd, $definition->getCreateArguments());
            } catch (RrdSourceException $e) {
                if (! $definition->hasSources()) {
                    throw $e;
                }

                Log::debug("RRD[%g$rrd creating without sources: {$e->getMessage()}%n]", ['color' => true]);
                $this->createFile($rrd, $definition->getCreateArguments(withSources: false));
            }
        } catch (RrdFileExistsException) {
            Log::debug("RRD[%g$rrd already exists%n]", ['color' => true]);
        } catch (RrdNotFoundException $e) {
            throw $this->remoteFallbackError($e, $rrd);
        }
    }

    /**
     * @param  string[]  $arguments  rrdtool create arguments
     *
     * @throws RrdException
     */
    protected function createFile(RrdPath $rrd, array $arguments): void
    {
        $this->run('create', $rrd->relativePath(), [...$arguments, ...$this->noOverwrite($rrd)]);
    }

    /**
     * Arguments to keep an existing file, rrdtool <1.4.3 doesn't support -O so check for the file instead
     *
     * @return string[]
     *
     * @throws RrdFileExistsException
     */
    protected function noOverwrite(RrdPath $rrd): array
    {
        if (version_compare($this->version(), '1.4.3', '>=')) {
            return ['-O'];
        }

        if (is_file($rrd->fullPath())) {
            throw new RrdFileExistsException("$rrd already exists");
        }

        return [];
    }

    protected function version(): string
    {
        return $this->version;
    }

    /**
     * @param  array<int|float|string|null>  $values
     *
     * @throws RrdException
     */
    public function update(RrdPath $rrd, array $values, ?int $timestamp = null): void
    {
        $this->run('update', $rrd->relativePath(), [($timestamp ?? 'N') . ':' . $this->formatValues($values)]);
    }

    /**
     * @param  array<string, array{min?: int|float|null, max?: int|float|null}>  $limits
     *
     * @throws RrdException
     */
    public function tune(RrdPath $rrd, array $limits): void
    {
        $this->run('tune', $rrd->relativePath(), $this->limitArguments($limits));
    }

    /**
     * @param  array<string, string>  $names
     *
     * @throws RrdException
     */
    public function renameDataSources(RrdPath $rrd, array $names): void
    {
        $this->run('tune', $rrd->relativePath(), $this->renameArguments($names));
    }

    /**
     * @throws RrdException
     */
    public function last(RrdPath $rrd): int
    {
        try {
            $output = $this->run('last', $rrd->relativePath());
        } catch (RrdNotFoundException $e) {
            throw $this->remoteFallbackError($e, $rrd);
        }

        if (! ctype_digit($output)) {
            throw new RrdUnknownException('Invalid RRD last update response for ' . $rrd);
        }

        return (int) $output;
    }

    /**
     * RRDtool falls back to local files if it cannot connect to the daemon,
     * so a missing file that rrdcached didn't report means the daemon is unreachable.
     */
    private function remoteFallbackError(RrdNotFoundException $e, RrdPath $rrd): RrdException
    {
        if ($this->remote() && ! preg_match('/^rrdcached[@:]/', $e->getMessage())) {
            return new RrdCachedConnectionException('Unable to reach rrdcached for ' . $rrd, previous: $e);
        }

        return $e;
    }

    /**
     * @return RrdPath[]
     *
     * @throws RrdException
     */
    public function list(string $hostname, string $prefix = ''): array
    {
        try {
            $output = $this->run('list', ($this->rrdcached ? '/' : '') . RrdPath::make($hostname)->relativePath());
        } catch (RrdNotFoundException) {
            return [];
        }

        return $this->toPaths($hostname, $prefix, explode("\n", $output));
    }

    /**
     * Graphs run in their own short lived rrdtool process so they can use the viewer's timezone
     *
     * @param  string[]  $options
     */
    public function graph(array $options, ?string $timezone = null): string
    {
        try {
            $process = app(RrdProcess::class, ['timeout' => 300, 'timezone' => $timezone]);

            return $process->run('"' . implode('" "', ['graph', '-', ...$options]) . '"');
        } catch (RrdException $e) {
            throw new RrdGraphException($e->getMessage(), 'Error');
        }
    }

    /**
     * @param  string[]  $options
     * @return array<string, array<int, float|null>>
     *
     * @throws RrdException
     */
    public function xport(array $options): array
    {
        $process = app(RrdProcess::class, ['timeout' => 300]);
        $export = json_decode($process->run('"' . implode('" "', ['xport', '--json', ...$options]) . '"'), true);
        $meta = $export['meta'] ?? null;

        if (! is_int($meta['start'] ?? null) || ! is_int($meta['step'] ?? null)) {
            throw new RrdUnknownException('Unexpected rrdtool xport output');
        }

        // a single pass, exports can be large
        $legends = $meta['legend'] ?? [];
        $columns = array_fill_keys($legends, []);
        foreach ($export['data'] ?? [] as $row => $values) {
            $time = $meta['start'] + $row * $meta['step'];
            foreach ($legends as $index => $legend) {
                $value = $values[$index] ?? null;
                $columns[$legend][$time] = is_float($value) ? $value : (is_int($value) ? (float) $value : null);
            }
        }

        return $columns;
    }

    /**
     * Pipe a command to rrdtool
     *
     * @param  string[]  $arguments
     *
     * @throws RrdException
     */
    private function run(string $command, string $filename, array $arguments = []): string
    {
        $this->process ??= app(RrdProcess::class, ['timeout' => 1200, 'allowMissingRrdDir' => $this->remote()]);
        $output = $this->process->run(implode(' ', [$command, $filename, ...$arguments]));

        if (Debug::isVerbose() && $output) {
            Log::debug('RRDtool Output: ' . $output);
        }

        return $output;
    }

    /**
     * Whether rrdcached is on another host, so the files may not be local.
     * librrd treats unix: and bare paths as unix sockets and resolves file names locally for them.
     */
    public function remote(): bool
    {
        return $this->rrdcached !== null
            && $this->rrdcached !== ''
            && ! str_starts_with($this->rrdcached, 'unix:')
            && ! str_starts_with($this->rrdcached, '/');
    }

    /**
     * @param  array<int|float|string|null>  $values
     */
    protected function formatValues(array $values): string
    {
        return implode(':', array_map(fn (int|float|string|null $v) => is_numeric($v) ? $v : 'U', $values));
    }

    /**
     * @param  array<string, array{min?: int|float|null, max?: int|float|null}>  $limits
     * @return string[] rrdtool tune arguments
     */
    protected function limitArguments(array $limits): array
    {
        $arguments = [];
        foreach ($limits as $ds => $limit) {
            if (array_key_exists('min', $limit)) {
                array_push($arguments, '--minimum', $ds . ':' . ($limit['min'] ?? 'U'));
            }
            if (array_key_exists('max', $limit)) {
                array_push($arguments, '--maximum', $ds . ':' . ($limit['max'] ?? 'U'));
            }
        }

        return $arguments;
    }

    /**
     * @param  array<string, string>  $names
     * @return string[]
     */
    protected function renameArguments(array $names): array
    {
        $arguments = [];
        $used = [];
        foreach ($names as $old => $new) {
            $used[(string) $old] = true;
            $used[(string) $new] = true;
            if ((string) $old === (string) $new) {
                // renaming to itself only checks that the file has the data source
                array_push($arguments, '--data-source-rename', $old . ':' . $new);
            }
        }

        // rrdtool applies each rename in turn, so go through temporary names in case a new name is an old one (a:b b:c)
        $temporary = [];
        $counter = 0;
        foreach ($names as $old => $new) {
            if ((string) $old !== (string) $new) {
                do {
                    $name = 'lnms_rename_' . $counter++;
                } while (isset($used[$name]));
                $temporary[$old] = $name;
                array_push($arguments, '--data-source-rename', $old . ':' . $name);
            }
        }
        foreach ($temporary as $old => $name) {
            array_push($arguments, '--data-source-rename', $name . ':' . $names[$old]);
        }

        return $arguments;
    }

    /**
     * Filter file names by prefix and turn them into paths for the host
     *
     * @param  string[]  $files
     * @return RrdPath[]
     */
    protected function toPaths(string $hostname, string $prefix, array $files): array
    {
        $paths = [];
        foreach ($files as $file) {
            $file = basename(trim($file));
            if ($file !== '' && str_starts_with($file, $prefix) && str_ends_with($file, '.rrd')) {
                $paths[] = RrdPath::make($hostname, $file);
            }
        }

        return $paths;
    }
}
