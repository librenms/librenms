<?php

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
    private function response(array $bounds, float $score, string $criteriaVersion = '*', string $part = 'o', string $vendor = 'cisco', string $product = 'ios'): array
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
                                    'criteria' => sprintf('cpe:2.3:%s:%s:%s:%s:*:*:*:*:*:*:*', $part, $vendor, $product, $criteriaVersion),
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
