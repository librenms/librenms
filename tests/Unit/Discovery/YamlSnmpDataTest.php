<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Discovery;

use App\Models\Mempool;
use App\Models\Processor;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Data\Source\Snmp\SnmpTranslatorInterface;
use LibreNMS\Discovery\Yaml\IndexField;
use LibreNMS\Discovery\Yaml\LiteralField;
use LibreNMS\Discovery\Yaml\OidField;
use LibreNMS\Discovery\Yaml\YamlDiscoveryField;
use LibreNMS\Discovery\Yaml\YamlSnmpData;
use LibreNMS\Discovery\Yaml\YamlSnmpFetcher;
use LibreNMS\Discovery\YamlDiscoveryDefinition;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\TestCase;
use LibreNMS\Tests\Traits\FakesSnmpBackend;

final class YamlSnmpDataTest extends TestCase
{
    use FakesSnmpBackend;

    public function testLegacyColumnsAreReadByIndex(): void
    {
        $data = YamlSnmpData::fromArray([
            'slotName' => [4353 => 'nt-a:', 4355 => 'lt:1/1/1:'],
            'product' => 'Shelf:',
        ]);

        $this->assertSame('lt:1/1/1:', $data->get('slotName', 4355));
        $this->assertSame('lt:1/1/1:', $data->get('slotName:0', '4355.2'));
        $this->assertSame('Shelf:', $data->get('product', 4355));
    }

    public function testGetResolvesTablesScalarsSubindexesAndFixedInstances(): void
    {
        $data = new YamlSnmpData(
            tables: [
                'ACME-MIB::sensorTable' => [
                    '1.2' => ['ACME-MIB::temp' => '42', 'ACME-MIB::name' => 'Core 2'],
                ],
                'ACME-MIB::limitTable' => [
                    '1' => ['ACME-MIB::limit' => '80'],
                ],
                'ACME-MIB::walkedScalar' => [
                    '0' => ['ACME-MIB::walkedScalar' => '99'],
                ],
            ],
            scalars: [
                'ACME-MIB::globalMax.0' => '100',
                '.1.3.6.1.4.1.99999.1.0' => '55',
            ],
        );

        $item = ['table' => 'ACME-MIB::sensorTable', 'high_limit' => 'ACME-MIB::limit.1'];

        $this->assertSame('42', $data->get('ACME-MIB::temp', '1.2', $item));
        $this->assertSame('100', $data->get('ACME-MIB::globalMax.0', '1.2', $item));
        $this->assertSame('100', $data->get('ACME-MIB::globalMax.0:0', '0.2', $item));
        $this->assertSame('55', $data->get('.1.3.6.1.4.1.99999.1.0', '1.2', $item));
        $this->assertSame('80', $data->get('high_limit', '1.2', $item));
        $this->assertSame('80', $data->get('ACME-MIB::limit:0', '1.2', $item));
        $this->assertSame('99', $data->get('ACME-MIB::walkedScalar.0', '0'));
        $this->assertSame('fallback', $data->get('ACME-MIB::missing', '1.2', $item, 'fallback'));
    }

    public function testMergeOverridesMatchingTablesAndScalarsAndToArrayExportsLegacyShape(): void
    {
        $base = new YamlSnmpData(
            tables: ['ACME-MIB::t' => ['1' => ['ACME-MIB::c' => 'old']]],
            scalars: ['ACME-MIB::s.0' => '10', 'ACME-MIB::absent.0' => null],
        );

        $override = new YamlSnmpData(
            tables: ['ACME-MIB::t' => ['1' => ['ACME-MIB::c' => 'new']]],
            scalars: ['ACME-MIB::s.0' => '20', 'ACME-MIB::extra.0' => '30'],
        );

        $base->merge($override);

        $this->assertSame('new', $base->get('ACME-MIB::c', '1', ['table' => 'ACME-MIB::t']));
        $this->assertSame('20', $base->scalar('ACME-MIB::s.0'));
        $this->assertSame('30', $base->scalar('ACME-MIB::extra.0'));
        $this->assertFalse($base->hasData('ACME-MIB::absent.0'));
        $this->assertTrue($base->hasScalar('ACME-MIB::absent.0'));

        $this->assertSame([
            'ACME-MIB::t' => ['1' => ['ACME-MIB::c' => 'new']],
            'ACME-MIB::s.0' => '20',
            'ACME-MIB::absent.0' => [],
            'ACME-MIB::extra.0' => '30',
        ], $base->toArray());
    }

    public function testMempoolDiscoveryBatchesMultipleNumericScalarsIntoOneGetAndOneRow(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(
            function (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) use (&$getCalls): SnmpResponse {
                $getCalls[] = ['oids' => $oids, 'oidFormat' => $options->oidFormat];

                return new SnmpResponse([
                    '.1.3.6.1.4.1.24693.100.4.1.1' => '1000',
                    '.1.3.6.1.4.1.24693.100.4.1.2' => '400',
                ]);
            }
        );
        $backend->shouldNotReceive('walk');

        $def = YamlDiscoveryDefinition::make(Mempool::class)
            ->addField(new IndexField('index', 'mempool_index'))
            ->addField(new LiteralField('type', 'mempool_type', 'firebrick'))
            ->addField(new LiteralField('class', 'mempool_class', 'system'))
            ->addField(new YamlDiscoveryField('precision', 'mempool_precision', 1))
            ->addField(new YamlDiscoveryField('descr', 'mempool_descr', 'Memory'))
            ->addField(new OidField('used', 'mempool_used'))
            ->addField(new OidField('free', 'mempool_free'))
            ->addField(new OidField('total', 'mempool_total', should_poll: false))
            ->afterEach(function (Mempool $mempool): void {
                $mempool->fillUsage($mempool->mempool_used, $mempool->mempool_total, $mempool->mempool_free);
            });

        $mempools = $def->discover([
            'data' => [
                [
                    'total' => '.1.3.6.1.4.1.24693.100.4.1.1',
                    'free' => '.1.3.6.1.4.1.24693.100.4.1.2',
                    'precision' => 1024,
                ],
            ],
        ]);

        $this->assertCount(1, $getCalls);
        $this->assertSame(['.1.3.6.1.4.1.24693.100.4.1.1', '.1.3.6.1.4.1.24693.100.4.1.2'], $getCalls[0]['oids']);
        $this->assertSame(SnmpOidOutput::Numeric, $getCalls[0]['oidFormat']);

        // produces a single mempool row (not duplicated per numeric oid) with index '0'
        $this->assertCount(1, $mempools);
        $mempool = $mempools->first();
        $this->assertSame('0', $mempool->mempool_index);
        $this->assertSame('.1.3.6.1.4.1.24693.100.4.1.2', $mempool->mempool_free_oid);
        $this->assertSame(1024000, $mempool->mempool_total);
        $this->assertSame(409600, $mempool->mempool_free);
        $this->assertSame(60.0, $mempool->mempool_perc);
    }

    public function testMempoolDiscoveryBatchesTextualScalarsIntoOneGet(): void
    {
        $getCalls = [];
        $backend = $this->fakeSnmpBackend(
            function (string $target, array $oids, SnmpConfig $config, SnmpQueryOptions $options) use (&$getCalls): SnmpResponse {
                $getCalls[] = ['oids' => $oids, 'numericEnums' => $options->numericEnums];

                return new SnmpResponse([
                    'AXIS-VIDEO-MIB::deviceMemoryTotal.0' => '1000',
                    'AXIS-VIDEO-MIB::deviceMemoryUsed.0' => '250',
                ]);
            }
        );
        $backend->shouldNotReceive('walk');

        $def = YamlDiscoveryDefinition::make(Mempool::class)
            ->addField(new IndexField('index', 'mempool_index'))
            ->addField(new LiteralField('type', 'mempool_type', 'axiscam'))
            ->addField(new LiteralField('class', 'mempool_class', 'system'))
            ->addField(new YamlDiscoveryField('precision', 'mempool_precision', 1))
            ->addField(new YamlDiscoveryField('descr', 'mempool_descr', 'Memory'))
            ->addField(new OidField('used', 'mempool_used'))
            ->addField(new OidField('total', 'mempool_total', should_poll: false))
            ->afterEach(function (Mempool $mempool): void {
                $mempool->fillUsage($mempool->mempool_used, $mempool->mempool_total);
            });

        $mempools = $def->discover([
            'data' => [
                [
                    'used' => 'AXIS-VIDEO-MIB::deviceMemoryUsed.0',
                    'used_num_oid' => '.1.3.6.1.4.1.368.4.1.100.1.3.0',
                    'total' => 'AXIS-VIDEO-MIB::deviceMemoryTotal.0',
                    'precision' => 1024,
                ],
            ],
        ]);

        $this->assertCount(1, $getCalls);
        $this->assertSame(['AXIS-VIDEO-MIB::deviceMemoryTotal.0', 'AXIS-VIDEO-MIB::deviceMemoryUsed.0'], $getCalls[0]['oids']);
        $this->assertFalse($getCalls[0]['numericEnums']);

        $this->assertCount(1, $mempools);
        $this->assertSame('0', $mempools->first()->mempool_index);
        $this->assertSame(25.0, $mempools->first()->mempool_perc);
    }

    public function testMempoolWithNonZeroTextualScalarInstanceKeepsInstanceAndPollingOid(): void
    {
        $backend = $this->fakeSnmpBackend(fn (): SnmpResponse => new SnmpResponse([
            'IF-MIB::ifInOctets.3' => '42',
        ]));
        $backend->shouldNotReceive('walk');

        $translator = $this->mock(SnmpTranslatorInterface::class);
        $translator->shouldReceive('translate')
            ->with('IF-MIB::ifInOctets.3', \Mockery::type(SnmpQueryOptions::class))
            ->once()
            ->andReturn('.1.3.6.1.2.1.2.2.1.10.3');

        $def = YamlDiscoveryDefinition::make(Mempool::class)
            ->addField(new IndexField('index', 'mempool_index'))
            ->addField(new LiteralField('type', 'mempool_type', 'test'))
            ->addField(new OidField('percent_used', 'mempool_perc'));

        $mempools = $def->discover([
            'data' => [
                ['percent_used' => 'IF-MIB::ifInOctets.3'],
            ],
        ]);

        $this->assertCount(1, $mempools);
        $this->assertSame('3', $mempools->first()->mempool_index);
        $this->assertSame('.1.3.6.1.2.1.2.2.1.10.3', $mempools->first()->mempool_perc_oid);
        $this->assertSame(42.0, $mempools->first()->mempool_perc);
    }

    public function testValueOnlyTableColumnWithoutOidDiscoversAllRows(): void
    {
        $backend = $this->fakeSnmpBackend();
        $backend->shouldReceive('walk')
            ->once()
            ->withArgs(fn (string $target, string $oid): bool => $oid === 'ACME-MIB::cpuLoad')
            ->andReturn(new SnmpResponse([
                'ACME-MIB::cpuLoad.1' => '15',
                'ACME-MIB::cpuLoad.2' => '35',
            ]));

        $def = YamlDiscoveryDefinition::make(Processor::class)
            ->addField(new OidField('value', 'processor_usage'))
            ->addField(new IndexField('index', 'processor_index'));

        $processors = $def->discover([
            'data' => [
                ['value' => 'ACME-MIB::cpuLoad', 'num_oid' => '.1.3.6.1.4.1.99999.1.{{ $index }}'],
            ],
        ]);

        $this->assertSame(['1' => 15, '2' => 35], $processors->pluck('processor_usage', 'processor_index')->all());
    }

    public function testUnqualifiedOidFieldsAreWalked(): void
    {
        $walked = [];
        $backend = $this->fakeSnmpBackend();
        $backend->shouldReceive('walk')->andReturnUsing(function (string $target, string $oid) use (&$walked): SnmpResponse {
            $walked[] = $oid;

            return new SnmpResponse(match ($oid) {
                'hrMemorySize' => ['hrMemorySize.0' => '1000'],
                'someUsedOid' => ['someUsedOid.0' => '400'],
                default => [],
            });
        });

        $def = YamlDiscoveryDefinition::make(Mempool::class)
            ->addField(new IndexField('index', 'mempool_index'))
            ->addField(new OidField('total', 'mempool_total', should_poll: false))
            ->addField(new OidField('used', 'mempool_used'));

        $mempools = $def->discover([
            'data' => [
                ['total' => 'hrMemorySize', 'used' => 'someUsedOid', 'used_num_oid' => '.1.3.6.1.4.1.99999.2.{{ $index }}'],
            ],
        ]);

        $this->assertSame(['hrMemorySize', 'someUsedOid'], $walked);
        $this->assertCount(1, $mempools);
        $this->assertSame(1000, $mempools->first()->mempool_total);
        $this->assertSame(400, $mempools->first()->mempool_used);
    }

    public function testNumericScalarOidKeepsIndexZero(): void
    {
        $backend = $this->fakeSnmpBackend(fn (): SnmpResponse => new SnmpResponse([
            '.1.3.6.1.4.1.99999.1.5' => '22',
        ]));
        $backend->shouldNotReceive('walk');

        $def = YamlDiscoveryDefinition::make(Processor::class)
            ->addField(new OidField('value', 'processor_usage'))
            ->addField(new IndexField('index', 'processor_index'));

        $processors = $def->discover([
            'data' => [
                ['table' => '.1.3.6.1.4.1.99999.1.5'],
            ],
        ]);

        $this->assertCount(1, $processors);
        $this->assertSame('0', $processors->first()->processor_index);
        $this->assertSame('.1.3.6.1.4.1.99999.1.5', $processors->first()->processor_oid);
        $this->assertSame(22, $processors->first()->processor_usage);
    }

    public function testFetcherDoesNotUseSnmpQueryCacheAndReusesPassedData(): void
    {
        $backend = $this->fakeSnmpBackend();
        $backend->shouldReceive('get')
            ->twice()
            ->andReturn(new SnmpResponse(['ACME-MIB::temp.0' => '42']));
        $backend->shouldReceive('walk')
            ->twice()
            ->andReturn(new SnmpResponse(['ACME-MIB::fanTable.1' => '1200']));

        $sections = [[
            'data' => [
                ['value' => 'ACME-MIB::temp.0', 'num_oid' => '.1.3.6.1.4.1.99999.1.0'],
                ['table' => 'ACME-MIB::fanTable', 'num_oid' => '.1.3.6.1.4.1.99999.2.{{ $index }}'],
            ],
        ]];

        $fetcher = new YamlSnmpFetcher;
        $first = $fetcher->fetch($sections);

        // Fetching again without passing data hits SNMP again (no SnmpQuery::cache() entries left behind)
        $fetcher->fetch($sections);

        // Passing previously fetched data skips already-fetched scalars and tables without mutating it
        $reused = $fetcher->fetch($sections, data: $first);
        $this->assertNotSame($first, $reused);
        $this->assertSame('42', $reused->scalar('ACME-MIB::temp.0'));
        $this->assertSame('1200', $reused->get('ACME-MIB::fanTable', '1', ['table' => 'ACME-MIB::fanTable']));
    }

    public function testLegacyOidKeyStillWorksForYamlDiscoveryDefinition(): void
    {
        $backend = $this->fakeSnmpBackend();
        $backend->shouldNotReceive('get');
        $backend->shouldReceive('walk')
            ->once()
            ->withArgs(fn (string $target, string $oid): bool => $oid === 'ACME-MIB::cpuLoad')
            ->andReturn(new SnmpResponse([
                'ACME-MIB::cpuLoad.1' => '25',
            ]));

        $def = YamlDiscoveryDefinition::make(Processor::class)
            ->addField(new OidField('value', 'processor_usage'))
            ->addField(new IndexField('index', 'processor_index'));

        $processors = $def->discover([
            'data' => [
                ['oid' => 'ACME-MIB::cpuLoad', 'num_oid' => '.1.3.6.1.4.1.99999.1.{{ $index }}'],
            ],
        ]);

        $this->assertCount(1, $processors);
        $this->assertSame('1', $processors->first()->processor_index);
        $this->assertSame('.1.3.6.1.4.1.99999.1.1', $processors->first()->processor_oid);
        $this->assertSame(25, $processors->first()->processor_usage);
    }
}
