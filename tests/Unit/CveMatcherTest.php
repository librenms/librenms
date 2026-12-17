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

final class CveMatcherTest extends TestCase
{
    public function testMatchesVersionInRange(): void
    {
        $result = $this->matcher($this->response(['versionEndExcluding' => '15.2'], 9.8))
            ->vulnerabilities('o', 'cisco', 'ios', '15.1');

        $this->assertCount(1, $result);
        $this->assertSame('CVE-0000-0001', $result[0]->cveId);
        $this->assertSame('critical', $result[0]->severity());
        $this->assertEqualsWithDelta(9.8, $result[0]->cvssScore, PHP_FLOAT_EPSILON);
    }

    public function testExcludesVersionOutOfRange(): void
    {
        $result = $this->matcher($this->response(['versionEndExcluding' => '15.2'], 9.8))
            ->vulnerabilities('o', 'cisco', 'ios', '15.3');

        $this->assertSame([], $result);
    }

    public function testStartBoundIsRespected(): void
    {
        $response = $this->response(['versionStartIncluding' => '15.0', 'versionEndExcluding' => '15.5'], 7.5);

        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '15.0'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '14.9'));
    }

    public function testExactVersionCriteriaOnlyMatchesThatVersion(): void
    {
        $response = $this->response([], 5.0, criteriaVersion: '15.1');

        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '15.1'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '15.2'));
    }

    public function testConfiguredOsCpesMatchTheirNvdVersionCriteria(): void
    {
        $cases = [
            ['iosxr', '7.5.3', ['vendor' => 'cisco', 'product' => 'ios_xr', 'part' => 'o']],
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
            ))->vulnerabilities($cpe['part'], $cpe['vendor'], $cpe['product'], $version);

            $this->assertCount(1, $result, "NVD version criteria did not match {$os} {$version}");
        }
    }

    public function testDateBoundedEntryDoesNotMatchVersionNumber(): void
    {
        // NVD date-bounded entry ("through 2019-08-07") cannot establish a version is vulnerable.
        $result = $this->matcher($this->response(['versionEndIncluding' => '2019-08-07'], 8.1))
            ->vulnerabilities('o', 'cisco', 'ios', '15.1');

        $this->assertSame([], $result);
    }

    public function testNotApplicableVersionWithoutBoundsMatchesNothing(): void
    {
        $response = $this->response([], 9.8, criteriaVersion: '-');

        $this->assertSame([], $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '15.1'));
    }

    public function testWrongProductIsIgnored(): void
    {
        // The NVD entry is for nx-os, but we asked about ios.
        $response = $this->response(['versionEndExcluding' => '15.2'], 9.0, product: 'nx-os');

        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '15.1'));
    }

    public function testWrongPartIsIgnored(): void
    {
        // Entry is an application (a), we asked about the operating system (o).
        $response = $this->response(['versionEndExcluding' => '15.2'], 9.0, part: 'a');

        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'ios', '15.1'));
    }

    public function testEmptyVersionMatchesNothingAndSkipsNvd(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        $nvd->shouldNotReceive('cves');
        $matcher = new CveMatcher($nvd);

        foreach (['', '   ', null] as $version) {
            $this->assertSame([], $matcher->vulnerabilities('o', 'cisco', 'ios', $version));
        }
    }

    public function testRepeatLookupIsCachedAndQueriesNvdOnce(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        $nvd->shouldReceive('cves')->once()->andReturn($this->response(['versionEndExcluding' => '7.6.4'], 9.8, vendor: 'fortinet', product: 'fortios'));
        $matcher = new CveMatcher($nvd);

        $first = $matcher->vulnerabilities('o', 'fortinet', 'fortios', '7.4.13');
        // A build suffix normalises to the same version, so it shares the cache entry.
        $second = $matcher->vulnerabilities('o', 'fortinet', 'fortios', 'v7.4.13,build2702,250604 (GA.M)');

        $this->assertCount(1, $first);
        $this->assertSame($first, $second);
    }

    public function testQueryKeyIgnoresBuildSuffixButNotCiscoRelease(): void
    {
        $this->assertSame(
            CveMatcher::queryKey('o', 'fortinet', 'fortios', '7.4.13'),
            CveMatcher::queryKey('o', 'fortinet', 'fortios', 'v7.4.13,build2702,250604 (GA.M)'),
        );
        $this->assertNotSame(
            CveMatcher::queryKey('o', 'cisco', 'ios', '15.2(4)E10'),
            CveMatcher::queryKey('o', 'cisco', 'ios', '15.2(7)E2'),
        );
    }

    public function testQueriesNvdByCpeNameForVulnerableCves(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        $nvd->shouldReceive('cves')->once()
            ->with(Mockery::subset(['cpeName' => 'cpe:2.3:o:fortinet:fortios:7.4.13:*:*:*:*:*:*:*', 'isVulnerable' => '']))
            ->andReturn([]);
        // Cisco names the release in the CPE version field, parentheses escaped.
        $nvd->shouldReceive('cves')->once()
            ->with(Mockery::subset(['cpeName' => 'cpe:2.3:o:cisco:nx-os:7.0\\(3\\)i7\\(8\\):*:*:*:*:*:*:*', 'isVulnerable' => '']))
            ->andReturn([]);
        $matcher = new CveMatcher($nvd);

        $this->assertSame([], $matcher->vulnerabilities('o', 'fortinet', 'fortios', 'v7.4.13,build2702,250604 (GA.M)'));
        $this->assertSame([], $matcher->vulnerabilities('o', 'cisco', 'nx-os', '7.0(3)I7(8)'));
    }

    public function testExactUpdateMatchDistinguishesJunosServiceReleases(): void
    {
        // NVD enumerates an exact CPE "23.4:r2-s4" (version in the CPE version
        // field, the service release in the update field).
        $response = $this->response([], 9.8, criteriaVersion: '23.4', vendor: 'juniper', product: 'junos', criteriaUpdate: 'r2-s4');

        // A device patched to r2-s6 must NOT be flagged for an r2-s4-only CVE.
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S6'));
        // The device actually on r2-s4 is flagged, and a build spin still matches.
        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S4'));
        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S4.1'));
    }

    public function testRangeBoundOrdersJunosServiceReleases(): void
    {
        // Vulnerable up to (excluding) the fixed service release 23.4R2-S6.
        $response = $this->response(['versionEndExcluding' => '23.4R2-S6'], 7.5, vendor: 'juniper', product: 'junos');

        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S4'));
        // The fixed release itself and a later one are not vulnerable.
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S6'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R3'));
    }

    public function testWildcardUpdateMatchesAnyRelease(): void
    {
        // An exact version with a wildcard update constrains only the version.
        $response = $this->response([], 9.0, criteriaVersion: '23.4', vendor: 'juniper', product: 'junos', criteriaUpdate: '*');

        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S6'));
    }

    public function testReleaseInVersionFieldMatchesOnlyThatRelease(): void
    {
        // NVD sometimes puts the release in the CPE version field ("17.4r2") with no update.
        $response = $this->response([], 7.5, criteriaVersion: '17.4r2', vendor: 'juniper', product: 'junos', criteriaUpdate: '-');

        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '17.4R2'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '17.4R3'));
    }

    public function testEvoSuffixIsTreatedAsRelease(): void
    {
        // A Junos Evolved version string ("22.4R1-EVO") resolves to release r1.
        $response = $this->response([], 8.1, criteriaVersion: '22.4', vendor: 'juniper', product: 'junos', criteriaUpdate: 'r1');

        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'juniper', 'junos', '22.4R1-EVO'));
    }

    public function testNxOsExactTrainMatchDistinguishesBuilds(): void
    {
        // NVD enumerates the exact NX-OS build in the CPE version field, escaped
        // per CPE 2.3 (parentheses backslash-escaped).
        $response = $this->response([], 9.8, criteriaVersion: '7.0\(3\)i7\(8\)', vendor: 'cisco', product: 'nx-os');

        // The device on the exact build is flagged; the neighbouring build is not.
        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'cisco', 'nx-os', '7.0(3)I7(8)'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'nx-os', '7.0(3)I7(9)'));
    }

    public function testNxOsRangeBoundExcludesTheFixedBuild(): void
    {
        // Vulnerable up to (excluding) the fixed build 7.0(3)I7(9), escaped per CPE.
        $response = $this->response(['versionEndExcluding' => '7.0\(3\)i7\(9\)'], 7.5, vendor: 'cisco', product: 'nx-os');

        // An earlier build is flagged; the fixed build and a later one are not.
        $this->assertCount(1, $this->matcher($response)->vulnerabilities('o', 'cisco', 'nx-os', '7.0(3)I7(8)'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'nx-os', '7.0(3)I7(9)'));
        $this->assertCount(0, $this->matcher($response)->vulnerabilities('o', 'cisco', 'nx-os', '7.0(3)I7(10)'));
    }

    public function testDifferentServiceReleasesShareOneNvdQuery(): void
    {
        $nvd = Mockery::mock(NvdApi::class);
        // Same major.minor, different service releases: one NVD request, filtered per release.
        $nvd->shouldReceive('cves')->once()->andReturn($this->response([], 9.8, criteriaVersion: '23.4', vendor: 'juniper', product: 'junos', criteriaUpdate: 'r2-s4'));
        $matcher = new CveMatcher($nvd);

        $this->assertCount(1, $matcher->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S4'));
        $this->assertCount(0, $matcher->vulnerabilities('o', 'juniper', 'junos', '23.4R2-S6'));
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
            ->vulnerabilities('o', 'cisco', 'ios', '15.1');

        $this->assertCount(250, $result);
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
