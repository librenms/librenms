<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\MaintenanceScheduleRequest;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\MaintenanceScheduleResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\AlertSchedule;
use Date;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\MaintenanceBehavior;

class MaintenanceScheduleController extends Controller
{
    public function index(ResourceRequest $request): ResourceCollection
    {
        return $request->collection(MaintenanceScheduleResource::class, AlertSchedule::query());
    }

    public function show(ResourceRequest $request, AlertSchedule $maintenanceSchedule): MaintenanceScheduleResource
    {
        return $request->single(MaintenanceScheduleResource::class, $maintenanceSchedule);
    }

    public function store(MaintenanceScheduleRequest $request): JsonResponse
    {
        $schedule = new AlertSchedule;
        $this->save($schedule, $request);

        return new MaintenanceScheduleResource($schedule->refresh())
            ->response()
            ->setStatusCode(201)
            ->header('Location', route('api.v1.maintenance-schedules.show', $schedule->schedule_id));
    }

    public function update(MaintenanceScheduleRequest $request, AlertSchedule $maintenanceSchedule): MaintenanceScheduleResource
    {
        $this->save($maintenanceSchedule, $request);

        return new MaintenanceScheduleResource($maintenanceSchedule->refresh());
    }

    public function destroy(AlertSchedule $maintenanceSchedule): Response
    {
        $this->authorize('delete', $maintenanceSchedule);

        DB::transaction(fn (): ?bool => $maintenanceSchedule->delete());

        return response()->noContent();
    }

    private function save(AlertSchedule $schedule, MaintenanceScheduleRequest $request): void
    {
        $attributes = $request->resourceAttributes();

        $schedule->title = $attributes['title'];
        $schedule->notes = $attributes['notes'] ?? null;
        if (isset($attributes['behavior'])) {
            $schedule->behavior = MaintenanceBehavior::from(MaintenanceScheduleResource::behaviors()[$attributes['behavior']]);
        }

        if ($request->isRecurring()) {
            $dayNumbers = array_flip(array_values(MaintenanceScheduleResource::DAYS));
            $schedule->setRecurringWindow(
                MaintenanceScheduleRequest::localDate($attributes['startAt']),
                isset($attributes['endAt']) ? MaintenanceScheduleRequest::localDate($attributes['endAt']) : null,
                $attributes['recurringStartTime'],
                $attributes['recurringEndTime'],
                array_map(fn (string $day): int => $dayNumbers[$day] + 1, $attributes['recurringDays'] ?? []),
            );
        } else {
            $schedule->setOneTimeWindow(Date::parse($attributes['startAt']), Date::parse($attributes['endAt']));
        }

        $schedule->saveWithTargets(
            $this->relatedIds($request, 'devices', $schedule),
            $this->relatedIds($request, 'deviceGroups', $schedule),
            $this->relatedIds($request, 'locations', $schedule),
        );
    }

    /**
     * The ids sent for a relationship, or the current ones when an update leaves it unchanged.
     *
     * @return int[]
     */
    private function relatedIds(MaintenanceScheduleRequest $request, string $relationship, AlertSchedule $schedule): array
    {
        $ids = $request->relatedIds($relationship);

        if ($ids !== null) {
            return array_map(intval(...), $ids);
        }

        if (! $schedule->exists) {
            return [];
        }

        $relation = match ($relationship) {
            'devices' => $schedule->devices(),
            'deviceGroups' => $schedule->deviceGroups(),
            default => $schedule->locations(),
        };

        return $relation->allRelatedIds()->map(fn (mixed $id): int => (int) $id)->all();
    }
}
