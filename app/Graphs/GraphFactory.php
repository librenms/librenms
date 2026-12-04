<?php

namespace App\Graphs;

use App\Data\Graphing\GraphParameters;
use App\Graphs\Legacy\LegacyGraph;
use App\Graphs\Legacy\LegacyGraphScript;
use Illuminate\Support\Str;
use LibreNMS\Exceptions\InvalidGraph;
use LibreNMS\Interfaces\Data\Graphing\GraphFamily;
use LibreNMS\Interfaces\Data\Graphing\GraphInterface;
use ReflectionClass;

/**
 * Resolves graph types to graph classes, falling back to the legacy graph include files
 */
class GraphFactory
{
    /** Directories of App\Graphs that hold graph machinery instead of graph types */
    private const array FRAMEWORK_DIRECTORIES = ['legacy', 'rrd'];

    /**
     * @throws InvalidGraph
     */
    public function graphFor(GraphParameters $params): GraphInterface
    {
        if (empty($params->type) || empty($params->subtype)) {
            throw new InvalidGraph;
        }

        $className = $this->graphClass($params->type, $params->subtype) ?? $this->familyClass($params->type, $params->subtype);

        // a graph type may draw subtypes without a graph of their own, such as sensor classes
        if ($className === null && LegacyGraphScript::find($params->type, $params->subtype) === null) {
            $className = $this->graphClass($params->type, 'generic');
        }

        if ($className !== null) {
            return app($className, ['params' => $params]);
        }

        return new LegacyGraph($params);
    }

    /**
     * All subtypes of the given graph type
     *
     * @return string[]
     */
    public function subtypes(string $type): array
    {
        $type = basename($type);
        $subtypes = LegacyGraphScript::subtypes($type);

        foreach (glob(app_path('Graphs/' . ucfirst($type) . '/*Graph.php')) ?: [] as $file) {
            $subtype = Str::snake(basename($file, 'Graph.php'));
            $className = $this->className($type, $subtype);
            if ($className !== null && is_subclass_of($className, GraphFamily::class)) {
                array_push($subtypes, ...$className::subtypes());
            } elseif ($className !== null) {
                $subtypes[] = $subtype;
            }
        }

        return array_values(array_unique($subtypes));
    }

    /**
     * The class of a family of graphs drawing the subtype, named after the longest prefix of the subtype that has one.
     * application_oslv_monitor_rss is drawn by App\Graphs\Application\OslvMonitorGraph when it lists oslv_monitor_rss.
     *
     * @return class-string<GraphFamily>|null
     */
    private function familyClass(string $type, string $subtype): ?string
    {
        $parts = explode('_', $subtype);
        for ($length = count($parts) - 1; $length > 0; $length--) {
            $className = $this->className($type, implode('_', array_slice($parts, 0, $length)));
            if ($className !== null && is_subclass_of($className, GraphFamily::class) && in_array($subtype, $className::subtypes(), true)) {
                return $className;
            }
        }

        return null;
    }

    /**
     * The class of its own of a subtype, a family of graphs only draws the subtypes it lists
     *
     * @return class-string<GraphInterface>|null
     */
    private function graphClass(string $type, string $subtype): ?string
    {
        $className = $this->className($type, $subtype);
        if ($className !== null && is_subclass_of($className, GraphFamily::class) && ! in_array($subtype, $className::subtypes(), true)) {
            return null;
        }

        return $className;
    }

    /**
     * Graph classes are named App\Graphs\{Type}\{Subtype}Graph, for example App\Graphs\Device\ProcessorGraph
     *
     * @return class-string<GraphInterface>|null
     */
    private function className(string $type, string $subtype): ?string
    {
        // only plain names map to classes, so other spellings of a subtype do not resolve to the same class
        if (! preg_match('/^[a-zA-Z0-9]+$/', $type) || ! preg_match('/^[a-z0-9_]+$/', $subtype)
            || in_array(strtolower($type), self::FRAMEWORK_DIRECTORIES, true)) {
            return null;
        }

        $className = 'App\\Graphs\\' . ucfirst($type) . '\\' . Str::studly($subtype) . 'Graph';

        if (is_subclass_of($className, GraphInterface::class) && new ReflectionClass($className)->isInstantiable()) {
            return $className;
        }

        return null;
    }
}
