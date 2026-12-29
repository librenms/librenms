<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Models;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Port;
use LibreNMS\Tests\TestCase;

final class PortLabelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::reloadDefaults();
    }

    public function testLabelSourceSelectsSingleOrCombinedColumnsWithIfDescrFallback(): void
    {
        $port = $this->makePort('generic', [
            'ifDescr' => 'GigabitEthernet0/1',
            'ifName' => 'Gi0/1',
            'ifAlias' => 'Uplink',
            'ifIndex' => 7,
        ]);

        // Default uses ifDescr
        $this->assertSame('GigabitEthernet0/1', $port->getLabel());

        // Single column string
        LibrenmsConfig::set('os.generic.ports.label.source', 'ifName');
        $this->assertSame('Gi0/1', $port->getLabel());

        LibrenmsConfig::set('os.generic.ports.label.source', 'ifAlias');
        $this->assertSame('Uplink', $port->getLabel());

        // Multi-column array joins non-empty parts with spaces
        LibrenmsConfig::set('os.generic.ports.label.source', ['ifDescr', 'ifIndex']);
        $this->assertSame('GigabitEthernet0/1 7', $port->getLabel());

        // Falls back to ifDescr when selected source is empty
        $emptyAliasPort = $this->makePort('generic', [
            'ifDescr' => 'eth0',
            'ifName' => '0',
            'ifAlias' => '',
            'ifIndex' => 0,
        ]);
        LibrenmsConfig::set('os.generic.ports.label.source', 'ifAlias');
        $this->assertSame('eth0', $emptyAliasPort->getLabel());

        // Literal '0' is preserved rather than treated as empty
        LibrenmsConfig::set('os.generic.ports.label.source', 'ifName');
        $this->assertSame('0', $emptyAliasPort->getLabel());
    }

    public function testLabelAppliesRewriteAndRewriteRegexp(): void
    {
        LibrenmsConfig::set('ports.label.rewrite', ['mgmt-if' => 'Management']);
        LibrenmsConfig::set('ports.label.rewrite_regexp', ['/^cpu interface/' => 'Mgmt']);

        $this->assertSame('Management', $this->makePort('generic', ['ifDescr' => 'eth-MGMT-IF-0'])->getLabel());
        $this->assertSame('Mgmt 0', $this->makePort('generic', ['ifDescr' => 'CPU Interface 0'])->getLabel());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePort(string $os, array $attributes): Port
    {
        $port = new Port($attributes);
        $port->setRelation('device', new Device(['os' => $os]));

        return $port;
    }
}
