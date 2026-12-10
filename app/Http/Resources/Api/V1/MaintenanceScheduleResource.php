<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use Carbon\Carbon;
use Illuminate\Http\Request;
use LibreNMS\Enum\AlertScheduleStatus;
use LibreNMS\Enum\MaintenanceBehavior;

/**
 * @mixin \App\Models\AlertSchedule
 */
class MaintenanceScheduleResource extends JsonApiResource
{
    private const array STATUSES = [
        'scheduled' => AlertScheduleStatus::SET,
        'active' => AlertScheduleStatus::ACTIVE,
        'lapsed' => AlertScheduleStatus::LAPSED,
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

    public function toType(Request $request): string
    {
        return 'maintenance-schedules';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        $behaviors = [];
        foreach (MaintenanceBehavior::cases() as $behavior) {
            $behaviors[lcfirst($behavior->name)] = $behavior->value;
        }

        return [
            Field::attribute('title', 'title')->sortable()->filterable(),
            Field::attribute('notes', 'notes'),
            Field::named('behavior', 'behavior', $behaviors)->filterable(),
            // status is computed by the model, its filter is AlertSchedule::filterStatus()
            Field::named('status', 'status', self::STATUSES)->filterable(),
            Field::boolean('isRecurring', 'recurring')->filterable(),
            Field::attribute('startAt', 'start')->sortable(),
            // recurring schedules without an end date are stored with an end in the year 9000
            Field::computed('endAt', fn (): ?Carbon => $this->recurring && $this->end->year >= 9000 ? null : $this->end),
            // no days stored means every day
            Field::computed('recurringDays', fn (): ?array => $this->recurring
                ? array_values(array_map(fn (string $day): string => self::DAYS[$day], $this->recurring_day ?: array_keys(self::DAYS)))
                : null),
            Field::computed('recurringStartTime', fn (): ?string => $this->recurring ? $this->start_recurring_hr : null),
            Field::computed('recurringEndTime', fn (): ?string => $this->recurring ? $this->end_recurring_hr : null),
            Field::computed('timezone', fn (): string => config('app.timezone')),
        ];
    }

    /**
     * Devices is a to-many relationship, it has a related link but may not be included.
     *
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        return [
            'devices' => route('api.v1.maintenance-schedules.devices', $this->schedule_id),
        ];
    }
}
