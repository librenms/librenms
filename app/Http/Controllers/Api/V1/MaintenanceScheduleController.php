<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\MaintenanceScheduleResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertSchedule;
use Closure;
use LibreNMS\Enum\MaintenanceBehavior;

class MaintenanceScheduleController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        $this->authorize('viewAny', AlertSchedule::class);
        $request->allowIncludes([]);

        $behaviors = [];
        foreach (MaintenanceBehavior::cases() as $behavior) {
            $behaviors[MaintenanceScheduleResource::behaviorName($behavior)] = $behavior->value;
        }
        $statuses = array_combine(MaintenanceScheduleResource::STATUSES, MaintenanceScheduleResource::STATUSES);

        return MaintenanceScheduleResource::collection($request->paginate(
            AlertSchedule::query(),
            sorts: [
                'title' => 'title',
                'startAt' => 'start',
                'endAt' => 'end',
            ],
            filters: [
                'id' => 'schedule_id',
                'search' => 'search',
                'title' => 'title',
                'behavior' => ['behavior', self::namedValueFilter($behaviors)],
                'status' => ['status', self::namedValueFilter($statuses)],
                'isRecurring' => ['recurring', ResourceRequest::booleanFilter()],
            ],
        ));
    }

    public function show(ResourceRequest $request, AlertSchedule $maintenanceSchedule): MaintenanceScheduleResource
    {
        $this->authorize('view', $maintenanceSchedule);
        $request->allowIncludes([]);

        return new MaintenanceScheduleResource($maintenanceSchedule);
    }

    /**
     * Converts API names to stored values, only equality and set operators.
     * An unknown name is a bad request.
     *
     * @param  array<string, int|string>  $values  API name => stored value
     * @return Closure(mixed, string): (int|string|list<int|string>|null)
     */
    private static function namedValueFilter(array $values): Closure
    {
        return function (mixed $value, string $operator) use ($values): int|string|array|null {
            if (! in_array($operator, ['eq', 'neq', 'in', 'not_in'], true)) {
                return null;
            }

            if (! is_array($value)) {
                return $values[$value] ?? null;
            }

            $converted = array_map(fn ($name) => $values[$name] ?? null, array_values($value));

            return in_array(null, $converted, true) ? null : $converted;
        };
    }
}
