<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use LibreNMS\OS\Timos;
use LibreNMS\Tests\TestCase;

final class TimosTest extends TestCase
{
    public function testSas7210UsesQueueCounters(): void
    {
        // 7210 SAS-K
        $this->assertSame(8128325839988, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedUncoloredOctets' => '18446743528248704896',
            'sapBaseStatsIngressQchipDroppedHiPrioOctets' => '0',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '0',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '8128325839988',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '0',
        ], true));
    }

    public function testSas7210ActiveSap(): void
    {
        // 7210 SAS-Mxp, SAP 40003119.36339712.0 in timos_7210.snmprec
        $this->assertSame(81555553488674, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedUncoloredOctets' => '18446743532543672192',
            'sapBaseStatsIngressQchipDroppedHiPrioOctets' => '0',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '0',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '81555553488674',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '0',
        ], true));
    }

    public function testSas7210IdleSapIsZero(): void
    {
        // 7210 SAS-Mxp
        $this->assertSame(0, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '18446743528248704896',
            'sapBaseStatsIngressPchipOfferedUncoloredOctets' => '18446743532543672192',
            'sapBaseStatsIngressQchipDroppedHiPrioOctets' => '0',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '0',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '0',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '0',
        ], true));
    }

    public function testOtherModelsUseOfferedCounters(): void
    {
        // 7250 IXR-R4
        $this->assertSame(80109654739, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '80109654739',
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedUncoloredOctets' => '0',
            'sapBaseStatsIngressQchipDroppedHiPrioOctets' => '0',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '0',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '0',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '0',
        ], false));
    }

    public function testOfferedCountersOnOlderReleases(): void
    {
        // 7705 SAR on TiMOS 9.0
        $this->assertSame(1052042092, Timos::sapIngressOctets([
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '1052042092',
            'sapBaseStatsIngressQchipDroppedHiPrioOctets' => '0',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '0',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '0',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '1052042092',
        ], false));
    }
}
