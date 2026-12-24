<?php

/**
 * CveMatcher.php
 *
 * Resolves the CVEs that apply to a single CPE vendor:product at a given
 * version, using NVD's cpeName query, which evaluates version ranges, and then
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
use App\Services\Nvd\Data\CpeMatch;
use App\Services\Nvd\Data\Release;
use App\Services\Nvd\Data\Vulnerability;
use Illuminate\Support\Str;

class CveMatcher
{
    /** Version-matched CVEs pulled from NVD in one page before filtering. */
    private const int FETCH_LIMIT = 2000;

    /** Max characters of a CVE description retained. */
    private const int DESCRIPTION_LIMIT = 500;

    /**
     * NVD results already fetched this run, keyed by queryKey().
     *
     * @var array<string, list<Vulnerability>>
     */
    private array $responses = [];

    public function __construct(private readonly NvdApi $nvd) {}

    /** The key one NVD request is made under. */
    public static function queryKey(string $part, string $vendor, string $product, ?string $version): string
    {
        return implode(':', [$part, $vendor, $product, self::cpeVersion((string) $version)]);
    }

    /**
     * The CPE version field NVD is queried with. Cisco names each release in it,
     * escaped: 15.2(4)E10 is 15.2\(4\)e10. Other vendors keep the release in the
     * update field, so every release of a version shares one request.
     */
    private static function cpeVersion(string $version): string
    {
        if (preg_match('/\d+(?:\.\d+)*\(\w+\)[\w().]*/', $version, $matches) === 1) {
            return addcslashes(strtolower($matches[0]), '()');
        }

        return Release::parse($version)->version;
    }

    /**
     * The CVEs affecting $vendor:$product at $version, most severe then most
     * recent first. None without a version, as every CVE for the product would match.
     *
     * @param  string  $part  CPE part: 'o' (OS), 'a' (application) or 'h' (hardware)
     * @return list<Vulnerability>
     */
    public function vulnerabilities(string $part, string $vendor, string $product, ?string $version): array
    {
        $cpe = $vendor . ':' . $product;
        $installed = Release::parse((string) $version, self::isTrain($cpe));

        if ($installed->version === '') {
            return [];
        }

        $vulnerabilities = $this->responses[self::queryKey($part, $vendor, $product, $version)]
            ??= $this->fetch($part, $cpe, $installed->version, self::cpeVersion((string) $version));

        $affecting = array_values(array_filter($vulnerabilities, fn (Vulnerability $vulnerability): bool => $vulnerability->affects($installed)));

        usort($affecting, fn (Vulnerability $a, Vulnerability $b): int => [$b->cvssScore ?? 0, $b->publishedAt ?? '']
            <=> [$a->cvssScore ?? 0, $a->publishedAt ?? '']);

        return $affecting;
    }

    /**
     * Fetch the CVEs NVD lists as vulnerable for a version. Responses run to
     * tens of MB, so only the fields used are kept, and exact cpeMatches only
     * for this version.
     *
     * @return list<Vulnerability>
     */
    private function fetch(string $part, string $cpe, string $version, string $cpeVersion): array
    {
        $response = $this->nvd->cves([
            'cpeName' => sprintf('cpe:2.3:%s:%s:%s:*:*:*:*:*:*:*', $part, $cpe, $cpeVersion),
            'isVulnerable' => '',
            'resultsPerPage' => self::FETCH_LIMIT,
        ]);

        $vulnerabilities = [];
        foreach ($response['vulnerabilities'] ?? [] as $entry) {
            $cve = $entry['cve'] ?? [];
            $id = $cve['id'] ?? null;

            $matches = [];
            foreach ($cve['configurations'] ?? [] as $configuration) {
                foreach ($configuration['nodes'] ?? [] as $node) {
                    foreach ($node['cpeMatch'] ?? [] as $cpeMatch) {
                        $match = $this->cpeMatch($cpeMatch, $part, $cpe, $version);
                        if ($match instanceof CpeMatch) {
                            $matches[] = $match;
                        }
                    }
                }
            }

            if (! is_string($id) || $id === '' || $matches === []) {
                continue;
            }

            $vulnerabilities[] = new Vulnerability(
                $id,
                $this->maxCvss($cve),
                isset($cve['published']) ? substr((string) $cve['published'], 0, 10) : null,
                $this->englishDescription($cve),
                $matches,
            );
        }

        return $vulnerabilities;
    }

    /**
     * A vulnerable cpeMatch for this part and product, or null when it cannot
     * affect any release of $version. NVD lists every affected release as an
     * exact criterion, so most are for other versions. A version of '-' (CPE NA)
     * names no version, so without bounds it affects none. The criteria string
     * is cpe:2.3:part:vendor:product:version:update:...
     *
     * @param  array<string, mixed>  $cpeMatch
     */
    private function cpeMatch(array $cpeMatch, string $part, string $cpe, string $version): ?CpeMatch
    {
        $criteria = explode(':', (string) ($cpeMatch['criteria'] ?? ''));

        if (($cpeMatch['vulnerable'] ?? false) !== true || count($criteria) < 11
            || $criteria[2] !== $part || $criteria[3] . ':' . $criteria[4] !== $cpe) {
            return null;
        }

        $criteriaVersion = self::unescape($criteria[5]);
        $exact = in_array($criteriaVersion, ['*', '-'], true) ? null : $criteriaVersion;
        $bounds = [];
        foreach (['versionStartIncluding', 'versionStartExcluding', 'versionEndIncluding', 'versionEndExcluding'] as $key) {
            $bounds[$key] = isset($cpeMatch[$key]) ? self::unescape((string) $cpeMatch[$key]) : null;
        }

        if ($criteriaVersion === '-' && array_filter($bounds, is_string(...)) === []) {
            return null;
        }

        if (! self::comparable($version, [$exact, ...$bounds])) {
            return null;
        }

        $isTrain = self::isTrain($cpe);

        if ($exact !== null) {
            $release = Release::criterion($exact, $criteria[6], $isTrain);

            return $release instanceof Release && version_compare($release->version, $version) === 0 ? new CpeMatch($release) : null;
        }

        $parse = fn (?string $bound): ?Release => $bound === null ? null : Release::parse($bound, $isTrain);

        return new CpeMatch(
            startIncluding: $parse($bounds['versionStartIncluding']),
            startExcluding: $parse($bounds['versionStartExcluding']),
            endIncluding: $parse($bounds['versionEndIncluding']),
            endExcluding: $parse($bounds['versionEndExcluding']),
        );
    }

    /**
     * Whether NVD versions can be ordered against $version. NVD bounds some
     * products by release date ("2019-08-07") or names old releases by year
     * ("2002"); neither orders against a normal version number.
     *
     * @param  array<?string>  $nvdVersions
     */
    private static function comparable(string $version, array $nvdVersions): bool
    {
        foreach ($nvdVersions as $nvdVersion) {
            if ($nvdVersion === null) {
                continue;
            }

            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $nvdVersion) === 1) {
                return false;
            }

            if ((int) $version < 1000 && preg_match('/^(19|20)\d{2}$/', $nvdVersion) === 1) {
                return false;
            }
        }

        return true;
    }

    /** Cisco NX-OS carries its train and build in the version: 7.0(3)I7(8). */
    private static function isTrain(string $cpe): bool
    {
        return $cpe === 'cisco:nx-os';
    }

    /** Decode CPE 2.3 backslash escaping, e.g. 7.0\(3\)i7\(8\) -> 7.0(3)i7(8). */
    private static function unescape(string $value): string
    {
        return (string) preg_replace('/\\\\(.)/', '$1', $value);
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
