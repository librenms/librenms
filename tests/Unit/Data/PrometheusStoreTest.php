<?php

/**
 * PrometheusStoreTest.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit\Data;

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Illuminate\Support\Facades\Http as LaravelHttp;
use LibreNMS\Data\Store\Prometheus;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

#[Group('datastores')]
final class PrometheusStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('prometheus.enable', true);
        LibrenmsConfig::set('prometheus.url', 'http://fake:9999');
    }

    public function testFailWrite(): void
    {
        LaravelHttp::fakeSequence()->push('Bad response', 422);
        $prometheus = app(Prometheus::class);

        \Log::shouldReceive('debug');
        \Log::shouldReceive('error')->once()->with('Prometheus Error: Bad response');
        $prometheus->write('none', ['one' => 1]);
    }

    public function testSimpleWrite(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);

        $prometheus = app(Prometheus::class);

        $measurement = 'testmeasure';
        $tags = ['ifName' => 'testifname', 'type' => 'testtype'];
        $fields = ['ifIn' => 234234, 'ifOut' => 53453];
        $meta = ['device' => new Device(['hostname' => 'testhost'])];

        \Log::shouldReceive('debug');
        \Log::shouldReceive('error')->times(0);

        $prometheus->write($measurement, $fields, $tags, $meta);

        LaravelHttp::assertSentCount(1);
        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->method() == 'POST' &&
            $request->url() == 'http://fake:9999/metrics/job/librenms/instance/testhost/measurement/testmeasure/ifName/testifname/type/testtype' &&
            $request->body() == "ifIn 234234\nifOut 53453\n");
    }

    public function testLabelValuesThatBreakTheUrlAreEncoded(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        $tags = ['plain' => 'CPU Temp', 'hash' => 'Fan#1', 'slash' => 'Gi0/1?', 'empty' => '', 'index' => '1'];
        app(Prometheus::class)->write('sensor', ['sensor' => 5], $tags, ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() == 'http://fake:9999/metrics/job/librenms/instance/testhost/measurement/sensor'
            . '/plain/CPU-Temp/hash@base64/RmFuIzE=/slash@base64/R2kwLzE_/empty@base64/=/index/1');
    }

    public function testNamesPrometheusDoesNotAllowAreSanitized(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        $fields = ['copy-on-write-faults' => 1, 'core_sched.force_idle-time' => 2, '5min' => 3, 'rss' => 4];
        app(Prometheus::class)->write('app', $fields, ['app-id' => 5], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() == 'http://fake:9999/metrics/job/librenms/instance/testhost/measurement/app/app_id/5' &&
            $request->body() == "copy_on_write_faults 1\ncore_sched_force_idle_time 2\n_5min 3\nrss 4\n");
    }

    public function testFieldsSanitizedToTheSameNameAreSentOnce(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        app(Prometheus::class)->write('app', ['cpu-time' => 1, 'cpu_time' => 2], [], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->body() == "cpu_time 2\n");
    }

    public function testThePrefixIsSanitized(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');
        LibrenmsConfig::set('prometheus.prefix', 'libre-nms');

        app(Prometheus::class)->write('app', ['rss' => 1], [], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->body() == "libre_nms_rss 1\n");
    }

    public function testTagsSanitizedToTheSameLabelAreSentOnce(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        app(Prometheus::class)->write('app', ['rss' => 1], ['app-id' => 5, 'app_id' => 6], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() == 'http://fake:9999/metrics/job/librenms/instance/testhost/measurement/app/app_id/6');
    }

    public function testLabelsDoNotStartWithTheReservedDoubleUnderscore(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        app(Prometheus::class)->write('app', ['__x' => 1], ['--zone' => 'a'], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() == 'http://fake:9999/metrics/job/librenms/instance/testhost/measurement/app/_zone/a' &&
            $request->body() == "__x 1\n");
    }

    public function testMetricNamesKeepTheirColonsAndLabelsDoNot(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        app(Prometheus::class)->write('app', ['foo:bar' => 1, 'foo_bar' => 2], ['zone:a' => 'x'], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() == 'http://fake:9999/metrics/job/librenms/instance/testhost/measurement/app/zone_a/x' &&
            $request->body() == "foo:bar 1\nfoo_bar 2\n");
    }

    public function testPrefixedFieldsStartingWithADigitKeepTheirName(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');
        LibrenmsConfig::set('prometheus.prefix', 'librenms');

        app(Prometheus::class)->write('app', ['5min' => 1], [], ['device' => new Device(['hostname' => 'testhost'])]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->body() == "librenms_5min 1\n");
    }

    public function testMetricIdentityIsTheInstance(): void
    {
        LaravelHttp::fake([
            '*' => LaravelHttp::response(),
        ]);
        \Log::shouldReceive('debug');

        $metric = new MetricIdentity('vm.cpu', ['cluster' => 'pve-cluster', 'type' => 'qemu', 'id' => 100]);
        app(Prometheus::class)->write($metric->measurement, ['usage' => 5], $metric->tags, ['device' => new Device(['hostname' => 'pve1']), 'metric' => $metric]);

        LaravelHttp::assertSent(fn (\Illuminate\Http\Client\Request $request) => $request->url() == 'http://fake:9999/metrics/job/librenms/instance/pve-cluster/measurement/vm.cpu/cluster/pve-cluster/type/qemu/id/100');
    }
}
