<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Http\Resources\Api\V1\MaintenanceScheduleResource;
use App\Models\AlertSchedule;
use Date;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Creates or updates a maintenance schedule.
 *
 * A one-time schedule runs from startAt to endAt. A recurring schedule runs daily between
 * recurringStartTime and recurringEndTime on recurringDays (none means every day), from
 * the date of startAt until the date of endAt (none means it never ends). Times without
 * an offset are in the schedule's timezone.
 */
final class MaintenanceScheduleRequest extends JsonApiWriteRequest
{
    private const string DATE_TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?$/';
    private const string DATE_OR_DATE_TIME = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})?)?$/';

    private const array RELATIONSHIPS = ['devices', 'deviceGroups', 'locations'];

    public function authorize(): bool
    {
        $schedule = $this->record();

        return $schedule instanceof AlertSchedule
            ? (bool) $this->user()?->can('update', $schedule)
            : (bool) $this->user()?->can('create', AlertSchedule::class);
    }

    public function isRecurring(): bool
    {
        return filter_var($this->input('data.attributes.isRecurring', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The date of a date or date time, in the schedule's timezone.
     */
    public static function localDate(string $value): string
    {
        return Date::parse($value)->tz((string) config('app.timezone'))->toDateString();
    }

    protected function resource(): string
    {
        return MaintenanceScheduleResource::class;
    }

    protected function readOnlyAttributes(): array
    {
        return ['status', 'timezone'];
    }

    protected function writableRelationships(): array
    {
        return self::RELATIONSHIPS;
    }

    protected function attributeRules(): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'behavior' => ['sometimes', 'string', Rule::in(array_keys(MaintenanceScheduleResource::behaviors()))],
            'isRecurring' => ['sometimes', 'boolean'],
        ];

        if (! $this->isRecurring()) {
            return [
                ...$rules,
                'startAt' => ['required', 'string', 'regex:' . self::DATE_TIME, 'date'],
                'endAt' => ['required', 'string', 'regex:' . self::DATE_TIME, 'date', 'after:data.attributes.startAt'],
            ];
        }

        return [
            ...$rules,
            'startAt' => ['required', 'string', 'regex:' . self::DATE_OR_DATE_TIME, 'date'],
            'endAt' => ['nullable', 'string', 'regex:' . self::DATE_OR_DATE_TIME, 'date'],
            'recurringDays' => ['nullable', 'list'],
            'recurringDays.*' => ['string', Rule::in(array_values(MaintenanceScheduleResource::DAYS))],
            'recurringStartTime' => ['required', 'date_format:H:i'],
            'recurringEndTime' => ['required', 'date_format:H:i'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->hasTargets()) {
                    $validator->errors()->add('data.relationships', 'A maintenance schedule needs at least one device, device group or location.');
                }
            },
            function (Validator $validator): void {
                $start = $this->input('data.attributes.startAt');
                $end = $this->input('data.attributes.endAt');
                $errors = $validator->errors();

                if ($this->isRecurring() && is_string($start) && is_string($end)
                    && ! $errors->has('data.attributes.startAt') && ! $errors->has('data.attributes.endAt')
                    && self::localDate($end) < self::localDate($start)) {
                    $errors->add('data.attributes.endAt', 'The end date must be on or after the start date.');
                }
            },
        ];
    }

    /**
     * At least one device, device group or location, counting the current ones of relationships an update leaves unchanged.
     */
    private function hasTargets(): bool
    {
        $schedule = $this->record();

        foreach (self::RELATIONSHIPS as $name) {
            $sent = $this->input("data.relationships.$name.data");
            $count = match (true) {
                is_array($sent) => count($sent),
                ! $schedule instanceof AlertSchedule => 0,
                $name === 'devices' => $schedule->devices()->count(),
                $name === 'deviceGroups' => $schedule->deviceGroups()->count(),
                default => $schedule->locations()->count(),
            };

            if ($count > 0) {
                return true;
            }
        }

        return false;
    }
}
