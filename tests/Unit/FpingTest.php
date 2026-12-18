<?php

declare(strict_types=1);

/**
 * FpingTest.php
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
 * @copyright  2019 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use App\Facades\LibrenmsConfig;
use LibreNMS\Data\Source\Icmp\Fping;
use LibreNMS\Data\Source\Icmp\FpingOutputBuffer;
use LibreNMS\Data\Source\Icmp\FpingResponse;
use LibreNMS\Enum\AddressFamily;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Binaries;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

final class FpingTest extends TestCase
{
    public function testUpPing(): void
    {
        $output = "192.168.1.3 : xmt/rcv/%loss = 3/3/0%, min/avg/max = 0.62/0.71/0.93\n";
        $this->mockFpingProcess($output, 0);

        $actual = app()->make(Fping::class)->ping('192.168.1.3');

        $this->assertTrue($actual->isAlive());
        $this->assertEquals('192.168.1.3', $actual->host);
        $this->assertEquals(3, $actual->transmitted);
        $this->assertEquals(3, $actual->received);
        $this->assertEquals(0, $actual->loss);
        $this->assertEquals(0.62, $actual->min_latency);
        $this->assertEquals(0.93, $actual->max_latency);
        $this->assertEquals(0.71, $actual->avg_latency);
        $this->assertEquals(0, $actual->duplicates);
        $this->assertEquals(0, $actual->getExitCode()->value);
    }

    public function testPartialDownPing(): void
    {
        $output = "192.168.1.7 : xmt/rcv/%loss = 5/3/40%, min/avg/max = 0.13/0.23/0.32\n";
        $this->mockFpingProcess($output, 0);

        $actual = app()->make(Fping::class)->ping('192.168.1.7');

        $this->assertTrue($actual->isAlive());
        $this->assertEquals('192.168.1.7', $actual->host);
        $this->assertEquals(5, $actual->transmitted);
        $this->assertEquals(3, $actual->received);
        $this->assertEquals(40, $actual->loss);
        $this->assertEquals(0.13, $actual->min_latency);
        $this->assertEquals(0.32, $actual->max_latency);
        $this->assertEquals(0.23, $actual->avg_latency);
        $this->assertEquals(0, $actual->duplicates);
        $this->assertEquals(0, $actual->getExitCode()->value);
    }

    public function testDownPing(): void
    {
        $output = "192.168.53.1 : xmt/rcv/%loss = 3/0/100%\n";
        $this->mockFpingProcess($output, 1);

        $actual = app()->make(Fping::class)->ping('192.168.53.1');

        $this->assertFalse($actual->isAlive());
        $this->assertEquals('192.168.53.1', $actual->host);
        $this->assertEquals(3, $actual->transmitted);
        $this->assertEquals(0, $actual->received);
        $this->assertEquals(100, $actual->loss);
        $this->assertEquals(0.0, $actual->min_latency);
        $this->assertEquals(0.0, $actual->max_latency);
        $this->assertEquals(0.0, $actual->avg_latency);
        $this->assertEquals(0, $actual->duplicates);
        $this->assertEquals(1, $actual->getExitCode()->value);
    }

    public function testDuplicatePing(): void
    {
        $output = <<<'OUT'
192.168.1.2 : duplicate for [0], 84 bytes, 0.91 ms
192.168.1.2 : duplicate for [0], 84 bytes, 0.95 ms
192.168.1.2 : xmt/rcv/%loss = 3/3/0%, min/avg/max = 0.68/0.79/0.91
OUT;

        $this->mockFpingProcess($output, 1);

        $actual = app()->make(Fping::class)->ping('192.168.1.2');

        $this->assertFalse($actual->isAlive());
        $this->assertEquals('192.168.1.2', $actual->host);
        $this->assertEquals(3, $actual->transmitted);
        $this->assertEquals(3, $actual->received);
        $this->assertEquals(0, $actual->loss);
        $this->assertEquals(0.68, $actual->min_latency);
        $this->assertEquals(0.91, $actual->max_latency);
        $this->assertEquals(0.79, $actual->avg_latency);
        $this->assertEquals(2, $actual->duplicates);
        $this->assertEquals(1, $actual->getExitCode()->value);
    }

    private function mockFpingProcess(string $output, int $exitCode)
    {
        $process = \Mockery::mock(Process::class);
        $process->shouldReceive('getCommandLine', 'run');
        $process->shouldReceive('getErrorOutput')->andReturn($output);
        $process->shouldReceive('getExitCode')->andReturn($exitCode);

        $this->app->bind(Process::class, fn ($app, $params) => $process);

        return $process;
    }

    public function testBulkPing(): void
    {
        $expected = [
            '192.168.1.4' => [0],
            'hostname' => [1],
            'invalid:characters!' => [2],
            '1.1.1.1' => [0],
        ];
        $hosts = array_keys($expected);

        $process = \Mockery::mock(Process::class);
        $process->shouldReceive('setTimeout')->with(LibrenmsConfig::get('rrd.step', 300) * 2);
        $process->shouldReceive('setInput')->with(implode("\n", $hosts) . "\n");
        $process->shouldReceive('getCommandLine');
        $process->shouldReceive('run')->withArgs(function ($callback): bool {
            // simulate incremental output (not always one full line per callback)
            call_user_func($callback, Process::ERR, "ICMP unreachable\n"); // this line should be ignored
            call_user_func($callback, Process::ERR, "192.168.1.4 is alive\nhostname is unreachable\n");
            call_user_func($callback, Process::ERR, "invalid:characters!: Name or service not known\n\n1.1.1.1 is alive\n");

            return true;
        });

        $this->app->bind(Process::class, fn ($app, $params) => $process);

        // make call
        $calls = 0;
        app()->make(Fping::class)->bulkPing($hosts, function ($response) use ($expected, &$calls): void {
            $calls++;

            $this->assertArrayHasKey($response->host, $expected);
            $current = $expected[$response->host];

            $this->assertSame($current[0], $response->getExitCode()->value);
        });

        $this->assertSame(count($expected), $calls);
    }

    public function testMtuSuccess(): void
    {
        $process = $this->mockFpingProcess('', 0);
        $process->shouldReceive('disableOutput')->once();
        $process->shouldReceive('isSuccessful')->once()->andReturn(true);

        $result = app()->make(Fping::class)->testMtu('192.168.1.3', 1500);
        $this->assertTrue($result);
    }

    public function testMtuFailure(): void
    {
        $process = $this->mockFpingProcess('', 1);
        $process->shouldReceive('disableOutput')->once();
        $process->shouldReceive('isSuccessful')->once()->andReturn(false);

        $result = app()->make(Fping::class)->testMtu('192.168.1.3', 1500);
        $this->assertFalse($result);
    }

    public function testPingCommandWithAddressFamilies(): void
    {
        config(['librenms.binaries.fping6' => '/nonexistent']);

        $capturedCommands = [];
        $this->app->bind(Process::class, function ($app, $params) use (&$capturedCommands) {
            $capturedCommands[] = $params['command'];
            $process = \Mockery::mock(Process::class);
            $process->shouldReceive('getCommandLine', 'run');
            $process->shouldReceive('getErrorOutput')->andReturn("192.168.1.3 : xmt/rcv/%loss = 3/3/0%, min/avg/max = 0.62/0.71/0.93\n");
            $process->shouldReceive('getExitCode')->andReturn(0);

            return $process;
        });

        // Default (null address family) -> no -4 or -6
        app()->make(Fping::class)->ping('192.168.1.3');
        $this->assertNotContains('-4', $capturedCommands[0]);
        $this->assertNotContains('-6', $capturedCommands[0]);

        // IPv4 -> includes -4
        app()->make(Fping::class)->ping('192.168.1.3', AddressFamily::IPv4);
        $this->assertContains('-4', $capturedCommands[1]);
        $this->assertNotContains('-6', $capturedCommands[1]);

        // IPv6 -> includes -6
        app()->make(Fping::class)->ping('2001:db8::1', AddressFamily::IPv6);
        $this->assertContains('-6', $capturedCommands[2]);
        $this->assertNotContains('-4', $capturedCommands[2]);
    }

    public function testMtuCommandWithAddressFamilies(): void
    {
        config(['librenms.binaries.fping6' => '/nonexistent']);

        $capturedCommands = [];
        $this->app->bind(Process::class, function ($app, $params) use (&$capturedCommands) {
            $capturedCommands[] = $params['command'];
            $process = \Mockery::mock(Process::class);
            $process->shouldReceive('getCommandLine', 'run', 'disableOutput');
            $process->shouldReceive('isSuccessful')->andReturn(true);

            return $process;
        });

        // Default (null address family) -> no -4 or -6
        app()->make(Fping::class)->testMtu('192.168.1.3', 1500);
        $this->assertNotContains('-4', $capturedCommands[0]);
        $this->assertNotContains('-6', $capturedCommands[0]);

        // IPv4 -> includes -4
        app()->make(Fping::class)->testMtu('192.168.1.3', 1500, AddressFamily::IPv4);
        $this->assertContains('-4', $capturedCommands[1]);

        // IPv6 -> includes -6
        app()->make(Fping::class)->testMtu('2001:db8::1', 1500, AddressFamily::IPv6);
        $this->assertContains('-6', $capturedCommands[2]);
    }

    /**
     * @return array<string, array<int, bool>>
     */
    public static function fping6Configurations(): array
    {
        return [
            'symlink to dual-stack binary' => [true],
            'separate IPv4 and IPv6 binaries' => [false],
        ];
    }

    #[DataProvider('fping6Configurations')]
    public function testCommandsWithFping6(bool $symlink): void
    {
        $fping = tempnam(sys_get_temp_dir(), 'fping-');
        $this->assertIsString($fping);
        $fping6 = $fping . '6';

        try {
            $this->assertTrue($symlink ? symlink($fping, $fping6) : touch($fping6));
            $binaries = \Mockery::mock(Binaries::class);
            $binaries->shouldReceive('path')->with('fping')->andReturn($fping);
            $binaries->shouldReceive('find')->with('fping6')->andReturn($fping6);

            $capturedCommands = [];
            $this->app->bind(Process::class, function ($app, $params) use (&$capturedCommands) {
                $capturedCommands[] = $params['command'];
                $process = \Mockery::mock(Process::class);
                $process->shouldReceive('getCommandLine', 'run', 'disableOutput');
                $process->shouldReceive('getErrorOutput')->andReturn("dual-stack.example : xmt/rcv/%loss = 3/3/0%, min/avg/max = 0.62/0.71/0.93\n");
                $process->shouldReceive('getExitCode')->andReturn(0);
                $process->shouldReceive('isSuccessful')->andReturn(true);

                return $process;
            });

            $source = new Fping($binaries);
            foreach ([null, AddressFamily::IPv4, AddressFamily::IPv6] as $family) {
                $source->ping('dual-stack.example', $family);
                $source->testMtu('dual-stack.example', 1500, $family);
            }

            foreach ([0, 1] as $index) {
                $auto = $capturedCommands[$index];
                $ipv4 = $capturedCommands[$index + 2];
                $ipv6 = $capturedCommands[$index + 4];

                $this->assertSame($fping, $auto[0]);
                $this->assertNotContains('-4', $auto);
                $this->assertNotContains('-6', $auto);

                $this->assertSame($fping, $ipv4[0]);
                $this->assertSame($symlink, in_array('-4', $ipv4, true));
                $this->assertNotContains('-6', $ipv4);

                $this->assertSame($symlink ? $fping : $fping6, $ipv6[0]);
                $this->assertSame($symlink, in_array('-6', $ipv6, true));
                $this->assertNotContains('-4', $ipv6);
            }
        } finally {
            if (file_exists($fping6) || is_link($fping6)) {
                unlink($fping6);
            }
            unlink($fping);
        }
    }

    public function testOutputBufferChunks(): void
    {
        $buffer = new FpingOutputBuffer;
        $hosts = fn (array $responses): array => array_map(fn (FpingResponse $response): array => [$response->host, $response->isAlive()], $responses);

        $this->assertSame([], $buffer->push(Process::OUT, '192.0.2.1 is al'));
        $this->assertSame([], $buffer->push(Process::ERR, "ICMP Host Unreachable from 192.0.2.254\n"), 'unrelated lines are ignored');
        $this->assertSame([['192.0.2.1', true], ['192.0.2.2', false]], $hosts($buffer->push(Process::OUT, "ive\n192.0.2.2 is unreachable\n192.0.2.3 is alive")));
        $this->assertSame([['192.0.2.3', true]], $hosts($buffer->flush()), 'the last line has no newline');
        $this->assertSame([], $buffer->flush());
    }
}
