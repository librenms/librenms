<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use LibreNMS\Enum\AlertScheduleStatus;
use LibreNMS\Enum\MaintenanceBehavior;

/**
 * @mixin \App\Models\AlertSchedule
 */
class MaintenanceScheduleResource extends JsonApiResource
{
    public const array STATUSES = [
        AlertScheduleStatus::SET => 'scheduled',
        AlertScheduleStatus::ACTIVE => 'active',
        AlertScheduleStatus::LAPSED => 'lapsed',
    ];

    private const array DAYS = [
        'Mo' => 'monday',
        'Tu' => 'tuesday',
        'We' => 'wednesday',
        'Th' => 'thursday',
        'Fr' => 'friday',
        'Sa' => 'saturday',
        'Su' => 'sunday',
    ];

    public static function behaviorName(MaintenanceBehavior $behavior): string
    {
        return lcfirst($behavior->name);
    }

    public function toType(Request $request): string
    {
        return 'maintenance-schedules';
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $recurring = (bool) $this->recurring;

        return [
            'title' => $this->title,
            'notes' => $this->notes,
            'behavior' => $this->behavior ? self::behaviorName($this->behavior) : null,
            'status' => self::STATUSES[$this->status] ?? null,
            'isRecurring' => $recurring,
            'startAt' => $this->start,
            // recurring schedules without an end date are stored with an end in the year 9000
            'endAt' => $recurring && $this->end->year >= 9000 ? null : $this->end,
            // no days stored means every day
            'recurringDays' => $recurring ? array_values(array_map(fn (string $day) => self::DAYS[$day], $this->recurring_day ?: array_keys(self::DAYS))) : null,
            'recurringStartTime' => $recurring ? $this->start_recurring_hr : null,
            'recurringEndTime' => $recurring ? $this->end_recurring_hr : null,
            'timezone' => config('app.timezone'),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        return [
            'devices' => route('api.v1.maintenance-schedules.devices', $this->schedule_id),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        return [
            'self' => route('api.v1.maintenance-schedules.show', $this->schedule_id),
        ];
    }
}
