<?php

namespace LibreNMS\Tests\Unit\Data;

use App\Data\TimeSeries\MetricIdentity;
use App\Data\TimeSeries\RrdFile;
use App\Data\TimeSeries\RrdLayout;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\Tests\TestCase;

final class RrdLayoutTest extends TestCase
{
    private MetricIdentity $metric;
    private RrdDefinition $memory;
    private RrdDefinition $gauge;

    protected function setUp(): void
    {
        parent::setUp();

        $this->metric = new MetricIdentity('app', ['hostname' => 'localhost', 'name' => 'example', 'app_id' => 5, 'instance' => 'www1']);
        $this->memory = RrdDefinition::make()->addDataset('rss', 'GAUGE', 0)->addDataset('cow_faults', 'DERIVE', 0);
        $this->gauge = RrdDefinition::make()->addDataset('data', 'GAUGE', 0);
    }

    public function testAFilePerField(): void
    {
        $layout = new RrdLayout([RrdFile::perField(['app', '{name}', '{app_id}', '{instance}___{field}'], $this->gauge)]);

        $this->assertEquals([
            ['rrd_name' => ['app', 'example', '5', 'www1___rss'], 'values' => ['data' => 1], 'definition' => $this->gauge],
            ['rrd_name' => ['app', 'example', '5', 'www1___vsz'], 'values' => ['data' => 2], 'definition' => $this->gauge],
        ], $layout->writesOf($this->metric, ['rss' => 1, 'vsz' => 2]));
    }

    public function testFilesHoldingSeveralFieldsUnderTheirDatasets(): void
    {
        $io = RrdDefinition::make()->addDataset('read', 'DERIVE', 0)->addDataset('write', 'DERIVE', 0);
        $layout = new RrdLayout([
            RrdFile::of(['app', '{name}', '{app_id}', 'mem'], ['rss' => 'rss', 'copy-on-write-faults' => 'cow_faults'], $this->memory),
            RrdFile::of(['app', '{name}', '{app_id}', 'io'], ['read' => 'read', 'write' => 'write'], $io),
        ]);

        $this->assertEquals([
            ['rrd_name' => ['app', 'example', '5', 'mem'], 'values' => ['rss' => 1, 'cow_faults' => 3], 'definition' => $this->memory],
            ['rrd_name' => ['app', 'example', '5', 'io'], 'values' => ['read' => 2, 'write' => 4], 'definition' => $io],
        ], $layout->writesOf($this->metric, ['rss' => 1, 'read' => 2, 'copy-on-write-faults' => 3, 'write' => 4]));
    }

    public function testAFieldIsKeptOnlyInTheFirstFileHoldingIt(): void
    {
        $layout = new RrdLayout([
            RrdFile::of(['app', '{name}', '{app_id}', 'mem'], ['rss' => 'rss'], $this->memory),
            RrdFile::perField(['app', '{name}', '{app_id}', '{field}'], $this->gauge),
        ]);

        $this->assertEquals([
            ['rrd_name' => ['app', 'example', '5', 'mem'], 'values' => ['rss' => 1], 'definition' => $this->memory],
            ['rrd_name' => ['app', 'example', '5', 'procs'], 'values' => ['data' => 2], 'definition' => $this->gauge],
        ], $layout->writesOf($this->metric, ['rss' => 1, 'procs' => 2]));
    }

    public function testFieldsNoFileHoldsAreNotKept(): void
    {
        $layout = new RrdLayout([RrdFile::of(['app', '{name}', '{app_id}', 'mem'], ['rss' => 'rss'], $this->memory)]);

        $this->assertSame([['rrd_name' => ['app', 'example', '5', 'mem'], 'values' => ['rss' => 1], 'definition' => $this->memory]], $layout->writesOf($this->metric, ['rss' => 1, 'unknown' => 2]));
        $this->assertNull($layout->locate($this->metric, 'unknown'));
    }

    public function testLocatesTheFileAndDatasetOfAField(): void
    {
        $layout = new RrdLayout([
            RrdFile::of(['app', '{name}', '{app_id}', 'mem'], ['copy-on-write-faults' => 'cow_faults'], $this->memory),
            RrdFile::perField(['app', '{name}', '{app_id}', 'totals_{field}'], $this->gauge),
        ]);

        $this->assertSame(['rrd_name' => ['app', 'example', '5', 'mem'], 'dataset' => 'cow_faults'], $layout->locate($this->metric, 'copy-on-write-faults'));
        $this->assertSame(['rrd_name' => ['app', 'example', '5', 'totals_rss'], 'dataset' => 'data'], $layout->locate($this->metric, 'rss'));
    }
}
