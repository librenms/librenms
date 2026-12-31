<?php

namespace App\View\Components\Device\Overview;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Carbon\CarbonInterval;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;
use LibreNMS\Util\Time;

class Availability extends Component
{
    /**
     * @var array{days: array<int, array{date: string, availability: float, color: string, outages: array<int, string>|null}>, total: float, totalColor: string}
     */
    public array $availability;

    /**
     * Create a new component instance.
     */
    public function __construct(public readonly Device $device)
    {
        $this->availability = $this->calculateAvailability();
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        return view('components.device.overview.availability');
    }

    /**
     * @return array{days: array<int, array{date: string, availability: float, color: string, outages: array<int, string>|null}>, total: float, totalColor: string}
     */
    private function calculateAvailability(): array
    {
        $days = 90;
        $now = Time::now();
        $nowTs = $now->getTimestamp();
        $startTs = $now->copy()->subDays($days)->getTimestamp();
        $outages = $this->device->outages()
            ->toBase()
            ->where(fn ($query) => $query->whereNull('up_again')->orWhere('up_again', '>', $startTs))
            ->orderBy('going_down')
            ->get(['going_down', 'up_again']);
        $deviceCreated = $this->device->inserted?->getTimestamp();
        $okThreshold = (float) LibrenmsConfig::get('availablity.threshold_ok', 99.9);
        $warningThreshold = (float) LibrenmsConfig::get('availablity.threshold_warning', 95);
        $dateFormat = (string) LibrenmsConfig::get('dateformat.date', 'Y-m-d');
        $timeFormat = (string) LibrenmsConfig::get('dateformat.time', 'H:i:s');

        $currentDay = $now->copy()->subDays($days - 1)->startOfDay();
        $dayStarts = [];
        $dayEnds = [];
        $dayDates = [];
        $dayOutageSeconds = array_fill(0, $days, 0);
        $dayOutageLines = array_fill(0, $days, []);

        for ($day = 0; $day < $days; $day++) {
            $dayStarts[$day] = $currentDay->getTimestamp();
            $dayDates[$day] = $currentDay->format($dateFormat);
            $dayEnds[$day] = $currentDay->addDay()->getTimestamp();
        }

        $timeFormatter = $now->copy();
        $outageAtTemplate = __('Outage at :time · :duration');
        $outageTemplate = __('Outage · :duration');
        $durationCache = [];
        $totalOutage = 0;
        $firstDayIndex = 0;

        foreach ($outages as $outage) {
            $goingDown = (int) $outage->going_down;
            $upAgain = $outage->up_again ? (int) $outage->up_again : $nowTs;

            $totalDown = max($goingDown, $startTs);
            $totalUp = min($upAgain, $nowTs);
            if ($totalUp > $totalDown) {
                $totalOutage += $totalUp - $totalDown;
            }

            while ($firstDayIndex < $days && $dayEnds[$firstDayIndex] <= $goingDown) {
                $firstDayIndex++;
            }

            for ($day = $firstDayIndex; $day < $days && $dayStarts[$day] < $upAgain; $day++) {
                $down = max($goingDown, $dayStarts[$day]);
                $up = min($upAgain, $dayEnds[$day]);
                if ($up <= $down) {
                    continue;
                }

                $duration = $up - $down;
                $dayOutageSeconds[$day] += $duration;

                if ($deviceCreated !== null && $dayStarts[$day] < $deviceCreated) {
                    continue;
                }

                $durationText = $durationCache[$duration] ??= CarbonInterval::seconds($duration)->cascade()->forHumans(['short' => true, 'parts' => 2]);
                $dayOutageLines[$day][] = $goingDown >= $dayStarts[$day]
                    ? str_replace([':time', ':duration'], [$timeFormatter->setTimestamp($goingDown)->format($timeFormat), $durationText], $outageAtTemplate)
                    : str_replace(':duration', $durationText, $outageTemplate);
            }
        }

        $dayData = [];
        for ($day = 0; $day < $days; $day++) {
            $period = min(86400, $nowTs - $dayStarts[$day]);
            $availability = $period <= 0 ? 100.0 : max(0, min(100, 100 - ($dayOutageSeconds[$day] / $period * 100)));
            if ($deviceCreated !== null && $dayStarts[$day] < $deviceCreated) {
                $color = 'tw:bg-gray-300';
                $lines = null;
            } elseif ($availability >= $okThreshold) {
                $color = 'tw:bg-green-400';
                $lines = $dayOutageLines[$day];
            } elseif ($availability >= $warningThreshold) {
                $color = 'tw:bg-orange-400';
                $lines = $dayOutageLines[$day];
            } else {
                $color = 'tw:bg-red-500';
                $lines = $dayOutageLines[$day];
            }

            $dayData[] = [
                'date' => $dayDates[$day],
                'availability' => round($availability, 2),
                'color' => $color,
                'outages' => $lines,
            ];
        }

        $total = round(max(0, min(100, 100 - ($totalOutage / ($nowTs - $startTs) * 100))), 3);

        return [
            'days' => $dayData,
            'total' => $total,
            'totalColor' => $total >= $okThreshold ? '' : ($total >= $warningThreshold ? 'tw:text-orange-400' : 'tw:text-red-500'),
        ];
    }
}
