<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use LibreNMS\OS\Timos;
use LibreNMS\Tests\TestCase;

final class TimosTest extends TestCase
{
    public function testSapIngressUsesTheCountersTheModelSupports(): void
    {
        // The offered value is what a 7210 SAS-Mxp returns for an idle SAP
        $counters = [
            'sapBaseStatsIngressPchipOfferedHiPrioOctets' => '0',
            'sapBaseStatsIngressPchipOfferedLoPrioOctets' => '18446743528248704896',
            'sapBaseStatsIngressQchipDroppedHiPrioOctets' => '20',
            'sapBaseStatsIngressQchipDroppedLoPrioOctets' => '3',
            'sapBaseStatsIngressQchipForwardedInProfOctets' => '81555553488000',
            'sapBaseStatsIngressQchipForwardedOutProfOctets' => '600',
        ];
        $this->assertSame(81555553488623, Timos::sapIngressOctets($counters, '7210 SAS-Mxp 22F2C 4SFP+-1'));

        $counters['sapBaseStatsIngressPchipOfferedHiPrioOctets'] = '80109654739';
        $counters['sapBaseStatsIngressPchipOfferedLoPrioOctets'] = '50';
        $this->assertSame(80109654789, Timos::sapIngressOctets($counters, '7250 IXR-R4'));
    }
}
