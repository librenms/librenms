<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use LibreNMS\OS\Timos;
use LibreNMS\Tests\TestCase;

final class TimosTest extends TestCase
{
    public function testSapIngressUsesTheCountersTheModelSupports(): void
    {
        // values from the test data, the SAS-Mxp returns a bogus offered value
        $this->assertSame(21514787074835, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '18446743528248704896',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '21514787074835',
        ], '7210 SAS-Mxp 22F2C 4SFP+-1'));
        $this->assertSame(174068978096, Timos::sapIngressOctets([
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '120564498317',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '53504479779',
        ], '7210 SAS-X 24F 2XFP-1'));
        $this->assertSame(46452010208, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '46452010208',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '91753197',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '46360257011',
        ], '7705 SAR-8 v2'));
        // 7750 SR-7, offered low plus uncolored equals the queue counters of this SAP
        $this->assertSame(3658173843826, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '3658133068527',
            'sapBaseStatsIngressPchipOfferedUncoloredOctets' => '40775299',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '3658173843826',
        ], '7750 SR-7'));
    }
}
