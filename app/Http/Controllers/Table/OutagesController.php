<?php

/**
 * OutagesController.php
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
 * @copyright  2020 Thomas Berberich
 * @author     Thomas Berberich <sourcehhdoctor@gmail.com>
 */

namespace App\Http\Controllers\Table;

use App\Models\DeviceOutage;
use Carbon\Carbon;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use LibreNMS\Util\Time;
use LibreNMS\Util\Url;

/**
 * @extends TableController<DeviceOutage>
 */
class OutagesController extends TableController
{
    protected ?string $model = DeviceOutage::class;
    protected bool $countTotal = false;

    protected function rules(): array
    {
        return [
            'device' => 'nullable|int',
            'from' => 'nullable|date_or_relative',
            'to' => 'nullable|date_or_relative',
            'status' => 'nullable|in:current,previous,all',
        ];
    }

    protected function filterFields(Request $request): array
    {
        return [
            'device_id' => 'device',
        ];
    }

    protected function sortFields(Request $request): array
    {
        return ['going_down', 'up_again', 'device_id'];
    }

    /**
     * Defines the base query for this resource
     */
    protected function baseQuery(Request $request): Builder
    {
        $this->authorize('viewAny', DeviceOutage::class);

        $from_ts = Time::parseInput($request->from);
        $to_ts = Time::parseInput($request->to);

        return DeviceOutage::hasAccess($request->user())
            ->with('device')
            ->whereHas('device', function ($query): void {
                $query->where('disabled', 0);
            })
            ->when($from_ts || $to_ts, function ($query) use ($request, $from_ts, $to_ts): void {
                if ($request->status === 'current') {
                    // Current outages: only filter by start date within range
                    $this->applyDateRangeCondition($query, 'going_down', $from_ts, $to_ts);
                } elseif ($request->status === 'previous') {
                    // Previous outages: both start AND end must be within range
                    $query->where(function ($q) use ($from_ts, $to_ts): void {
                        $this->applyDateRangeCondition($q, 'going_down', $from_ts, $to_ts);
                        $this->applyDateRangeCondition($q, 'up_again', $from_ts, $to_ts);
                    });
                } else {
                    // All outages: use original logic (any overlap with range)
                    // Outage starts within range
                    $this->applyDateRangeCondition($query, 'going_down', $from_ts, $to_ts);

                    // Outage either has not ended, or end is within date range
                    $query->where(function ($q) use ($from_ts, $to_ts): void {
                        // OR outage ends within range (if it has ended)
                        $q->where(function ($subQuery) use ($from_ts, $to_ts): void {
                            $this->applyDateRangeCondition($subQuery, 'up_again', $from_ts, $to_ts);
                            $subQuery->orWhereNull('up_again');
                        });
                    });
                }
            })
            ->when($request->status === 'current', function ($query): void {
                $query->whereNull('up_again');
            })
            ->when($request->status === 'previous', function ($query): void {
                $query->whereNotNull('up_again');
            });
    }

    /**
     * @param  DeviceOutage  $model
     * @return array<string, scalar>
     */
    public function formatItem(Model $model): array
    {
        $start = $this->formatDatetime($model->going_down);
        $end = $model->up_again ? $this->formatDatetime($model->up_again) : '-';

        return [
            'status' => $this->statusLabel($model),
            'going_down' => $start,
            'up_again' => $end,
            'device_id' => Url::modernDeviceLink($model->device),
            'duration' => $this->asDuration($model)->forHumans(['parts' => 2]),
        ];
    }

    private function asDuration(DeviceOutage $outage): CarbonInterval
    {
        $start = Carbon::createFromTimestamp($outage->going_down);
        $end = $outage->up_again ? Carbon::createFromTimestamp($outage->up_again) : Carbon::now();

        return $end->diffAsCarbonInterval($start);
    }

    private function formatDatetime(?int $timestamp): string
    {
        if (! $timestamp) {
            return '';
        }

        // Convert epoch to local time
        return Time::format($timestamp, 'compact');
    }

    private function statusLabel(DeviceOutage $outage): string
    {
        if (empty($outage->up_again)) {
            $label = 'label-danger';
        } else {
            $label = 'label-success';
        }

        return "<span class='alert-status " . $label . "'></span>";
    }

    /**
     * Get headers for CSV export
     */
    protected function getExportHeaders(): array
    {
        return [
            'Device Hostname',
            'Start',
            'End',
            'Duration',
        ];
    }

    /**
     * Format a row for CSV export
     *
     * @param  DeviceOutage  $outage
     * @return array<scalar>
     */
    protected function formatExportRow(Model $outage): array
    {
        $device = $outage->device;

        return [
            $outage->device ? $device->display : '',
            Carbon::createFromTimestamp($outage->going_down)->toIso8601ZuluString(),
            $outage->up_again ? Carbon::createFromTimestamp($outage->up_again)->toIso8601ZuluString() : '-',
            $this->asDuration($outage)->format('%H:%I:%S'),
        ];
    }

    private function applyDateRangeCondition(Builder $query, string $column, ?int $from_ts, ?int $to_ts): void
    {
        if ($from_ts && $to_ts) {
            $query->whereBetween($column, [$from_ts, $to_ts]);
        } elseif ($from_ts) {
            $query->where($column, '>=', $from_ts);
        } elseif ($to_ts) {
            $query->where($column, '<=', $to_ts);
        }
    }
}
