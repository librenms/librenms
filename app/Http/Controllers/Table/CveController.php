<?php

/**
 * CveController.php
 *
 * Bootgrid data controller for the global vulnerabilities table: CVEs across
 * all devices the user can access, with per-CVE accessible device counts,
 * filtering, sorting, pagination and CSV export.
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

use App\Models\Cve;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Util\StringHelpers;

/**
 * @extends TableController<Cve>
 */
class CveController extends TableController
{
    protected ?string $model = Cve::class;

    /** @var array<string, string> */
    protected array $default_sort = ['cvss_score' => 'desc'];

    /** @var array<string, string> Bootstrap-3 label class per NVD severity band. */
    private array $severityLabels = [
        'critical' => 'label-danger',
        'high' => 'label-danger',
        'medium' => 'label-warning',
        'low' => 'label-info',
        'unscored' => 'label-default',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            ...Cve::filterValidationRules(),
            'device' => 'nullable|int',
            'sort' => 'sometimes|array',
        ];
    }

    /**
     * @return list<string>
     */
    protected function searchFields(Request $request): array
    {
        return ['cve_id', 'summary'];
    }

    /**
     * @return array<string, string>
     */
    protected function sortFields(Request $request): array
    {
        return [
            'cve_id' => 'cve_id',
            'severity' => 'severity',
            'cvss_score' => 'cvss_score',
            'published_at' => 'published_at',
            'device_count' => 'device_count',
        ];
    }

    /**
     * Sort severity by rank so ascending/descending follow NVD severity
     * seriousness rather than the alphabetical order of the stored text.
     * Every other column (including the default CVSS sort) is left to the parent.
     *
     * @param  Builder<Cve>  $query
     * @return Builder<Cve>
     */
    protected function sort(Request $request, Builder $query): Builder
    {
        $sort = $request->input('sort', $this->default_sort);

        if (is_array($sort) && isset($sort['severity'])) {
            $direction = $sort['severity'] === 'desc' ? 'desc' : 'asc';

            $cases = str_repeat('WHEN ? THEN ? ', count(Cve::SEVERITY_RANK));
            $bindings = [];
            foreach (Cve::SEVERITY_RANK as $severity => $rank) {
                $bindings[] = $severity;
                $bindings[] = $rank;
            }

            $query->orderByRaw("CASE severity {$cases}ELSE -1 END $direction", $bindings);

            unset($sort['severity']);
            $request->merge(['sort' => $sort]);
        }

        return parent::sort($request, $query);
    }

    protected function baseQuery(Request $request): Builder
    {
        abort_if(Gate::denies('vulnerability.view'), 403);

        $user = $request->user();
        $deviceId = $request->input('device') === null ? null : $request->integer('device');

        return Cve::query()
            ->whereHas('devices', function ($query) use ($user, $deviceId): void {
                $query->hasAccess($user);
                if ($deviceId !== null) {
                    $query->where('devices.device_id', $deviceId);
                }
            })
            ->withCount(['devices as device_count' => fn ($query) => $query->hasAccess($user)])
            ->when($request->array('filter'), fn (Builder $query, array $filters) => $query->applyFilters($filters));
    }

    /**
     * @param  Cve  $model
     * @return array<string, scalar>
     */
    public function formatItem(Model $model): array
    {
        $labelClass = $this->severityLabels[$model->severity] ?? 'label-default';

        return [
            'cve_id' => sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
                htmlspecialchars($model->url()),
                htmlspecialchars($model->cve_id),
            ),
            'severity' => sprintf('<span class="label %s">%s</span>', $labelClass, htmlspecialchars(ucfirst($model->severity))),
            'cvss_score' => $model->cvss_score !== null ? number_format($model->cvss_score, 1) : '',
            'published_at' => $model->published_at?->format('Y-m-d') ?? '',
            'device_count' => $this->deviceCountLink($model),
            'summary' => htmlspecialchars((string) $model->summary),
        ];
    }

    /**
     * The affected-device count, linked to the devices list filtered to this CVE
     * when there is at least one accessible device. Zero is rendered plain.
     */
    private function deviceCountLink(Cve $model): string
    {
        $count = (int) $model->getAttribute('device_count');

        if ($count === 0) {
            return '0';
        }

        $url = route('devices', ['filter' => ['cves.cve_id' => ['eq' => $model->cve_id]]]);

        return sprintf('<a href="%s">%d</a>', htmlspecialchars($url), $count);
    }

    /**
     * @return string[]
     */
    protected function getExportHeaders(): array
    {
        return [
            'CVE',
            'Severity',
            'CVSS',
            'Published',
            'Devices Affected',
            'Summary',
        ];
    }

    /**
     * @param  Cve  $model
     * @return array<scalar>
     */
    protected function formatExportRow(Model $model): array
    {
        return array_map(StringHelpers::neutralizeCsvFormula(...), [
            $model->cve_id,
            ucfirst($model->severity),
            $model->cvss_score !== null ? number_format($model->cvss_score, 1) : '',
            $model->published_at?->format('Y-m-d') ?? '',
            (string) (int) $model->getAttribute('device_count'),
            (string) $model->summary,
        ]);
    }
}
