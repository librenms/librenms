<?php

declare(strict_types=1);

namespace LibreNMS\Applications;

use App\Models\Application;
use LibreNMS\Util\Time;

class Haproxy extends ApplicationDefinition
{
    public const string TYPE = 'haproxy';
    protected const ?string NAME = 'HAProxy';
    protected const ?string DOCS = 'HAProxy';

    protected const ?array OVERVIEW = [
        'srv_states',
        'be_states',
        'traffic',
        'sessions',
        'rates',
        'hrsp',
        'errors',
        'denied',
        'aborts',
        'retries',
        'queue',
    ];

    /** @var list<string> page options that select an item, passed along to the graphs */
    private const array ITEM_OPTIONS = ['haproxy_fe', 'haproxy_be', 'haproxy_srv', 'haproxy_li'];

    private const array TYPE_NAMES = [
        'fe' => 'Frontend',
        'be' => 'Backend',
        'srv' => 'Server',
        'li' => 'Listener',
    ];

    /**
     * Builds the device page for one of four views, picked by the page options:
     * the totals overview, the status table of everything (haproxy_page=status),
     * or a single frontend, backend, server, or listener (haproxy_fe, haproxy_be,
     * haproxy_be + haproxy_srv, haproxy_fe + haproxy_li).
     */
    protected function buildDevicePage(ApplicationPage $page, Application $application): void
    {
        $appData = $application->data ?? [];
        $frontends = $appData['frontends'] ?? [];
        $backends = $appData['backends'] ?? [];
        $servers = $appData['servers'] ?? [];
        $listeners = $appData['listeners'] ?? [];
        ksort($frontends);
        ksort($backends);

        $frontend = $page->option('haproxy_fe');
        $backend = $page->option('haproxy_be');
        $server = $page->option('haproxy_srv');
        $listener = $page->option('haproxy_li');

        $viewType = 'totals';
        $itemInfo = null;
        if ($backend !== null && $server !== null) {
            $viewType = 'srv';
            $itemInfo = $servers[$backend][$server] ?? null;
        } elseif ($frontend !== null && $listener !== null) {
            $viewType = 'li';
            $itemInfo = $listeners[$frontend][$listener] ?? null;
        } elseif ($backend !== null) {
            $viewType = 'be';
            $itemInfo = $backends[$backend] ?? null;
        } elseif ($frontend !== null) {
            $viewType = 'fe';
            $itemInfo = $frontends[$frontend] ?? null;
        } elseif ($page->option('haproxy_page') === 'status') {
            // the status table for everything can get massive, so it gets its own page
            $viewType = 'status';
        }

        $page->addFilter('HAProxy', 'haproxy_page', ['' => 'Overview', 'status' => 'Status'], $viewType === 'totals' || $viewType === 'status' ? $page->option('haproxy_page') : false);
        $frontendNames = array_map(strval(...), array_keys($frontends));
        $page->addFilter('Frontends', 'haproxy_fe', array_combine($frontendNames, $frontendNames), $frontend ?? false);
        $backendNames = array_map(strval(...), array_keys($backends));
        $page->addFilter('Backends', 'haproxy_be', array_combine($backendNames, $backendNames), $backend ?? false);

        if ($backend !== null && ! empty($servers[$backend])) {
            $serverNames = array_map(strval(...), array_keys($servers[$backend]));
            sort($serverNames);
            $page->addFilter('Servers in ' . $backend, 'haproxy_srv', array_combine($serverNames, $serverNames), $server ?? false, ['haproxy_be' => $backend]);
        }
        if ($frontend !== null && ! empty($listeners[$frontend])) {
            $listenerNames = array_map(strval(...), array_keys($listeners[$frontend]));
            sort($listenerNames);
            $page->addFilter('Listeners in ' . $frontend, 'haproxy_li', array_combine($listenerNames, $listenerNames), $listener ?? false, ['haproxy_fe' => $frontend]);
        }

        $statusRows = [];
        if ($viewType === 'status') {
            foreach ($frontends as $proxyName => $info) {
                $statusRows[] = $this->statusRow('fe', (string) $proxyName, $application->deviceAppsUrl(['haproxy_fe' => $proxyName]), $info);
            }
            foreach ($backends as $proxyName => $info) {
                $statusRows[] = $this->statusRow('be', (string) $proxyName, $application->deviceAppsUrl(['haproxy_be' => $proxyName]), $info);
            }
        }
        if ($viewType === 'status' || $viewType === 'be') {
            $shownServers = $viewType === 'be' ? [$backend => $servers[$backend] ?? []] : $servers;
            ksort($shownServers);
            foreach ($shownServers as $proxyName => $proxyServers) {
                ksort($proxyServers);
                foreach ($proxyServers as $serverName => $info) {
                    $url = $application->deviceAppsUrl(['haproxy_be' => $proxyName, 'haproxy_srv' => $serverName]);
                    $statusRows[] = $this->statusRow('srv', $proxyName . '/' . $serverName, $url, $info);
                }
            }
        } elseif ($itemInfo !== null) {
            $itemName = implode('/', array_filter([$frontend ?? $backend, $server ?? $listener], fn (?string $name): bool => $name !== null));
            $statusRows[] = $this->statusRow($viewType, $itemName, null, $itemInfo);
        }

        if ($statusRows !== []) {
            $page->content = view('apps.haproxy-status', ['rows' => $statusRows]);
        }

        // the status page is just the table
        if ($viewType === 'status') {
            return;
        }

        $sharedDefinitions = require base_path('includes/haproxy-shared.inc.php');
        $graphDefinitions = require base_path('includes/html/graphs/application/haproxy-definitions.inc.php');

        // http only graphs are skipped if it is known to not be http,
        // for the totals that is if no frontends or backends are http
        if ($viewType === 'totals') {
            $isHttp = false;
            foreach ([...array_values($frontends), ...array_values($backends)] as $info) {
                if (($info['mode'] ?? null) === 'http') {
                    $isHttp = true;
                    break;
                }
            }
        } else {
            $isHttp = ! isset($itemInfo['mode']) || $itemInfo['mode'] === 'http';
        }

        // RRD name of the item being viewed, used for checking if gated groups are active
        $itemRrd = match ($viewType) {
            'fe' => 'fe_-_' . $frontend,
            'be' => 'be_-_' . $backend,
            'srv' => 'srv_-_' . $backend . '_-_' . $server,
            'li' => 'li_-_' . $frontend . '_-_' . $listener,
            default => null,
        };

        $graphVars = ['id' => $application->app_id];
        foreach (self::ITEM_OPTIONS as $option) {
            $graphVars[$option] = $page->option($option);
        }

        foreach ($graphDefinitions as $graphKey => $definition) {
            if (! in_array($viewType, $definition['types'], true) || ($definition['http'] && ! $isHttp)) {
                continue;
            }

            // gated groups, such as QUIC, are only shown once they have been seen active
            $group = $definition['group'] ?? null;
            if ($group !== null && $sharedDefinitions['groups'][$group]['gated']) {
                $activeItems = $appData['gated'][$group] ?? [];
                if ($viewType === 'totals' ? $activeItems === [] : ! isset($activeItems[$itemRrd])) {
                    continue;
                }
            }

            $page->addGraph($definition['title'], $this->graphType($graphKey), $graphVars);
        }
    }

    /**
     * Turns the info the poller saved for one item into a display ready row for the
     * apps.haproxy-status view. Used by the status page, the backend view for each of
     * its servers, and the single item views.
     *
     * Args:
     * - $type :: item type, one of fe, be, srv, or li
     * - $name :: display name, the proxy name, or "proxy/server" for servers and listeners
     * - $url :: link to the item's own view, or null to show the name unlinked
     * - $info :: the item's entry from the app data frontends, backends, servers, or
     *   listeners arrays, with keys like status, mode, check_status, check_desc,
     *   check_health, check_rise, check_fall, weight, lastchg, and lastsess
     *
     * Returns an array with these keys, all strings besides url:
     * - type :: Frontend, Backend, Server, or Listener
     * - name, url :: as passed
     * - status :: raw status, such as "UP 1/3"
     * - statusClass :: bootstrap label class picked from the first word of the status
     * - mode, check, checkDescription, weight :: as polled, blank if missing
     * - checkHealth :: like "3/4 (rise 2, fall 3)", blank if missing
     * - lastChange, lastSession :: time since, lastSession is "never" when polled as -1
     *
     * Example:
     *   $this->statusRow('srv', 'web/app1', $url, ['status' => 'UP', 'check_health' => 4, 'check_rise' => 2, 'check_fall' => 3])
     *   returns type 'Server', statusClass 'label-success', checkHealth '4/4 (rise 2, fall 3)', ...
     *
     * @param  array<string, mixed>  $info
     * @return array{type: string, name: string, url: ?string, status: string, statusClass: string, mode: string, check: string, checkDescription: string, checkHealth: string, weight: string, lastChange: string, lastSession: string}
     */
    private function statusRow(string $type, string $name, ?string $url, array $info): array
    {
        $status = (string) ($info['status'] ?? '');

        // health goes from 0 to rise+fall-1, being UP at rise or more
        $checkHealth = '';
        if (isset($info['check_health'], $info['check_rise'], $info['check_fall'])) {
            $checkHealth = $info['check_health'] . '/' . ($info['check_rise'] + $info['check_fall'] - 1)
                . ' (rise ' . $info['check_rise'] . ', fall ' . $info['check_fall'] . ')';
        }

        $lastSession = '';
        if (isset($info['lastsess'])) {
            $lastSession = $info['lastsess'] < 0 ? 'never' : Time::formatInterval((int) $info['lastsess']);
        }

        return [
            'type' => self::TYPE_NAMES[$type],
            'name' => $name,
            'url' => $url,
            'status' => $status,
            // only the first word matters, as status may be like "UP 1/3"
            'statusClass' => match (strtok($status, ' ')) {
                'UP', 'OPEN' => 'label-success',
                'DOWN' => 'label-danger',
                'MAINT', 'DRAIN', 'NOLB' => 'label-warning',
                default => 'label-default',
            },
            'mode' => (string) ($info['mode'] ?? ''),
            'check' => (string) ($info['check_status'] ?? ''),
            'checkDescription' => (string) ($info['check_desc'] ?? ''),
            'checkHealth' => $checkHealth,
            'weight' => (string) ($info['weight'] ?? ''),
            'lastChange' => isset($info['lastchg']) ? Time::formatInterval((int) $info['lastchg']) : '',
            'lastSession' => $lastSession,
        ];
    }
}
