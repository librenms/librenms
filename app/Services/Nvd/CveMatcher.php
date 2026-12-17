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

    /** Max characters of a CVE description retained. */
    private const int DESCRIPTION_LIMIT = 500;

    /**
     * Summaries already computed this run, keyed by lookupKey(). Many devices
     * share one OS and version, so this spares a repeat NVD call per device.
     *
     * @var array<string, array{cve_count: int, critical_count: int, high_count: int, medium_count: int, records: list<array{cve_id: string, severity: string, cvss_score: float|null, published_at: string|null, summary: string}>}>
     */
    private array $cache = [];

    /**
     * Slimmed NVD vulnerability lists already fetched this run, keyed by queryKey().
     * NVD puts the release/service release in the CPE update field, not the query,
     * so every release of one major.minor is served from a single fetch.
     *
     * @var array<string, list<array{cve_id: string, cvss_score: float|null, published_at: string|null, summary: string, matches: list<array<string, mixed>>}>>
     */
    private array $responses = [];

    public function __construct(private readonly NvdApi $nvd) {}

    /**
     * The key a summarize() result is cached under: a given part/vendor/product
     * at a given release (version + update) resolves to the same CVEs for every
     * device, so devices on the same release share one result while devices on
     * different service releases are matched separately.
     */
    public static function lookupKey(string $part, string $vendor, string $product, ?string $version): string
    {
        if (self::trainSignificant($vendor . ':' . $product)) {
            // NX-OS builds that share a major.minor (7.0(3)I7(8) vs 7.0(3)I7(9))
            // are different releases with different CVEs, so each caches separately.
            return implode(':', [$part, $vendor, $product, self::canonicalTrain((string) $version)]);
        }

        $release = self::splitRelease((string) $version);

        return implode(':', [$part, $vendor, $product, $release['version'], $release['update']]);
    }

    /**
     * The key one NVD request is made under: a part/vendor/product at a given
     * major.minor version. The release/service release does not change the query
     * (NVD holds it in the CPE update field), so every release of one major.minor
     * shares a single fetch.
     */
    public static function queryKey(string $part, string $vendor, string $product, ?string $version): string
    {
        return implode(':', [$part, $vendor, $product, self::splitRelease((string) $version)['version']]);
    }

    /**
     * Summarise the CVEs that apply to $vendor:$product at $version.
     *
     * @param  string  $part  CPE part: 'o' (OS), 'a' (application) or 'h' (hardware)
     * @return array{cve_count: int, critical_count: int, high_count: int, medium_count: int, records: list<array{cve_id: string, severity: string, cvss_score: float|null, published_at: string|null, summary: string}>}
     */
    public function summarize(string $part, string $vendor, string $product, ?string $version): array
    {
        $release = self::splitRelease((string) $version);
        $installed = $release['version'];
        $installedUpdate = $release['update'];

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

        // One NVD request per major.minor: the release/service release lives in
        // the CPE update field, not the query, so every release of a major.minor
        // shares this fetch and applicability is filtered per release below.
        $vulnerabilities = $this->responses[self::queryKey($part, $vendor, $product, $version)]
            ??= $this->fetch($part, $cpeBase, $installed);

        $records = [];
        $critical = 0;
        $high = 0;
        $medium = 0;

        foreach ($vulnerabilities as $vulnerability) {
            if (! $this->applies($vulnerability['matches'], $cpeBase, $installed, $installedUpdate, (string) $version)) {
                continue;
            }

            $severity = $this->severityFromScore($vulnerability['cvss_score']);

            match ($severity) {
                'critical' => $critical++,
                'high' => $high++,
                'medium' => $medium++,
                default => null,
            };

            $records[] = [
                'cve_id' => $vulnerability['cve_id'],
                'severity' => $severity,
                'cvss_score' => $vulnerability['cvss_score'],
                'published_at' => $vulnerability['published_at'],
                'summary' => $vulnerability['summary'],
            ];
        }

        // Most severe, then most recent, first. Every applicable CVE is kept and
        // linked to the device; the UI (table / API) applies its own pagination.
        usort($records, fn (array $a, array $b): int => [$b['cvss_score'] ?? 0, $b['published_at'] ?? '']
            <=> [$a['cvss_score'] ?? 0, $a['published_at'] ?? '']);

        return $this->cache[$cacheKey] = [
            'cve_count' => count($records),
            'critical_count' => $critical,
            'high_count' => $high,
            'medium_count' => $medium,
            'records' => $records,
        ];
    }

    /**
     * Fetch the NVD vulnerabilities for a CPE at a major.minor version. The
     * result is cached in $responses by queryKey() so each major.minor is
     * requested once per run regardless of how many releases of it are scanned.
     * Raw responses run to tens of MB each, so only the fields used for matching
     * are kept.
     *
     * @return list<array{cve_id: string, cvss_score: float|null, published_at: string|null, summary: string, matches: list<array<string, mixed>>}>
     */
    private function fetch(string $part, string $cpeBase, string $installed): array
    {
        $vms = sprintf('cpe:2.3:%s:%s:%s:*:*:*:*:*:*:*', $part, $cpeBase, $installed);

        $response = $this->nvd->cves([
            'virtualMatchString' => $vms,
            'resultsPerPage' => self::FETCH_LIMIT,
        ]);

        $vulnerabilities = [];
        foreach ($response['vulnerabilities'] ?? [] as $vulnerability) {
            $cve = $vulnerability['cve'] ?? [];
            $id = $cve['id'] ?? null;
            $matches = $this->productMatches($cve, $part, $cpeBase, $installed);

            if (! is_string($id) || $id === '' || $matches === []) {
                continue;
            }

            $vulnerabilities[] = [
                'cve_id' => $id,
                'cvss_score' => $this->maxCvss($cve),
                'published_at' => isset($cve['published']) ? substr((string) $cve['published'], 0, 10) : null,
                'summary' => $this->englishDescription($cve),
                'matches' => $matches,
            ];
        }

        return $vulnerabilities;
    }

    /**
     * The vulnerable cpeMatch entries of a CVE for this exact part/vendor/product,
     * each with its criteria split into 'version' and 'update'. Exact criteria for
     * another version core can never match and are dropped (NVD lists thousands).
     *
     * @param  array<string, mixed>  $cve
     * @return list<array<string, mixed>>
     */
    private function productMatches(array $cve, string $part, string $cpeBase, string $installed): array
    {
        $matches = [];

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

                    // parts[2] = part, parts[3] = vendor, parts[4] = product,
                    // parts[5] = version, parts[6] = update (release / service release)
                    if ($parts[2] !== $part || ($parts[3] . ':' . $parts[4]) !== $cpeBase) {
                        continue;
                    }

                    if (! in_array($parts[5], ['*', '-'], true) && $this->compareVersions($installed, self::unescapeCpe($parts[5])) !== 0) {
                        continue;
                    }

                    $matches[] = array_intersect_key($match, array_flip(['versionStartIncluding', 'versionStartExcluding', 'versionEndIncluding', 'versionEndExcluding']))
                        + ['version' => $parts[5], 'update' => $parts[6]];
                }
            }
        }

        return $matches;
    }

    /**
     * Whether any of a CVE's product matches covers the installed version and release.
     *
     * @param  list<array<string, mixed>>  $matches
     */
    private function applies(array $matches, string $cpeBase, string $installed, string $installedUpdate, string $installedRaw): bool
    {
        foreach ($matches as $match) {
            if ($this->versionMatches($installed, $installedUpdate, $installedRaw, $cpeBase, (string) $match['version'], (string) $match['update'], $match)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the installed release satisfies a single cpeMatch. An exact
     * criteria version must equal the install and its update (release / service
     * release) must be satisfied; otherwise the range bounds must contain the
     * installed release. Bounds that carry a Junos-style release (e.g.
     * "23.4R2-S4") are ordered release-aware so service releases compare correctly.
     *
     * @param  array<string, mixed>  $match
     */
    private function versionMatches(string $installed, string $installedUpdate, string $installedRaw, string $cpeBase, string $criteriaVersion, string $criteriaUpdate, array $match): bool
    {
        if ($installed === '') {
            return false; // no known version: cannot confirm the installed release is vulnerable
        }

        // NVD stores version fields CPE-escaped (e.g. 7.0\(3\)i7\(8\)); decode
        // before any comparison so the criterion reads as a plain version.
        $criteriaVersion = self::unescapeCpe($criteriaVersion);

        $bounds = [];
        foreach (['versionStartIncluding', 'versionStartExcluding', 'versionEndIncluding', 'versionEndExcluding'] as $key) {
            if (isset($match[$key])) {
                $bounds[$key] = self::unescapeCpe((string) $match[$key]);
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

        // Cisco NX-OS carries its train and build in the version itself
        // (e.g. 7.0(3)I7(8)); the numeric core cannot tell I7(8) from I7(9), so an
        // exact criterion matches only the full, CPE-unescaped train/build identity.
        if (self::trainSignificant($cpeBase) && $criteriaVersion !== '*' && $criteriaVersion !== '-') {
            return self::canonicalTrain($installedRaw) === self::canonicalTrain($criteriaVersion);
        }

        // Exact version criteria (not a range): version must be equal and the
        // update (release / service release) must match.
        if ($criteriaVersion !== '*' && $criteriaVersion !== '-') {
            return $this->compareVersions($installed, $criteriaVersion) === 0
                && $this->updateSatisfies($installedUpdate, $criteriaUpdate);
        }

        if (isset($bounds['versionStartIncluding']) && $this->compareBound($cpeBase, $installed, $installedUpdate, $installedRaw, $bounds['versionStartIncluding']) < 0) {
            return false;
        }
        if (isset($bounds['versionStartExcluding']) && $this->compareBound($cpeBase, $installed, $installedUpdate, $installedRaw, $bounds['versionStartExcluding']) <= 0) {
            return false;
        }
        if (isset($bounds['versionEndIncluding']) && $this->compareBound($cpeBase, $installed, $installedUpdate, $installedRaw, $bounds['versionEndIncluding']) > 0) {
            return false;
        }

        return ! isset($bounds['versionEndExcluding']) || $this->compareBound($cpeBase, $installed, $installedUpdate, $installedRaw, $bounds['versionEndExcluding']) < 0;
    }

    /**
     * Whether the installed update component satisfies an exact cpeMatch's update.
     * A criteria update of "*", "-" or empty constrains nothing (any release). A
     * Junos-style R/-S update is compared by its release order key so build spins
     * ("r2-s6.1") and case do not matter; otherwise a plain string match is used.
     */
    private function updateSatisfies(string $installedUpdate, string $criteriaUpdate): bool
    {
        $criteriaUpdate = strtolower(trim($criteriaUpdate));

        if (in_array($criteriaUpdate, ['', '*', '-'], true)) {
            return true;
        }

        if (self::hasReleaseUpdate($installedUpdate) && self::hasReleaseUpdate($criteriaUpdate)) {
            return self::releaseOrderKey('', $installedUpdate) === self::releaseOrderKey('', $criteriaUpdate);
        }

        return $installedUpdate === $criteriaUpdate;
    }

    /**
     * Compare the installed release against a range bound string. NX-OS carries
     * its train and build inside the version, so both sides are ordered by their
     * full numeric token sequence (7.0(3)I7(8) < 7.0(3)I7(9)) rather than being
     * reduced to the train, keeping versionEndExcluding build-accurate. Junos
     * bounds carry their own release (e.g. "23.4R2-S4"); everything else falls
     * back to plain version comparison on the numeric core.
     */
    private function compareBound(string $cpeBase, string $installed, string $installedUpdate, string $installedRaw, string $bound): int
    {
        if (self::trainSignificant($cpeBase)) {
            return self::compareTrains($installedRaw, $bound);
        }

        $boundRelease = self::splitRelease($bound);

        return $this->compareReleases($installed, $installedUpdate, $boundRelease['version'], $boundRelease['update']);
    }

    /**
     * Order two releases (-1/0/1). When either side has a Junos-style R/-S update,
     * order by [numeric version..., R number, S number] so 23.4R2-S4 < 23.4R2-S6
     * < 23.4R3; otherwise fall back to version_compare on the numeric cores so
     * semver products behave exactly as before.
     */
    private function compareReleases(string $versionA, string $updateA, string $versionB, string $updateB): int
    {
        if (! self::hasReleaseUpdate($updateA) && ! self::hasReleaseUpdate($updateB)) {
            return $this->compareVersions($versionA, $versionB);
        }

        $keyA = self::releaseOrderKey($versionA, $updateA);
        $keyB = self::releaseOrderKey($versionB, $updateB);
        $length = max(count($keyA), count($keyB));

        for ($i = 0; $i < $length; $i++) {
            $cmp = ($keyA[$i] ?? 0) <=> ($keyB[$i] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        return 0;
    }

    /** Whether an update component carries a Junos-style "rN" release. */
    private static function hasReleaseUpdate(string $update): bool
    {
        return preg_match('/r\d+/', strtolower($update)) === 1;
    }

    /**
     * Lexicographic order key for a release: the numeric version parts followed by
     * the R release number and -S service release number parsed from the update
     * component (each defaulting to 0 when absent).
     *
     * @return list<int>
     */
    private static function releaseOrderKey(string $version, string $update): array
    {
        $key = array_map(intval(...), explode('.', $version === '' ? '0' : $version));

        if (preg_match('/r(\d+)(?:-s(\d+))?/', strtolower($update), $m) === 1) {
            $key[] = (int) $m[1];
            $key[] = isset($m[2]) ? (int) $m[2] : 0;
        }

        return $key;
    }

    /** Compare two version strings after normalising both (-1, 0, 1). */
    private function compareVersions(string $installed, string $other): int
    {
        return version_compare(self::normalizeVersion($installed), self::normalizeVersion($other));
    }

    /**
     * Split a raw version into the CPE version core (dotted-numeric major.minor...)
     * and the CPE update component (release / service release), lowercased to match
     * NVD, e.g. "23.4R2-S6" -> ['version' => '23.4', 'update' => 'r2-s6']. A pure
     * semver version yields an empty update.
     *
     * @return array{version: string, update: string}
     */
    private static function splitRelease(string $raw): array
    {
        // Drop parenthetical build text ("15.1(4)M" -> "15.1").
        $raw = (string) preg_replace('/\([^)]*\)/', '', trim($raw));

        $version = preg_match('/(\d+(?:\.\d+)*)/', $raw, $m) === 1 ? $m[1] : trim($raw);

        $update = '';
        if ($version !== '' && str_starts_with($raw, $version)) {
            $tail = strtolower(ltrim(substr($raw, strlen($version)), ' .-_'));
            // "-EVO" marks the junos_os_evolved product, not part of the release.
            $tail = (string) preg_replace('/-?evo$/', '', $tail);
            // Only a Junos-style "rN" / "rN-sN" release is a meaningful CPE update.
            // Other trailing build text (e.g. a Cisco train "(4)M") is dropped, as
            // before, so those products keep matching on the numeric core alone.
            if (preg_match('/^r\d+(?:-s\d+)?/', $tail, $r) === 1) {
                $update = $r[0];
            }
        }

        return ['version' => $version, 'update' => $update];
    }

    /** Reduce a version string to its dotted-numeric core (drops build/hotfix suffixes). */
    private static function normalizeVersion(string $version): string
    {
        return self::splitRelease($version)['version'];
    }

    /**
     * Whether a product encodes its train and build inside the version string, so
     * exact matches must compare the whole identity rather than the numeric core.
     * Cisco NX-OS does this (e.g. 7.0(3)I7(8)); Junos keeps its rN-sN update path.
     */
    private static function trainSignificant(string $cpeBase): bool
    {
        return $cpeBase === 'cisco:nx-os';
    }

    /** Canonical train/build identity for an exact comparison: CPE-unescaped, trimmed and lowercased. */
    private static function canonicalTrain(string $raw): string
    {
        return strtolower(self::unescapeCpe(trim($raw)));
    }

    /**
     * Order two train-encoded versions (-1/0/1) by their full numeric token
     * sequence, so 7.0(3)I7(8) < 7.0(3)I7(9). Both sides are CPE-unescaped first;
     * missing trailing tokens sort as 0 so a shorter prefix orders below a longer.
     */
    private static function compareTrains(string $rawA, string $rawB): int
    {
        $keyA = self::trainOrderKey($rawA);
        $keyB = self::trainOrderKey($rawB);
        $length = max(count($keyA), count($keyB));

        for ($i = 0; $i < $length; $i++) {
            $cmp = ($keyA[$i] ?? 0) <=> ($keyB[$i] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
        }

        return 0;
    }

    /**
     * The numeric tokens of a train-encoded version, in order, used to order
     * builds, e.g. 7.0(3)I7(8) -> [7, 0, 3, 7, 8].
     *
     * @return list<int>
     */
    private static function trainOrderKey(string $raw): array
    {
        preg_match_all('/\d+/', self::unescapeCpe($raw), $matches);

        return array_map(intval(...), $matches[0]);
    }

    /** Decode CPE 2.3 backslash escaping, e.g. 7.0\(3\)i7\(8\) -> 7.0(3)i7(8). */
    private static function unescapeCpe(string $value): string
    {
        return (string) preg_replace('/\\\\(.)/', '$1', $value);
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
