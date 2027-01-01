<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\AlertSchedule;
use Carbon\Carbon;
use Illuminate\Http\Request;
use LibreNMS\Enum\AlertScheduleStatus;
use LibreNMS\Enum\MaintenanceBehavior;

/**
 * @mixin AlertSchedule
 */
class MaintenanceScheduleResource extends JsonApiResource
{
    public static string $model = AlertSchedule::class;

    private const array STATUSES = [
        'scheduled' => AlertScheduleStatus::SET,
        'active' => AlertScheduleStatus::ACTIVE,
        'lapsed' => AlertScheduleStatus::LAPSED,
    ];

    /**
     * Day names by the model's day abbreviations, in ISO order (Monday is day 1).
     */
    public const array DAYS = [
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
        return [
            Field::attribute('title', 'title')->sortable()->filterable(),
            Field::attribute('notes', 'notes'),
            Field::named('behavior', 'behavior', self::behaviors())->filterable(),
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
     * Behavior values by name, such as skipAlerts.
     *
     * @return array<string, int>
     */
    public static function behaviors(): array
    {
        $behaviors = [];
        foreach (MaintenanceBehavior::cases() as $behavior) {
            $behaviors[lcfirst($behavior->name)] = $behavior->value;
        }

        return $behaviors;
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toMany('devices', DeviceResource::class),
            Relationship::toMany('deviceGroups', DeviceGroupResource::class),
            Relationship::toMany('locations', LocationResource::class),
        ];
    }
}
