<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Discovery;

use App\Models\Sensor;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\Snmp\RawSnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Discovery\SensorYamlDiscoveryDefinition;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Discovery\Yaml\YamlSnmpFetcher;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\TestCase;
use LibreNMS\Tests\Traits\FakesSnmpBackend;
use Symfony\Component\Yaml\Yaml;

final class SensorYamlDiscoveryTest extends TestCase
{
    use FakesSnmpBackend;

    public function testSensorTypeReplacesTheOsName(): void
    {
        $sensors = $this->discover(SensorType::Current, [
            ['table' => 'TEST-MIB::current', 'value' => 'TEST-MIB::current', 'num_oid' => '.1.2.{{ $index }}', 'descr' => 'Legacy', 'sensor_type' => 'legacy'],
            ['table' => 'TEST-MIB::current', 'value' => 'TEST-MIB::current', 'num_oid' => '.1.3.{{ $index }}', 'index' => 'b{{ $index }}', 'descr' => 'Yaml'],
        ], new YamlSnmpData(['TEST-MIB::current' => [1 => ['TEST-MIB::current' => 5]]]));

        $this->assertSame(['Legacy' => 'legacy', 'Yaml' => 'test-os'], $sensors->pluck('sensor_type', 'sensor_descr')->all());
    }

    public function testSkipLimitValuesSkipsRawLimitsBeforeScaling(): void
    {
        $walked = new YamlSnmpData([
            'TEST-MIB::tempTable' => [
                1 => [
                    'TEST-MIB::tempValue' => 35000,
                    'TEST-MIB::tempLow' => -100001,
                    'TEST-MIB::tempLowWarn' => -100002,
                    'TEST-MIB::tempWarn' => 65000,
                    'TEST-MIB::tempHigh' => 80000,
                ],
            ],
        ]);

        $sensors = new SensorYamlDiscoveryDefinition(SensorType::Temperature, ['skip_limit_values' => -100002])->discover([
            'data' => [[
                'table' => 'TEST-MIB::tempTable',
                'value' => 'TEST-MIB::tempValue',
                'num_oid' => '.1.2.{{ $index }}',
                'descr' => 'Temp',
                'divisor' => 1000,
                'low_limit' => 'TEST-MIB::tempLow',
                'low_warn_limit' => 'TEST-MIB::tempLowWarn',
                'warn_limit' => 'TEST-MIB::tempWarn',
                'high_limit' => 'TEST-MIB::tempHigh',
                'skip_limit_values' => [-100001],
            ]],
        ], [
            'poller_type' => 'snmp',
            'sensor_class' => SensorType::Temperature->value,
            'sensor_type' => 'test-os',
        ], $walked);

        $sensor = $sensors->sole();
        $this->assertSame(35, $sensor->sensor_current);
        $this->assertNull($sensor->sensor_limit_low);
        $this->assertNull($sensor->sensor_limit_low_warn);
        $this->assertSame(65, $sensor->sensor_limit_warn);
        $this->assertSame(80, $sensor->sensor_limit);
    }

    public function testApcUpsPhaseSensorsOfAThreePhaseUps(): void
    {
        $walked = [
            'PowerNet-MIB::upsPhaseNumInputPhases' => [1 => ['PowerNet-MIB::upsPhaseNumInputPhases' => 3]],
            'PowerNet-MIB::upsPhaseOutputPercentLoad' => ['1.1.1' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => 40], '1.1.2' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => 41], '1.1.3' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => -1]],
            'PowerNet-MIB::upsPhaseOutputCurrent' => ['1.1.1' => ['PowerNet-MIB::upsPhaseOutputCurrent' => 125], '1.1.3' => ['PowerNet-MIB::upsPhaseOutputCurrent' => 127]],
            'PowerNet-MIB::upsPhaseInputVoltage' => ['1.1.1' => ['PowerNet-MIB::upsPhaseInputVoltage' => 230], '1.1.2' => ['PowerNet-MIB::upsPhaseInputVoltage' => 229], '2.1.2' => ['PowerNet-MIB::upsPhaseInputVoltage' => 231], '3.1.1' => ['PowerNet-MIB::upsPhaseInputVoltage' => 232]],
            'PowerNet-MIB::upsHighPrecOutputCurrent.0' => '50',
        ];

        $this->assertSame([
            'load 1.1.1 Phase 1' => 40,
            'load 1.1.2 Phase 2' => 41,
            'voltage 3.1.3.1.1.1 Phase 1 Input' => 230,
            'voltage 3.1.3.1.1.2 Phase 2 Input' => 229,
            'voltage 3.1.3.2.1.2 Phase 2 Bypass Input' => 231,
            'current 1.1.1 Phase 1 Output' => 12.5,
            'current 1.1.3 Phase 3 Output' => 12.7,
        ], $this->discoverApc($walked, [SensorType::Load, SensorType::Voltage, SensorType::Current]));
    }

    public function testApcUpsPhaseSensorsOfASinglePhaseUps(): void
    {
        $walked = [
            'PowerNet-MIB::upsPhaseOutputPercentLoad' => ['1.1' => ['PowerNet-MIB::upsPhaseOutputPercentLoad' => 40]],
            'PowerNet-MIB::upsHighPrecOutputCurrent.0' => '50',
        ];

        $this->assertSame(['current 0 Phase 0 Output' => 5], $this->discoverApc($walked, [SensorType::Load, SensorType::Voltage, SensorType::Current]));
    }

    public function testApcInRowChillerTemperatures(): void
    {
        $walked = [
            'PowerNet-MIB::airIRRCGroupSetpointsCoolMetric.0' => '240',
            'PowerNet-MIB::airIRRCUnitStatusRackInletTempMetric.0' => '221',
            'PowerNet-MIB::airIRRCUnitStatusLeavingFluidTemperatureMetric.0' => '135',
        ];

        $this->assertSame([
            'temperature Ra 0 Rack Inlet' => 22.1,
            'temperature Le 0 Leaving Fluid' => 13.5,
        ], $this->discoverApc($walked, [SensorType::Temperature]));
    }

    public function testApcInRowChillerTemperaturesNeedTheCoolSetpoint(): void
    {
        $walked = [
            'PowerNet-MIB::airIRRCUnitStatusRackInletTempMetric.0' => '221',
        ];

        $this->assertSame([], $this->discoverApc($walked, [SensorType::Temperature]));
    }

    public function testTextualScalarSensorsAreFetchedInASingleBatchedGet(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(function (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) use (&$getCalls): SnmpResponse {
            $getCalls[] = ['oids' => $oids, 'oidFormat' => $options->oidFormat, 'displayHints' => $options->applyDisplayHints];

            return new SnmpResponse([
                'ACME-MIB::chassisTemp.0' => '425',
                'ACME-MIB::ambientTemp.1' => '0',
                'ACME-MIB::missingTemp.0' => 'No Such Instance currently exists at this OID',
                'ACME-MIB::psuStatus.0' => '1',
                'ACME-MIB::subScalar.5.0' => '120',
            ]);
        });
        $backend->shouldNotReceive('walk');

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'value' => 'ACME-MIB::chassisTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.3.2.0',
                        'descr' => 'Chassis Temperature',
                        'divisor' => 10,
                    ],
                    [
                        'value' => 'ACME-MIB::ambientTemp.1',
                        'num_oid' => '.1.3.6.1.4.1.99999.3.3.1',
                        'descr' => 'Ambient Temperature',
                    ],
                    [
                        'value' => 'ACME-MIB::missingTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.3.4.0',
                        'descr' => 'Missing Temperature',
                    ],
                    [
                        'value' => 'ACME-MIB::subScalar.5.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.3.5.5.0',
                        'descr' => 'Sub Scalar',
                        'index' => 'sub.{{ $index }}',
                    ],
                ],
            ],
            'state' => [
                'data' => [
                    [
                        'value' => 'ACME-MIB::psuStatus.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.4.1.0',
                        'descr' => 'PSU Status',
                        'state_name' => 'acmePsuStatus',
                        'states' => [
                            ['value' => 1, 'descr' => 'ok', 'generic' => 0],
                            ['value' => 2, 'descr' => 'fault', 'generic' => 2],
                        ],
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        $this->assertCount(1, $getCalls);
        $this->assertEqualsCanonicalizing([
            'ACME-MIB::chassisTemp.0',
            'ACME-MIB::ambientTemp.1',
            'ACME-MIB::missingTemp.0',
            'ACME-MIB::subScalar.5.0',
            'ACME-MIB::psuStatus.0',
        ], $getCalls[0]['oids']);
        $this->assertSame(SnmpOidOutput::Module, $getCalls[0]['oidFormat']);
        $this->assertFalse($getCalls[0]['displayHints']);

        $temps = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $this->assertCount(3, $temps);

        $this->assertSame([
            '0' => ['.1.3.6.1.4.1.99999.3.2.0', 'Chassis Temperature', 42.5],
            '1' => ['.1.3.6.1.4.1.99999.3.3.1', 'Ambient Temperature', 0],
            'sub.5.0' => ['.1.3.6.1.4.1.99999.3.5.5.0', 'Sub Scalar', 120],
        ], $temps->mapWithKeys(fn (Sensor $s): array => [$s->sensor_index => [$s->sensor_oid, $s->sensor_descr, $s->sensor_current]])->all());

        $states = $this->discover(SensorType::State, $sections['state']['data'], $fetched);
        $this->assertCount(1, $states);
        $this->assertSame('acmePsuStatus', $states->first()->sensor_type);
        $this->assertSame(0, $states->first()->sensor_index);
        $this->assertSame('.1.3.6.1.4.1.99999.4.1.0', $states->first()->sensor_oid);
        $this->assertSame(1, $states->first()->sensor_current);
    }

    public function testNumericScalarSensorsBatchWithNumericOutputAndInferNumOid(): void
    {
        $getCalls = [];
        $walkCalls = [];
        $backend = $this->fakeSnmpBackend(function (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) use (&$getCalls): SnmpResponse {
            $getCalls[] = ['oids' => $oids, 'oidFormat' => $options->oidFormat];

            if ($options->oidFormat === SnmpOidOutput::Numeric) {
                return new SnmpResponse([
                    '.1.3.6.1.4.1.89.53.15.1.9.1' => '35',
                    '.1.3.6.1.4.1.99999.3.2.0' => '240',
                    '.1.3.6.1.4.1.99999.4.1.0' => '2',
                ]);
            }

            return new SnmpResponse([
                'ACME-MIB::textTemp.0' => '25',
            ]);
        });
        $backend->shouldReceive('walk')->once()->andReturnUsing(function (string $target, string $oid) use (&$walkCalls): SnmpResponse {
            $walkCalls[] = $oid;

            return new SnmpResponse([
                'ACME-MIB::fanRpm.1' => '1200',
            ]);
        });

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'value' => '.1.3.6.1.4.1.89.53.15.1.9.1',
                        'descr' => 'Chassis Temperature',
                        'sensor_type' => 'alcatel-device',
                    ],
                    [
                        'value' => '.1.3.6.1.4.1.99999.3.2.0',
                        'descr' => 'Board Temperature',
                        'index' => 'board',
                        'divisor' => 10,
                    ],
                    [
                        'value' => 'ACME-MIB::textTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.3.9.0',
                        'descr' => 'Textual Scalar',
                        'index' => 'text',
                    ],
                ],
            ],
            'state' => [
                'data' => [
                    [
                        'value' => '.1.3.6.1.4.1.99999.4.1.0',
                        'descr' => 'Numeric State',
                        'states' => [
                            ['value' => 1, 'descr' => 'ok', 'generic' => 0],
                            ['value' => 2, 'descr' => 'warn', 'generic' => 1],
                        ],
                    ],
                ],
            ],
            'fanspeed' => [
                'data' => [
                    [
                        'table' => 'ACME-MIB::fanTable',
                        'value' => 'ACME-MIB::fanRpm',
                        'num_oid' => '.1.3.6.1.4.1.99999.5.1.1.2.{{ $index }}',
                        'descr' => 'Fan {{ $index }}',
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        $this->assertSame(['ACME-MIB::fanTable'], $walkCalls);
        $this->assertCount(2, $getCalls);
        $this->assertSame([
            '.1.3.6.1.4.1.89.53.15.1.9.1',
            '.1.3.6.1.4.1.99999.3.2.0',
            '.1.3.6.1.4.1.99999.4.1.0',
        ], $getCalls[0]['oids']);
        $this->assertSame(SnmpOidOutput::Numeric, $getCalls[0]['oidFormat']);
        $this->assertSame(['ACME-MIB::textTemp.0'], $getCalls[1]['oids']);
        $this->assertSame(SnmpOidOutput::Module, $getCalls[1]['oidFormat']);

        $temps = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $this->assertSame([
            '1' => ['.1.3.6.1.4.1.89.53.15.1.9.1', 'alcatel-device', 35],
            'board' => ['.1.3.6.1.4.1.99999.3.2.0', 'test-os', 24],
            'text' => ['.1.3.6.1.4.1.99999.3.9.0', 'test-os', 25],
        ], $temps->mapWithKeys(fn (Sensor $s): array => [$s->sensor_index => [$s->sensor_oid, $s->sensor_type, $s->sensor_current]])->all());

        $states = $this->discover(SensorType::State, $sections['state']['data'], $fetched);
        $this->assertCount(1, $states);
        $this->assertSame('.1.3.6.1.4.1.99999.4.1.0', $states->first()->sensor_oid);
        $this->assertSame('.1.3.6.1.4.1.99999.4.1.0', $states->first()->sensor_type);
        $this->assertSame(2, $states->first()->sensor_current);

        $fans = $this->discover(SensorType::Fanspeed, $sections['fanspeed']['data'], $fetched);
        $this->assertCount(1, $fans);
        $this->assertSame(1200, $fans->first()->sensor_current);
    }

    public function testScalarReferencesAreBatchedAndSkippedWhenPrimaryScalarIsAbsent(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(function (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) use (&$getCalls): SnmpResponse {
            $getCalls[] = $oids;

            $map = [
                '.1.3.6.1.4.1.99999.1.1.0' => '300',
                '.1.3.6.1.4.1.99999.1.2.0' => 'Intake',
                '.1.3.6.1.4.1.99999.1.3.0' => '600',
                '.1.3.6.1.4.1.99999.1.4.0' => '1',
                '.1.3.6.1.4.1.99999.2.1.0' => '200',
                '.1.3.6.1.4.1.99999.2.4.0' => '0',
                'ACME-MIB::zeroTemp.0' => '0',
                'ACME-MIB::zeroName.0' => 'Freezer',
                'ACME-MIB::zeroLimit.0' => '100',
                'ACME-MIB::zeroEnabled.0' => '1',
            ];

            $response = [];
            foreach ($oids as $oid) {
                $response[$oid] = $map[$oid] ?? 'No Such Instance currently exists at this OID';
            }

            return new SnmpResponse($response);
        });
        $backend->shouldNotReceive('walk');

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'value' => '.1.3.6.1.4.1.99999.1.1.0',
                        'index' => 'intake',
                        'descr' => '{{ .1.3.6.1.4.1.99999.1.2.0 }} Temp',
                        'divisor' => 10,
                        'high_limit' => '.1.3.6.1.4.1.99999.1.3.0',
                        'skip_values' => [
                            ['oid' => '.1.3.6.1.4.1.99999.1.4.0', 'op' => '!=', 'value' => 1],
                        ],
                    ],
                    [
                        'value' => '.1.3.6.1.4.1.99999.2.1.0',
                        'index' => 'disabled',
                        'descr' => 'Disabled Sensor',
                        'skip_values' => [
                            ['oid' => '.1.3.6.1.4.1.99999.2.4.0', 'op' => '!=', 'value' => 1],
                        ],
                    ],
                    [
                        'value' => '.1.3.6.1.4.1.99999.9.1.0',
                        'index' => 'absent',
                        'descr' => '{{ .1.3.6.1.4.1.99999.9.2.0 }}',
                        'high_limit' => '.1.3.6.1.4.1.99999.9.3.0',
                    ],
                    [
                        'value' => 'ACME-MIB::zeroTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.3.1.0',
                        'index' => 'freezer',
                        'descr' => 'ACME-MIB::zeroName.0',
                        'divisor' => 10,
                        'high_limit' => 'ACME-MIB::zeroLimit.0',
                        'skip_values' => [
                            ['oid' => 'ACME-MIB::zeroEnabled.0', 'op' => '!=', 'value' => 1],
                        ],
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        // Pass 1: primary numeric batch + primary textual batch
        // Pass 2: referenced numeric batch (excluding absent sensor's refs) + referenced textual batch (including zero-valued sensor's refs)
        $this->assertSame([
            ['.1.3.6.1.4.1.99999.1.1.0', '.1.3.6.1.4.1.99999.2.1.0', '.1.3.6.1.4.1.99999.9.1.0'],
            ['ACME-MIB::zeroTemp.0'],
            ['.1.3.6.1.4.1.99999.1.2.0', '.1.3.6.1.4.1.99999.1.3.0', '.1.3.6.1.4.1.99999.1.4.0', '.1.3.6.1.4.1.99999.2.4.0'],
            ['ACME-MIB::zeroEnabled.0', 'ACME-MIB::zeroLimit.0', 'ACME-MIB::zeroName.0'],
        ], $getCalls);

        $sensors = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $this->assertSame([
            'intake' => ['Intake Temp', 30, 60],
            'freezer' => ['Freezer', 0, 10],
        ], $sensors->mapWithKeys(fn (Sensor $s): array => [$s->sensor_index => [$s->sensor_descr, $s->sensor_current, $s->sensor_limit]])->all());
    }

    public function testScalarGetGroupsBySnmpFlagsAndIgnoresTheirOidFormat(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(function (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) use (&$getCalls): SnmpResponse {
            $getCalls[] = ['oids' => $oids, 'oidFormat' => $options->oidFormat];

            return new SnmpResponse(array_intersect_key([
                'ACME-MIB::defaultTemp.0' => '40',
                'ACME-MIB::customTemp.0' => '55',
            ], array_flip($oids)));
        });
        $backend->shouldNotReceive('walk');

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'value' => 'ACME-MIB::defaultTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.1.0',
                        'index' => 'default',
                        'descr' => 'Default',
                    ],
                    [
                        'value' => 'ACME-MIB::customTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.2.0',
                        'index' => 'custom',
                        'descr' => 'Custom',
                        'snmp_flags' => '-OteQUsab',
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        $this->assertCount(2, $getCalls);
        $this->assertSame(SnmpOidOutput::Module, $getCalls[0]['oidFormat']);
        $this->assertSame(SnmpOidOutput::Module, $getCalls[1]['oidFormat']);

        $sensors = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $this->assertSame(['default' => 40, 'custom' => 55], $sensors->pluck('sensor_current', 'sensor_index')->all());
    }

    public function testScalarGetThrowsOnConnectionError(): void
    {
        $backend = $this->fakeSnmpBackend(fn (): SnmpResponse => new RawSnmpResponse('', 'Timeout: No Response from 192.0.2.1', 1));
        $backend->shouldNotReceive('walk');

        $this->expectException(SnmpConnectionException::class);

        new YamlSnmpFetcher()->fetch([
            'temperature' => [
                'data' => [
                    [
                        'value' => '.1.3.6.1.4.1.99999.1.0',
                        'descr' => 'Chassis Temp',
                    ],
                ],
            ],
        ]);
    }

    public function testTextualScalarsBatchPerMibAndRetryOnUnknownOid(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(function (string $target, array $oids) use (&$getCalls): SnmpResponse {
            $getCalls[] = $oids;

            if (in_array('MIB-A::broken.0', $oids, true)) {
                return new RawSnmpResponse('', 'MIB-A::broken.0: Unknown Object Identifier (Sub-id not found)', 2);
            }

            return new SnmpResponse(array_intersect_key([
                'MIB-A::good.0' => '42',
                'MIB-B::other.0' => '33',
            ], array_flip($oids)));
        });
        $backend->shouldNotReceive('walk');

        $sections = [
            'temperature' => [
                'data' => [
                    ['value' => 'MIB-A::good.0', 'num_oid' => '.1.3.6.1.4.1.99999.1.0', 'index' => 'a-good', 'descr' => 'Good'],
                    ['value' => 'MIB-A::broken.0', 'num_oid' => '.1.3.6.1.4.1.99999.2.0', 'index' => 'a-broken', 'descr' => 'Broken'],
                    ['value' => 'MIB-B::other.0', 'num_oid' => '.1.3.6.1.4.1.99999.3.0', 'index' => 'b-other', 'descr' => 'Other'],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        $this->assertSame([
            ['MIB-A::broken.0', 'MIB-A::good.0'],
            ['MIB-A::broken.0'],
            ['MIB-A::good.0'],
            ['MIB-B::other.0'],
        ], $getCalls);

        $sensors = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $this->assertSame(['a-good' => 42, 'b-other' => 33], $sensors->pluck('sensor_current', 'sensor_index')->all());
    }

    public function testFixedInstanceReferencesResolveFromWalkedTables(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(function (string $target, array $oids) use (&$getCalls): SnmpResponse {
            $getCalls[] = $oids;

            return new SnmpResponse(['ACME-MIB::temp.0' => '40']);
        });
        $backend->shouldReceive('walk')->once()->andReturn(new SnmpResponse([
            'ACME-MIB::limitValue.1' => '80',
            'ACME-MIB::limitLabel.1' => 'Board',
        ]));

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'table' => 'ACME-MIB::limitTable',
                        'value' => 'ACME-MIB::limitValue',
                        'num_oid' => '.1.3.6.1.4.1.99999.1.1.2.{{ $index }}',
                        'index' => 'table.{{ $index }}',
                        'descr' => 'Table Temp',
                    ],
                    [
                        'value' => 'ACME-MIB::temp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.2.0',
                        'index' => 'scalar',
                        'descr' => '{{ ACME-MIB::limitLabel.1 }} Temp',
                        'high_limit' => 'ACME-MIB::limitValue.1',
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        $this->assertSame([['ACME-MIB::temp.0']], $getCalls);

        $sensors = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $scalar = $sensors->firstWhere('sensor_index', 'scalar');
        $this->assertSame('Board Temp', $scalar->sensor_descr);
        $this->assertSame(80, $scalar->sensor_limit);
    }

    public function testScalarSensorReadsFromAlreadyWalkedOid(): void
    {
        $backend = $this->fakeSnmpBackend();
        $backend->shouldReceive('walk')->once()->andReturn(new SnmpResponse([
            'ACME-MIB::sharedTemp.0' => '42',
        ]));

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'table' => 'ACME-MIB::sharedTemp.0',
                        'value' => 'ACME-MIB::sharedTemp',
                        'num_oid' => '.1.3.6.1.4.1.99999.1.{{ $index }}',
                        'index' => 'walked',
                        'descr' => 'Walked Temp',
                    ],
                    [
                        'value' => 'ACME-MIB::sharedTemp.0',
                        'num_oid' => '.1.3.6.1.4.1.99999.1.0',
                        'index' => 'scalar',
                        'descr' => 'Scalar Temp',
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);
        $sensors = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);

        $this->assertSame(['walked' => 42, 'scalar' => 42], $sensors->pluck('sensor_current', 'sensor_index')->all());
    }

    public function testScalarGetAcceptsTrailingDotZeroResponse(): void
    {
        $backend = $this->fakeSnmpBackend(fn (): SnmpResponse => new SnmpResponse([
            '.1.3.6.1.4.1.89.53.15.1.9.1.0' => '35',
        ]));
        $backend->shouldNotReceive('walk');

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'value' => '.1.3.6.1.4.1.89.53.15.1.9.1',
                        'descr' => 'Chassis Temperature',
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);
        $sensors = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);

        $this->assertCount(1, $sensors);
        $this->assertSame(35, $sensors->first()->sensor_current);
    }

    public function testLiteralNumericOidIndexDoesNotTriggerNeedlessGet(): void
    {
        $backend = $this->fakeSnmpBackend();
        $backend->shouldReceive('walk')->once()->andReturn(new SnmpResponse([
            'ACME-MIB::load.0' => '50',
        ]));

        $sections = [
            'load' => [
                'data' => [
                    [
                        'table' => 'ACME-MIB::load',
                        'num_oid' => '.1.3.6.1.4.1.318.1.1.1.4.2.3.{{ $index }}',
                        'index' => '.1.3.6.1.4.1.318.1.1.1.4.2.3.0',
                        'descr' => 'UPS Load',
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);
        $sensors = $this->discover(SensorType::Load, $sections['load']['data'], $fetched);

        $this->assertSame(['.1.3.6.1.4.1.318.1.1.1.4.2.3.0' => 50], $sensors->pluck('sensor_current', 'sensor_index')->all());
    }

    public function testLegacyOidKeyContinuesToWorkForExternalYaml(): void
    {
        $walkCalls = [];
        $backend = $this->fakeSnmpBackend();
        $backend->shouldNotReceive('get');
        $backend->shouldReceive('walk')->twice()->andReturnUsing(function (string $target, string $oid) use (&$walkCalls): SnmpResponse {
            $walkCalls[] = $oid;

            return match ($oid) {
                'ACME-MIB::tempTable' => new SnmpResponse([
                    'ACME-MIB::tempName.1' => 'CPU',
                    'ACME-MIB::tempValue.1' => '45',
                ]),
                'ACME-MIB::psuStatus' => new SnmpResponse([
                    'ACME-MIB::psuStatus.1' => '1',
                ]),
                default => new SnmpResponse([]),
            };
        });

        $sections = [
            'temperature' => [
                'data' => [
                    [
                        'oid' => 'ACME-MIB::tempTable',
                        'value' => 'ACME-MIB::tempValue',
                        'num_oid' => '.1.3.6.1.4.1.99999.1.1.2.{{ $index }}',
                        'descr' => '{{ ACME-MIB::tempName }} Temp',
                    ],
                ],
            ],
            'state' => [
                'data' => [
                    [
                        'oid' => 'ACME-MIB::psuStatus',
                        'num_oid' => '.1.3.6.1.4.1.99999.2.1.{{ $index }}',
                        'descr' => 'PSU {{ $index }}',
                        'states' => [
                            ['value' => 1, 'descr' => 'ok', 'generic' => 0],
                        ],
                    ],
                ],
            ],
        ];

        $fetched = new YamlSnmpFetcher()->fetch($sections);

        $this->assertSame(['ACME-MIB::tempTable', 'ACME-MIB::psuStatus'], $walkCalls);

        $temps = $this->discover(SensorType::Temperature, $sections['temperature']['data'], $fetched);
        $this->assertCount(1, $temps);
        $this->assertSame('CPU Temp', $temps->first()->sensor_descr);
        $this->assertSame(45, $temps->first()->sensor_current);

        $states = $this->discover(SensorType::State, $sections['state']['data'], $fetched);
        $this->assertCount(1, $states);
        $this->assertSame('ACME-MIB::psuStatus', $states->first()->sensor_type);
        $this->assertSame(1, $states->first()->sensor_current);
    }

    /**
     * Discover the apc.yaml items that set a legacy sensor_type
     *
     * @param  array<string, array<int|string, array<string, mixed>>|string>  $walked
     * @param  list<SensorType>  $types
     * @return array<string, int|float>
     */
    private function discoverApc(array $walked, array $types): array
    {
        $yaml = Yaml::parseFile(resource_path('definitions/os_discovery/apc.yaml'))['modules']['sensors'];
        $result = [];

        foreach ($types as $type) {
            $items = array_values(array_filter($yaml[$type->value]['data'], fn (array $item): bool => isset($item['sensor_type'])));
            foreach ($this->discover($type, $items, YamlSnmpData::fromArray($walked)) as $sensor) {
                $key = $sensor->sensor_type === 'apcUPS' ? '' : "$sensor->sensor_type ";
                $result["$sensor->sensor_class $key$sensor->sensor_index $sensor->sensor_descr"] = $sensor->sensor_current;
            }
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return Collection<int, Sensor>
     */
    private function discover(SensorType $type, array $items, YamlSnmpData $walked): Collection
    {
        return new SensorYamlDiscoveryDefinition($type)->discover(['data' => $items], [
            'poller_type' => 'snmp',
            'sensor_class' => $type->value,
            'sensor_type' => 'test-os',
        ], $walked);
    }
}
