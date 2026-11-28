<?php

namespace LibreNMS\Polling\Method\DataSources;

use App\Models\Device;
use App\Models\Sensor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LibreNMS\Data\Source\BmcSnmp;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Discovery\SensorYamlDiscoveryDefinition;
use LibreNMS\Discovery\YamlDiscoveryDefinition;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Enum\SnmpQuickPrint;
use LibreNMS\Enum\SnmpStringOutput;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Discovery\SensorsDiscovery;
use LibreNMS\Interfaces\Polling\SensorsPolling;
use LibreNMS\Polling\Method\Config\BmcConfig;
use LibreNMS\Polling\Method\ProbeResult;
use Symfony\Component\Yaml\Yaml;

/**
 * Sensors of the BMC or iDRAC, discovered from the yaml of the BMC's os, which the check detected.
 * Discovery and polling query the BMC at its own address with the SNMP settings of the host.
 */
final readonly class BmcDataSource implements SensorsDiscovery, SensorsPolling
{
    public function __construct(
        private Device $device,
        private BmcConfig $config,
        private ProbeResult $result,
    ) {
    }

    private function bmcOs(): string
    {
        return (string) $this->result->stat('bmc_os', 'generic');
    }

    private function bmcDevice(): Device
    {
        return BmcSnmp::device($this->device, $this->config, $this->bmcOs());
    }

    /**
     * @return array<string, array{data?: list<array<string, mixed>>, options?: array{divisor?: int|string, multiplier?: int|string}}>
     */
    private function sensorsYaml(): array
    {
        $file = resource_path('definitions/os_discovery/' . $this->bmcOs() . '.yaml');

        if (! is_file($file)) {
            return [];
        }

        return Yaml::parseFile($file)['modules']['sensors'] ?? [];
    }

    /**
     * @param  list<SensorType>  $types
     * @return Collection<int, Sensor>
     *
     * @throws SnmpConnectionException
     */
    public function discoverSensors(array $types): Collection
    {
        $yaml = $this->sensorsYaml();
        $sensors = new Collection;

        $sections = [];
        foreach ($types as $type) {
            if (! empty($yaml[$type->value]['data'])) {
                $sections[$type->value] = $yaml[$type->value];
            }
        }

        if (empty($sections)) {
            return $sensors;
        }

        // items may use data walked for other items and sensor classes
        $walked = YamlDiscoveryDefinition::walkAll($sections, [], $this->bmcDevice());

        foreach ($types as $type) {
            $section = $sections[$type->value] ?? null;
            if ($section === null) {
                continue;
            }

            // the value of an item defaults to its oid
            $section['data'] = array_map(fn (array $item) => isset($item['oid']) ? $item + ['value' => $item['oid']] : $item, $section['data']);

            $sensors = $sensors->merge((new SensorYamlDiscoveryDefinition($type, $section['options'] ?? [])->discover($section, [
                'poller_type' => 'bmc',
                'sensor_class' => $type->value,
                'sensor_type' => $this->bmcOs(),
            ], $walked)));
        }

        return $sensors;
    }

    /**
     * @param  EloquentCollection<int, Sensor>  $sensors
     * @return array<int, int|float|string>
     *
     * @throws SnmpConnectionException
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $oids = $sensors->pluck('sensor_oid')->filter()->unique()->values()->all();
        if (empty($oids)) {
            return [];
        }

        $data = \SnmpQuery::device($this->bmcDevice())->options(new SnmpQueryOptions(
            oidFormat: SnmpOidOutput::Numeric,
            numericEnums: true,
            numericTimeticks: true,
            printUnits: false,
            stringFormat: SnmpStringOutput::Ascii,
            quickPrint: SnmpQuickPrint::Equals,
        ))->get($oids)->throwIfConnectionError()->values();

        $values = [];

        foreach ($sensors as $sensor) {
            $value = $data[$sensor->sensor_oid] ?? $data[$sensor->sensor_oid . '.0'] ?? null;
            if ($value !== null) {
                $values[$sensor->sensor_id] = trim(str_replace('"', '', (string) $value));
            }
        }

        return $values;
    }
}
