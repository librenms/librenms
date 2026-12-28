<?php

namespace App\Graphs\Legacy;

use App\Data\Graphing\GraphPageContext;
use App\Data\Graphing\GraphParameters;
use App\Data\Graphing\Legacy\LegacyAuthResult;
use App\Data\Graphing\Legacy\LegacyGraphParameters;
use App\Data\Graphing\Legacy\LegacyGraphResult;
use App\Facades\DeviceCache;
use App\Graphs\GraphAccess;
use App\Models\Device;
use App\Models\Port;
use LibreNMS\Exceptions\GraphException;
use LibreNMS\Exceptions\NoGraphData;
use LibreNMS\Exceptions\RrdNotFoundException;
use LibreNMS\RRD\RrdPath;
use Throwable;

/**
 * Runs the auth and graph files in includes/html/graphs, which communicate through local variables
 */
final readonly class LegacyGraphScript
{
    private function __construct(
        private string $authFile,
        private string $graphFile,
    ) {
    }

    /**
     * Find the files for the graph type, null when there are none
     */
    public static function find(string $type, string $subtype): ?self
    {
        // the names become file paths: no directories, and the auth file is not a graph
        if (! preg_match('/^[a-zA-Z0-9]+$/', $type) || ! preg_match(GraphParameters::SUBTYPE_PATTERN, $subtype) || $subtype === 'auth' || str_contains($subtype, '..')) {
            return null;
        }

        $authFile = base_path("includes/html/graphs/$type/auth.inc.php");
        if (! is_file($authFile)) {
            return null;
        }

        foreach ([$subtype, 'generic'] as $name) {
            $graphFile = base_path("includes/html/graphs/$type/$name.inc.php");
            if (is_file($graphFile)) {
                return new self($authFile, $graphFile);
            }
        }

        return null;
    }

    /**
     * The graphs in the legacy directory of the graph type
     *
     * @return array<int, string>
     */
    public static function subtypes(string $type): array
    {
        $files = glob(base_path("includes/html/graphs/$type/*.inc.php")) ?: [];

        return array_values(array_diff(array_map(fn (string $file): string => basename($file, '.inc.php'), $files), ['auth']));
    }

    /**
     * Auth files may resolve the device and port when they were not requested directly.
     * They start authorized only when a guest may view graphs, otherwise they check the permissions of the user.
     *
     * @param  array<string, mixed>  $vars
     *
     * @throws GraphException
     */
    public function runAuth(?Device $device, ?Port $port, array $vars): LegacyAuthResult
    {
        if ($device instanceof Device) {
            DeviceCache::setPrimary($device->device_id);
        }

        $scope = $this->include($this->authFile, [
            'device' => $device ?? new Device,
            'port' => $port,
            'vars' => $vars,
            'auth' => app(GraphAccess::class)->guestAllowed(),
        ]);

        if (! $device instanceof Device) {
            $device = $this->deviceFromScope($scope);

            if ($device instanceof Device) {
                DeviceCache::setPrimary($device->device_id);
            }
        }

        if (! $port instanceof Port && ($scope['port'] ?? null) instanceof Port) {
            $port = $scope['port'];
        }

        $title = $scope['title'] ?? null;

        return new LegacyAuthResult(
            authorized: (bool) ($scope['auth'] ?? false),
            pageContext: new GraphPageContext($device, $port, is_string($title) && $title !== '' ? $title : null),
            scope: $scope,
        );
    }

    /**
     * @throws GraphException
     */
    public function runGraph(LegacyAuthResult $auth, GraphParameters $params): LegacyGraphResult
    {
        $legacyParams = new LegacyGraphParameters($params);

        try {
            $scope = $this->include($this->graphFile, [
                ...$auth->scope,
                'graph_params' => $legacyParams,
                'type' => $params->type,
                'subtype' => $params->subtype,
                'height' => $params->height,
                'width' => $params->width,
                'from' => $params->from,
                'to' => $params->to,
                'period' => $params->period,
                'prev_from' => $params->prev_from,
                'inverse' => $params->inverse,
                'in' => $params->in,
                'out' => $params->out,
                'float_precision' => 2,
                'title' => $params->visible('title'),
                'nototal' => ! $params->visible('total'),
                'nodetails' => ! $params->visible('details'),
                'noagg' => ! $params->visible('aggregate'),
                'rrd_options' => [],
            ]);
        } catch (GraphException $graphException) {
            $graphException->graphTitle ??= $legacyParams->title ?: null;

            throw $graphException;
        }

        return new LegacyGraphResult(
            rrdOptions: $scope['rrd_options'] ?? [],
            options: $legacyParams->toOptions(),
            title: $legacyParams->title,
            rrdFiles: $this->rrdFilesFromScope($scope),
        );
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    private function deviceFromScope(array $scope): ?Device
    {
        $device = $scope['device'] ?? null;

        if (is_array($device) && isset($device['device_id'])) {
            $device = DeviceCache::get($device['device_id']);
        }

        return $device instanceof Device && $device->exists ? $device : null;
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return array<int, RrdPath>
     */
    private function rrdFilesFromScope(array $scope): array
    {
        if (isset($scope['rrd_list']) && is_array($scope['rrd_list'])) {
            $files = array_column($scope['rrd_list'], 'filename');
        } elseif (isset($scope['rrd_filenames']) && is_array($scope['rrd_filenames'])) {
            $files = $scope['rrd_filenames'];
        } else {
            $files = [$scope['rrd_filename'] ?? $scope['filename'] ?? null];
        }

        return array_values(array_filter($files, fn ($file): bool => $file instanceof RrdPath));
    }

    /**
     * Include a legacy file with the given local variables
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed> the local variables after the include
     *
     * @throws GraphException
     */
    private function include(string $file, array $scope): array
    {
        $previousCwd = getcwd();
        chdir(base_path());

        try {
            include_once base_path('includes/common.php');
            include_once base_path('includes/html/functions.inc.php');
            include_once base_path('includes/dbFacile.php');

            return (static function (string $__file, array $__scope): array {
                extract($__scope, EXTR_SKIP);
                unset($__scope);

                include $__file;
                unset($__file);

                return get_defined_vars();
            })($file, $scope);
        } catch (GraphException $e) {
            throw $e;
        } catch (RrdNotFoundException $e) {
            throw new NoGraphData(__('graph.errors.no_data_files'), $e);
        } catch (Throwable $e) {
            // legacy scripts fail with warnings and errors on unexpected input, keep the details out of the image
            report($e);

            throw new GraphException(__('graph.errors.graph'), __('graph.errors.graph_short'), $e);
        } finally {
            if ($previousCwd !== false) {
                chdir($previousCwd);
            }
        }
    }
}
