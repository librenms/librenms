<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Util;

use App\Facades\LibrenmsConfig;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\OsDiscoveryDefinition;

final class OsDiscoveryDefinitionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/librenms-os-discovery-' . uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob("$this->directory/*.yaml"));
        rmdir($this->directory);

        parent::tearDown();
    }

    public function testImportedDefinitionIsMergedWithImporterTakingPrecedence(): void
    {
        LibrenmsConfig::set('os.template-parent', ['os' => 'template-parent']);
        LibrenmsConfig::set('os.template-child', ['os' => 'template-child', 'import' => 'template-parent']);

        file_put_contents("$this->directory/template-parent.yaml", <<<'YAML'
            modules:
                os:
                    hardware: PARENT-MIB::hardware.0
                    version: PARENT-MIB::version.0
                    serial:
                        - PARENT-MIB::serial.0
                        - ENTITY-MIB::entPhysicalSerialNum.1
                processors:
                    data:
                        - { oid: PARENT-MIB::cpu, num_oid: '.1.3.6.1.4.1.1.1.{{ $index }}' }
                sensors:
                    temperature:
                        data:
                            - { oid: PARENT-MIB::temp, num_oid: '.1.3.6.1.4.1.1.2.{{ $index }}' }
                            - { oid: PARENT-MIB::temp2, num_oid: '.1.3.6.1.4.1.1.3.{{ $index }}' }
            YAML);
        file_put_contents("$this->directory/template-child.yaml", <<<'YAML'
            modules:
                os:
                    version: CHILD-MIB::version.0
                    serial:
                        - CHILD-MIB::serial.0
                        - ENTITY-MIB::entPhysicalSerialNum.1
                sensors:
                    temperature:
                        data:
                            - { oid: CHILD-MIB::temp, num_oid: '.1.3.6.1.4.1.2.2.{{ $index }}' }
                            - { oid: CHILD-MIB::tempOverride, num_oid: '.1.3.6.1.4.1.1.3.{{ $index }}' }
                    fanspeed:
                        data:
                            - { oid: CHILD-MIB::fan, num_oid: '.1.3.6.1.4.1.2.3.{{ $index }}' }
            YAML);

        $definition = OsDiscoveryDefinition::load('template-child', $this->directory);

        $this->assertSame([
            'hardware' => 'PARENT-MIB::hardware.0',
            'version' => 'CHILD-MIB::version.0',
            // importer entries first, then imported entries not already present
            'serial' => ['CHILD-MIB::serial.0', 'ENTITY-MIB::entPhysicalSerialNum.1', 'PARENT-MIB::serial.0'],
        ], $definition['modules']['os']);
        $this->assertSame('PARENT-MIB::cpu', $definition['modules']['processors']['data'][0]['oid']);
        // an importer entry with the same num_oid replaces the imported entry
        $this->assertSame(
            ['CHILD-MIB::temp', 'CHILD-MIB::tempOverride', 'PARENT-MIB::temp'],
            array_column($definition['modules']['sensors']['temperature']['data'], 'oid')
        );
        $this->assertSame(['CHILD-MIB::fan'], array_column($definition['modules']['sensors']['fanspeed']['data'], 'oid'));
    }

    public function testEntriesSharingNumOidAreMatchedByIndexAndStateName(): void
    {
        LibrenmsConfig::set('os.template-parent', ['os' => 'template-parent']);
        LibrenmsConfig::set('os.template-child', ['os' => 'template-child', 'import' => 'template-parent']);

        file_put_contents("$this->directory/template-parent.yaml", <<<'YAML'
            modules:
                sensors:
                    state:
                        data:
                            - { oid: PARENT-MIB::psu, num_oid: '.1.3.6.1.4.1.1.4.{{ $index }}', index: 'psu.{{ $index }}', state_name: psuStatus, descr: Parent PSU }
                            - { oid: PARENT-MIB::psu, num_oid: '.1.3.6.1.4.1.1.4.{{ $index }}', index: 'psu-alarm.{{ $index }}', state_name: psuAlarm, descr: Parent PSU alarm }
                            - { oid: PARENT-MIB::psu, num_oid: '.1.3.6.1.4.1.1.4.{{ $index }}', index: 'psu.{{ $index }}', state_name: psuHealth, descr: Parent PSU health }
            YAML);
        file_put_contents("$this->directory/template-child.yaml", <<<'YAML'
            modules:
                sensors:
                    state:
                        data:
                            - { oid: PARENT-MIB::psu, num_oid: '.1.3.6.1.4.1.1.4.{{ $index }}', index: 'psu.{{ $index }}', state_name: psuStatus, descr: Child PSU }
            YAML);

        $definition = OsDiscoveryDefinition::load('template-child', $this->directory);

        // same num_oid, index and state_name replaces; a different index or state_name is another sensor
        $this->assertSame(
            ['Child PSU', 'Parent PSU alarm', 'Parent PSU health'],
            array_column($definition['modules']['sensors']['state']['data'], 'descr')
        );
    }

    public function testImportsAreFollowedThroughChainAndStopAtLoop(): void
    {
        LibrenmsConfig::set('os.template-a', ['os' => 'template-a', 'import' => 'template-b']);
        LibrenmsConfig::set('os.template-b', ['os' => 'template-b', 'import' => 'template-c']);
        LibrenmsConfig::set('os.template-c', ['os' => 'template-c', 'import' => 'template-a']);

        file_put_contents("$this->directory/template-a.yaml", "modules:\n    os:\n        version: A-MIB::version.0\n");
        file_put_contents("$this->directory/template-c.yaml", "modules:\n    os:\n        version: C-MIB::version.0\n        serial: C-MIB::serial.0\n");

        $this->assertSame(['template-a', 'template-b', 'template-c'], OsDiscoveryDefinition::importChain('template-a'));
        $this->assertSame([
            'version' => 'A-MIB::version.0',
            'serial' => 'C-MIB::serial.0',
        ], OsDiscoveryDefinition::load('template-a', $this->directory)['modules']['os']);
    }

    public function testImportOfUnknownOsIsIgnored(): void
    {
        LibrenmsConfig::set('os.template-orphan', ['os' => 'template-orphan', 'import' => 'template-missing']);

        $this->assertSame(['template-orphan'], OsDiscoveryDefinition::importChain('template-orphan'));
    }
}
