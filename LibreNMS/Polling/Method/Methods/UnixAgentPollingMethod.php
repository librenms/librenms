<?php

namespace LibreNMS\Polling\Method\Methods;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use Illuminate\Support\Facades\Log;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\Config\UnixAgentConfig;
use LibreNMS\Polling\Method\DataSources\UnixAgentDataSource;
use LibreNMS\Polling\Method\Definitions\UnixAgentDefinition;
use LibreNMS\Polling\Method\ProbeResult;
use LibreNMS\Util\Rewrite;

/**
 * @extends PollingMethod<UnixAgentConfig>
 */
final class UnixAgentPollingMethod extends PollingMethod
{
    /**
     * @param  string|null  $recordedOutput  agent output to use instead of connecting, for test fixtures (tests/unix-agent)
     */
    public function __construct(
        private readonly ?string $recordedOutput = null,
    ) {
    }

    /**
     * Use an agent output recorded from a device, like `nc <host> 6556 > tests/unix-agent/<os>_<variant>.txt`.
     */
    public static function recorded(string $file): self
    {
        return new self((string) file_get_contents($file));
    }

    public function definition(): UnixAgentDefinition
    {
        return new UnixAgentDefinition;
    }

    public function defaultAffectsAvailability(): bool
    {
        return false;
    }

    /**
     * @return array{use_localhost: bool, port: int, timeout: int}
     */
    public function defaults(?Device $device = null): array
    {
        return [
            'use_localhost' => false,
            'port' => (int) LibrenmsConfig::get('unix-agent.port', 6556),
            'timeout' => (int) LibrenmsConfig::get('unix-agent.connection-timeout', 10),
        ];
    }

    public function config(Device $device, ?DevicePollingMethod $deviceMethod = null): UnixAgentConfig
    {
        $settings = ($deviceMethod->settings ?? []) + $this->defaults($device);

        return new UnixAgentConfig(
            port: $settings['port'],
            timeout: $settings['timeout'],
            useLocalhost: $settings['use_localhost'],
        );
    }

    public function dataSourceClass(): string
    {
        return UnixAgentDataSource::class;
    }

    public function dataSource(Device $device, PollingMethodConfig $config, ProbeResult $result): UnixAgentDataSource
    {
        return new UnixAgentDataSource($result);
    }

    /**
     * Connecting runs the whole agent, so the check fetches its output for the unix-agent module (output and time stats).
     */
    public function probe(Device $device, PollingMethodConfig $config): ProbeResult
    {
        assert($config instanceof UnixAgentConfig);

        $stats = ['port' => $config->port, 'timeout' => $config->timeout];

        if ($this->recordedOutput !== null) {
            return ProbeResult::success($stats + ['output' => $this->recordedOutput, 'time' => 0]);
        }

        $start = microtime(true);
        $hostname = $config->useLocalhost ? '127.0.0.1' : $device->pollerTarget();

        try {
            $socket = @fsockopen(Rewrite::addIpv6Brackets($hostname), $config->port, $errno, $errstr, $config->timeout);
        } catch (\ErrorException $errorException) {
            return ProbeResult::failure($stats, $errorException->getMessage()); // usually connection timed out
        }

        if (! $socket) {
            return ProbeResult::failure($stats, $errstr ?: null);
        }

        stream_set_timeout($socket, (int) LibrenmsConfig::get('unix-agent.read-timeout'));

        $output = '';
        $info = stream_get_meta_data($socket);
        while (! feof($socket) && ! $info['timed_out']) {
            $output .= fgets($socket, 128);
            $info = stream_get_meta_data($socket);
        }
        fclose($socket);

        if ($info['timed_out']) {
            Log::error("Connection to UNIX agent timed out during fetch on port $config->port");
        }

        return ProbeResult::success($stats + [
            'output' => $output,
            'time' => round((microtime(true) - $start) * 1000),
            'timed_out' => (bool) $info['timed_out'],
        ]);
    }
}
