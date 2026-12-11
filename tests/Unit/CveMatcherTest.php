<?php

declare(strict_types=1);

/**
 * CveMatcherTest.php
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

namespace LibreNMS\Tests\Unit;

use App\ApiClients\NvdApi;
use App\Facades\LibrenmsConfig;
use App\Services\Nvd\CveMatcher;
use LibreNMS\Tests\TestCase;
use Mockery;

class CveMatcherTest extends TestCase
{
    public function testMatchesVersionInRange(): void
    {
        $result = $this->matcher($this->response(['versionEndExcluding' => '15.2'], 9.8))
            ->summarize('o', 'cisco', 'ios', '15.1');

        $this->assertSame(1, $result['cve_count']);
        $this->assertSame(1, $result['critical_count']);
        $this->assertSame('CVE-0000-0001', $result['records'][0]['cve_id']);
        $this->assertSame('critical', $result['records'][0]['severity']);
        $this->assertSame(9.8, $result['records'][0]['cvss_score']);
    }

    public function testExcludesVersionOutOfRange(): void
    {
        $result = $this->matcher($this->response(['versionEndExcluding' => '15.2'], 9.8))
            ->summarize('o', 'cisco', 'ios', '15.3');

        $this->assertSame(0, $result['cve_count']);
        $this->assertSame([], $result['records']);
    }

    public function testStartBoundIsRespected(): void
    {
        $response = $this->response(['versionStartIncluding' => '15.0', 'versionEndExcluding' => '15.5'], 7.5);

        $this->assertSame(1, $this->matcher($response)->summarize('o', 'cisco', 'ios', '15.0')['cve_count']);
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'ios', '14.9')['cve_count']);
    }

    public function testExactVersionCriteriaOnlyMatchesThatVersion(): void
    {
        $response = $this->response([], 5.0, criteriaVersion: '15.1');

        $this->assertSame(1, $this->matcher($response)->summarize('o', 'cisco', 'ios', '15.1')['cve_count']);
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'ios', '15.2')['cve_count']);
    }

    public function testConfiguredOsCpesMatchTheirNvdVersionCriteria(): void
    {
        $cases = [
            ['iosxr', '7.5.3', ['vendor' => 'cisco', 'product' => 'ios_xr', 'part' => 'o']],
            ['f5', '9.4.3', ['vendor' => 'f5', 'product' => 'tmos', 'part' => 'o']],
            ['fortiadc', '7.6.4', ['vendor' => 'fortinet', 'product' => 'fortiadc', 'part' => 'a']],
        ];

        foreach ($cases as [$os, $version, $expectedCpe]) {
            $cpe = LibrenmsConfig::getOsSetting($os, 'nvd');
            $this->assertSame($expectedCpe, $cpe, "Unexpected NVD CPE mapping for {$os}");

            $result = $this->matcher($this->response(
                [],
                7.5,
                criteriaVersion: $version,
                part: $cpe['part'],
                vendor: $cpe['vendor'],
                product: $cpe['product'],
            ))->summarize($cpe['part'], $cpe['vendor'], $cpe['product'], $version);

            $this->assertSame(1, $result['cve_count'], "NVD version criteria did not match {$os} {$version}");
        }
    }

    public function testDateBoundedEntryDoesNotMatchVersionNumber(): void
    {
        // NVD date-bounded entry ("through 2019-08-07") cannot establish a version is vulnerable.
        $result = $this->matcher($this->response(['versionEndIncluding' => '2019-08-07'], 8.1))
            ->summarize('o', 'cisco', 'ios', '15.1');

        $this->assertSame(0, $result['cve_count']);
    }

    public function testWrongProductIsIgnored(): void
    {
        // The NVD entry is for nx-os, but we asked about ios.
        $response = $this->response(['versionEndExcluding' => '15.2'], 9.0, product: 'nx-os');

        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'ios', '15.1')['cve_count']);
    }

    public function testWrongPartIsIgnored(): void
    {
        // Entry is an application (a), we asked about the operating system (o).
        $response = $this->response(['versionEndExcluding' => '15.2'], 9.0, part: 'a');

        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'ios', '15.1')['cve_count']);
    }

    public function testEmptyVersionMatchesNothingAndSkipsNvd(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        $nvd->shouldNotReceive('cves');
        $matcher = new CveMatcher($nvd);

        foreach (['', '   ', null] as $version) {
            $result = $matcher->summarize('o', 'cisco', 'ios', $version);

            $this->assertSame(0, $result['cve_count']);
            $this->assertSame(0, $result['critical_count']);
            $this->assertSame(0, $result['high_count']);
            $this->assertSame(0, $result['medium_count']);
            $this->assertSame([], $result['records']);
        }
    }

    public function testRepeatLookupIsCachedAndQueriesNvdOnce(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        // Same product at the same (normalised) version must hit NVD only once.
        $nvd->shouldReceive('cves')->once()->andReturn($this->response(['versionEndExcluding' => '15.2'], 9.8));
        $matcher = new CveMatcher($nvd);

        $first = $matcher->summarize('o', 'cisco', 'ios', '15.1');
        // A build suffix normalises to the same version, so it shares the cache entry.
        $second = $matcher->summarize('o', 'cisco', 'ios', '15.1(4)M');

        $this->assertSame(1, $first['cve_count']);
        $this->assertSame($first, $second);
    }

    public function testLookupKeyIgnoresBuildSuffix(): void
    {
        $this->assertSame(
            CveMatcher::lookupKey('o', 'cisco', 'ios', '15.1'),
            CveMatcher::lookupKey('o', 'cisco', 'ios', '15.1(4)M'),
        );
        $this->assertNotSame(
            CveMatcher::lookupKey('o', 'cisco', 'ios', '15.1'),
            CveMatcher::lookupKey('o', 'cisco', 'ios', '15.2'),
        );
    }

    public function testExactUpdateMatchDistinguishesJunosServiceReleases(): void
    {
        // NVD enumerates an exact CPE "23.4:r2-s4" (version in the CPE version
        // field, the service release in the update field).
        $response = $this->response([], 9.8, criteriaVersion: '23.4', vendor: 'juniper', product: 'junos', criteriaUpdate: 'r2-s4');

        // A device patched to r2-s6 must NOT be flagged for an r2-s4-only CVE.
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R2-S6')['cve_count']);
        // The device actually on r2-s4 is flagged, and a build spin still matches.
        $this->assertSame(1, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R2-S4')['cve_count']);
        $this->assertSame(1, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R2-S4.1')['cve_count']);
    }

    public function testRangeBoundOrdersJunosServiceReleases(): void
    {
        // Vulnerable up to (excluding) the fixed service release 23.4R2-S6.
        $response = $this->response(['versionEndExcluding' => '23.4R2-S6'], 7.5, vendor: 'juniper', product: 'junos');

        $this->assertSame(1, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R2-S4')['cve_count']);
        // The fixed release itself and a later one are not vulnerable.
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R2-S6')['cve_count']);
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R3')['cve_count']);
    }

    public function testWildcardUpdateMatchesAnyRelease(): void
    {
        // An exact version with a wildcard update constrains only the version.
        $response = $this->response([], 9.0, criteriaVersion: '23.4', vendor: 'juniper', product: 'junos', criteriaUpdate: '*');

        $this->assertSame(1, $this->matcher($response)->summarize('o', 'juniper', 'junos', '23.4R2-S6')['cve_count']);
    }

    public function testEvoSuffixIsTreatedAsRelease(): void
    {
        // A Junos Evolved version string ("22.4R1-EVO") resolves to release r1.
        $response = $this->response([], 8.1, criteriaVersion: '22.4', vendor: 'juniper', product: 'junos', criteriaUpdate: 'r1');

        $this->assertSame(1, $this->matcher($response)->summarize('o', 'juniper', 'junos', '22.4R1-EVO')['cve_count']);
    }

    public function testNxOsExactTrainMatchDistinguishesBuilds(): void
    {
        // NVD enumerates the exact NX-OS build in the CPE version field, escaped
        // per CPE 2.3 (parentheses backslash-escaped).
        $response = $this->response([], 9.8, criteriaVersion: '7.0\(3\)i7\(8\)', vendor: 'cisco', product: 'nx-os');

        // The device on the exact build is flagged; the neighbouring build is not.
        $this->assertSame(1, $this->matcher($response)->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(8)')['cve_count']);
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(9)')['cve_count']);
    }

    public function testNxOsRangeBoundExcludesTheFixedBuild(): void
    {
        // Vulnerable up to (excluding) the fixed build 7.0(3)I7(9), escaped per CPE.
        $response = $this->response(['versionEndExcluding' => '7.0\(3\)i7\(9\)'], 7.5, vendor: 'cisco', product: 'nx-os');

        // An earlier build is flagged; the fixed build and a later one are not.
        $this->assertSame(1, $this->matcher($response)->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(8)')['cve_count']);
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(9)')['cve_count']);
        $this->assertSame(0, $this->matcher($response)->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(10)')['cve_count']);
    }

    public function testLookupKeySeparatesNxOsBuildsButSharesQuery(): void
    {
        // Each NX-OS build is matched separately (own summary cache)...
        $this->assertNotSame(
            CveMatcher::lookupKey('o', 'cisco', 'nx-os', '7.0(3)I7(8)'),
            CveMatcher::lookupKey('o', 'cisco', 'nx-os', '7.0(3)I7(9)'),
        );
        // ...but share one NVD query (keyed on major.minor only).
        $this->assertSame(
            CveMatcher::queryKey('o', 'cisco', 'nx-os', '7.0(3)I7(8)'),
            CveMatcher::queryKey('o', 'cisco', 'nx-os', '7.0(3)I7(9)'),
        );
    }

    public function testDifferentNxOsBuildsShareOneNvdQuery(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        // Same major.minor, different builds: one NVD request, filtered per build.
        $nvd->shouldReceive('cves')->once()->andReturn($this->response([], 9.8, criteriaVersion: '7.0\(3\)i7\(8\)', vendor: 'cisco', product: 'nx-os'));
        $matcher = new CveMatcher($nvd);

        $this->assertSame(1, $matcher->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(8)')['cve_count']);
        $this->assertSame(0, $matcher->summarize('o', 'cisco', 'nx-os', '7.0(3)I7(9)')['cve_count']);
    }

    public function testLookupKeySeparatesServiceReleasesButSharesQuery(): void
    {
        // Different service releases are matched separately (own summary cache)...
        $this->assertNotSame(
            CveMatcher::lookupKey('o', 'juniper', 'junos', '23.4R2-S4'),
            CveMatcher::lookupKey('o', 'juniper', 'junos', '23.4R2-S6'),
        );
        // ...but share one NVD query (keyed on major.minor only).
        $this->assertSame(
            CveMatcher::queryKey('o', 'juniper', 'junos', '23.4R2-S4'),
            CveMatcher::queryKey('o', 'juniper', 'junos', '23.4R2-S6'),
        );
    }

    public function testDifferentServiceReleasesShareOneNvdQuery(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        // Same major.minor, different service releases: one NVD request, filtered per release.
        $nvd->shouldReceive('cves')->once()->andReturn($this->response([], 9.8, criteriaVersion: '23.4', vendor: 'juniper', product: 'junos', criteriaUpdate: 'r2-s4'));
        $matcher = new CveMatcher($nvd);

        $this->assertSame(1, $matcher->summarize('o', 'juniper', 'junos', '23.4R2-S4')['cve_count']);
        $this->assertSame(0, $matcher->summarize('o', 'juniper', 'junos', '23.4R2-S6')['cve_count']);
    }

    public function testPersistsAllApplicableCvesWithoutTruncation(): void
    {
        // More than the former 200-record cap: every applicable CVE must be kept
        // so DeviceVulnerabilityScanner links them all, not just the most severe.
        $vulnerabilities = [];
        for ($i = 1; $i <= 250; $i++) {
            $vulnerabilities[] = [
                'cve' => [
                    'id' => sprintf('CVE-0000-%04d', $i),
                    'published' => '2024-01-02T00:00:00.000',
                    'descriptions' => [['lang' => 'en', 'value' => 'Test vulnerability']],
                    'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => 7.5]]]],
                    'configurations' => [[
                        'nodes' => [[
                            'cpeMatch' => [[
                                'vulnerable' => true,
                                'criteria' => 'cpe:2.3:o:cisco:ios:*:*:*:*:*:*:*:*',
                                'versionEndExcluding' => '16.0',
                            ]],
                        ]],
                    ]],
                ],
            ];
        }

        $result = $this->matcher(['totalResults' => 250, 'vulnerabilities' => $vulnerabilities])
            ->summarize('o', 'cisco', 'ios', '15.1');

        $this->assertSame(250, $result['cve_count']);
        $this->assertCount(250, $result['records']);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function matcher(array $response): CveMatcher
    {
        $nvd = Mockery::mock(NvdApi::class);
        $nvd->shouldReceive('cves')->andReturn($response);

        return new CveMatcher($nvd);
    }

    /**
     * Build a one-CVE NVD response with a single cpeMatch.
     *
     * @param  array<string, string>  $bounds
     * @return array<string, mixed>
     */
    private function response(array $bounds, float $score, string $criteriaVersion = '*', string $part = 'o', string $vendor = 'cisco', string $product = 'ios', string $criteriaUpdate = '*'): array
    {
        return [
            'totalResults' => 1,
            'vulnerabilities' => [
                [
                    'cve' => [
                        'id' => 'CVE-0000-0001',
                        'published' => '2024-01-02T00:00:00.000',
                        'descriptions' => [['lang' => 'en', 'value' => 'Test vulnerability']],
                        'metrics' => ['cvssMetricV31' => [['cvssData' => ['baseScore' => $score]]]],
                        'configurations' => [[
                            'nodes' => [[
                                'cpeMatch' => [array_merge([
                                    'vulnerable' => true,
                                    'criteria' => sprintf('cpe:2.3:%s:%s:%s:%s:%s:*:*:*:*:*:*', $part, $vendor, $product, $criteriaVersion, $criteriaUpdate),
                                ], $bounds)],
                            ]],
                        ]],
                    ],
                ],
            ],
        ];
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
