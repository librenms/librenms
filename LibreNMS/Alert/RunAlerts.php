<?php

/*
 * RunAlerts.php
 *
 * Copyright (C) 2014 Daniel Preussker <f0o@devilcode.org>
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
 * Original Code:
 * @author Daniel Preussker <f0o@devilcode.org>
 * @copyright 2014 f0o, LibreNMS
 * @license GPL
 * @package LibreNMS
 * @subpackage Alerts
 *
 * Modified by:
 * @author Heath Barnhart <barnhart@kanren.net>
 *
 */

namespace LibreNMS\Alert;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\AlertFault;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\AlertTransport;
use App\Models\ApplicationMetric;
use App\Models\Eventlog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\AlertRuleOperationPhase;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\MaintenanceStatus;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Interfaces\Alert\AlertTransport as AlertTransportInterface;
use LibreNMS\Util\Time;

class RunAlerts
{
    /** @var array<int, array<int, true>> rule validity cache, keyed by device_id then rule_id */
    private array $rulescache = [];

    /**
     * Populate variables
     *
     * @param  string  $txt  Text with variables
     * @param  bool  $wrap  Wrap variable for text-usage (default: true)
     * @return string
     */
    public function populate($txt, $wrap = true)
    {
        preg_match_all('/%([\w\.]+)/', $txt, $m);
        foreach ($m[1] as $tmp) {
            $orig = $tmp;
            $rep = false;
            if ($tmp == 'key' || $tmp == 'value') {
                $rep = '$' . $tmp;
            } else {
                if (strstr($tmp, '.')) {
                    $tmp = explode('.', $tmp, 2);
                    $pre = '$' . $tmp[0];
                    $tmp = $tmp[1];
                } else {
                    $pre = '$obj';
                }

                $rep = $pre . "['" . str_replace('.', "']['", $tmp) . "']";
                if ($wrap) {
                    $rep = '{' . $rep . '}';
                }
            }

            $txt = str_replace('%' . $orig, $rep, $txt);
        }

        return $txt;
    }

    /**
     * @param  array  $alert  Alert-Result from DB
     */
    public function describeAlert($alert): ?AlertData
    {
        $obj = [];
        $device = DeviceCache::get($alert['device_id']);

        $obj['hostname'] = $device->hostname;
        $obj['sysName'] = $device->sysName;
        $obj['display'] = $device->display;
        $obj['sysDescr'] = $device->sysDescr;
        $obj['sysContact'] = $device->sysContact;
        $obj['os'] = $device->os;
        $obj['type'] = $device->type;
        $obj['ip'] = $device->ip;
        $obj['device_groups'] = $device->groups->pluck('name', 'id')->all();
        $obj['hardware'] = $device->hardware;
        $obj['version'] = $device->version;
        $obj['serial'] = $device->serial;
        $obj['features'] = $device->features;
        $obj['location'] = (string) $device->location;
        $obj['uptime'] = $device->uptime;
        $obj['uptime_short'] = Time::formatInterval($device->uptime, true);
        $obj['uptime_long'] = Time::formatInterval($device->uptime);
        $obj['description'] = $device->purpose;
        $obj['notes'] = $device->notes;
        $obj['alert_notes'] = $alert['note'];
        $obj['device_id'] = $device->device_id;
        $obj['rule_id'] = $alert['rule_id'];
        $obj['id'] = $alert['id'];
        $obj['proc'] = $alert['proc'];
        $obj['status'] = $device->status;
        $obj['status_reason'] = $device->status_reason;

        if ($device->polling()->isEnabled(PollingMethodType::Icmp)) {
            if ($device->stats) {
                $obj['ping_timestamp'] = $device->stats->ping_last_timestamp?->toImmutable();
                $obj['ping_loss'] = $device->stats->ping_loss_last;
                $obj['ping_avg'] = $device->stats->ping_rtt_last;
                $obj['debug'] = 'unsupported';
            } else {
                Log::info("No last ping stats for device {$device->hostname}");
            }
        }
        $extra = is_array($alert['details'] ?? null) ? $alert['details'] : [];

        $obj['applications'] = $device->applications->groupBy('app_type');
        $obj['applications_metrics'] = [];
        foreach ($obj['applications'] as $app_name => $app_instances) {
            $obj['applications_metrics'][$app_name] = [];
            foreach ($app_instances as $app) {
                $app_metrics = ApplicationMetric::where(['app_id' => $app->app_id])->get();
                $rendered_app_metrics = [];
                foreach ($app_metrics as $metric) {
                    $rendered_app_metrics[$metric['metric']] = [
                        'value' => $metric['value'],
                        'value_prev' => $metric['value_prev'],
                    ];
                }
                $obj['applications_metrics'][$app_name][] = $rendered_app_metrics;
            }
        }

        if ($alert['state'] >= AlertState::ACTIVE) {
            $obj['faults'] = $this->describeFaults($extra['rule'] ?? []);
            $obj['elapsed'] = Time::formatInterval(time() - strtotime((string) $alert['time_logged']), true) ?: 'none';
            if (! empty($extra['diff'])) {
                $obj['diff'] = $extra['diff'];
            }
        } elseif ($alert['state'] == AlertState::RECOVERED) {
            // Alert is now cleared. Scope to the same problem when notifying per entity.
            $previousLogQuery = AlertLog::query()
                ->whereNotIn('state', [AlertState::ACKNOWLEDGED, AlertState::RECOVERED])
                ->where('rule_id', $alert['rule_id'])
                ->where('device_id', $alert['device_id'])
                ->where('id', '<', $alert['id']);

            if (! empty($alert['fault_id'])) {
                $previousLogQuery->where('fault_id', $alert['fault_id']);
            }

            $previousLog = $previousLogQuery->orderByDesc('id')->first();
            if ($previousLog === null) {
                return null;
            }

            $extra = $previousLog->details;
            // Prefer the recovered fault's own rows when they were already selected
            // (partial recovery). Full recovery has the same set as the previous log.
            if (! empty($alert['details']['rule'])) {
                $extra['rule'] = $alert['details']['rule'];
            }
            if (! empty($alert['details']['contacts'])) {
                $extra['contacts'] = $alert['details']['contacts'];
            }
            $extra['count'] = 0;

            // Reset count on the recovery log only. After a partial recovery the newest
            // rule/device row is BETTER/CHANGED and still holds the remaining problem's
            // escalation count; writing 0 there would restart that timer.
            $currentLog = AlertLog::query()->find($alert['id']);
            if ($currentLog instanceof AlertLog) {
                $logState = $currentLog->state instanceof \BackedEnum ? $currentLog->state->value : (int) $currentLog->state;
                if (! in_array($logState, [AlertState::ACTIVE, AlertState::WORSE, AlertState::BETTER, AlertState::CHANGED], true)) {
                    $currentDetails = $currentLog->details;
                    $currentDetails['count'] = 0;
                    $currentLog->details = $currentDetails;
                    $currentLog->save();
                }
            }

            $obj['elapsed'] = Time::formatInterval(strtotime((string) $alert['time_logged']) - strtotime((string) $previousLog->time_logged), true) ?: 'none';
            $obj['id'] = $previousLog->id;
            $obj['faults'] = $this->describeFaults($extra['rule'] ?? []);
        } else {
            return null;
        }//end if
        $obj['builder'] = $alert['builder'];
        $obj['uid'] = $alert['id'];
        $obj['alert_id'] = $alert['alert_id'];
        $obj['severity'] = $alert['severity'];
        $obj['rule'] = $alert['builder']; //Backwards compatibility for old rule
        $obj['name'] = $alert['name'];
        $obj['timestamp'] = $alert['time_logged'];
        $obj['contacts'] = $extra['contacts'] ?? [];
        $obj['state'] = $alert['state'];
        $obj['alerted'] = $alert['alerted'];
        $obj['operation_phase'] = AlertUtil::mapAlertStateToOperationPhase((int) $alert['state']);
        $detailCount = (int) ($extra['count'] ?? 0);
        $obj['escalation_step'] = max(1, $detailCount);
        // Acknowledgements (and non-problem phases) should hit the same transports as the
        // first problem step, not a stale extra.count that no longer matches any segment.
        if ($obj['operation_phase'] !== AlertRuleOperationPhase::PROBLEM
            || (int) $alert['state'] === AlertState::ACKNOWLEDGED) {
            $obj['escalation_step'] = 1;
        }

        return new AlertData($obj);
    }

    /**
     * Number the fault rows from 1 and add a short 'string' summary of their id, desc and msg columns.
     *
     * @param  array<mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function describeFaults(array $rows): array
    {
        $faults = [];
        $i = 0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $string = '';
            foreach ($row as $k => $v) {
                $k = (string) $k;
                if (! empty($v) && $k !== 'device_id' && (stristr($k, 'id') || stristr($k, 'desc') || stristr($k, 'msg')) && substr_count($k, '_') <= 1) {
                    $string .= $k . ' = ' . $v . '; ';
                }
            }

            $faults[++$i] = [...$row, 'string' => $string];
        }

        return $faults;
    }

    public function clearStaleAlerts(): void
    {
        $sql = 'SELECT `alerts`.`id` AS `alert_id`, `devices`.`hostname` AS `hostname` FROM `alerts` LEFT JOIN `devices` ON `alerts`.`device_id`=`devices`.`device_id`  RIGHT JOIN `alert_rules` ON `alerts`.`rule_id`=`alert_rules`.`id` WHERE `alerts`.`state`!=' . AlertState::CLEAR . ' AND `devices`.`hostname` IS NULL';
        foreach (dbFetchRows($sql) as $alert) {
            if (empty($alert['hostname']) && isset($alert['alert_id'])) {
                \App\Models\Alert::where('id', $alert['alert_id'])->delete();
                Log::info("Stale-alert: #{$alert['alert_id']}");
            }
        }
    }

    /**
     * Re-Validate Rule-Mappings
     *
     * @param  int  $device_id  Device-ID
     * @param  int  $rule  Rule-ID
     */
    public function isRuleValid($device_id, $rule): bool
    {
        if (empty($this->rulescache[$device_id])) {
            foreach (AlertRule::enabled()->forDevice(DeviceCache::get($device_id))->get() as $chk) {
                $this->rulescache[$device_id][$chk->id] = true;
            }
        }

        return ($this->rulescache[$device_id][$rule] ?? false) === true;
    }

    /**
     * @param  array  $alert
     * @param  array<int, array<string, mixed>>|null  $transportOverride  explicit transports to deliver to (per-segment scheduling); null uses the default lookup
     */
    public function issueAlert($alert, ?array $transportOverride = null): bool
    {
        $rule = AlertRule::query()->find($alert['rule_id']);

        $recovering = (int) $alert['state'] === AlertState::RECOVERED;
        $faults = AlertFault::query()
            ->where('rule_id', $alert['rule_id'])
            ->where('device_id', $alert['device_id'])
            ->where('open', 1)
            ->where('state', $recovering ? '=' : '!=', AlertState::RECOVERED)
            ->orderBy('id')
            ->get();
        if ($recovering) {
            $faults = $faults->filter(fn (AlertFault $fault): bool => (int) $fault->alerted !== 0)->values();
        }

        $perEntity = $rule !== null && AlertUtil::shouldNotifyPerEntity($rule, $faults->count());

        // Build the set of notifications to send: one per fault (per-entity) or one aggregate (grouped).
        $units = [];
        if ((int) $alert['state'] === AlertState::ACKNOWLEDGED) {
            // Acknowledgement alerts are one notification per rule/device (runAcks), not per fault.
            if ($faults->isNotEmpty()) {
                $rows = [];
                foreach ($faults as $fault) {
                    foreach (($fault->details['rule'] ?? []) as $row) {
                        $rows[] = $row;
                    }
                }
                $alert['details']['rule'] = $rows;
                if (LibrenmsConfig::get('alert.fixed-contacts') == false) {
                    $alert['details']['contacts'] = AlertUtil::getContacts($rows);
                }
                $notes = $faults->where('state', AlertState::ACKNOWLEDGED)
                    ->pluck('note')->filter(fn ($note): bool => trim((string) $note) !== '')->uniqueStrict()->all();
                if ($notes !== []) {
                    $alert['note'] = implode(PHP_EOL, $notes);
                }
            }
            $units[] = $alert;
        } elseif ($faults->isEmpty()) {
            if ($recovering) {
                return true;
            }
            $units[] = $alert; // legacy fallback (e.g. data with no fault rows yet)
        } elseif ($perEntity) {
            foreach ($faults as $fault) {
                $faultState = (int) $fault->state;
                if ($faultState === AlertState::ACKNOWLEDGED
                    && (int) $fault->alerted === AlertState::ACKNOWLEDGED) {
                    continue;
                }
                $unit = $alert;
                $unit['state'] = $faultState;
                $unit['fault_id'] = $fault->id;
                $unit['note'] = ($fault->note !== null && $fault->note !== '') ? $fault->note : null;
                $unit['details']['rule'] = $fault->details['rule'] ?? [];
                $unit['details']['contacts'] = $fault->details['contacts'] ?? ($alert['details']['contacts'] ?? []);
                $latestLogId = AlertLog::query()->where('fault_id', $fault->id)->max('id');
                if ($latestLogId) {
                    $unit['id'] = $latestLogId;
                }
                $unit['time_logged'] = (string) ($fault->last_seen ?? $fault->timestamp);
                $units[] = $unit;
            }
        } else {
            $rows = [];
            foreach ($faults as $fault) {
                if (! $recovering && (int) $fault->state === AlertState::ACKNOWLEDGED) {
                    continue;
                }
                foreach (($fault->details['rule'] ?? []) as $row) {
                    $rows[] = $row;
                }
            }
            if ($rows !== [] || $recovering) {
                $alert['details']['rule'] = $rows;
                if (LibrenmsConfig::get('alert.fixed-contacts') == false) {
                    $alert['details']['contacts'] = AlertUtil::getContacts($rows);
                }
                if ($recovering) {
                    $recoveryLog = AlertLog::query()
                        ->whereIn('fault_id', $faults->pluck('id'))
                        ->orderByDesc('id')
                        ->first();
                    if ($recoveryLog) {
                        $alert['id'] = $recoveryLog->id;
                        $alert['fault_id'] = $recoveryLog->fault_id;
                        $alert['time_logged'] = (string) $recoveryLog->time_logged;
                    }
                }
                $units[] = $alert;
            }
        }

        $problemState = in_array((int) $alert['state'], [AlertState::ACTIVE, AlertState::WORSE, AlertState::BETTER, AlertState::CHANGED], true);
        if ($units !== []) {
            if ($problemState) {
                $notifiedIds = $perEntity
                    ? array_values(array_filter(array_map(
                        static fn (array $unit): int => (int) ($unit['state'] ?? 0) === AlertState::ACKNOWLEDGED ? 0 : (int) ($unit['fault_id'] ?? 0),
                        $units
                    )))
                    : $faults->filter(fn (AlertFault $fault): bool => (int) $fault->state !== AlertState::ACKNOWLEDGED)
                        ->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                if ($notifiedIds !== []) {
                    AlertFault::query()->whereIn('id', $notifiedIds)->update(['alerted' => (int) $alert['state']]);
                }
            }
            // runAcks sends one acknowledgement for the rule/device. Mark its entities
            // too, so a later per-entity problem does not send their acknowledgements again.
            $ackIds = (int) $alert['state'] === AlertState::ACKNOWLEDGED && $perEntity
                ? $faults->where('state', AlertState::ACKNOWLEDGED)
                    ->where('alerted', '!=', AlertState::ACKNOWLEDGED)->pluck('id')->all()
                : array_values(array_filter(array_map(
                    static fn (array $unit): int => (int) ($unit['state'] ?? 0) === AlertState::ACKNOWLEDGED ? (int) ($unit['fault_id'] ?? 0) : 0,
                    $units
                )));
            if ($ackIds !== []) {
                AlertFault::query()->whereIn('id', $ackIds)->where('state', AlertState::ACKNOWLEDGED)
                    ->update(['alerted' => AlertState::ACKNOWLEDGED]);
            }
        }

        foreach ($units as $unit) {
            $alertData = $this->describeAlert($unit);
            if ($alertData instanceof AlertData) {
                Log::info("Issuing Alert-UID #{$unit['id']}/{$unit['state']}:");
                if ((int) $unit['state'] !== AlertState::ACKNOWLEDGED || LibrenmsConfig::get('alert.acknowledged')) {
                    $this->extTransports($alertData, $transportOverride);
                }
            }
        }

        if (! $recovering) {
            $recovered = AlertFault::query()
                ->where('rule_id', $alert['rule_id'])
                ->where('device_id', $alert['device_id'])
                ->where('open', 1)
                ->where('state', AlertState::RECOVERED)
                ->orderBy('id')
                ->get();
            $notifiedRecovered = $recovered->filter(fn (AlertFault $fault): bool => (int) $fault->alerted !== 0);

            // Per-entity rules notify each recovered entity as it clears. Grouped rules
            // send a single recovery when the aggregate alert is RECOVERED.
            if ($perEntity && $notifiedRecovered->isNotEmpty() && AlertUtil::shouldSendRecovery((int) $alert['rule_id'], (int) $alert['device_id'])) {
                foreach ($notifiedRecovered as $fault) {
                    $unit = $alert;
                    $unit['state'] = AlertState::RECOVERED;
                    $unit['fault_id'] = $fault->id;
                    $unit['details']['rule'] = $fault->details['rule'] ?? [];
                    $unit['details']['contacts'] = $fault->details['contacts'] ?? ($alert['details']['contacts'] ?? []);
                    $recoveryLog = AlertLog::query()->where('fault_id', $fault->id)->orderByDesc('id')->first();
                    if ($recoveryLog) {
                        $unit['id'] = $recoveryLog->id;
                        $unit['time_logged'] = (string) $recoveryLog->time_logged;
                    }
                    $alertData = $this->describeAlert($unit);
                    if ($alertData instanceof AlertData) {
                        Log::info("Issuing Alert-UID #{$unit['id']}/{$unit['state']}:");
                        $this->extTransports($alertData);
                    }
                }
            }

            if ($recovered->isNotEmpty()) {
                AlertFault::query()->whereIn('id', $recovered->pluck('id'))->update(['open' => 0]);
            }
        }

        return true;
    }

    /**
     * Issue ACK notification
     */
    public function runAcks(): void
    {
        foreach ($this->loadAlerts('alerts.state = ' . AlertState::ACKNOWLEDGED . ' AND alerts.open = 1') as $alert) {
            if ((int) $alert['alerted'] === AlertState::ACKNOWLEDGED) {
                $this->dispatchOpenRecoveries($alert);
                continue;
            }

            $rextra = json_decode((string) $alert['extra'], true);
            $rextra['acknowledgement'] ??= true;

            if ($rextra['acknowledgement']) {
                $this->issueAlert($alert);
            }

            $this->closeRecoveredFaults((int) $alert['rule_id'], (int) $alert['device_id']);

            \App\Models\Alert::query()
                ->where('rule_id', $alert['rule_id'])
                ->where('device_id', $alert['device_id'])
                ->update([
                    'open' => 0,
                    'alerted' => AlertState::ACKNOWLEDGED,
                ]);
        }
    }

    public function loadAlerts($where): array
    {
        $this->rulescache = []; // rule mappings may change between passes
        $alerts = [];
        foreach (dbFetchRows("SELECT alerts.id, alerts.alerted, alerts.device_id, alerts.rule_id, alerts.state, alerts.note, alerts.info FROM alerts WHERE $where") as $alert_status) {
            $alert = dbFetchRow(
                'SELECT alert_log.id,alert_log.rule_id,alert_log.device_id,alert_log.state,alert_log.details,alert_log.time_logged,alert_rules.severity,alert_rules.extra,alert_rules.name,alert_rules.query,alert_rules.builder,alert_rules.proc FROM alert_log,alert_rules WHERE alert_log.rule_id = alert_rules.id AND alert_log.device_id = ? AND alert_log.rule_id = ? AND alert_rules.disabled = 0 ORDER BY alert_log.id DESC LIMIT 1',
                [$alert_status['device_id'], $alert_status['rule_id']]
            );

            $alert['alert_id'] = $alert_status['id'];

            if (empty($alert['rule_id']) || ! $this->isRuleValid($alert_status['device_id'], $alert_status['rule_id'])) {
                Log::info("Stale-Rule: #{$alert_status['rule_id']}/{$alert_status['device_id']}");
                // Alert-Rule does not exist anymore, let's remove the alert-state.
                \App\Models\Alert::where('rule_id', $alert_status['rule_id'])->where('device_id', $alert_status['device_id'])->delete();
            } else {
                $alert['state'] = $alert_status['state'];
                $alert['alerted'] = $alert_status['alerted'];
                $alert['note'] = $alert_status['note'];
                if (! empty($alert['details'])) {
                    $alert['details'] = json_decode(gzuncompress($alert['details']), true);
                } else {
                    $alert['details'] = [];
                }
                $alert['info'] = json_decode((string) $alert_status['info'], true);
                $alerts[] = $alert;
            }
        }

        return $alerts;
    }

    /**
     * Run all alerts
     */
    public function runAlerts(): void
    {
        $parentDownLogged = [];

        foreach ($this->loadAlerts('alerts.state != ' . AlertState::ACKNOWLEDGED . ' AND alerts.open = 1') as $alert) {
            $noiss = false;
            $noacc = false;
            $updet = false;
            $rextra = json_decode((string) $alert['extra'], true);

            $alert['details']['count'] ??= 0;

            $status_check = DB::table('devices')
                ->where('device_id', $alert['device_id'])
                ->first(['ignore', 'disabled']);

            if ($status_check === null) {
                Log::warning("Alert #{$alert['id']} references non-existent device {$alert['device_id']}, cleaning up");
                AlertLog::query()->where('id', $alert['id'])->delete();
                $this->closeRecoveredFaults((int) $alert['rule_id'], (int) $alert['device_id']);

                continue;
            }

            if ($alert['alerted'] == $alert['state']) {
                $noiss = true;
                if ((int) $alert['state'] === AlertState::RECOVERED) {
                    $pendingNotifiedRecovery = AlertFault::query()
                        ->where('rule_id', $alert['rule_id'])
                        ->where('device_id', $alert['device_id'])
                        ->where('open', 1)
                        ->where('state', AlertState::RECOVERED)
                        ->where('alerted', '!=', 0)
                        ->exists();
                    if ($pendingNotifiedRecovery) {
                        $noiss = false;
                    }
                }
            }

            $activeState = in_array($alert['state'], [AlertState::ACTIVE, AlertState::WORSE, AlertState::BETTER, AlertState::CHANGED], true);
            $dueSegments = [];
            $dueTransports = [];

            $hasUnacknowledgedFaults = $activeState && AlertFault::query()
                ->where('rule_id', $alert['rule_id'])
                ->where('device_id', $alert['device_id'])
                ->where('open', 1)
                ->where('state', AlertState::ACTIVE)
                ->exists();

            // Faults can be ack'd while the aggregate alerts row is still ACTIVE.
            if ($activeState && ! $hasUnacknowledgedFaults) {
                $remainingAcked = AlertFault::query()
                    ->where('rule_id', $alert['rule_id'])
                    ->where('device_id', $alert['device_id'])
                    ->where('open', 1)
                    ->where('state', AlertState::ACKNOWLEDGED)
                    ->exists();
                $sentAck = false;
                if ($remainingAcked && (int) $alert['alerted'] !== AlertState::ACKNOWLEDGED) {
                    $rextra['acknowledgement'] ??= true;
                    if ($rextra['acknowledgement']) {
                        $ackAlert = $alert;
                        $ackAlert['state'] = AlertState::ACKNOWLEDGED;
                        $this->issueAlert($ackAlert);
                    }
                    $sentAck = true;
                }

                $this->dispatchOpenRecoveries($alert);
                $rule = AlertRule::query()->find($alert['rule_id']);
                if ($rule !== null) {
                    new AlertRules($alert['device_id'])->syncAlertState($rule);
                }

                if ($sentAck) {
                    \App\Models\Alert::query()
                        ->where('rule_id', $alert['rule_id'])
                        ->where('device_id', $alert['device_id'])
                        ->update([
                            'open' => 0,
                            'alerted' => AlertState::ACKNOWLEDGED,
                        ]);
                }

                continue;
            }

            if ($activeState && AlertUtil::ruleHasAlertOperations((int) $alert['rule_id'])) {
                if (AlertUtil::operationNotificationsSuppressed((int) $alert['rule_id'])) {
                    $rextra['mute'] = true;
                } else {
                    $dueSegments = AlertUtil::dueProblemSegments((int) $alert['rule_id'], $alert['details']);
                    if (empty($alert['details']['op_sent']) && ! empty($alert['details']['op_missed'])) {
                        $alert['details']['op_missed'] = AlertUtil::currentProblemSegments((int) $alert['rule_id'], $alert['details']['op_missed']);
                        $dueSegments = array_values(array_unique([...$dueSegments, ...$alert['details']['op_missed']]));
                    }
                    $updet = true;
                    $noacc = true;
                    if ($dueSegments !== []) {
                        $dueTransports = AlertUtil::segmentTransports($dueSegments);
                        $noiss = $dueTransports === [];
                    } else {
                        $noiss = true;
                    }
                }
            } elseif ($activeState) {
                $rextra['mute'] = true;
            }

            if ($status_check->ignore || $status_check->disabled) {
                $noiss = true;
                $updet = false;
                $noacc = false;
            }

            $maintenance_status = DeviceCache::get($alert['device_id'])->getMaintenanceStatus();
            // Do not send alert notifications for these types of scheduled maintenance
            if ($maintenance_status == MaintenanceStatus::MuteAlerts) {
                $noiss = true;
            }

            // If alert rule checks are to be skipped, ensure that this alert is
            // not to be handled again by this method again (by changing open to 0 later)
            if ($maintenance_status == MaintenanceStatus::SkipAlerts) {
                $noiss = true;
                $noacc = true;
            }

            $info = is_array($alert['info']) ? $alert['info'] : [];
            if ($this->isParentDown($alert['device_id'])) {
                $noiss = true;
                $updet = false;
                if (empty($info['parent_down_logged'])) {
                    $deviceId = (int) $alert['device_id'];
                    if (! isset($parentDownLogged[$deviceId])) {
                        Eventlog::log('Skipped alerts because all parent devices are down', $deviceId, 'alert', Severity::Ok);
                        $parentDownLogged[$deviceId] = true;
                    }
                    $alert['info'] = $this->setParentDownLogged((int) $alert['rule_id'], (int) $alert['device_id'], true);
                }
            } elseif (! empty($info['parent_down_logged'])) {
                $alert['info'] = $this->setParentDownLogged((int) $alert['rule_id'], (int) $alert['device_id'], false);
            }

            if ($dueTransports !== [] && empty($alert['details']['op_sent'])) {
                if ($maintenance_status == MaintenanceStatus::MuteAlerts || $maintenance_status == MaintenanceStatus::SkipAlerts) {
                    if ((int) $alert['alerted'] === 0) {
                        $alert['details']['op_missed'] = array_values(array_unique([...$alert['details']['op_missed'] ?? [], ...$dueSegments]));
                    }
                } elseif (! $noiss && empty($rextra['mute'])) {
                    $alert['details']['op_sent'] = 1;
                    unset($alert['details']['op_missed']);
                }
            }

            if ($updet && ! $this->persistAlertDetails($alert)) {
                continue;
            }

            if (! empty($rextra['mute'])) {
                Log::info("Muted Alert-UID #{$alert['id']}");
                $noiss = true;
            }

            if ($alert['state'] == AlertState::RECOVERED && ! AlertUtil::shouldSendRecovery((int) $alert['rule_id'], (int) $alert['device_id'])) {
                $noiss = true;
            }

            if (! $noacc) {
                dbUpdate(['open' => 0], 'alerts', 'rule_id = ? AND device_id = ? AND state = 0', [$alert['rule_id'], $alert['device_id']]);
            }

            if (! $noiss) {
                $issue = $alert;
                $state = (int) $alert['state'];
                // BETTER/WORSE/CHANGED is a one-shot transition notice. Later repeats for the
                // same incident go out as a normal ACTIVE alert until the count changes again.
                if ((int) $alert['alerted'] === $state
                    && in_array($state, [AlertState::WORSE, AlertState::BETTER, AlertState::CHANGED], true)) {
                    $issue['state'] = AlertState::ACTIVE;
                }
                dbUpdate(['alerted' => $alert['state']], 'alerts', 'rule_id = ? AND device_id = ?', [$alert['rule_id'], $alert['device_id']]);
                $this->issueAlert($issue, $dueTransports !== [] ? $dueTransports : null);
            }

            // Recovered faults are dispatched inside issueAlert() for BETTER/CHANGED/ACK.
            // When this pass does not issue (mute, parent-down, no due segment, ...), still
            // close them so they are not retried by a second dispatcher.
            $this->closeRecoveredFaults((int) $alert['rule_id'], (int) $alert['device_id']);
        }
    }

    /**
     * Send recoveries for open recovered faults (via issueAlert) and close them.
     * Used when the main/ack loop would otherwise `continue` before issueAlert.
     *
     * @param  array<string, mixed>  $alert
     */
    private function dispatchOpenRecoveries(array $alert): void
    {
        $recovered = AlertFault::query()
            ->where('rule_id', $alert['rule_id'])
            ->where('device_id', $alert['device_id'])
            ->where('open', 1)
            ->where('state', AlertState::RECOVERED);

        if ($recovered->exists() && AlertUtil::shouldSendRecovery((int) $alert['rule_id'], (int) $alert['device_id'])) {
            $rule = AlertRule::query()->find($alert['rule_id']);
            $remaining = AlertFault::query()
                ->where('rule_id', $alert['rule_id'])
                ->where('device_id', $alert['device_id'])
                ->where('open', 1)
                ->where('state', '!=', AlertState::RECOVERED)
                ->count();
            $entityCount = $remaining + $recovered->count();
            if ($rule !== null && (AlertUtil::shouldNotifyPerEntity($rule, $entityCount) || ($remaining === 0 && $this->deviceCanNotify((int) $alert['device_id'])))) {
                $recoveryAlert = $alert;
                $recoveryAlert['state'] = AlertState::RECOVERED;
                $this->issueAlert($recoveryAlert);
            }
        }

        $this->closeRecoveredFaults((int) $alert['rule_id'], (int) $alert['device_id']);
    }

    private function closeRecoveredFaults(int $ruleId, int $deviceId): void
    {
        AlertFault::query()
            ->where('rule_id', $ruleId)
            ->where('device_id', $deviceId)
            ->where('open', 1)
            ->where('state', AlertState::RECOVERED)
            ->update(['open' => 0]);
    }

    /**
     * @param  array<string, mixed>  $alert
     */
    private function persistAlertDetails(array &$alert): bool
    {
        try {
            return Cache::lock(AlertUtil::operationLockKey((int) $alert['rule_id'], (int) $alert['device_id']), 10)
                ->block(5, function () use (&$alert): bool {
                    $currentAlert = \App\Models\Alert::query()
                        ->where('rule_id', $alert['rule_id'])
                        ->where('device_id', $alert['device_id'])
                        ->first(['info']);
                    $currentInfo = is_array($currentAlert?->info) ? $currentAlert->info : [];
                    $recoveredLogId = isset($currentInfo['recovered_log_id']) ? (int) $currentInfo['recovered_log_id'] : null;
                    if ($recoveredLogId !== null && (int) $alert['id'] <= $recoveredLogId) {
                        return false;
                    }

                    $latestId = AlertLog::query()
                        ->where('rule_id', $alert['rule_id'])
                        ->where('device_id', $alert['device_id'])
                        ->max('id');

                    if ($latestId !== null && (int) $latestId !== (int) $alert['id']) {
                        $incidentLogs = AlertLog::query()
                            ->where('rule_id', $alert['rule_id'])
                            ->where('device_id', $alert['device_id']);
                        if ($recoveredLogId !== null) {
                            $incidentLogs->where('id', '>', $recoveredLogId);
                        }

                        $notificationPending = true;
                        foreach ($incidentLogs->cursor() as $incidentLog) {
                            $incidentDetails = is_array($incidentLog->details) ? $incidentLog->details : [];
                            if (! empty($incidentDetails['op_sent'])) {
                                $notificationPending = false;
                                break;
                            }
                        }

                        if ($notificationPending) {
                            $latest = AlertLog::query()->find($latestId);
                            if ($latest !== null) {
                                $details = is_array($latest->details) ? $latest->details : [];
                                foreach (['op_anchor', 'op_seg', 'op_sent'] as $key) {
                                    if (array_key_exists($key, $alert['details'])) {
                                        $details[$key] = $alert['details'][$key];
                                    }
                                }
                                if (array_key_exists('op_missed', $alert['details'])) {
                                    $details['op_missed'] = $alert['details']['op_missed'];
                                } else {
                                    unset($details['op_missed']);
                                }
                                $latest->details = $details;
                                $latest->save();
                                $alert['id'] = (int) $latestId;
                                $alert['details'] = $details;

                                return true;
                            }
                        }
                    }

                    dbUpdate(['details' => gzcompress(json_encode($alert['details']), 9)], 'alert_log', 'id = ?', [$alert['id']]);

                    return true;
                });
        } catch (LockTimeoutException) {
            Log::warning("Timed out saving alert operation state for rule {$alert['rule_id']} device {$alert['device_id']}");

            return false;
        }
    }

    /**
     * @return array{
     *     parent_down_logged?: int,
     *     recovered_log_id?: int,
     *     open_fault_count?: int,
     *     ...<string, mixed>
     * }
     */
    private function setParentDownLogged(int $ruleId, int $deviceId, bool $logged): array
    {
        $alert = \App\Models\Alert::query()
            ->where('rule_id', $ruleId)
            ->where('device_id', $deviceId)
            ->first();

        $info = is_array($alert?->info) ? $alert->info : [];
        if ($logged) {
            $info['parent_down_logged'] = 1;
        } else {
            unset($info['parent_down_logged']);
        }

        $alert?->update(['info' => $info]);

        return $info;
    }

    private function deviceCanNotify(int $deviceId): bool
    {
        $device = DB::table('devices')->where('device_id', $deviceId)->first(['ignore', 'disabled']);

        return $device !== null && ! $device->ignore && ! $device->disabled && ! $this->isParentDown($deviceId);
    }

    /**
     * Run external transports
     *
     * @param  array<int, array<string, mixed>>|null  $transportOverride
     */
    public function extTransports(AlertData $alert, ?array $transportOverride = null): void
    {
        // Per-segment scheduling supplies an explicit transport list; otherwise use the default lookup.
        $transport_maps = $transportOverride ?? AlertUtil::getAlertTransports(
            $alert->alert_id,
            $alert->operation_phase,
            $alert->escalation_step ?? 1
        );

        if (! $transport_maps || count($transport_maps) === 0) {
            $reason = 'No mapped transport for this operation';
            if ($alert->rule_id !== null && ! AlertUtil::ruleHasAlertOperations($alert->rule_id)) {
                $reason = 'No operations configured for this rule';
            }

            Eventlog::log($reason . ' (notification skipped)', $alert->device_id, 'alert', Severity::Notice);
            Log::info(" :: Skipped => $reason");

            return;
        }

        $template = Template::forRule($alert->rule_id);

        foreach ($transport_maps as $item) {
            $class = Transport::getClass($item['transport_type']);
            if (class_exists($class)) {
                try {
                    $transportAlert = $alert->forTransport($item['transport_type'], $item['transport_name'], $template);
                    $instance = new $class(AlertTransport::find($item['transport_id']));
                    $tmp = $instance instanceof AlertTransportInterface
                        ? $instance->deliver($transportAlert)
                        : $instance->deliverAlert($transportAlert->toTransportPayload($template->template));
                    $this->alertLog($tmp, $alert, $item['transport_type']);
                } catch (AlertTransportDeliveryException $e) {
                    Log::warning("Alert transport '{$item['transport_type']}' delivery failed for device {$alert->device_id}: {$e->getMessage()}", ['exception' => $e]);
                    $this->alertLog($e->getMessage(), $alert, $item['transport_type']);
                } catch (\Throwable $e) {
                    $this->alertLog($e, $alert, $item['transport_type']);
                }
                unset($instance);
            }
        }
    }

    // Log alert event
    public function alertLog($result, AlertData $alert, $transport): void
    {
        $prefix = [
            AlertState::RECOVERED => 'recovery',
            AlertState::ACTIVE => $alert->severity . ' alert',
            AlertState::ACKNOWLEDGED => 'acknowledgment',
            AlertState::WORSE => 'worsened',
            AlertState::BETTER => 'improved',
            AlertState::CHANGED => 'changed',
        ];

        $severity = match ($alert->state) {
            AlertState::RECOVERED => Severity::Ok,
            AlertState::ACTIVE => Severity::fromAlertRule($alert->severity),
            AlertState::ACKNOWLEDGED => Severity::Notice,
            default => Severity::Unknown,
        };

        if ($result === true) {
            Log::info(" :: Transport $transport => OK");
            Eventlog::log('Issued ' . $prefix[$alert->state] . " for rule '" . $alert->name . "' to transport '" . $transport . "'", $alert->device_id, 'alert', $severity);
        } elseif ($result === false) {
            Log::info(" :: Transport $transport => ERROR");
            Eventlog::log('Could not issue ' . $prefix[$alert->state] . " for rule '" . $alert->name . "' to transport '" . $transport . "'", $alert->device_id, null, Severity::Error);
        } else {
            Log::info(" :: Transport $transport => ERROR: $result");
            Eventlog::log('Could not issue ' . $prefix[$alert->state] . " for rule '" . $alert->name . "' to transport '" . $transport . "' Error: " . $result, $alert->device_id, 'error', Severity::Error);
        }
    }

    /**
     * Check if a device's all parent are down
     * Returns true if all parents are down
     *
     * @param  int  $device  Device-ID
     */
    public function isParentDown($device): bool
    {
        $parent_count = dbFetchCell('SELECT count(*) from `device_relationships` WHERE `child_device_id` = ?', [$device]);
        if (! $parent_count) {
            return false;
        }

        $down_parent_count = dbFetchCell('SELECT count(*) from devices as d LEFT JOIN device_relationships as r ON d.device_id=r.parent_device_id WHERE d.status=0 AND d.ignore=0 AND d.disabled=0 AND r.child_device_id=?', [$device]);

        return $down_parent_count == $parent_count;
    }
}
