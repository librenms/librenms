<?php

/**
 * Cve.php
 *
 * One NVD CVE record, deduplicated across devices by its CVE id. Devices are
 * linked through the device_cve pivot by App\Services\Nvd\DeviceVulnerabilityScanner.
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
 *
 * @property string $cve_id
 * @property float|null $cvss_score
 * @property string $severity
 * @property string|null $summary
 * @property \Illuminate\Support\Carbon|null $published_at
 */

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Cve extends BaseModel
{
    use Filterable;

    protected $table = 'cves';
    protected $primaryKey = 'cve_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = true;

    protected $fillable = [
        'cve_id',
        'cvss_score',
        'severity',
        'summary',
        'published_at',
    ];

    /** @var string[] */
    protected array $filterable = ['cve_id', 'severity', 'cvss_score', 'published_at', 'search'];

    /**
     * NVD severity bands, ordered most to least severe, each mapped to an
     * explicit rank (higher = more severe) so severity can be sorted by rank
     * rather than by the alphabetical order of the stored text.
     *
     * @var array<string, int>
     */
    public const SEVERITY_RANK = [
        'critical' => 4,
        'high' => 3,
        'medium' => 2,
        'low' => 1,
        'unscored' => 0,
    ];

    /**
     * Fields offered by the filter bar on the vulnerabilities page.
     *
     * @return array<array{key: string, label: string, type: string, search?: bool, options?: array<string, string>}>
     */
    public static function filterFieldDefinitions(): array
    {
        $severityOptions = [];
        foreach (array_keys(self::SEVERITY_RANK) as $severity) {
            $severityOptions[$severity] = __(ucfirst($severity));
        }

        return [
            ['key' => 'search', 'label' => __('CVE or summary'), 'type' => 'text', 'search' => true],
            ['key' => 'severity', 'label' => __('Severity'), 'type' => 'select', 'options' => $severityOptions],
            ['key' => 'cvss_score', 'label' => __('CVSS score'), 'type' => 'number'],
            ['key' => 'published_at', 'label' => __('Published'), 'type' => 'date'],
        ];
    }

    /**
     * Search the CVE id and its summary text.
     *
     * @param  Builder<static>  $query
     * @param  array{operator?: string, wildcard?: string, not?: bool, null?: bool, set?: bool}  $config
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['cve_id', 'summary'], $query, $value, $config);
    }

    protected function casts(): array
    {
        return [
            'cvss_score' => 'float',
            'published_at' => 'date',
        ];
    }

    /** The NVD detail URL for this CVE. */
    public function url(): string
    {
        return 'https://nvd.nist.gov/vuln/detail/' . $this->cve_id;
    }

    /**
     * Limit to CVEs affecting a device the user can access. Admin and
     * global-read users see every CVE (Device::hasAccess is unrestricted for them).
     *
     * @param  Builder<Cve>  $query
     * @return Builder<Cve>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $query->whereHas('devices', fn ($devices) => $devices->hasAccess($user));
    }

    // ---- Define Relationships ----

    /**
     * @return BelongsToMany<Device, $this>
     */
    public function devices(): BelongsToMany
    {
        return $this->belongsToMany(Device::class, 'device_cve', 'cve_id', 'device_id')
            ->withPivot('matched_version')
            ->withTimestamps();
    }
}
