<?php

/**
 * SmokepingCliTest.php
 *
 * Checks that smokeping configuration output is consistent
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
 * @link       https://librenms.org
 *
 * @copyright  2020 Adam Bishop
 * @author     Adam Bishop <adam@omega.org.uk>
 */

namespace LibreNMS\Tests\Feature;

use App\Console\Commands\SmokepingGenerateCommand;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\Util\Binaries;

final class SmokepingCliTest extends DBTestCase
{
    use DatabaseTransactions;

    protected $groups = [
        'Le23HKVMvN' => [
            'Cl09bZU4sn' => [
                'transport' => 'udp',
                'displayname' => 'Cl09bZU4sn',
            ],
            'c559TvthzY' => [
                'transport' => 'udp6',
                'displayname' => 'c559TvthzY',
            ],
            'sNtzSdxdw8' => [
                'transport' => 'udp6',
                'displayname' => 'sNtzSdxdw8',
            ],
            '10.0.0.3' => [
                'transport' => 'udp',
                'displayname' => '10.0.0.3',
            ],
            '2600::' => [
                'transport' => 'udp',
                'displayname' => '2600::',
            ],
        ],
        'Psv9oZcxdC' => [
            'oHiPfLzrmU' => [
                'transport' => 'udp',
                'displayname' => 'oHiPfLzrmU',
            ],
            'kEn7hZ7N37' => [
                'transport' => 'udp6',
                'displayname' => 'kEn7hZ7N37',
            ],
            'PcbZ5FKtS3' => [
                'transport' => 'udp6',
                'displayname' => 'PcbZ5FKtS3',
            ],
            '192.168.1.1' => [
                'transport' => 'udp',
                'displayname' => '192.168.1.1',
            ],
            'fe80::' => [
                'transport' => 'udp',
                'displayname' => 'fe80::',
            ],
        ],
        '4diY0pWFik' => [
            'example.org' => [
                'transport' => 'udp',
                'displayname' => 'example.org',
            ],
            'host_with_under_score.example.org' => [
                'transport' => 'udp6',
                'displayname' => 'host_with_under_score.example.org',
            ],
        ],
    ];

    private $instance = null;

    protected function setUp(): void
    {
        // We need an app instance available for these tests to load the translation machinary
        $this->app = $this->createApplication();

        $this->instance = new SmokepingGenerateCommand();
        $this->instance->disableDNSLookup();
        parent::setUp();
    }

    public function testNonsense(): void
    {
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --probes --targets --no-header'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --probes --targets --single-process'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --probes --targets'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --slaves --targets'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --slaves --probes'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --slaves --compat'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --no-header'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --single-process'));
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate'));

        $this->expectException('RuntimeException');
        \Artisan::call('smokeping:generate --foobar');
    }

    public function testBuildHeader(): void
    {
        $warnings = ['rpPvjwdI0M0hlg6ZgZA', '2aUjOMql6ZWN7H0DthWDOyCvkXs0kVShhnASnc', 'HYMWbDplSW9PLNK9o9tySeJF4Ac61uTRHUUxxBXHiCl'];

        $this->instance->setWarning($warnings[0]);
        $this->instance->setWarning($warnings[1]);
        $this->instance->setWarning($warnings[2]);

        $header = $this->instance->buildHeader(false, false);

        $this->assertEmpty(array_pop($header));

        foreach ($header as $line) {
            $this->assertTrue(Str::startsWith($line, '# '), $line);
            $this->assertTrue(Str::contains($line, array_merge($warnings, [__('commands.smokeping:generate.header-first'), __('commands.smokeping:generate.header-second'), __('commands.smokeping:generate.header-third')])), $line);
        }

        $this->assertEquals($this->instance->buildHeader(true, false), []);
    }

    public function testAssembleProbes(): void
    {
        $tests = [0, -1];

        foreach ($tests as $test) {
            $this->assertEmpty($this->instance->assembleProbes($test, new Binaries));
        }
    }

    public function testProbesRequireFping(): void
    {
        config(['librenms.binaries.fping' => '/nonexistent/fping']);
        Device::factory()->create();

        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --probes'));
        $this->assertStringContainsString(__('commands.smokeping:generate.no-fping'), \Artisan::output());
        $this->assertEquals(0, \Artisan::call('smokeping:generate --targets --no-dns'));
    }

    public function testFping6FallsBackToFping(): void
    {
        $fping = base_path('lnms'); // any executable file
        config(['librenms.binaries.fping' => $fping, 'librenms.binaries.fping6' => '/nonexistent/fping6']);

        $probes = $this->instance->assembleProbes(1, new Binaries);

        $this->assertContains('+ FPing6', $probes);
        $this->assertSame(["  binary = $fping", "  binary = $fping"], array_values(array_filter($probes, fn (string $line): bool => str_starts_with($line, '  binary = '))));
    }

    public function testBuildProbe(): void
    {
        $saved = ['+ Pl0JnP2vfE',
            '  binary = /usr/bin/G28F3fFeew',
            '  blazemode = true',
            '++ Xq93BufZAU',
            '++ etzY41dSRj0',
            '++ etzY41dSRj1',
            '++ etzY41dSRj2',
            '',
        ];

        $output = $this->instance->buildProbes('Pl0JnP2vfE', 'Xq93BufZAU', 'etzY41dSRj', '/usr/bin/G28F3fFeew', 3);

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));
    }

    public function testBuildTargets(): void
    {
        $saved = [
            '+ Le23HKVMvN',
            '  menu = Le23HKVMvN',
            '  title = Le23HKVMvN',
            '',
            '++ Cl09bZU4sn',
            '   menu = Cl09bZU4sn',
            '   title = Cl09bZU4sn',
            '   probe = lnmsFPing-0',
            '   host = Cl09bZU4sn',
            '',
            '++ c559TvthzY',
            '   menu = c559TvthzY',
            '   title = c559TvthzY',
            '   probe = lnmsFPing6-0',
            '   host = c559TvthzY',
            '',
            '++ sNtzSdxdw8',
            '   menu = sNtzSdxdw8',
            '   title = sNtzSdxdw8',
            '   probe = lnmsFPing6-1',
            '   host = sNtzSdxdw8',
            '',
            '++ 10_0_0_3',
            '   menu = 10.0.0.3',
            '   title = 10.0.0.3',
            '   probe = lnmsFPing-1',
            '   host = 10.0.0.3',
            '',
            '++ 2600::',
            '   menu = 2600::',
            '   title = 2600::',
            '   probe = lnmsFPing-2',
            '   host = 2600::',
            '',
            '+ Psv9oZcxdC',
            '  menu = Psv9oZcxdC',
            '  title = Psv9oZcxdC',
            '',
            '++ oHiPfLzrmU',
            '   menu = oHiPfLzrmU',
            '   title = oHiPfLzrmU',
            '   probe = lnmsFPing-3',
            '   host = oHiPfLzrmU',
            '',
            '++ kEn7hZ7N37',
            '   menu = kEn7hZ7N37',
            '   title = kEn7hZ7N37',
            '   probe = lnmsFPing6-2',
            '   host = kEn7hZ7N37',
            '',
            '++ PcbZ5FKtS3',
            '   menu = PcbZ5FKtS3',
            '   title = PcbZ5FKtS3',
            '   probe = lnmsFPing6-3',
            '   host = PcbZ5FKtS3',
            '',
            '++ 192_168_1_1',
            '   menu = 192.168.1.1',
            '   title = 192.168.1.1',
            '   probe = lnmsFPing-0',
            '   host = 192.168.1.1',
            '',
            '++ fe80::',
            '   menu = fe80::',
            '   title = fe80::',
            '   probe = lnmsFPing-1',
            '   host = fe80::',
            '',
            '+ 4diY0pWFik',
            '  menu = 4diY0pWFik',
            '  title = 4diY0pWFik',
            '',
            '++ example_org',
            '   menu = example.org',
            '   title = example.org',
            '   probe = lnmsFPing-2',
            '   host = example.org',
            '',
            '++ host_with_under_score_example_org',
            '   menu = host_with_under_score.example.org',
            '   title = host_with_under_score.example.org',
            '   probe = lnmsFPing6-0',
            '   host = host_with_under_score.example.org',
            '',
        ];

        $output = $this->instance->buildTargets($this->groups, 4, false);

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));
    }

    public function testSingleProccess(): void
    {
        $saved = [
            '+ Le23HKVMvN',
            '  menu = Le23HKVMvN',
            '  title = Le23HKVMvN',
            '',
            '++ Cl09bZU4sn',
            '   menu = Cl09bZU4sn',
            '   title = Cl09bZU4sn',
            '   host = Cl09bZU4sn',
            '',
            '++ c559TvthzY',
            '   menu = c559TvthzY',
            '   title = c559TvthzY',
            '   host = c559TvthzY',
            '',
            '++ sNtzSdxdw8',
            '   menu = sNtzSdxdw8',
            '   title = sNtzSdxdw8',
            '   host = sNtzSdxdw8',
            '',
            '++ 10_0_0_3',
            '   menu = 10.0.0.3',
            '   title = 10.0.0.3',
            '   host = 10.0.0.3',
            '',
            '++ 2600::',
            '   menu = 2600::',
            '   title = 2600::',
            '   host = 2600::',
            '',
            '+ Psv9oZcxdC',
            '  menu = Psv9oZcxdC',
            '  title = Psv9oZcxdC',
            '',
            '++ oHiPfLzrmU',
            '   menu = oHiPfLzrmU',
            '   title = oHiPfLzrmU',
            '   host = oHiPfLzrmU',
            '',
            '++ kEn7hZ7N37',
            '   menu = kEn7hZ7N37',
            '   title = kEn7hZ7N37',
            '   host = kEn7hZ7N37',
            '',
            '++ PcbZ5FKtS3',
            '   menu = PcbZ5FKtS3',
            '   title = PcbZ5FKtS3',
            '   host = PcbZ5FKtS3',
            '',
            '++ 192_168_1_1',
            '   menu = 192.168.1.1',
            '   title = 192.168.1.1',
            '   host = 192.168.1.1',
            '',
            '++ fe80::',
            '   menu = fe80::',
            '   title = fe80::',
            '   host = fe80::',
            '',
            '+ 4diY0pWFik',
            '  menu = 4diY0pWFik',
            '  title = 4diY0pWFik',
            '',
            '++ example_org',
            '   menu = example.org',
            '   title = example.org',
            '   host = example.org',
            '',
            '++ host_with_under_score_example_org',
            '   menu = host_with_under_score.example.org',
            '   title = host_with_under_score.example.org',
            '   host = host_with_under_score.example.org',
            '',
        ];

        $output = $this->instance->buildTargets($this->groups, 4, true);

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));
    }

    public function testControlCharactersStripped(): void
    {
        $groups = [
            "server\nslave evil" => [
                'host.example.org' => [
                    'transport' => 'udp',
                    'displayname' => "Host\r\nhost = 192.0.2.1",
                ],
            ],
        ];

        $saved = [
            '+ server_slave_evil',
            '  menu = server slave evil',
            '  title = server slave evil',
            '',
            '++ host_example_org',
            '   menu = Host host = 192.0.2.1',
            '   title = Host host = 192.0.2.1',
            '   host = host.example.org',
            '',
        ];

        $output = $this->instance->buildTargets($groups, 4, true);

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));
    }

    public function testCompareLegacy(): void
    {
        $data = [];

        // Generate a ridiculous number of random devices for testing
        foreach (range(1, 1000) as $i) {
            $device = Device::factory()->create(); /** @var Device $device */
            $data[$device->type][] = $device->hostname;
        }

        // Sort the data so the output matches the one from the database
        $data = Arr::sortRecursive($data);

        // Disable DNS lookups
        \Artisan::call('smokeping:generate --targets --no-header --no-dns --single-process --compat');
        $new = \Artisan::output();
        $old = $this->legacyAlgo($data);

        $this->assertEquals($this->canonicalise($new), $this->canonicalise($old));
    }

    public function testTargetsUseTheSnmpTransport(): void
    {
        $device = Device::factory()->create(['hostname' => 'smoke.example.com', 'type' => 'server']);
        DevicePollingMethod::factory()->create([
            'device_id' => $device->device_id,
            'method_type' => PollingMethodType::Snmp,
            'settings' => ['transport' => 'udp6'],
        ]);

        \Artisan::call('smokeping:generate --targets --no-header --no-dns');
        $output = \Artisan::output();

        $this->assertStringContainsString("   title = $device->display", $output);
        $this->assertStringContainsString('   probe = lnmsFPing6-', $output);
    }

    public function testTargetsUseTheIcmpAddressFamily(): void
    {
        // Polled over IPv4 by ICMP although SNMP is on udp6 (or absent): FPing, not FPing6
        $v4 = Device::factory()->create(['hostname' => 'v4only.example.com', 'type' => 'server']);
        DevicePollingMethod::factory()->create([
            'device_id' => $v4->device_id,
            'method_type' => PollingMethodType::Snmp,
            'settings' => ['transport' => 'udp6'],
        ]);
        DevicePollingMethod::factory()->create([
            'device_id' => $v4->device_id,
            'method_type' => PollingMethodType::Icmp,
            'settings' => ['ip_version' => 'ipv4'],
        ]);

        // Ping-only device polled over IPv6: FPing6 even if the SNMP default transport is udp
        $v6 = Device::factory()->create(['hostname' => 'v6only.example.com', 'type' => 'server']);
        DevicePollingMethod::factory()->create([
            'device_id' => $v6->device_id,
            'method_type' => PollingMethodType::Icmp,
            'settings' => ['ip_version' => 'ipv6'],
        ]);

        \Artisan::call('smokeping:generate --targets --no-header --no-dns');
        $output = \Artisan::output();

        $this->assertMatchesRegularExpression('/\+\+ v4only_example_com\n.*\n.*\n   probe = lnmsFPing-\d+\n/', $output);
        $this->assertMatchesRegularExpression('/\+\+ v6only_example_com\n.*\n.*\n   probe = lnmsFPing6-\d+\n/', $output);
    }

    public function testBuildSlaves(): void
    {
        $saved = [
            'secrets = /etc/smokeping/qL3vB8xkTe.conf',
            '',
            '+ probe1_example_org',
            '  display_name = probe1.example.org',
            '  color = e6194b',
            '',
            '+ 10_0_0_9',
            '  display_name = 10.0.0.9',
            '  color = 3cb44b',
            '',
            '+ site_b',
            '  display_name = site b',
            '  color = 4363d8',
            '',
        ];

        $output = $this->instance->buildSlaves(['probe1.example.org', '10.0.0.9', ' ', 'site b'], '/etc/smokeping/qL3vB8xkTe.conf');

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));
        $this->assertEmpty($this->instance->buildSlaves([], '/etc/smokeping/qL3vB8xkTe.conf'));
        $this->assertEmpty($this->instance->buildSlaves(null, '/etc/smokeping/qL3vB8xkTe.conf'));
    }

    public function testInvalidSlaveNames(): void
    {
        $saved = [
            'secrets = /etc/smokeping/qL3vB8xkTe.conf',
            '',
            '+ probe1_example_org',
            '  display_name = probe1.example.org',
            '  color = e6194b',
            '',
        ];

        // smokeping rejects any other character in a slave section name, so these are left out
        $output = $this->instance->buildSlaves(['2001:db8::9', 'probe1.example.org', 'site/b'], '/etc/smokeping/qL3vB8xkTe.conf');

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));

        $header = implode(PHP_EOL, $this->instance->buildHeader(false, false));
        $this->assertStringContainsString('# "2001:db8::9" ' . __('commands.smokeping:generate.slave-invalid'), $header);
        $this->assertStringContainsString('# "site/b" ' . __('commands.smokeping:generate.slave-invalid'), $header);

        $this->assertEmpty($this->instance->buildSlaves(['2001:db8::9'], '/etc/smokeping/qL3vB8xkTe.conf'));
    }

    public function testSlaveColors(): void
    {
        $palette = SmokepingGenerateCommand::SLAVECOLORS;
        $slaves = array_map(fn (int $i): string => "probe$i.example.org", range(0, count($palette) + 1));

        $output = $this->instance->buildSlaves($slaves, '/etc/smokeping/qL3vB8xkTe.conf');
        $colors = array_values(array_filter($output, fn (string $line): bool => str_starts_with($line, '  color = ')));

        // smokeping requires a colour for every slave and only accepts lowercase rrggbb
        $this->assertCount(count($slaves), $colors);
        foreach ($colors as $line) {
            $this->assertMatchesRegularExpression('/^  color = [0-9a-f]{6}$/', $line);
        }

        // the palette wraps around, and the same list always gets the same colours
        $this->assertSame('  color = ' . $palette[0], $colors[0]);
        $this->assertSame($colors[0], $colors[count($palette)]);
        $this->assertSame($colors[1], $colors[count($palette) + 1]);
        $this->assertSame($output, $this->instance->buildSlaves($slaves, '/etc/smokeping/qL3vB8xkTe.conf'));
    }

    public function testTargetsInheritSlaves(): void
    {
        LibrenmsConfig::set('smokeping.slaves', ['Cl09bZU4sn', 'probe1.example.org']);

        $saved = [
            '+ 4diY0pWFik',
            '  menu = 4diY0pWFik',
            '  title = 4diY0pWFik',
            '  slaves = Cl09bZU4sn probe1_example_org',
            '',
            '++ example_org',
            '   menu = example.org',
            '   title = example.org',
            '   host = example.org',
            '',
            '+ Le23HKVMvN',
            '  menu = Le23HKVMvN',
            '  title = Le23HKVMvN',
            '  slaves = Cl09bZU4sn probe1_example_org',
            '',
            '++ Cl09bZU4sn',
            '   menu = Cl09bZU4sn',
            '   title = Cl09bZU4sn',
            '   slaves =',
            '   host = Cl09bZU4sn',
            '',
        ];

        $groups = [
            '4diY0pWFik' => ['example.org' => $this->groups['4diY0pWFik']['example.org']],
            'Le23HKVMvN' => ['Cl09bZU4sn' => $this->groups['Le23HKVMvN']['Cl09bZU4sn']],
        ];

        $output = $this->instance->buildTargets($groups, 4, true);

        $this->assertEquals(implode(PHP_EOL, $saved), implode(PHP_EOL, $output));
    }

    public function testSlavesCommand(): void
    {
        $this->assertNotEquals(0, \Artisan::call('smokeping:generate --slaves'));
        $this->assertStringContainsString(__('commands.smokeping:generate.no-slaves'), \Artisan::output());

        LibrenmsConfig::set('smokeping.slaves', ['probe1.example.org']);

        $this->assertEquals(0, \Artisan::call('smokeping:generate --slaves --no-header'));
        $output = \Artisan::output();

        $this->assertStringContainsString('secrets = /etc/smokeping/slavesecrets.conf', $output);
        $this->assertStringContainsString('+ probe1_example_org', $output);
        $this->assertStringContainsString('  display_name = probe1.example.org', $output);
        $this->assertStringContainsString('  color = e6194b', $output);
    }

    public function legacyAlgo($data)
    {
        // This is the code taken from the old gen_smokeping script, with echos and sql queries replaced
        $lines = [];
        $lines[] = '' . PHP_EOL;
        $lines[] = 'menu = Top' . PHP_EOL;
        $lines[] = 'title = Network Latency Grapher' . PHP_EOL;
        $lines[] = '' . PHP_EOL;

        foreach ($data as $groupName => $devices) {
            //Dot and space need to be replaced, since smokeping doesn't accept it at this level
            $lines[] = '+ ' . str_replace(['.', ' '], '_', $groupName) . PHP_EOL;
            $lines[] = 'menu = ' . $groupName . PHP_EOL;
            $lines[] = 'title = ' . $groupName . PHP_EOL;
            foreach ($devices as $device) {
                $lines[] = '++ ' . str_replace(['.', ' '], '_', $device) . PHP_EOL;
                $lines[] = 'menu = ' . $device . PHP_EOL;
                $lines[] = 'title = ' . $device . PHP_EOL;
                $lines[] = 'host = ' . $device . PHP_EOL . PHP_EOL;
            }
        }

        // Return a string as we need to evaluate the entire thing as a block
        return implode('', $lines);
    }

    public function canonicalise($input)
    {
        $input = explode(PHP_EOL, (string) $input);

        $output = [];

        foreach ($input as $line) {
            if (trim($line) !== '') {
                $output[] = trim($line);
            }
        }

        return implode(PHP_EOL, $output);
    }
}
