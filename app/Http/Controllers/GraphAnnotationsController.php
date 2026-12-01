<?php

namespace App\Http\Controllers;

use App\Data\Graphing\GraphAnnotationSource;
use App\Graphs\AbstractSeriesGraph;
use App\Http\Requests\GraphRequest;
use App\Models\AlertLog;
use App\Models\DeviceRelatedModel;
use App\Models\Eventlog;
use App\Models\Syslog;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use LibreNMS\Enum\AlertLogState;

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
        $devices = $graph->getAnnotationDeviceIds();
        $showDevice = count($devices) > 1;
        $from = max(0, (int) $input['from']);
        $to = min(time(), (int) $input['to']);
        $annotations = [];
        $limited = false;

        foreach ($input['sources'] as $value) {
            $source = GraphAnnotationSource::from($value);
            $model = $source->model();
            Gate::authorize('viewAny', $model);
            if ($devices === [] || $from > $to) {
                continue;
            }

            $query = $model::hasAccess($request->user())->whereIntegerInRaw('device_id', $devices);
            [$time, $columns] = match ($source) {
                GraphAnnotationSource::Eventlog => ['datetime', ['datetime', 'type', 'message']],
                GraphAnnotationSource::Syslog => ['timestamp', ['program', 'msg']],
                GraphAnnotationSource::AlertLog => ['time_logged', ['rule_id', 'state']],
            };
            $key = $query->getModel()->getKeyName();
            $query->select([$key, 'device_id', ...$columns]);
            // Eventlog stores application-local datetimes. The other sources use database timestamps.
            if ($source === GraphAnnotationSource::Eventlog) {
                $query->whereBetween($time, [date('Y-m-d H:i:s', $from), date('Y-m-d H:i:s', $to)]);
            } else {
                $query->selectRaw("UNIX_TIMESTAMP(`$time`) as annotation_time")
                    ->whereRaw("`$time` BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)", [$from, $to]);
            }

            $rows = $query
                ->orderByDesc($time)
                ->orderByDesc($key)
                ->when($showDevice, fn ($query) => $query->with('device'))
                ->when($source === GraphAnnotationSource::AlertLog, fn ($query) => $query->with('rule:id,name'))
                ->limit(self::PER_SOURCE_LIMIT + 1)
                ->get();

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

        usort($annotations, fn (array $a, array $b) => $b['time'] <=> $a['time']);

        return response()->json(['annotations' => $annotations, 'limited' => $limited]);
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
        $state = match ($row->state) {
            AlertLogState::Clear => __('Ok (recovered)'),
            AlertLogState::Active => __('Alert'),
            AlertLogState::Acknowledged => __('Acknowledged'),
            AlertLogState::Worse => __('Worse'),
            AlertLogState::Better => __('Better'),
            AlertLogState::Changed => __('Changed'),
            AlertLogState::Recovered => __('Recovered'),
        };
        $rule = $row->rule?->name;

        return $rule ? "$rule ($state)" : $state;
    }
}
