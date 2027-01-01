<?php

namespace App\Http\Controllers;

use App\Http\Requests\AlertScheduleRequest;
use App\Models\AlertRule;
use App\Models\AlertSchedule;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\UserPref;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\MaintenanceBehavior;

class AlertScheduleController extends Controller
{
    public function index(): View
    {
        $this->authorize('viewAny', AlertSchedule::class);

        return view('alert-schedule.index', [
            'defaultBehavior' => MaintenanceBehavior::fromConfig()->value,
        ]);
    }

    public function show(AlertSchedule $alertSchedule): JsonResponse
    {
        $this->authorize('view', $alertSchedule);

        return $this->scheduleResponse($alertSchedule);
    }

    public function edit(AlertSchedule $alertSchedule): JsonResponse
    {
        $this->authorize('update', $alertSchedule);

        return $this->scheduleResponse($alertSchedule);
    }

    private function scheduleResponse(AlertSchedule $alertSchedule): JsonResponse
    {
        $targets = $alertSchedule->devices()->get()
            ->map(fn (Device $device): array => ['id' => $device->device_id, 'text' => $device->display])
            ->concat($alertSchedule->deviceGroups()->get()
                ->map(fn (DeviceGroup $group): array => ['id' => 'g' . $group->id, 'text' => $group->name]))
            ->concat($alertSchedule->locations()->get()
                ->map(fn (Location $location): array => ['id' => 'l' . $location->id, 'text' => $location->location]));

        return response()->json(array_merge($alertSchedule->toArray(), [
            'targets' => $targets->values(),
            'rules' => $alertSchedule->alertRules()->get(['alert_rules.id', 'alert_rules.name'])
                ->map(fn (AlertRule $rule): array => ['id' => $rule->id, 'text' => $rule->name])->values(),
        ]));
    }

    public function store(AlertScheduleRequest $request): JsonResponse
    {
        $alertSchedule = $this->save($request, new AlertSchedule);

        return response()->json([
            'message' => __('Maintenance scheduled'),
            'schedule_id' => $alertSchedule->schedule_id,
        ], 201);
    }

    public function update(AlertScheduleRequest $request, AlertSchedule $alertSchedule): JsonResponse
    {
        $this->save($request, $alertSchedule);

        return response()->json([
            'message' => __('Maintenance updated'),
            'schedule_id' => $alertSchedule->schedule_id,
        ]);
    }

    public function end(AlertSchedule $alertSchedule): JsonResponse
    {
        $this->authorize('update', $alertSchedule);

        $alertSchedule->end = Carbon::now();
        $alertSchedule->save();

        return response()->json([
            'message' => __('Maintenance has been ended'),
        ]);
    }

    public function destroy(AlertSchedule $alertSchedule): JsonResponse
    {
        $this->authorize('delete', $alertSchedule);

        DB::transaction(function () use ($alertSchedule): void {
            $alertSchedule->devices()->detach();
            $alertSchedule->deviceGroups()->detach();
            $alertSchedule->locations()->detach();
            $alertSchedule->delete();
        });

        return response()->json([
            'message' => __('Maintenance schedule has been removed'),
        ]);
    }

    private function save(AlertScheduleRequest $request, AlertSchedule $alertSchedule): AlertSchedule
    {
        $validated = $request->validated();

        $alertSchedule->fill([
            'title' => $validated['title'],
            'notes' => $validated['notes'] ?? '',
            'behavior' => $request->enum('behavior', MaintenanceBehavior::class),
            'recurring' => (int) $validated['recurring'],
        ]);

        if ($validated['recurring']) {
            $alertSchedule->start = Carbon::parse($validated['start_recurring_dt'] . ' ' . $validated['start_recurring_hr']);
            $alertSchedule->end = Carbon::parse(($validated['end_recurring_dt'] ?? '9000-09-09') . ' ' . $validated['end_recurring_hr']);
            $alertSchedule->recurring_day = empty($validated['recurring_day']) ? null : $validated['recurring_day'];
        } else {
            $start = Carbon::parse($validated['start']);
            if (! empty($validated['duration'])) {
                [$hours, $minutes] = explode(':', (string) $validated['duration']);
                $end = $start->copy()->addHours((int) $hours)->addMinutes((int) $minutes);
            } else {
                $end = Carbon::parse($validated['end']);
            }

            $alertSchedule->start = $start;
            $alertSchedule->end = $end;
            $alertSchedule->recurring_day = null;
        }

        [$devices, $groups, $locations] = $this->parseTargets($validated['maps']);
        $rules = array_map(intval(...), $validated['rules'] ?? []);

        DB::transaction(function () use ($alertSchedule, $devices, $groups, $locations, $rules): void {
            $alertSchedule->save();
            $alertSchedule->devices()->sync($devices);
            $alertSchedule->deviceGroups()->sync($groups);
            $alertSchedule->locations()->sync($locations);
            $alertSchedule->alertRules()->sync($rules);
        });

        if ($alertSchedule->notes && UserPref::getPref($request->user(), 'add_schedule_note_to_device')) {
            $this->addNoteToDevices($devices, $alertSchedule->notes);
        }

        return $alertSchedule;
    }

    /**
     * Split prefixed select2 ids into device, device group, and location ids
     *
     * @param  string[]  $maps
     * @return array{int[], int[], int[]}
     */
    private function parseTargets(array $maps): array
    {
        $devices = [];
        $groups = [];
        $locations = [];

        foreach ($maps as $target) {
            if (str_starts_with($target, 'g')) {
                $groups[] = (int) substr($target, 1);
            } elseif (str_starts_with($target, 'l')) {
                $locations[] = (int) substr($target, 1);
            } else {
                $devices[] = (int) $target;
            }
        }

        return [$devices, $groups, $locations];
    }

    /**
     * @param  int[]  $device_ids
     */
    private function addNoteToDevices(array $device_ids, string $notes): void
    {
        $note = Carbon::now()->format('Y-m-d H:i') . ' Alerts delayed: ' . $notes;

        Device::whereIntegerInRaw('device_id', $device_ids)->get()->each(function (Device $device) use ($note): void {
            $device->notes = empty($device->notes) ? $note : $device->notes . PHP_EOL . $note;
            $device->save();
        });
    }
}
