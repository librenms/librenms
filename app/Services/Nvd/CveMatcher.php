<?php

/**
 * CveMatcher.php
 *
 * Resolves the CVEs that apply to a single CPE vendor:product at a given
 * version, using NVD's version-accurate virtualMatchString query and then
 * filtering the returned configurations in code. NVD tracks vulnerability at
 * release level and expresses applicability as exact versions or as version
 * ranges (versionStart/EndIncluding/Excluding), so we must compare the
 * installed version against those bounds ourselves.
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

namespace App\Services\Nvd;

use App\ApiClients\NvdApi;
use Illuminate\Support\Str;

class CveMatcher
{
    /** Version-matched CVEs pulled from NVD in one page before filtering. */
    private const int FETCH_LIMIT = 2000;

    /** Max CVE records retained (most severe first). */
    private const int STORE_LIMIT = 200;

    /** Max characters of a CVE description retained. */
    private const int DESCRIPTION_LIMIT = 500;

    /**
     * Summaries already computed this run, keyed by lookupKey(). Many devices
     * share one OS and version, so this spares a repeat NVD call per device.
     *
     * @var array<string, array{cve_count: int, critical_count: int, high_count: int, medium_count: int, records: list<array{cve_id: string, severity: string, cvss_score: float|null, published_at: string|null, summary: string}>}>
     */
    private array $cache = [];

    public function __construct(private readonly NvdApi $nvd) {}

    /**
     * The key a summarize() result is cached under: a given part/vendor/product
     * at a given (normalised) version resolves to the same CVEs for every device.
     */
    public static function lookupKey(string $part, string $vendor, string $product, ?string $version): string
    {
        return implode(':', [$part, $vendor, $product, self::normalizeVersion(trim((string) $version))]);
    }

    /**
     * Summarise the CVEs that apply to $vendor:$product at $version.
     *
     * @param  string  $part  CPE part: 'o' (OS), 'a' (application) or 'h' (hardware)
     * @return array{cve_count: int, critical_count: int, high_count: int, medium_count: int, records: list<array{cve_id: string, severity: string, cvss_score: float|null, published_at: string|null, summary: string}>}
     */
    public function summarize(string $part, string $vendor, string $product, ?string $version): array
    {
        $installed = self::normalizeVersion(trim((string) $version));

        // Without a known version we cannot match a specific vulnerable release.
        // Skip rather than flag every CVE for the product.
        if ($installed === '') {
            return [
                'cve_count' => 0,
                'critical_count' => 0,
                'high_count' => 0,
                'medium_count' => 0,
                'records' => [],
            ];
        }

        $cacheKey = self::lookupKey($part, $vendor, $product, $version);
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $cpeBase = $vendor . ':' . $product;

        $vms = sprintf('cpe:2.3:%s:%s:%s:*:*:*:*:*:*:*', $part, $cpeBase, $installed);

        $response = $this->nvd->cves([
            'virtualMatchString' => $vms,
            'resultsPerPage' => self::FETCH_LIMIT,
        ]);

        $records = [];
        $critical = $high = $medium = 0;

        foreach ($response['vulnerabilities'] ?? [] as $vulnerability) {
            $cve = $vulnerability['cve'] ?? [];
            $id = $cve['id'] ?? null;

            if (! is_string($id) || $id === '') {
                continue;
            }

            if (! $this->applies($cve, $part, $cpeBase, $installed)) {
                continue;
            }

            $score = $this->maxCvss($cve);
            $severity = $this->severityFromScore($score);

            match ($severity) {
                'critical' => $critical++,
                'high' => $high++,
                'medium' => $medium++,
                default => null,
            };

            $records[] = [
                'cve_id' => $id,
                'severity' => $severity,
                'cvss_score' => $score,
                'published_at' => isset($cve['published']) ? substr((string) $cve['published'], 0, 10) : null,
                'summary' => $this->englishDescription($cve),
            ];
        }

        // Most severe, then most recent, first.
        usort($records, fn (array $a, array $b): int => [$b['cvss_score'] ?? 0, $b['published_at'] ?? '']
            <=> [$a['cvss_score'] ?? 0, $a['published_at'] ?? '']);

        return $this->cache[$cacheKey] = [
            'cve_count' => count($records),
            'critical_count' => $critical,
            'high_count' => $high,
            'medium_count' => $medium,
            'records' => array_slice($records, 0, self::STORE_LIMIT),
        ];
    }

    /**
     * Whether a CVE has a vulnerable cpeMatch for this exact part/vendor/product
     * whose version range covers the installed version.
     *
     * @param  array<string, mixed>  $cve
     */
    private function applies(array $cve, string $part, string $cpeBase, string $installed): bool
    {
        foreach ($cve['configurations'] ?? [] as $configuration) {
            foreach ($configuration['nodes'] ?? [] as $node) {
                foreach ($node['cpeMatch'] ?? [] as $match) {
                    if (($match['vulnerable'] ?? false) !== true) {
                        continue;
                    }

                    $parts = explode(':', (string) ($match['criteria'] ?? ''));
                    if (count($parts) < 11) {
                        continue;
                    }

                    // parts[2] = part, parts[3] = vendor, parts[4] = product, parts[5] = version
                    if ($parts[2] !== $part || ($parts[3] . ':' . $parts[4]) !== $cpeBase) {
                        continue;
                    }

                    if ($this->versionMatches($installed, $parts[5], $match)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether the installed version satisfies a single cpeMatch: an exact
     * criteria version must equal it, otherwise the range bounds must contain it.
     *
     * @param  array<string, mixed>  $match
     */
    private function versionMatches(string $installed, string $criteriaVersion, array $match): bool
    {
        if ($installed === '') {
            return false; // no known version: cannot confirm the installed release is vulnerable
        }

        $bounds = [];
        foreach (['versionStartIncluding', 'versionStartExcluding', 'versionEndIncluding', 'versionEndExcluding'] as $key) {
            if (isset($match[$key])) {
                $bounds[$key] = (string) $match[$key];
            }
        }
        $allVersions = array_merge([$criteriaVersion], array_values($bounds));

        // NVD sometimes bounds a product by release DATE ("through 2019-08-07").
        // A version number cannot be ordered against a date, so such an entry
        // cannot establish that this installed version is vulnerable.
        foreach ($allVersions as $candidate) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $candidate) === 1) {
                return false;
            }
        }

        // NVD names some old releases by YEAR ("through 2002"). A normal build
        // number must not be ordered against a product year, so a bare-year bound
        // with a sub-1000 install cannot establish applicability.
        if ((int) explode('.', $installed)[0] < 1000) {
            foreach ($allVersions as $candidate) {
                if (preg_match('/^(19|20)\d{2}$/', $candidate) === 1) {
                    return false;
                }
            }
        }

        // Exact version criteria (not a range): must be equal.
        if ($criteriaVersion !== '*' && $criteriaVersion !== '-') {
            return $this->compareVersions($installed, $criteriaVersion) === 0;
        }

        if (isset($bounds['versionStartIncluding']) && $this->compareVersions($installed, $bounds['versionStartIncluding']) < 0) {
            return false;
        }
        if (isset($bounds['versionStartExcluding']) && $this->compareVersions($installed, $bounds['versionStartExcluding']) <= 0) {
            return false;
        }
        if (isset($bounds['versionEndIncluding']) && $this->compareVersions($installed, $bounds['versionEndIncluding']) > 0) {
            return false;
        }
        if (isset($bounds['versionEndExcluding']) && $this->compareVersions($installed, $bounds['versionEndExcluding']) >= 0) {
            return false;
        }

        return true;
    }

    /** Compare two version strings after normalising both (-1, 0, 1). */
    private function compareVersions(string $installed, string $other): int
    {
        return version_compare(self::normalizeVersion($installed), self::normalizeVersion($other));
    }

    /** Reduce a version string to its dotted-numeric core (drops build/hotfix suffixes). */
    private static function normalizeVersion(string $version): string
    {
        // Drop parenthetical build text ("15.1(4)M" -> "15.1") then keep the dotted-numeric core.
        $version = (string) preg_replace('/\([^)]*\)/', '', $version);

        return preg_match('/(\d+(?:\.\d+)*)/', $version, $m) === 1 ? $m[1] : trim($version);
    }

    /** Map a CVSS base score to an NVD severity band. */
    private function severityFromScore(?float $score): string
    {
        if ($score === null) {
            return 'unscored';
        }

        return match (true) {
            $score >= 9.0 => 'critical',
            $score >= 7.0 => 'high',
            $score >= 4.0 => 'medium',
            default => 'low',
        };
    }

    /**
     * Highest CVSS base score across the v3.1 / v3.0 / v2 metrics of a CVE.
     *
     * @param  array<string, mixed>  $cve
     */
    private function maxCvss(array $cve): ?float
    {
        $scores = [];

        foreach (['cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'] as $key) {
            foreach ($cve['metrics'][$key] ?? [] as $entry) {
                if (isset($entry['cvssData']['baseScore'])) {
                    $scores[] = (float) $entry['cvssData']['baseScore'];
                }
            }
        }

        return $scores === [] ? null : max($scores);
    }

    /**
     * The English description of a CVE, trimmed.
     *
     * @param  array<string, mixed>  $cve
     */
    private function englishDescription(array $cve): string
    {
        foreach ($cve['descriptions'] ?? [] as $entry) {
            if (($entry['lang'] ?? '') === 'en') {
                return Str::limit(trim((string) ($entry['value'] ?? '')), self::DESCRIPTION_LIMIT);
            }
        }

        return '';
    }
}
