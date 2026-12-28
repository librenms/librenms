<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use LibreNMS\Data\Source\Icmp\Ping;
use LibreNMS\Enum\AddressFamily;
use LibreNMS\Enum\MtuFragOption;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

#[RequiresOperatingSystemFamily('Linux')]
final class PingTest extends TestCase
{
    /**
     * @param  list<string>  $expected
     */
    #[TestWith([MtuFragOption::Default, null, ['-c', '1', '-s', '1472', '-w', '4', '192.0.2.1']])]
    #[TestWith([MtuFragOption::PMTU, AddressFamily::IPv4, ['-c', '1', '-s', '1472', '-w', '4', '-4', '-M', 'want', '192.0.2.1']])]
    #[TestWith([MtuFragOption::Allow, AddressFamily::IPv4, ['-c', '1', '-s', '1472', '-w', '4', '-4', '-M', 'dont', '192.0.2.1']])]
    #[TestWith([MtuFragOption::Deny, AddressFamily::IPv6, ['-c', '1', '-s', '1452', '-w', '4', '-6', '-M', 'do', '192.0.2.1']])]
    public function testMtuCommand(MtuFragOption $fragmentation, ?AddressFamily $addressFamily, array $expected): void
    {
        $command = [];
        $this->app->bind(Process::class, function ($app, array $params) use (&$command): Process {
            $command = $params['command'];
            $process = Mockery::mock(Process::class);
            $process->shouldReceive('disableOutput', 'run');
            $process->shouldReceive('isSuccessful')->andReturn(false);

            return $process;
        });

        $this->assertFalse(app(Ping::class)->testMtu('192.0.2.1', 1500, $fragmentation, $addressFamily));
        $this->assertSame($expected, array_slice($command, 1));
    }
}
