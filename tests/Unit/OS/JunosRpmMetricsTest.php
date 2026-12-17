<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use LibreNMS\OS\Junos;
use LibreNMS\Tests\TestCase;

final class JunosRpmMetricsTest extends TestCase
{
    public function testNormalResult(): void
    {
        $m = Junos::rpmMetrics([
            'jnxPingResultsMinRttUs' => '1000',
            'jnxPingResultsMaxRttUs' => '5000',
            'jnxPingResultsStdDevRttUs' => '1500',
            'jnxPingResultsJitterRttUs' => '2000',
            'jnxPingLastTestResultPeakToPeakJitterRttUs' => '4000',
            'jnxPingLastTestResultSentProbes' => '10',
            'jnxPingLastTestResultProbeResponses' => '8',
        ]);

        $this->assertEquals(['MinRttUs' => 1.0, 'MaxRttUs' => 5.0, 'StdDevRttUs' => 1.5, 'ProbeResponses' => '8', 'ProbeLoss' => 2], $m['spread']);
        $this->assertEquals(['JitterRtt' => 2.0, 'PeakToPeakJitterRtt' => 4.0], $m['jitter']);
    }

    public function testTotalLossHasNoTimings(): void
    {
        $m = Junos::rpmMetrics([
            'jnxPingResultsMinRttUs' => '0',
            'jnxPingResultsMaxRttUs' => '0',
            'jnxPingResultsStdDevRttUs' => '0',
            'jnxPingResultsJitterRttUs' => '0',
            'jnxPingLastTestResultPeakToPeakJitterRttUs' => '0',
            'jnxPingLastTestResultSentProbes' => '5',
            'jnxPingLastTestResultProbeResponses' => '0',
        ]);

        $this->assertNull($m['spread']['MinRttUs']);
        $this->assertNull($m['spread']['MaxRttUs']);
        $this->assertNull($m['spread']['StdDevRttUs']);
        $this->assertEquals(0, $m['spread']['ProbeResponses']);
        $this->assertSame(5, $m['spread']['ProbeLoss']);
        $this->assertSame(['JitterRtt' => null, 'PeakToPeakJitterRtt' => null], $m['jitter']);
    }

    public function testMissingOidsAreNull(): void
    {
        $m = Junos::rpmMetrics([]);

        $this->assertSame(['MinRttUs' => null, 'MaxRttUs' => null, 'StdDevRttUs' => null, 'ProbeResponses' => null, 'ProbeLoss' => null], $m['spread']);
        $this->assertSame(['JitterRtt' => null, 'PeakToPeakJitterRtt' => null], $m['jitter']);
    }

    public function testNoProbesSentKeepsTimings(): void
    {
        $m = Junos::rpmMetrics([
            'jnxPingResultsMinRttUs' => '0',
            'jnxPingResultsJitterRttUs' => '0',
            'jnxPingLastTestResultSentProbes' => '0',
            'jnxPingLastTestResultProbeResponses' => '0',
        ]);

        $this->assertEqualsWithDelta(0.0, $m['spread']['MinRttUs'], PHP_FLOAT_EPSILON);
        $this->assertNotNull($m['spread']['MinRttUs']);
        $this->assertNotNull($m['jitter']['JitterRtt']);
        $this->assertSame(0, $m['spread']['ProbeLoss']);
    }
}
