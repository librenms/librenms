<?php

/**
 * AlertsController.php
 *
 * Controller for the active faults bootgrid table.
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
 * @copyright  2026 LibreNMS Contributors
 */

namespace App\Http\Controllers\Table;

use App\Http\Parsers\AlertLogDetailParser;
use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Alert\AlertUtil;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\Html;
use LibreNMS\Util\Time;
use LibreNMS\Util\Url;

/**
 * @extends TableController<AlertFault>
 */
class AlertsController extends TableController
{
    /** @var array<string, string> */
    protected array $default_sort = ['timestamp' => 'desc'];

    /** Maps the min_severity filter's UI values to alert_rules.severity comparisons. */
    private const array SEVERITY_MAP = [
        'ok' => 1,
        'warning' => 2,
        'critical' => 3,
        'ok only' => 4,
        'warning only' => 5,
        'critical only' => 6,
    ];

    public function __construct(
        private readonly AlertLogDetailParser $parser
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            ...AlertFault::filterValidationRules(),
            'rule_id' => 'nullable|integer|min:1',
            'alert_id' => 'nullable|integer',
            'device_id' => 'nullable|integer',
            'acknowledged' => 'nullable|integer|in:0,1',
            'fired' => 'nullable|integer|in:0,1',
            'unreachable' => 'nullable|integer|in:0,1',
            'state' => 'nullable|integer',
            'min_severity' => 'nullable|string',
            'group' => 'nullable|integer|min:1',
            'uncollapse_key_count' => 'nullable|integer',
            'widget_id' => 'nullable|integer|min:1',
        ];
    }

    /**
     * @return array<string, string|array<int, string>>
     */
    protected function sortFields(Request $request): array
    {
        return [
            'timestamp' => 'timestamp',
            'severity' => ['alert_rules.severity', 'timestamp'],
            'rule' => 'alert_rules.name',
            'hostname' => 'devices.hostname',
            'location' => 'locations.location',
        ];
    }

    /**
     * @return array<int|string, string|array<int, string>>
     */
    protected function searchFields(Request $request): array
    {
        return [
            'alert_faults.timestamp',
            'rule' => ['builder', 'name'],
            'device' => ['hostname', 'sysName'],
        ];
    }

    /**
     * @return array<string, string|\Closure>
     */
    protected function filterFields(Request $request): array
    {
        return [
            'rule_id' => fn (Builder $q, ?int $id) => $id > 0 ? $q->where('alert_faults.rule_id', $id) : null,
            'alert_id' => fn (Builder $q, ?int $id) => $id > 0 ? $q->where('alert_faults.id', $id) : null,
            'device_id' => fn (Builder $q, ?int $id) => $id > 0 ? $q->where('alert_faults.device_id', $id) : null,

            'acknowledged' => function (Builder $q, ?string $acknowledged): void {
                if ($acknowledged !== null) {
                    if ((int) $acknowledged) {
                        $q->where('alert_faults.state', AlertState::ACKNOWLEDGED);
                    } else {
                        $q->where('alert_faults.state', '!=', AlertState::ACKNOWLEDGED);
                    }
                }
            },

            'fired' => function (Builder $q, ?string $fired): void {
                if ($fired) {
                    $q->where('alert_faults.state', AlertState::ACTIVE);
                }
            },

            'unreachable' => function ($q, ?string $unreachable): void {
                /** @var Builder<AlertFault> $q */
                if ($unreachable !== null) {
                    $q->unreachable((bool) $unreachable);
                }
            },

            'state' => function (Builder $q, ?string $state): void {
                if ($state !== null) {
                    $q->where('alert_faults.state', (int) $state);
                }
            },

            'min_severity' => function (Builder $q, ?string $minSeverity): void {
                if (! $minSeverity) {
                    return;
                }

                $severityId = is_numeric($minSeverity)
                    ? (int) $minSeverity
                    : (self::SEVERITY_MAP[$minSeverity] ?? null);

                if ($severityId === null) {
                    return;
                }

                $q->whereHas('rule', function (Builder $rq) use ($severityId): void {
                    if ($severityId > 3) {
                        $rq->where('severity', $severityId - 3);
                    } else {
                        $rq->where('severity', '>=', $severityId);
                    }
                });
            },

            'group' => function ($q, ?int $group): void {
                /** @var Builder<AlertFault> $q */
                if ($group) {
                    $q->inDeviceGroup($group);
                }
            },
        ];
    }

    protected function baseQuery(Request $request): Builder
    {
        $this->authorize('viewAny', Alert::class);

        $query = AlertFault::query()
            ->select('alert_faults.*')
            ->with(['device', 'device.location', 'rule'])
            ->open()
            ->onEnabledDevicesAndRules()
            ->hasAccess($request->user())
            ->when($request->array('filter'), fn (Builder $q, array $filters) => $q->applyFilters($filters));

        $stateFilter = $request->input('state');
        if ($stateFilter === null || (int) $stateFilter !== AlertState::RECOVERED) {
            $query->where('alert_faults.state', '!=', AlertState::RECOVERED);
        }

        // Per-entity rules show every fault until the entity ceiling; then collapse like grouped rules.
        $openCountSql = AlertUtil::sqlOpenFaultCountForRow();
        $defaultMax = AlertUtil::defaultMaxEntities();
        $query->whereRaw('(
            (
                coalesce((select ar.notify_per_entity from alert_rules ar where ar.id = alert_faults.rule_id), 0) = 1
                and ' . $openCountSql . ' <= coalesce((select ar.max_entities from alert_rules ar where ar.id = alert_faults.rule_id), ?)
            )
            or alert_faults.id = (
                select min(f2.id) from alert_faults f2
                where f2.device_id = alert_faults.device_id
                  and f2.rule_id = alert_faults.rule_id
                  and f2.open = 1
                  and f2.state != ?
            )
        )', [$defaultMax, AlertState::RECOVERED]);

        $sort = $request->input('sort', []);
        if (isset($sort['severity']) || isset($sort['rule'])) {
            $query->leftJoin('alert_rules', 'alert_faults.rule_id', '=', 'alert_rules.id');
        }
        if (isset($sort['hostname'])) {
            $query->leftJoin('devices', 'alert_faults.device_id', '=', 'devices.device_id');
        }
        if (isset($sort['location'])) {
            if (! isset($sort['hostname'])) {
                $query->leftJoin('devices', 'alert_faults.device_id', '=', 'devices.device_id');
            }
            $query->leftJoin('locations', 'devices.location_id', '=', 'locations.id');
        }

        return $query;
    }

    /**
     * @param  AlertFault  $model
     * @return array<string, scalar>
     */
    public function formatItem(Model $model): array
    {
        $state = (int) $model->state;
        $noteClass = empty($model->note) ? 'default' : 'warning';
        $location = $model->device?->location?->location;
        $locationId = $model->device?->location?->id;
        $entityCount = $this->entityCount($model);
        $ruleName = e((string) $model->rule?->name);
        if ($entityCount > 1) {
            $ruleName .= ' <span class="label label-default" title="' . $entityCount . ' matching entities grouped into this alert">' . $entityCount . '&times;</span>';
        }
        $clearedAt = $this->conditionClearedAt($model, $entityCount);
        if ($clearedAt !== null) {
            $ruleName .= ' <span class="label label-warning" title="' . e(__('Condition cleared at :time. The alert stays active until it is acknowledged.', ['time' => $clearedAt])) . '">' . e(__('Condition cleared :time', ['time' => $clearedAt])) . '</span>';
        }

        $alertLogId = AlertLog::query()->where('fault_id', $model->id)->max('id');
        $incidentId = $this->incidentId($model->id);

        return [
            'rule' => '<i title="' . e(json_encode($model->rule?->builder)) . '"><a href="' . route('alert-rules.index') . '">' . $ruleName . '</a></i>',
            'details' => '<a class="fa-solid fa-plus incident-toggle" style="display:none" data-toggle="collapse" data-target="#' . $incidentId . '" data-parent="#alerts"></a>',
            'verbose_details' => $this->verboseDetailsButton($alertLogId),
            'hostname' => $this->renderHostname($model, $incidentId),
            'location' => '<a href="' . e(route('devices', $locationId ? ['filter' => ['location_id' => ['eq' => $locationId]]] : [])) . '">' . e($location ?? 'N/A') . '</a>',
            'timestamp' => $model->timestamp ? Time::format($model->timestamp, 'compact') : 'N/A',
            'severity' => $this->severityIcon($model->rule?->severity, $state),
            'state' => $state,
            'alert_id' => $model->id,
            'ack_ico' => $this->ackButton($model, $state),
            'proc' => $this->procButton($model->rule?->proc),
            'notes' => "<button type='button' class='btn btn-$noteClass fa fa-sticky-note-o command-alert-note' aria-label='Notes' id='alert-notes' data-alert_id='$model->id'></button>",
        ];
    }

    /**
     * When the condition of a latched fault cleared, or null if it is not latched.
     * A grouped row is only cleared once all of its faults are, so it shows the latest time.
     */
    private function conditionClearedAt(AlertFault $fault, int $entityCount): ?string
    {
        if ((int) $fault->state === AlertState::RECOVERED) {
            return null;
        }

        $faults = $entityCount > 1
            ? AlertFault::query()
                ->where('device_id', $fault->device_id)
                ->where('rule_id', $fault->rule_id)
                ->where('open', 1)
                ->where('state', '!=', AlertState::RECOVERED)
                ->get(['id', 'info'])
            : collect([$fault]);

        $clearedTimes = $faults->map(fn (AlertFault $f) => $f->info['condition_cleared_at'] ?? null);
        if ($clearedTimes->isEmpty() || $clearedTimes->contains(null)) {
            return null;
        }

        return Time::format($clearedTimes->map(fn (string $time): Carbon => Carbon::parse($time))->max(), 'compact');
    }

    private function entityCount(AlertFault $fault): int
    {
        $count = AlertUtil::openEntityCountForRuleDevice((int) $fault->rule_id, (int) $fault->device_id);
        if ($fault->rule && AlertUtil::shouldNotifyPerEntity($fault->rule, $count)) {
            return 1;
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function faultDetails(AlertFault $fault): array
    {
        $details = is_array($fault->details) ? $fault->details : [];

        $openCount = AlertUtil::openEntityCountForRuleDevice((int) $fault->rule_id, (int) $fault->device_id);
        if ($fault->rule && AlertUtil::shouldGroupFaultDetails($fault->rule, $openCount)) {
            $rows = [];
            $siblings = AlertFault::query()
                ->where('device_id', $fault->device_id)
                ->where('rule_id', $fault->rule_id)
                ->where('open', 1)
                ->where('state', '!=', AlertState::RECOVERED)
                ->get(['id', 'details']);
            foreach ($siblings as $sibling) {
                foreach ((array) ($sibling->details['rule'] ?? []) as $row) {
                    $rows[] = $row;
                }
            }
            if (! empty($rows)) {
                $details = ['rule' => $rows] + $details;
            }
        }

        return $details;
    }

    private function renderFaultDetail(AlertFault $fault): string
    {
        $details = $this->faultDetails($fault);
        if (empty($details)) {
            return '';
        }

        return view('alerts.fault-detail', [
            'details' => $this->parser->parse($details),
        ])->render();
    }

    private function renderHostname(AlertFault $fault, string $incidentId): string
    {
        $faultDetail = $this->renderFaultDetail($fault);
        $collapseClass = $this->incidentCollapseClass($faultDetail);

        return '<div class="incident">'
            . Url::modernDeviceLink($fault->device)
            . '<div id="' . $incidentId . '"' . $collapseClass . '>' . $faultDetail . '</div>'
            . '</div>';
    }

    /**
     * Build the incident element id, namespaced by the dashboard widget instance when present.
     */
    private function incidentId(int $faultId): string
    {
        $widgetId = request()->integer('widget_id');

        return $widgetId > 0 ? "incident{$widgetId}-{$faultId}" : "incident{$faultId}";
    }

    private function countPrintableCharacters(string $string): int
    {
        $string = trim(strip_tags($string));
        $string = preg_replace('/[[:^print:]]\s/u', '', $string);
        $string = preg_replace('/ +/', ' ', $string);

        return strlen($string);
    }

    private function incidentCollapseClass(string $detail): string
    {
        if (empty($detail)) {
            return '';
        }

        $uncollapseKeyCount = request()->input('uncollapse_key_count');
        $maxRowLength = $this->countPrintableCharacters($detail);

        return (is_numeric($uncollapseKeyCount) && $maxRowLength < (int) $uncollapseKeyCount)
            ? ''
            : ' class="collapse"';
    }

    private function severityIcon(?string $severity, int $state): string
    {
        $severity = $state === AlertState::ACKNOWLEDGED
            ? Severity::Notice
            : Severity::fromAlertRule($severity);

        $label = Html::severityToLabel($severity, '&nbsp;', class: 'alert-status');
        if ($state === AlertState::WORSE) {
            $label .= ' <strong>+</strong>';
        } elseif ($state === AlertState::BETTER) {
            $label .= ' <strong>-</strong>';
        }

        return $label;
    }

    private function ackButton(AlertFault $model, int $state): string
    {
        if (! Gate::allows('alert.update')) {
            return '';
        }

        $info = is_array($model->info) ? $model->info : [];
        $btnBase = "type=\"button\" data-target=\"ack-alert\" data-state=\"$state\" data-alert_id=\"{$model->id}\" data-alert_state=\"$state\" name=\"ack-alert\"";

        if ($state !== AlertState::ACKNOWLEDGED) {
            return "<button $btnBase class=\"btn btn-danger command-ack-alert fa fa-eye\" aria-hidden=\"true\" title=\"Mark as acknowledged\"></button>";
        }

        $icon = ($info['until_clear'] ?? true) === false ? 'fa-eye' : 'fa-eye-slash';

        return "<button $btnBase class=\"btn btn-primary command-ack-alert fa $icon\" aria-hidden=\"true\" title=\"Mark as not acknowledged\"></button>";
    }

    private function procButton(?string $proc): string
    {
        if (! $proc || $proc === 'NULL' || ! preg_match('#^https?://#', $proc)) {
            return '';
        }

        return '<a href="' . e($proc) . '" target="_blank"><button type="button" class="btn btn-info fa fa-external-link" aria-hidden="true"></button></a>';
    }

    private function verboseDetailsButton(?int $alertLogId): string
    {
        if (! Gate::allows('alert.detail')) {
            return '';
        }

        return "<button type='button' class='btn btn-alert-details command-alert-details' aria-label='Details' id='alert-details' data-alert_log_id='$alertLogId'><i class='fa-solid fa-circle-info'></i></button>";
    }
}
