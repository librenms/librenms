<?php

/**
 * AlertSchedule.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Models;

use App\Models\Traits\Filterable;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Date;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LibreNMS\Enum\AlertScheduleStatus;
use LibreNMS\Enum\MaintenanceBehavior;

/**
 * @method static \Database\Factories\AlertScheduleFactory factory(...$parameters)
 */
class AlertSchedule extends Model
{
    use Filterable;
    use HasFactory;

    public $timestamps = false;
    protected $table = 'alert_schedule';
    protected $primaryKey = 'schedule_id';
    protected $appends = ['start_recurring_dt', 'end_recurring_dt', 'start_recurring_hr', 'end_recurring_hr', 'status'];
    protected $fillable = ['title', 'notes', 'recurring', 'behavior'];

    private $timezone;
    private array $days = [
        'Mo' => 1,
        'Tu' => 2,
        'We' => 3,
        'Th' => 4,
        'Fr' => 5,
        'Sa' => 6,
        'Su' => 7,
    ];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->timezone = config('app.timezone');
    }

    protected static function booted(): void
    {
        static::creating(function (AlertSchedule $schedule): void {
            $schedule->behavior ??= MaintenanceBehavior::fromConfig();
        });

        static::saving(function (AlertSchedule $schedule): void {
            $schedule->notes ??= '';
        });

        static::deleting(function (AlertSchedule $schedule): void {
            $schedule->devices()->detach();
            $schedule->deviceGroups()->detach();
            $schedule->locations()->detach();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'behavior' => MaintenanceBehavior::class,
        ];
    }

    // ---- Accessors/Mutators ----

    /**
     * @return Attribute<string[], string[]|int[]|string|null>
     */
    protected function recurringDay(): Attribute
    {
        return Attribute::make(
            get: fn (?string $days): array => empty($days) ? [] : explode(',', str_replace(array_values($this->days), array_keys($this->days), $days)),
            set: fn (array|string|null $days): ?string => is_array($days) ? implode(',', $days) : $days,
        );
    }

    public function getStartAttribute()
    {
        return Date::parse($this->attributes['start'], 'UTC')->tz($this->timezone);
    }

    public function setStartAttribute($start): void
    {
        $this->attributes['start'] = $this->fromDateTime(Date::parse($start)->tz('UTC'));
    }

    public function getEndAttribute()
    {
        return Date::parse($this->attributes['end'], 'UTC')->tz($this->timezone);
    }

    public function setEndAttribute($end): void
    {
        $this->attributes['end'] = $this->fromDateTime(Date::parse($end)->tz('UTC'));
    }

    public function getStartRecurringDtAttribute()
    {
        return $this->start->toDateString();
    }

    public function getStartRecurringHrAttribute()
    {
        return $this->start->toTimeString('minute');
    }

    public function getEndRecurringDtAttribute()
    {
        $end = $this->end;

        return $end->year == '9000' ? null : $end->toDateString();
    }

    public function getEndRecurringHrAttribute()
    {
        return $this->end->toTimeString('minute');
    }

    public function setStartRecurringDtAttribute($date): void
    {
        $this->start = $this->start->setDateFrom(Date::parse($date, $this->timezone));
    }

    public function setStartRecurringHrAttribute($time): void
    {
        $this->start = $this->start->setTimeFrom(Date::parse($time, $this->timezone));
    }

    public function setEndRecurringDtAttribute($date): void
    {
        $this->end = $this->end->setDateFrom(Date::parse($date ?: '9000-09-09', $this->timezone));
    }

    public function setEndRecurringHrAttribute($time): void
    {
        $this->end = $this->end->setTimeFrom(Date::parse($time, $this->timezone));
    }

    /**
     * @return int \LibreNMS\Enum\AlertScheduleStatus
     */
    public function getStatusAttribute(): int
    {
        $now = Carbon::now();

        if ($now > $this->end) {
            return AlertScheduleStatus::LAPSED;
        }

        if (! $this->recurring) {
            return $now > $this->start ? AlertScheduleStatus::ACTIVE : AlertScheduleStatus::SET;
        }

        // recurring
        if ($now < $this->start) {
            return AlertScheduleStatus::SET;
        }

        $now_time = $now->secondsSinceMidnight();
        $start_time = $this->start->secondsSinceMidnight();
        $end_time = $this->end->secondsSinceMidnight();
        $spans_days = $start_time > $end_time;

        // check inside start and end times or outside start and end times (if we span a day)
        $active = $spans_days ? ($now_time < $end_time || $now_time >= $start_time) : ($now_time >= $start_time && $now_time < $end_time);

        // no days means every day, the same as scopeIsActive()
        $days = $this->attributes['recurring_day'] ?? null;

        return $active && ($days === null || Str::contains($days, $now->format('N'))) ? AlertScheduleStatus::ACTIVE : AlertScheduleStatus::SET;
    }

    // ---- Schedule windows ----

    /**
     * One window from start to end.
     */
    public function setOneTimeWindow(CarbonInterface $start, CarbonInterface $end): void
    {
        $this->recurring = false;
        $this->start = $start;
        $this->end = $end;
        $this->recurring_day = null;
    }

    /**
     * A daily window between two times, on the given days, from the start date until the end date.
     * Dates and times are in the schedule's timezone. Without an end date it never ends, and
     * without days it runs every day.
     *
     * @param  int[]|null  $days  ISO day numbers, 1 is Monday
     */
    public function setRecurringWindow(string $startDate, ?string $endDate, string $startTime, string $endTime, ?array $days): void
    {
        $this->recurring = true;
        $this->start = Date::parse("$startDate $startTime", $this->timezone);
        $this->end = Date::parse(($endDate ?? '9000-09-09') . " $endTime", $this->timezone);
        $this->recurring_day = empty($days) ? null : array_values(array_unique($days));
    }

    /**
     * Save the schedule and replace the devices, device groups and locations it covers.
     *
     * @param  int[]  $devices
     * @param  int[]  $deviceGroups
     * @param  int[]  $locations
     */
    public function saveWithTargets(array $devices, array $deviceGroups, array $locations): void
    {
        DB::transaction(function () use ($devices, $deviceGroups, $locations): void {
            $this->save();
            $this->devices()->sync($devices);
            $this->deviceGroups()->sync($deviceGroups);
            $this->locations()->sync($locations);
        });
    }

    // ---- Filters ----

    /**
     * The v1 API search filter: title or notes.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['title', 'notes'], $query, $value, $config);
    }

    /**
     * The v1 API status filter, by AlertScheduleStatus value.
     */
    public function filterStatus(Builder $query, mixed $value, array $config): void
    {
        $now = CarbonImmutable::now('UTC');

        $this->applyMappedFilter($query, $value, $config, fn (Builder $q, $status) => match ((int) $status) {
            AlertScheduleStatus::ACTIVE => $this->scopeIsActive($q),
            AlertScheduleStatus::LAPSED => $q->where('end', '<', $now),
            default => $q->where('end', '>=', $now)->whereNot(fn (Builder $active) => $this->scopeIsActive($active)),
        });
    }

    // ---- Query scopes ----

    /**
     * Schedules have no per-device access, the view permission sees all of them, as on the web page.
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return Gate::forUser($user)->allows('view', static::class) ? $query : $query->whereRaw('0 = 1');
    }

    public function scopeIsActive($query)
    {
        return $query->where(function ($query): void {
            $now = CarbonImmutable::now('UTC');
            $localDayNum = CarbonImmutable::now()->format('N');
            $query->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->where(function ($query) use ($now, $localDayNum): void {
                    $query->where('recurring', 0) // Non recurring simply between start and end
                    ->orWhere(function ($query) use ($now, $localDayNum): void {
                        $query->where('recurring', 1)
                            // Check the time is after the start date and before the end date, or end date is not set
                            ->where(function ($query) use ($now): void {
                                $query->where(function ($query) use ($now): void {
                                    // normal, inside one day
                                    $query->whereTime('start', '<', DB::raw('time(`end`)'))
                                        ->whereTime('start', '<=', $now->toTimeString())
                                        ->whereTime('end', '>', $now->toTimeString());
                                })->orWhere(function ($query) use ($now): void {
                                    // outside, spans days
                                    $query->whereTime('start', '>', DB::raw('time(`end`)'))
                                        ->where(function ($query) use ($now): void {
                                            $query->whereTime('start', '<=', $now->toTimeString())
                                                ->orWhereTime('end', '>', $now->toTimeString());
                                        });
                                });
                            })
                            // Check we are on the correct day of the week
                            ->where(function ($query) use ($localDayNum): void {
                                $query->where('recurring_day', 'like', "%{$localDayNum}%")
                                    ->orWhereNull('recurring_day');
                            });
                    });
                });
        });
    }

    // ---- Define Relationships ----
    /**
     * @return MorphToMany<Device, $this>
     */
    public function devices(): MorphToMany
    {
        return $this->morphedByMany(Device::class, 'alert_schedulable', 'alert_schedulables', 'schedule_id', 'alert_schedulable_id');
    }

    /**
     * @return MorphToMany<DeviceGroup, $this>
     */
    public function deviceGroups(): MorphToMany
    {
        return $this->morphedByMany(DeviceGroup::class, 'alert_schedulable', 'alert_schedulables', 'schedule_id', 'alert_schedulable_id');
    }

    /**
     * @return MorphToMany<Location, $this>
     */
    public function locations(): MorphToMany
    {
        return $this->morphedByMany(Location::class, 'alert_schedulable', 'alert_schedulables', 'schedule_id', 'alert_schedulable_id');
    }

    public function __toString(): string
    {
        return ($this->recurring ?
            'Recurring Alert Schedule (' . implode(',', $this->recurring_day) . ') ' :
            'Alert Schedule ')
            . "start: $this->start end: $this->end";
    }
}
