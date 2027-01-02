<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Syslog;
use App\Models\UserPref;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use LibreNMS\Util\Time;

class LogController extends Controller
{
    public function eventlog(Request $request, ?Device $device = null): View
    {
        $this->authorizeLogPage(Eventlog::class, $device);

        $request->validate([
            ...($device instanceof Device ? ['port' => 'nullable|int'] : []),
            ...Eventlog::filterValidationRules(),
        ]);

        $filter = $request->array('filter');
        if ($device instanceof Device && $request->filled('port')) {
            // Only an explicit query parameter overrides the port shortcut.
            parse_str($request->getQueryString() ?? '', $query);
            if (! array_key_exists('filter', $query)) {
                $filter = ['port' => ['eq' => $request->integer('port')]];
            }
        }

        return view($device instanceof Device ? 'device.tabs.logs.eventlog' : 'logs.eventlog', [
            'device' => $device,
            'filter' => $filter,
            'filterFields' => Eventlog::filterFieldDefinitions($device),
        ]);
    }

    public function syslog(Request $request, ?Device $device = null): View
    {
        $this->authorizeLogPage(Syslog::class, $device);

        $request->validate([
            'from' => 'exclude_if:from,today|nullable|date_or_relative',
            'to' => 'nullable|date_or_relative',
            ...Syslog::filterValidationRules(),
        ]);

        // a range in the url replaces the saved preset, '?from=&to=' explicitly clears it
        $from = $device instanceof Device || $request->hasAny(['from', 'to'])
            ? $request->string('from')->value()
            : (string) UserPref::getPref($request->user(), 'syslog_from');
        $today = $from === 'today';

        return view($device instanceof Device ? 'device.tabs.logs.syslog' : 'logs.syslog', [
            'device' => $device,
            'perPage' => max(50, (int) UserPref::getPref($request->user(), 'syslog_per_page')),
            'filter' => $request->array('filter'),
            'filterFields' => Syslog::filterFieldDefinitions(withDevice: ! $device instanceof Device),
            'from' => $today ? (string) Time::now()->startOfDay()->timestamp : $from,
            'today' => $today,
            'to' => $request->string('to')->value(),
        ]);
    }

    public function confirmSyslogExpunge(): View
    {
        $this->authorize('syslog.delete');

        return view('logs.syslog-expunge');
    }

    public function expungeSyslog(): RedirectResponse
    {
        $this->authorize('syslog.delete');

        Syslog::truncate();

        return to_route('syslog')->with('syslogCleared', true);
    }

    public function graylog(Request $request, ?Device $device = null): View
    {
        $this->authorizeLogPage(Syslog::class, $device); // Graylog replaces syslog

        $request->validate([
            ...($device instanceof Device ? [] : ['device' => 'nullable|int']),
            'stream' => 'nullable|alpha_num',
            'range' => 'nullable|int',
            'loglevel' => 'nullable|int|min:0|max:7',
        ]);

        return view($device instanceof Device ? 'device.tabs.logs.graylog' : 'logs.graylog', [
            'device' => $device ?? $this->requestedDevice($request),
            'stream' => $request->string('stream')->value(),
            'range' => $request->integer('range'),
            'loglevel' => $request->filled('loglevel') ? $request->integer('loglevel') : null,
        ]);
    }

    private function authorizeLogPage(string $model, ?Device $device): void
    {
        if ($device instanceof Device) {
            $this->authorize('view', $device);
        }

        $this->authorize('viewAny', $model);
    }

    private function requestedDevice(Request $request): ?Device
    {
        return $request->filled('device')
            ? Device::hasAccess($request->user())->find($request->integer('device'))
            : null;
    }
}
