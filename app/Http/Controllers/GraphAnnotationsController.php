<?php

namespace App\Http\Controllers;

use App\Data\Graphing\GraphAnnotationSource;
use App\Graphs\AbstractSeriesGraph;
use App\Http\Requests\GraphRequest;
use App\Models\AlertLog;
use App\Models\DeviceRelatedModel;
use App\Models\Eventlog;
use App\Models\Syslog;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GraphAnnotationsController extends Controller
{
    private const int PER_SOURCE_LIMIT = 100;

    public function __invoke(GraphRequest $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'integer'],
            'to' => ['required', 'integer', 'gte:from'],
            'sources' => ['required', 'array', 'list', 'max:' . count(GraphAnnotationSource::cases())],
            'sources.*' => ['required', 'distinct', Rule::enum(GraphAnnotationSource::class)],
        ]);

        $graph = $request->graph();
        abort_unless($graph instanceof AbstractSeriesGraph, 404);

        $sources = array_map(GraphAnnotationSource::from(...), $input['sources']);
        foreach ($sources as $source) {
            Gate::authorize('viewAny', $source->model());
        }

        $devices = $graph->getAnnotationDeviceIds();
        $from = max(0, (int) $input['from']);
        $to = min(time(), (int) $input['to']);
        if ($devices === [] || $from > $to) {
            return response()->json(['annotations' => [], 'limited' => false]);
        }

        $showDevice = count($devices) > 1;
        $annotations = [];
        $limited = false;
        foreach ($sources as $source) {
            $rows = $this->rowsForSource($source, $request->user(), $devices, $from, $to, $showDevice);
            $limited = $limited || $rows->count() > self::PER_SOURCE_LIMIT;
            foreach ($rows->take(self::PER_SOURCE_LIMIT) as $row) {
                $annotations[] = [
                    'id' => $source->value . ':' . $row->getKey(),
                    'source' => $source->value,
                    'time' => $row instanceof Eventlog ? (int) strtotime($row->datetime) : (int) $row->getAttribute('annotation_time'),
                    'device' => $showDevice ? $row->device?->shortDisplayName() : null,
                    'message' => Str::limit($this->message($row), 1024),
                ];
            }
        }

        usort($annotations, fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return response()->json(['annotations' => $annotations, 'limited' => $limited]);
    }

    /**
     * @param  list<int>  $devices
     * @return Collection<int, covariant DeviceRelatedModel>
     */
    private function rowsForSource(GraphAnnotationSource $source, User $user, array $devices, int $from, int $to, bool $showDevice): Collection
    {
        $model = $source->model();
        $query = $model === AlertLog::class ? AlertLog::with('rule:id,name') : $model::query();
        $query->hasAccess($user)->whereIntegerInRaw('device_id', $devices);
        [$time, $columns] = match ($source) {
            GraphAnnotationSource::Eventlog => ['datetime', ['type', 'message']],
            GraphAnnotationSource::Syslog => ['timestamp', ['program', 'msg']],
            GraphAnnotationSource::AlertLog => ['time_logged', ['rule_id', 'state']],
        };
        $key = $query->getModel()->getKeyName();
        $query->select([$key, 'device_id', ...$columns]);

        // Eventlog stores application-local datetimes. The other sources use database timestamps.
        if ($source === GraphAnnotationSource::Eventlog) {
            $query->addSelect($time)->whereBetween($time, [date('Y-m-d H:i:s', $from), date('Y-m-d H:i:s', $to)]);
        } else {
            $query->selectRaw("UNIX_TIMESTAMP(`$time`) as annotation_time")
                ->whereRaw("`$time` BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)", [$from, $to]);
        }

        return $query
            ->orderByDesc($time)
            ->orderByDesc($key)
            ->when($showDevice, fn ($query) => $query->with('device'))
            ->limit(self::PER_SOURCE_LIMIT + 1)
            ->get();
    }

    private function message(DeviceRelatedModel $row): string
    {
        return match (true) {
            $row instanceof Eventlog => $row->message ?: (string) $row->type,
            $row instanceof Syslog => $row->program ? "$row->program: $row->msg" : (string) $row->msg,
            $row instanceof AlertLog => $this->alertMessage($row),
            default => '',
        };
    }

    private function alertMessage(AlertLog $row): string
    {
        $state = $row->state->label();
        $rule = $row->rule?->name;

        return $rule ? "$rule ($state)" : $state;
    }
}
