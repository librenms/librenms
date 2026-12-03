<?php

/**
 * SmokepingGenerateCommand.php
 *
 * CLI command to generate a smokeping configuration.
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
 * @copyright  2020 Adam Bishop
 * @author     Adam Bishop <adam@omega.org.uk>
 */

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Illuminate\Support\Collection;
use LibreNMS\Enum\AddressFamily;
use LibreNMS\Polling\Method\Methods\IcmpPollingMethod;
use LibreNMS\Polling\Method\Methods\SnmpPollingMethod;
use LibreNMS\Util\Binaries;
use Symfony\Component\Console\Input\InputOption;

class SmokepingGenerateCommand extends LnmsCommand
{
    protected $name = 'smokeping:generate';
    protected $dnsLookup = true;

    private $ip4count = 0;
    private $ip6count = 0;
    private $warnings = [];

    const IP4PROBE = 'lnmsFPing-';
    const IP6PROBE = 'lnmsFPing6-';

    // These entries are solely used to appease the smokeping config parser and serve no function
    const DEFAULTIP4PROBE = 'FPing';
    const DEFAULTIP6PROBE = 'FPing6';
    const DEFAULTPROBE = self::DEFAULTIP4PROBE;

    // Smokeping wants a colour for each slave, these are handed out in order and reused when they run out
    const SLAVECOLORS = ['e6194b', '3cb44b', '4363d8', 'f58231', '911eb4', '42d4f4', 'f032e6', '9a6324'];

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->setDescription(__('commands.smokeping:generate.description'));

        $this->addOption('probes', null, InputOption::VALUE_NONE);
        $this->addOption('targets', null, InputOption::VALUE_NONE);
        $this->addOption('slaves', null, InputOption::VALUE_NONE);
        $this->addOption('no-header', null, InputOption::VALUE_NONE);
        $this->addOption('single-process', null, InputOption::VALUE_NONE);
        $this->addOption('no-dns', null, InputOption::VALUE_NONE);
        $this->addOption('compat', null, InputOption::VALUE_NONE);
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(Binaries $binaries): int
    {
        if (! $this->validateOptions($binaries)) {
            return 1;
        }

        // the slave list comes from config alone, so it does not need any devices
        if ($this->option('slaves')) {
            return $this->buildSlavesConfiguration();
        }

        $devices = Device::isActive()->with(['pollingMethods'])->orderBy('type')->orderBy('hostname')->get();

        if (count($devices) < 1) {
            $this->error(__('commands.smokeping:generate.no-devices'));

            return 3;
        }

        if ($this->option('probes')) {
            return $this->buildProbesConfiguration($binaries);
        } elseif ($this->option('targets')) {
            return $this->buildTargetsConfiguration($devices);
        }

        return 2;
    }

    /**
     * Disable DNS lookups by the configuration builder
     *
     * @return bool
     */
    public function disableDNSLookup()
    {
        return $this->dnsLookup = false;
    }

    /**
     * Build and output the probe configuration
     *
     * @return int
     */
    public function buildProbesConfiguration(Binaries $binaries)
    {
        $probes = $this->assembleProbes(LibrenmsConfig::get('smokeping.probes'), $binaries);
        $header = $this->buildHeader($this->option('no-header'), $this->option('compat'));

        return $this->render($header, $probes);
    }

    /**
     * Build and output the target configuration
     *
     * @param  Collection<Device>  $devices
     * @return int
     */
    public function buildTargetsConfiguration(Collection $devices): int
    {
        // Take the devices array and build it into a hierarchical list
        $smokelist = [];
        $icmp = new IcmpPollingMethod;
        $snmp = new SnmpPollingMethod;
        foreach ($devices as $device) {
            $smokelist[$device->type][$device->hostname] = [
                'transport' => $this->deviceTransport($device, $icmp, $snmp),
                'displayname' => $device->display,
            ];
        }

        $targets = $this->buildTargets($smokelist, LibrenmsConfig::get('smokeping.probes'), $this->option('single-process'));
        $header = $this->buildHeader($this->option('no-header'), $this->option('compat'));

        return $this->render($header, $targets);
    }

    private function deviceTransport(Device $device, IcmpPollingMethod $icmp, SnmpPollingMethod $snmp): string
    {
        return match ($icmp->resolveAddressFamily($device)) {
            AddressFamily::IPv4 => 'udp',
            AddressFamily::IPv6 => 'udp6',
            default => $snmp->transport($device),
        };
    }

    /**
     * Build and output the slave configuration
     *
     * @return int
     */
    public function buildSlavesConfiguration(): int
    {
        $slaves = $this->buildSlaves(LibrenmsConfig::get('smokeping.slaves'), LibrenmsConfig::get('smokeping.slave_secrets'));

        if (empty($slaves)) {
            $this->error(__('commands.smokeping:generate.no-slaves'));

            return 4;
        }

        $header = $this->buildHeader($this->option('no-header'), false);

        return $this->render($header, $slaves);
    }

    /**
     * Determine if a list of slaves is needed, and write one if so
     *
     * @param  array  $slaves  Slave names, as the slaves report them to the master
     * @param  string  $secrets  Path to the master's slave secrets file
     * @return array
     */
    public function buildSlaves($slaves, $secrets)
    {
        $names = $this->slaveNames($slaves);

        if (empty($names)) {
            return [];
        }

        $lines = [];

        $lines[] = sprintf('secrets = %s', $this->cleanValue($secrets));
        $lines[] = '';

        $index = 0;

        foreach ($names as $name => $displayName) {
            $lines[] = sprintf('+ %s', $name);
            $lines[] = sprintf('  display_name = %s', $displayName);
            $lines[] = sprintf('  color = %s', self::SLAVECOLORS[$index++ % count(self::SLAVECOLORS)]);
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * Set a warning to be emitted
     *
     * @return void
     */
    public function setWarning($warning)
    {
        $this->warnings[] = sprintf('# %s', $warning);
    }

    /**
     * Bring together the probe lists
     *
     * @param  int  $probeCount  Number of processes to create
     * @param  Binaries  $binaries
     * @return array
     */
    public function assembleProbes($probeCount, Binaries $binaries)
    {
        if ($probeCount < 1) {
            return [];
        }

        return array_merge(
            $this->buildProbes('FPing', self::DEFAULTIP4PROBE, self::IP4PROBE, $binaries->path('fping'), $probeCount),
            $this->buildProbes('FPing6', self::DEFAULTIP6PROBE, self::IP6PROBE, $binaries->find('fping6') ?? $binaries->path('fping'), $probeCount)
        );
    }

    /**
     * Determine if a list of probes is needed, and write one if so
     *
     * @param  string  $module  The smokeping module to use for this probe (FPing or FPing6, typically)
     * @param  string  $defaultProbe  A default probe, needed by the smokeping configuration parser
     * @param  string  $probe  The first part of the probe name, e.g. 'lnmsFPing' or 'lnmsFPing6'
     * @param  string  $binary  Path to the relevant probe binary (i.e. the output of `which fping` or `which fping6`)
     * @param  int  $probeCount  Number of processes to create
     * @return array
     */
    public function buildProbes($module, $defaultProbe, $probe, $binary, $probeCount)
    {
        $lines = [];

        $lines[] = sprintf('+ %s', $module);
        $lines[] = sprintf('  binary = %s', $binary);
        $lines[] = '  blazemode = true';
        $lines[] = sprintf('++ %s', $defaultProbe);

        for ($i = 0; $i < $probeCount; $i++) {
            $lines[] = sprintf('++ %s%s', $probe, $i);
        }

        $lines[] = '';

        return $lines;
    }

    /**
     * Generate a header to append to the smokeping configuration file
     *
     * @return array
     */
    public function buildHeader($noHeader, $compat)
    {
        $lines = [];

        if ($compat) {
            $lines[] = '';
            $lines[] = 'menu = Top';
            $lines[] = 'title = Network Latency Grapher';
            $lines[] = '';
        }

        if (! $noHeader) {
            $lines[] = sprintf('# %s', __('commands.smokeping:generate.header-first'));
            $lines[] = sprintf('# %s', __('commands.smokeping:generate.header-second'));
            $lines[] = sprintf('# %s', __('commands.smokeping:generate.header-third'));

            return array_merge($lines, $this->warnings, ['']);
        }

        return $lines;
    }

    /**
     * Determine if a list of targets is needed, and write one if so
     *
     * @param  array  $smokelist  A list of devices to create a a config block for
     * @return array
     */
    public function buildTargets($smokelist, $probeCount, $singleProcess)
    {
        $lines = [];
        $slaves = array_keys($this->slaveNames(LibrenmsConfig::get('smokeping.slaves')));

        foreach ($smokelist as $type => $devices) {
            if (empty($type)) {
                $type = 'Ungrouped';
            }

            $lines[] = sprintf('+ %s', $this->buildMenuEntry($type));
            $lines[] = sprintf('  menu = %s', $this->cleanValue($type));
            $lines[] = sprintf('  title = %s', $this->cleanValue($type));

            if (! empty($slaves)) {
                $lines[] = sprintf('  slaves = %s', implode(' ', $slaves));
            }

            $lines[] = '';

            $lines = array_merge($lines, $this->buildDevices($devices, $probeCount, $singleProcess, $slaves));
        }

        return $lines;
    }

    /**
     * Check arguments passed are sensible
     *
     * @return bool
     */
    private function validateOptions(Binaries $binaries)
    {
        if (! LibrenmsConfig::has('smokeping.probes')) {
            $this->error(__('commands.smokeping:generate.config-insufficient'));

            return false;
        }

        if (count(array_filter([$this->option('probes'), $this->option('targets'), $this->option('slaves')])) !== 1) {
            $this->error(__('commands.smokeping:generate.args-nonsense'));

            return false;
        }

        // only the probes contain the path to fping
        if ($this->option('probes') && $binaries->find('fping') === null) {
            $this->error(__('commands.smokeping:generate.no-fping'));

            return false;
        }

        if (LibrenmsConfig::get('smokeping.probes') < 1) {
            $this->error(__('commands.smokeping:generate.no-probes'));

            return false;
        }

        if ($this->option('compat') && ! $this->option('targets')) {
            $this->error(__('commands.smokeping:generate.args-nonsense'));

            return false;
        }

        if ($this->option('no-dns')) {
            $this->disableDNSLookup();
        }

        return true;
    }

    /**
     * Take config lines and output them to stdout
     *
     * @param  array  ...$blocks  Blocks of smokeping configuration arranged in arrays of strings
     * @return int
     */
    private function render(...$blocks)
    {
        foreach (array_merge(...$blocks) as $line) {
            $this->line($line);
        }

        return 0;
    }

    /**
     * Build the configuration for a set of devices inside a type block
     *
     * @param  array  $devices  A list of devices to create a a config block for
     * @param  array  $slaves  Slave section names inherited from the type block
     * @return array
     */
    private function buildDevices($devices, $probeCount, $singleProcess, $slaves = [])
    {
        $lines = [];

        foreach ($devices as $hostname => $config) {
            if (! $this->dnsLookup || $this->deviceIsResolvable($hostname)) {
                $lines[] = sprintf('++ %s', $this->buildMenuEntry($hostname));
                $lines[] = sprintf('   menu = %s', $this->cleanValue($config['displayname']));
                $lines[] = sprintf('   title = %s', $this->cleanValue($config['displayname']));

                // a slave does not need to measure the latency to itself
                if (in_array($this->buildMenuEntry($hostname), $slaves, true)) {
                    $lines[] = '   slaves =';
                }

                if (! $singleProcess) {
                    $lines[] = sprintf('   probe = %s', $this->balanceProbes($config['transport'], $probeCount));
                }

                $lines[] = sprintf('   host = %s', $this->cleanValue($hostname));
                $lines[] = '';
            }
        }

        return $lines;
    }

    /**
     * Smokeping refuses to load if it has an unresolvable host, so check for this
     *
     * @param  string  $hostname  Hostname to be checked
     * @return bool
     */
    private function deviceIsResolvable($hostname)
    {
        if (empty($hostname)) {
            return false;
        }
        // First we check for IP literals, then for a dns entry, finally for a hosts entry due to a PHP/libc limitation
        // We look for the hosts entry last (and separately) as this only works for v4 - v6 host entries won't be found
        if (filter_var($hostname, FILTER_VALIDATE_IP) || checkdnsrr($hostname, 'ANY') || is_array(gethostbynamel($hostname))) {
            return true;
        }

        $this->setWarning(sprintf('"%s" %s', $hostname, __('commands.smokeping:generate.dns-fail')));

        return false;
    }

    /**
     * Map the configured slave names to their smokeping section names. These use
     * the same encoding as targets, so Target~Slave.rrd decodes back to the
     * configured name, and from there to a device with that hostname if one exists.
     * Names that still contain characters smokeping rejects are left out with a warning.
     *
     * @param  array|null  $slaves
     * @return array<string, string> section name => configured name
     */
    private function slaveNames($slaves): array
    {
        $names = [];

        foreach ((array) $slaves as $slave) {
            $slave = trim($this->cleanValue($slave));

            if ($slave === '') {
                continue;
            }

            $name = $this->buildMenuEntry($slave);

            // smokeping only accepts letters, digits, - and _ in a slave section name
            if (! preg_match('/^[-_0-9a-zA-Z]+$/', $name)) {
                $this->setWarning(sprintf('"%s" %s', $slave, __('commands.smokeping:generate.slave-invalid')));

                continue;
            }

            $names[$name] = $slave;
        }

        return $names;
    }

    /**
     * Rewrite menu entries to a format that smokeping finds acceptable
     *
     * @param  string  $entry  The LibreNMS device hostname to rewrite
     * @return string
     */
    private function buildMenuEntry($entry)
    {
        return str_replace(['.', ' '], '_', $this->cleanValue($entry));
    }

    /**
     * Replace control characters (such as newlines) so a value cannot break out of its config line
     */
    private function cleanValue(?string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value);
    }

    /**
     * Select a probe to use deterministically.
     *
     * @param  string  $transport  The transport (udp or udp6) as per the device database entry
     * @return string
     */
    private function balanceProbes($transport, $probeCount)
    {
        if ($transport === 'udp' || $transport === 'tcp') {
            if ($probeCount === $this->ip4count) {
                $this->ip4count = 0;
            }

            return sprintf('%s%s', self::IP4PROBE, $this->ip4count++);
        }

        if ($probeCount === $this->ip6count) {
            $this->ip6count = 0;
        }

        return sprintf('%s%s', self::IP6PROBE, $this->ip6count++);
    }
}
