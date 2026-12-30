<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Util;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\OsDiscoveryDefinition;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

final class OsDiscoveryDefinitionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/librenms-os-discovery-' . uniqid('', true);
        mkdir("$this->directory/shared/vendor", 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->directory);
        }

        parent::tearDown();
    }

    public function testIncludedFragmentsMergeInOrderWithOsPrecedence(): void
    {
        file_put_contents("$this->directory/shared/base.yaml", <<<'YAML'
            modules:
                os:
                    hardware: BASE-MIB::hardware.0
                    version: BASE-MIB::version.0
                    serial:
                        - BASE-MIB::serial.0
                        - ENTITY-MIB::entPhysicalSerialNum.1
                processors:
                    additional_oids:
                        oids: BASE-MIB::cpuDesc
                    data:
                        - { oid: BASE-MIB::cpu, num_oid: '.1.3.6.1.4.1.1.1.{{ $index }}' }
                sensors:
                    additional_oids:
                        data:
                            - { oid: BASE-MIB::entityTable }
                    temperature:
                        data:
                            - { oid: BASE-MIB::temp, num_oid: '.1.3.6.1.4.1.1.2.{{ $index }}', descr: Base Temp }
            YAML);

        file_put_contents("$this->directory/shared/vendor/extra.yaml", <<<'YAML'
            modules:
                os:
                    version: EXTRA-MIB::version.0
                    features: EXTRA-MIB::features.0
                sensors:
                    temperature:
                        data:
                            - { oid: EXTRA-MIB::temp, num_oid: '.1.3.6.1.4.1.2.2.{{ $index }}', descr: Extra Temp }
            YAML);

        file_put_contents("$this->directory/example-os.yaml", <<<'YAML'
            include:
                - base
                - vendor/extra
            modules:
                os:
                    version: OS-MIB::version.0
                    serial: OS-MIB::serial.0
                processors:
                    additional_oids:
                        oids:
                            - BASE-MIB::cpuDesc
                            - OS-MIB::cpuName
                    data:
                        - { oid: BASE-MIB::cpu, num_oid: '.1.3.6.1.4.1.1.1.{{ $index }}' }
                        - { oid: OS-MIB::cpu, num_oid: '.1.3.6.1.4.1.3.1.{{ $index }}' }
                sensors:
                    additional_oids:
                        data:
                            - { oid: BASE-MIB::entityTable }
                            - { oid: OS-MIB::extraTable }
                    temperature:
                        data:
                            - { oid: OS-MIB::temp, num_oid: '.1.3.6.1.4.1.3.2.{{ $index }}', descr: OS Temp }
                    fanspeed:
                        data:
                            - { oid: OS-MIB::fan, num_oid: '.1.3.6.1.4.1.3.3.{{ $index }}', descr: OS Fan }
            YAML);

        $definition = OsDiscoveryDefinition::load('example-os', $this->directory);

        $this->assertArrayNotHasKey('include', $definition);
        $this->assertSame([
            'hardware' => 'BASE-MIB::hardware.0',
            'version' => 'OS-MIB::version.0',
            'serial' => 'OS-MIB::serial.0',
            'features' => 'EXTRA-MIB::features.0',
        ], $definition['modules']['os']);

        $this->assertSame(
            ['BASE-MIB::cpuDesc', 'OS-MIB::cpuName'],
            $definition['modules']['processors']['additional_oids']['oids']
        );
        $this->assertSame(
            ['BASE-MIB::cpu', 'OS-MIB::cpu'],
            array_column($definition['modules']['processors']['data'], 'oid')
        );
        $this->assertSame(
            ['BASE-MIB::entityTable', 'OS-MIB::extraTable'],
            array_column($definition['modules']['sensors']['additional_oids']['data'], 'oid')
        );
        $this->assertSame(
            ['BASE-MIB::temp', 'EXTRA-MIB::temp', 'OS-MIB::temp'],
            array_column($definition['modules']['sensors']['temperature']['data'], 'oid')
        );
        $this->assertSame(
            ['OS-MIB::fan'],
            array_column($definition['modules']['sensors']['fanspeed']['data'], 'oid')
        );
    }

    public function testIncludeOnlyOsDefinitionLoadsSharedModules(): void
    {
        file_put_contents("$this->directory/shared/power-ethernet-mib.yaml", <<<'YAML'
            modules:
                sensors:
                    power:
                        data:
                            - { oid: POWER-ETHERNET-MIB::pethMainPseConsumptionPower, num_oid: '.1.3.6.1.2.1.105.1.3.1.1.4.{{ $index }}', descr: 'PoE Power' }
            YAML);

        file_put_contents("$this->directory/include-only.yaml", <<<'YAML'
            include:
                - power-ethernet-mib
            YAML);

        $definition = OsDiscoveryDefinition::load('include-only', $this->directory);

        $this->assertArrayNotHasKey('include', $definition);
        $this->assertSame(
            ['POWER-ETHERNET-MIB::pethMainPseConsumptionPower'],
            array_column($definition['modules']['sensors']['power']['data'], 'oid')
        );
    }

    public function testSensorOptionsDoNotLeakAcrossFiles(): void
    {
        file_put_contents("$this->directory/shared/shared-temps.yaml", <<<'YAML'
            modules:
                sensors:
                    temperature:
                        options:
                            divisor: 10
                            skip_values: 0
                        data:
                            - { oid: FRAG-MIB::tempA, num_oid: '.1.3.6.1.4.1.1.1.{{ $index }}', descr: 'Frag Temp A' }
                            - { oid: FRAG-MIB::tempB, num_oid: '.1.3.6.1.4.1.1.2.{{ $index }}', descr: 'Frag Temp B', divisor: 1, skip_values: [99] }
                    state:
                        options:
                            divisor: 10
                            skip_value_lt: 0
                        data:
                            -
                                oid: FRAG-MIB::psuState
                                num_oid: '.1.3.6.1.4.1.1.3.{{ $index }}'
                                descr: 'Frag PSU'
                                states:
                                    - { value: 1, generic: 0, descr: OK }
            YAML);

        file_put_contents("$this->directory/local-options.yaml", <<<'YAML'
            include:
                - shared-temps
            modules:
                sensors:
                    temperature:
                        options:
                            divisor: 100
                            skip_value_lt: -50
                        data:
                            - { oid: LOCAL-MIB::temp, num_oid: '.1.3.6.1.4.1.2.1.{{ $index }}', descr: 'Local Temp' }
            YAML);

        $definition = OsDiscoveryDefinition::load('local-options', $this->directory);
        $tempSection = $definition['modules']['sensors']['temperature'];
        $stateSection = $definition['modules']['sensors']['state'];

        $this->assertArrayNotHasKey('options', $tempSection);
        $this->assertArrayNotHasKey('options', $stateSection);

        $this->assertSame(10, $tempSection['data'][0]['divisor']);
        $this->assertSame(0, $tempSection['data'][0]['skip_values']);
        $this->assertArrayNotHasKey('skip_value_lt', $tempSection['data'][0]);

        $this->assertSame(1, $tempSection['data'][1]['divisor']);
        $this->assertSame([99], $tempSection['data'][1]['skip_values']);

        $this->assertSame(100, $tempSection['data'][2]['divisor']);
        $this->assertSame(-50, $tempSection['data'][2]['skip_value_lt']);
        $this->assertArrayNotHasKey('skip_values', $tempSection['data'][2]);

        $this->assertArrayNotHasKey('divisor', $stateSection['data'][0]);
        $this->assertSame(0, $stateSection['data'][0]['skip_value_lt']);
    }

    public function testOnlySharedFragmentsCanBeIncluded(): void
    {
        file_put_contents("$this->directory/other-os.yaml", <<<'YAML'
            modules:
                os:
                    hardware: OTHER-MIB::hardware.0
            YAML);

        file_put_contents("$this->directory/consumer.yaml", <<<'YAML'
            include:
                - other-os
                - ../other-os
                - /etc/passwd
                - other-os.yaml
            modules:
                os:
                    version: CONSUMER-MIB::version.0
            YAML);

        $definition = OsDiscoveryDefinition::load('consumer', $this->directory);

        $this->assertSame(['version' => 'CONSUMER-MIB::version.0'], $definition['modules']['os']);
    }

    public function testNestedIncludesInSharedFragmentsAreIgnored(): void
    {
        file_put_contents("$this->directory/shared/inner.yaml", <<<'YAML'
            modules:
                os:
                    hardware: INNER-MIB::hardware.0
            YAML);

        file_put_contents("$this->directory/shared/outer.yaml", <<<'YAML'
            include:
                - inner
            modules:
                os:
                    version: OUTER-MIB::version.0
            YAML);

        file_put_contents("$this->directory/consumer.yaml", <<<'YAML'
            include:
                - outer
            YAML);

        $definition = OsDiscoveryDefinition::load('consumer', $this->directory);

        $this->assertSame(['version' => 'OUTER-MIB::version.0'], $definition['modules']['os']);
    }

    public function testOsIncludingMatchesParsedYamlIncludes(): void
    {
        file_put_contents("$this->directory/os-block.yaml", "include:\n    - power-ethernet-mib\n");
        file_put_contents("$this->directory/os-quoted.yaml", "'include':\n    - vendor/extra\n    - power-ethernet-mib\n");
        file_put_contents("$this->directory/os-inline.yaml", "include: [vendor/extra]\n");
        file_put_contents("$this->directory/os-comment.yaml", "# include: power-ethernet-mib\nmodules:\n    os:\n        version: FOO::bar.0\n");

        $this->assertSame(
            ['os-block', 'os-quoted'],
            OsDiscoveryDefinition::osIncluding(['power-ethernet-mib'], $this->directory)
        );
        $this->assertSame(
            ['os-inline', 'os-quoted'],
            OsDiscoveryDefinition::osIncluding(['vendor/extra'], $this->directory)
        );
        $this->assertSame(
            [],
            OsDiscoveryDefinition::osIncluding(['unused'], $this->directory)
        );
    }

    public function testDiscoverySchemaAcceptsValidIncludesAndMergedOutput(): void
    {
        file_put_contents("$this->directory/shared/common.yaml", <<<'YAML'
            modules:
                sensors:
                    temperature:
                        options:
                            divisor: 10
                        data:
                            -
                                oid: FRAG-MIB::tempTable
                                value: FRAG-MIB::tempValue
                                num_oid: '.1.3.6.1.4.1.1.1.{{ $index }}'
                                descr: 'Temp {{ $index }}'
            YAML);

        file_put_contents("$this->directory/os-with-include.yaml", <<<'YAML'
            include:
                - common
            YAML);

        $schema = (object) ['$ref' => 'file://' . resource_path('definitions/schema/discovery_schema.json')];
        $validator = new Validator;

        foreach ([
            Yaml::parseFile("$this->directory/os-with-include.yaml"),
            Yaml::parseFile("$this->directory/shared/common.yaml"),
            OsDiscoveryDefinition::load('os-with-include', $this->directory),
        ] as $data) {
            $validator->validate($data, $schema, Constraint::CHECK_MODE_TYPE_CAST | Constraint::CHECK_MODE_VALIDATE_SCHEMA);
            $this->assertTrue($validator->isValid(), json_encode($validator->getErrors()));
        }

        foreach ([
            ['include' => ['../ios']],
            ['include' => []],
            ['include' => ['common', 'common']],
        ] as $invalid) {
            $validator->validate($invalid, $schema, Constraint::CHECK_MODE_TYPE_CAST | Constraint::CHECK_MODE_VALIDATE_SCHEMA);
            $this->assertFalse($validator->isValid());
        }
    }
}
