<?php

/*
 * Ping.php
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
 * @package    LibreNMS
 * @link       https://librenms.org
 * @copyright  2026 Steven Wilton
 * @author     Steven Wilton <swilton@fluentit.au>
 */

namespace LibreNMS\Data\Source\Icmp;

use LibreNMS\Enum\AddressFamily;
use LibreNMS\Enum\MtuFragOption;
use LibreNMS\Util\Binaries;
use Log;
use Symfony\Component\Process\Process;

class Ping
{
    private readonly string $ping_bin;

    public function __construct(Binaries $binaries)
    {
        $this->ping_bin = $binaries->path('ping');
    }

    /**
     * Test MTU by sending a ping with a specific payload size, fping cannot control fragmentation.
     *
     * @param  string  $host  hostname or ip
     * @param  int  $size  packet size in bytes (headers included)
     */
    public function testMtu(string $host, int $size, MtuFragOption $fragmentation, ?AddressFamily $address_family = null): bool
    {
        $headers = $address_family === AddressFamily::IPv6 ? 48 : 28;
        $bytes = $size > $headers ? $size - $headers : $size;

        $cmd = [$this->ping_bin, '-c', '1', '-s', (string) $bytes, '-w', '4'];

        if ($address_family !== null) {
            $cmd[] = $address_family === AddressFamily::IPv6 ? '-6' : '-4';
        }

        if (PHP_OS_FAMILY === 'BSD') {
            // BSD ping can only set the DF bit
            if ($fragmentation === MtuFragOption::Deny) {
                $cmd[] = '-D';
            }

            if ($address_family === AddressFamily::IPv6) {
                $cmd[] = '-u';
            }
        } else {
            $pmtudisc = match ($fragmentation) {
                MtuFragOption::Allow => 'dont',
                MtuFragOption::Deny => 'do',
                MtuFragOption::PMTU => 'want',
                MtuFragOption::Default => null,
            };

            if ($pmtudisc !== null) {
                array_push($cmd, '-M', $pmtudisc);
            }
        }

        $cmd[] = $host;

        Log::debug('[MTU] ' . implode(' ', $cmd));

        $process = app()->make(Process::class, ['command' => $cmd]);
        $process->disableOutput();
        $process->run();

        return $process->isSuccessful();
    }
}
