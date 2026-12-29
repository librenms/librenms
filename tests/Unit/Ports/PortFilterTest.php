<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Ports;

use App\Facades\LibrenmsConfig;
use App\Models\Port;
use LibreNMS\Ports\PortFilter;
use LibreNMS\Tests\TestCase;

final class PortFilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::reloadDefaults();
    }

    public function testFiltersSubstringsRegexesCaseSensitivityAndIncludePrecedence(): void
    {
        LibrenmsConfig::set('ports.exclude.ifDescr', ['global-bad', '/^ng[0-9]+$/']);
        LibrenmsConfig::set('ports.exclude.ifName', ['/^drop/']);
        LibrenmsConfig::set('ports.exclude.ifAlias', ['internal']);
        LibrenmsConfig::set('ports.exclude.ifType', ['tunnel']);
        LibrenmsConfig::set('ports.exclude.ifOperStatus', ['notPresent']);
        LibrenmsConfig::set('ports.include.ifDescr', ['keep-global']);
        LibrenmsConfig::set('ports.include.ifAlias', ['vip']);

        LibrenmsConfig::set('os.generic.ports', [
            'include' => ['ifDescr' => ['os-keep']],
            'exclude' => ['ifDescr' => ['os-bad']],
        ]);

        $device = ['os' => 'generic'];

        // Substring and regex exclude on ifDescr (case-insensitive)
        $this->assertFalse(is_port_valid(['ifDescr' => 'GLOBAL-BAD-1'], $device));
        $this->assertFalse(is_port_valid(['ifDescr' => 'NG12'], $device));
        $this->assertFalse(is_port_valid(['ifDescr' => 'OS-BAD-1'], $device));

        // OS include on ifDescr replaces global include on ifDescr, while global include on ifAlias still applies
        $this->assertFalse(is_port_valid(['ifDescr' => 'global-bad keep-global'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => 'global-bad os-keep'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => 'global-bad', 'ifAlias' => 'VIP link'], $device));

        // ifName and ifAlias exclude (case-insensitive)
        $this->assertFalse(is_port_valid(['ifDescr' => 'eth0', 'ifName' => 'DROP0'], $device));
        $this->assertFalse(is_port_valid(['ifDescr' => 'eth0', 'ifAlias' => 'INTERNAL link'], $device));

        // ifType and ifOperStatus are case-sensitive
        $this->assertFalse(is_port_valid(['ifDescr' => 'eth0', 'ifType' => 'tunnel'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => 'eth0', 'ifType' => 'mplsTunnel'], $device));
        $this->assertFalse(is_port_valid(['ifDescr' => 'eth0', 'ifOperStatus' => 'notPresent'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => 'eth0', 'ifOperStatus' => 'NOTPRESENT'], $device));

        // Port model instance behaves identically to port attribute array
        $filter = new PortFilter('generic');
        $this->assertFalse($filter->accepts(new Port(['ifDescr' => 'OS-BAD-1'])));
        $this->assertTrue($filter->accepts(new Port(['ifDescr' => 'global-bad os-keep'])));
    }

    public function testEmptyIfDescrAndAllEmptyPorts(): void
    {
        $device = ['os' => 'generic'];

        // Default excludes empty ifDescr even when ifName is present
        $this->assertFalse(is_port_valid(['ifDescr' => '', 'ifName' => 'eth0'], $device));

        // Allowing empty ifDescr keeps ports with ifName or ifAlias
        LibrenmsConfig::set('ports.exclude.empty_ifDescr', false);
        $this->assertTrue(is_port_valid(['ifDescr' => '', 'ifName' => 'eth0'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => '', 'ifAlias' => 'uplink'], $device));

        // Ports with empty ifDescr, ifName and ifAlias are always skipped
        LibrenmsConfig::set('ports.include.ifType', ['ethernetCsmacd']);
        $this->assertFalse(is_port_valid(['ifDescr' => '', 'ifName' => '', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd'], $device));
        $this->assertFalse(new PortFilter('generic')->accepts(new Port(['ifDescr' => '', 'ifName' => '', 'ifAlias' => '', 'ifType' => 'ethernetCsmacd'])));

        // OS empty_ifDescr overrides global setting
        LibrenmsConfig::set('os.generic.ports.exclude.empty_ifDescr', true);
        $this->assertFalse(is_port_valid(['ifDescr' => '', 'ifName' => 'eth0'], $device));
    }

    public function testEscapedRegexLookalikeMatchesOnlyLiteralSubstring(): void
    {
        LibrenmsConfig::set('ports.exclude.ifDescr', ['/\/loop\//']);

        $device = ['os' => 'generic'];
        $this->assertFalse(is_port_valid(['ifDescr' => 'eth0/LOOP/1'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => 'eth0loop1'], $device));
    }

    public function testInvalidRegexFallsBackToLiteralSubstringWithoutCrashing(): void
    {
        LibrenmsConfig::set('ports.exclude.ifDescr', ['/eth0/0/', '/^broken[0-9/']);

        $device = ['os' => 'generic'];
        $this->assertFalse(is_port_valid(['ifDescr' => 'slot/eth0/0/1'], $device));
        $this->assertTrue(is_port_valid(['ifDescr' => 'eth0'], $device));
        $this->assertFalse(is_port_valid(['ifDescr' => '/^broken[0-9/'], $device));
    }

    public function testOsIncludeForEmptyArrayCancelsGlobalInclude(): void
    {
        LibrenmsConfig::set('ports.exclude.ifDescr', ['virtual-']);
        LibrenmsConfig::set('ports.include.ifDescr', ['virtual-keep']);
        LibrenmsConfig::set('os.generic.ports.include.ifDescr', []);

        $this->assertTrue(is_port_valid(['ifDescr' => 'virtual-keep'], ['os' => 'linux']));
        $this->assertFalse(is_port_valid(['ifDescr' => 'virtual-keep'], ['os' => 'generic']));
    }
}
