<?php

namespace LibreNMS\Cache;

use App\Models\AlertSchedule;
use Illuminate\Container\Attributes\Scoped;
use LibreNMS\Enum\MaintenanceStatus;

#[Scoped]
class DeviceMaintenanceCache
{
    /** @var array<int, MaintenanceStatus>|null schedules that apply to all rules, by device */
    private ?array $statuses = null;

    /** @var array<int, array<int, MaintenanceStatus>> schedules limited to specific rules, by device then rule */
    private array $ruleStatuses = [];

    /**
     * Without a rule only schedules that apply to all rules count. With a rule,
     * schedules limited to that rule count too and the most restrictive status wins.
     */
    public function statusFor(int $deviceId, ?int $ruleId = null): MaintenanceStatus
    {
        if ($this->statuses === null) {
            $this->build();
        }

        $status = $this->statuses[$deviceId] ?? MaintenanceStatus::None;

        if ($ruleId === null || ! isset($this->ruleStatuses[$deviceId][$ruleId])) {
            return $status;
        }

        return self::mostRestrictive($status, $this->ruleStatuses[$deviceId][$ruleId]);
    }

    private function build(): void
    {
        $this->statuses = [];
        $this->ruleStatuses = [];

        $schedules = AlertSchedule::isActive()
            ->with([
                'devices:device_id',
                'locations:id',
                'locations.devices:device_id,location_id',
                'deviceGroups:id',
                'deviceGroups.devices:device_id',
                'alertRules:id',
            ])
            ->get(['schedule_id', 'behavior']);

        foreach ($schedules as $schedule) {
            $status = MaintenanceStatus::fromBehavior($schedule->behavior);
            $ruleIds = $schedule->alertRules->pluck('id');

            foreach ($this->scheduleDeviceIds($schedule) as $deviceId) {
                if ($ruleIds->isEmpty()) {
                    $this->statuses[$deviceId] = $status;
                    continue;
                }

                foreach ($ruleIds as $ruleId) {
                    $this->ruleStatuses[$deviceId][$ruleId] = self::mostRestrictive(
                        $this->ruleStatuses[$deviceId][$ruleId] ?? MaintenanceStatus::None,
                        $status,
                    );
                }
            }
        }
    }

    /**
     * @return iterable<int>
     */
    private function scheduleDeviceIds(AlertSchedule $schedule): iterable
    {
        foreach ($schedule->devices as $device) {
            yield $device->device_id;
        }
        foreach ($schedule->locations as $location) {
            foreach ($location->devices as $device) {
                yield $device->device_id;
            }
        }
        foreach ($schedule->deviceGroups as $group) {
            foreach ($group->devices as $device) {
                yield $device->device_id;
            }
        }
    }

    private static function mostRestrictive(MaintenanceStatus $a, MaintenanceStatus $b): MaintenanceStatus
    {
        $rank = fn (MaintenanceStatus $status): int => match ($status) {
            MaintenanceStatus::SkipAlerts => 3,
            MaintenanceStatus::MuteAlerts => 2,
            MaintenanceStatus::RunAlerts => 1,
            MaintenanceStatus::None => 0,
        };

        return $rank($b) > $rank($a) ? $b : $a;
    }
}
