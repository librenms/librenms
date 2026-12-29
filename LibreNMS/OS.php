<?php

/**
 * OS.php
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
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS;

use App\Discovery\CustomSensors;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DeviceGraph;
use App\Models\Mempool;
use App\Models\Sensor;
use DeviceCache;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Device\WirelessSensor;
use LibreNMS\Discovery\DiscoversSensors;
use LibreNMS\Discovery\YamlDiscoveryDefinition;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\ProcessType;
use LibreNMS\Enum\SensorType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Enum\SnmpQuickPrint;
use LibreNMS\Enum\SnmpStringOutput;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Discovery\BgpPeerDiscovery;
use LibreNMS\Interfaces\Discovery\EntityPhysicalDiscovery;
use LibreNMS\Interfaces\Discovery\FdbTableDiscovery;
use LibreNMS\Interfaces\Discovery\Ipv4AddressDiscovery;
use LibreNMS\Interfaces\Discovery\Ipv6AddressDiscovery;
use LibreNMS\Interfaces\Discovery\MefDiscovery;
use LibreNMS\Interfaces\Discovery\MempoolsDiscovery;
use LibreNMS\Interfaces\Discovery\NeighborDiscovery;
use LibreNMS\Interfaces\Discovery\OSDiscovery;
use LibreNMS\Interfaces\Discovery\PackagesDiscovery;
use LibreNMS\Interfaces\Discovery\ProcessorDiscovery;
use LibreNMS\Interfaces\Discovery\SensorsDiscovery;
use LibreNMS\Interfaces\Discovery\StorageDiscovery;
use LibreNMS\Interfaces\Discovery\StpInstanceDiscovery;
use LibreNMS\Interfaces\Discovery\StpPortDiscovery;
use LibreNMS\Interfaces\Discovery\VlanDiscovery;
use LibreNMS\Interfaces\Discovery\VlanPortDiscovery;
use LibreNMS\Interfaces\Discovery\VrfDiscovery;
use LibreNMS\Interfaces\Discovery\VrfPortDiscovery;
use LibreNMS\Interfaces\Polling\MefPolling;
use LibreNMS\Interfaces\Polling\MempoolsPolling;
use LibreNMS\Interfaces\Polling\Netstats\IcmpNetstatsPolling;
use LibreNMS\Interfaces\Polling\Netstats\IpForwardNetstatsPolling;
use LibreNMS\Interfaces\Polling\Netstats\IpNetstatsPolling;
use LibreNMS\Interfaces\Polling\Netstats\SnmpNetstatsPolling;
use LibreNMS\Interfaces\Polling\Netstats\TcpNetstatsPolling;
use LibreNMS\Interfaces\Polling\Netstats\UdpNetstatsPolling;
use LibreNMS\Interfaces\Polling\SensorsPolling;
use LibreNMS\Interfaces\Polling\StpInstancePolling;
use LibreNMS\Interfaces\Polling\StpPortPolling;
use LibreNMS\OS\Generic;
use LibreNMS\OS\Traits\Bgp4Mib;
use LibreNMS\OS\Traits\BridgeMib;
use LibreNMS\OS\Traits\EntityMib;
use LibreNMS\OS\Traits\EntitySensorMib;
use LibreNMS\OS\Traits\HostResources;
use LibreNMS\OS\Traits\IpMib;
use LibreNMS\OS\Traits\LegacySensorDiscovery;
use LibreNMS\OS\Traits\LegacySensorPolling;
use LibreNMS\Interfaces\Polling\PortDataSource;
use LibreNMS\OS\Traits\IfMib;
use LibreNMS\OS\Traits\LldpMib;
use LibreNMS\OS\Traits\LmSensorsMib;
use LibreNMS\OS\Traits\MefUniEvcMib;
use LibreNMS\OS\Traits\MplsVpnMib;
use LibreNMS\OS\Traits\NetstatsPolling;
use LibreNMS\OS\Traits\QBridgeMib;
use LibreNMS\OS\Traits\UcdResources;
use LibreNMS\OS\Traits\UpsMib;
use LibreNMS\OS\Traits\YamlMempoolsDiscovery;
use LibreNMS\OS\Traits\YamlOSDiscovery;
use LibreNMS\OS\Traits\YamlProcessorDiscovery;
use LibreNMS\OS\Traits\YamlSensorDiscovery;
use LibreNMS\OS\Traits\YamlStorageDiscovery;
use LibreNMS\Polling\PerDeviceMethodResults;
use LibreNMS\Util\ModuleList;
use LibreNMS\Util\StringHelpers;
use ReflectionClass;
use Throwable;

class OS implements
    BgpPeerDiscovery,
    ProcessorDiscovery,
    OSDiscovery,
    SensorsDiscovery,
    SensorsPolling,
    MempoolsDiscovery,
    MempoolsPolling,
    PackagesDiscovery,
    StpInstanceDiscovery,
    StpPortDiscovery,
    EntityPhysicalDiscovery,
    FdbTableDiscovery,
    IcmpNetstatsPolling,
    Ipv4AddressDiscovery,
    Ipv6AddressDiscovery,
    NeighborDiscovery,
    PortDataSource,
    IpNetstatsPolling,
    IpForwardNetstatsPolling,
    MefDiscovery,
    MefPolling,
    SnmpNetstatsPolling,
    StorageDiscovery,
    StpInstancePolling,
    StpPortPolling,
    TcpNetstatsPolling,
    UdpNetstatsPolling,
    VlanDiscovery,
    VlanPortDiscovery,
    VrfDiscovery,
    VrfPortDiscovery
{
    use HostResources {
        HostResources::discoverProcessors as discoverHrProcessors;
        HostResources::discoverMempools as discoverHrMempools;
        HostResources::discoverStorage as discoverHrStorage;
    }
    use UcdResources {
        UcdResources::discoverProcessors as discoverUcdProcessors;
        UcdResources::discoverMempools as discoverUcdMempools;
        UcdResources::discoverStorage as discoverUcdStorage;
    }
    use YamlOSDiscovery;
    use YamlMempoolsDiscovery;
    use YamlProcessorDiscovery;
    use YamlStorageDiscovery;
    use YamlSensorDiscovery;
    use LegacySensorDiscovery;
    use LegacySensorPolling;
    use UpsMib;
    use LmSensorsMib;
    use NetstatsPolling;
    use Bgp4Mib;
    use BridgeMib;
    use EntityMib;
    use EntitySensorMib;
    use IfMib;
    use IpMib;
    use LldpMib;
    use MefUniEvcMib;
    use MplsVpnMib;
    use QBridgeMib;

    /**
     * @var float|null
     */
    public $stpTimeFactor; // for stp time quirks
    private ?array $device = null; // annoying use of references to make sure this is in sync with global $device variable
    private array $graphs; // stores device graphs
    private $cache; // data cache
    private ?PerDeviceMethodResults $methodResults = null;

    protected ?string $entityVendorTypeMib = null;

    /** @var array<class-string<OS>, array<string, DiscoversSensors>> */
    private static array $sensorDiscoveryMethods = [];

    /**
     * OS constructor. Not allowed to be created directly.  Use OS::make()
     *
     * @param  array<string, mixed>  $device
     */
    protected function __construct(array &$device)
    {
        $this->device = &$device;
        $this->graphs = [];
    }

    /**
     * Get the device array that owns this OS instance
     *
     * @return array
     */
    public function &getDeviceArray(): ?array
    {
        return $this->device;
    }

    /**
     * Get the device_id of the device that owns this OS instance
     */
    public function getDeviceId(): int
    {
        return (int) $this->device['device_id'];
    }

    /**
     * Get the Eloquent Device Model for the current device
     *
     * @return Device
     */
    public function getDevice()
    {
        return DeviceCache::get($this->getDeviceId());
    }

    /**
     * The polling method results of the current poll or discovery
     */
    public function getMethodResults(): PerDeviceMethodResults
    {
        return $this->methodResults ??= new PerDeviceMethodResults($this->getDevice());
    }

    public function setMethodResults(PerDeviceMethodResults $methodResults): void
    {
        $this->methodResults = $methodResults;
    }

    /**
     * The sources of a module's data for this device: the data sources of the polling methods,
     * then this OS when it implements the interface, most of its data is read with SNMP.
     *
     * @template T of object
     *
     * @param  class-string<T>  $interface
     * @return list<T>
     */
    public function dataSources(string $interface): array
    {
        $sources = $this->getMethodResults()->dataSources($interface);
        $os = $this->dataSource(PollingMethodType::Snmp, $interface);

        if ($os !== null) {
            $sources[] = $os;
        }

        return $sources;
    }

    /**
     * The source of a module's data from one polling method, for modules that prefer one method. SNMP data comes from this OS.
     * Null when the method is not available or does not have data for the interface.
     *
     * @template T of object
     *
     * @param  class-string<T>  $interface
     * @return T|null
     */
    public function dataSource(PollingMethodType $type, string $interface): ?object
    {
        if ($type !== PollingMethodType::Snmp) {
            return $this->getMethodResults()->dataSource($type, $interface);
        }

        return $this instanceof $interface && $this->getMethodResults()->isAvailable($type) ? $this : null;
    }

    /**
     * Enable a graph for this device
     *
     * @param  string  $name
     */
    public function enableGraph($name): void
    {
        $this->graphs[$name] = true;
    }

    public function persistGraphs(bool $cleanup = true): void
    {
        $device = $this->getDevice();
        $graphs = collect(array_keys($this->graphs));

        if ($cleanup) {
            // delete extra graphs
            $device->graphs->keyBy('graph')->collect()->except($graphs)->each->delete();
        }

        // create missing graphs
        $device->graphs()->saveMany($graphs->diff($device->graphs->pluck('graph'))->map(fn ($graph): DeviceGraph => new DeviceGraph(['graph' => $graph])));
    }

    /**
     * Snmpwalk the specified oid and return an array of the data indexed by the oid index.
     * If the data is cached, return the cached data.
     * DO NOT use numeric oids with this function! The snmp result must contain only one oid.
     *
     * @param  string  $oid  textual oid
     * @param  string  $mib  mib for this oid
     * @param  string  $snmpflags  snmpflags for this oid
     * @return array|null array indexed by the snmp index with the value as the data returned by snmp
     *
     * @deprecated Please use SnmpQuery instead
     */
    public function getCacheByIndex($oid, $mib = null, $snmpflags = '-OQUs')
    {
        if (Str::contains($oid, '.')) {
            echo "Error: don't use this with numeric oids!\n";

            return null;
        }

        if (! isset($this->cache['cache_oid'][$oid])) {
            $data = snmpwalk_cache_oid($this->getDeviceArray(), $oid, [], $mib, null, $snmpflags);
            $this->cache['cache_oid'][$oid] = array_map(current(...), $data);
        }

        return $this->cache['cache_oid'][$oid];
    }

    /**
     * Snmpwalk the specified oid table and return an array of the data indexed by the oid index.
     * If the data is cached, return the cached data.
     * DO NOT use numeric oids with this function! The snmp result must contain only one oid.
     *
     * @param  string  $oid  textual oid
     * @param  string  $mib  mib for this oid (optional)
     * @param  int  $depth  depth for snmpwalk_group (optional)
     * @return array|null array indexed by the snmp index with the value as the data returned by snmp
     *
     * @deprecated Use SnmpQuery
     */
    public function getCacheTable($oid, $mib = null, $depth = 1)
    {
        if (Str::contains($oid, '.')) {
            echo "Error: don't use this with numeric oids!\n";

            return null;
        }

        $this->cache['group'][$depth][$oid] ??= snmpwalk_group($this->getDeviceArray(), $oid, $mib, $depth);

        return $this->cache['group'][$depth][$oid];
    }

    /**
     * Check if an OID has been cached
     *
     * @param  string  $oid
     *
     * @deprecated Only applies to getCacheByIndex(), use SnmpQuery::cache() instead
     */
    public function isCached($oid): bool
    {
        return isset($this->cache['cache_oid'][$oid]);
    }

    /**
     * OS Factory, returns an instance of the OS for this device
     * If no specific OS is found, Try the OS group.
     * Otherwise, returns Generic
     *
     * @param  array<string, mixed>  $device
     *
     * @param-out  array  $device
     */
    public static function make(array &$device): self
    {
        if (isset($device['os'])) {
            // Populate os_group
            $device['os_group'] = LibrenmsConfig::get("os.{$device['os']}.group");

            $class = StringHelpers::toClass($device['os'], 'LibreNMS\\OS\\');
            d_echo('Attempting to initialize OS: ' . $device['os'] . PHP_EOL);
            if (class_exists($class)) {
                d_echo("OS initialized: $class\n");

                return new $class($device);
            }

            // If not a specific OS, check for a group one.
            if ($os_group = LibrenmsConfig::get("os.{$device['os']}.group")) {
                $class = StringHelpers::toClass($os_group, 'LibreNMS\\OS\\Shared\\');
                d_echo("Attempting to initialize Group OS: $os_group\n");
                if (class_exists($class)) {
                    d_echo("OS initialized: $class\n");

                    return new $class($device);
                }
            }
        }

        d_echo("OS initialized as Generic ({$device['os']})\n");

        return new Generic($device);
    }

    public function getName()
    {
        if (isset($this->device['os'])) {
            return $this->device['os'];
        }

        $rf = new ReflectionClass($this);
        $name = $rf->getShortName();
        preg_match_all('/[A-Z][a-z]*/', $name, $segments);

        return implode('-', array_map(strtolower(...), $segments[0]));
    }

    /**
     * Poll a channel based OID, but return data in MHz
     *
     * @param  array  $sensors
     * @param  callable  $callback  Function to modify the value before converting it to a frequency
     */
    protected function pollWirelessChannelAsFrequency($sensors, $callback = null): array
    {
        if (empty($sensors)) {
            return [];
        }

        $oids = [];
        foreach ($sensors as $sensor) {
            $oids[$sensor['sensor_id']] = current($sensor['sensor_oids']);
        }

        $snmp_data = snmp_get_multi_oid($this->getDeviceArray(), $oids);

        $data = [];
        foreach ($oids as $id => $oid) {
            if (isset($snmp_data[$oid])) {
                if (isset($callback)) {
                    $channel = call_user_func($callback, $snmp_data[$oid]);
                } else {
                    $channel = $snmp_data[$oid];
                }

                $data[$id] = WirelessSensor::channelToFrequency($channel);
            }
        }

        return $data;
    }

    /**
     * Fill version, serial and hardware from the ENTITY-MIB chassis entry
     * when OS specific discovery did not set them.
     */
    public function discoverEntityMibOS(): void
    {
        $device = $this->getDevice();

        // fields defined in the os discovery yaml belong to the OS, even if it found no value or is set to null
        $osYaml = $this->getDiscovery('os');
        $missing = array_filter([
            'version' => 'entPhysicalSoftwareRev',
            'serial' => 'entPhysicalSerialNum',
            'hardware' => 'entPhysicalModelName',
        ], fn ($field): bool => ! array_key_exists($field, $osYaml) && in_array($device->{$field}, [null, ''], true), ARRAY_FILTER_USE_KEY);

        if ($missing === [] || ! (new ModuleList)->moduleStatus(ProcessType::Discovery, 'entity-physical', $device)->isEnabled()) {
            return;
        }

        // the walk is cached and reused by the entity-physical module, which runs after this one
        $response = $this->entPhysicalTable();

        // without the containment data a nested chassis could be picked, skip on a timeout
        if ($response->hasConnectionError()) {
            return;
        }

        // find the chassis, it is not always at index 1
        $entities = $response->table(1);

        $chassis = array_filter($entities, fn (array $entity): bool => ($entity['entPhysicalClass'] ?? null) === 'chassis');

        // prefer a top level chassis, then the lowest index stack member
        // other chassis entries are often line cards in a slot, not the device
        // some agents do not return entPhysicalContainedIn, treat a missing value as top level
        $candidates = array_filter($chassis, fn (array $entity): bool => ! isset($entity['entPhysicalContainedIn']) || $entity['entPhysicalContainedIn'] == 0)
            ?: array_filter($chassis, fn (array $entity): bool => ($entities[$entity['entPhysicalContainedIn'] ?? 0]['entPhysicalClass'] ?? null) === 'stack');
        if ($candidates === []) {
            return;
        }

        $index = min(array_keys($candidates));

        foreach ($missing as $field => $column) {
            $value = trim((string) ($entities[$index][$column] ?? ''));
            // skip junk: binary (hex dumped, has control characters) or no letters or numbers (such as ".")
            if (preg_match('/^[^\p{Cc}]*[\p{L}\p{N}][^\p{Cc}]*$/u', $value)) {
                $device->{$field} = $value;
            }
        }
    }

    /**
     * Returns a Collection of Processor models that have been discovered
     *
     * @return Collection<int, \App\Models\Processor>
     */
    public function discoverProcessors(): Collection
    {
        $processors = $this->discoverYamlProcessors();
        if ($processors->isNotEmpty()) {
            return $processors;
        }

        $processors = $this->discoverHrProcessors();
        if ($processors->isNotEmpty()) {
            return collect($processors);
        }

        return $this->discoverUcdProcessors();
    }

    public function discoverMempools()
    {
        if ($this->hasYamlDiscovery('mempools')) {
            return $this->discoverYamlMempools();
        }

        $mempools = $this->discoverHrMempools();
        if ($mempools->isNotEmpty()) {
            return $mempools;
        }

        return $this->discoverUcdMempools();
    }

    /**
     * Read the OIDs set when the mempools were discovered.
     */
    public function pollMempools(EloquentCollection $mempools): EloquentCollection
    {
        $oids = $mempools->map->only(['mempool_perc_oid', 'mempool_used_oid', 'mempool_free_oid', 'mempool_total_oid'])
            ->flatten()->filter()->unique()->values()->all();

        if (empty($oids)) {
            return $mempools;
        }

        $data = \SnmpQuery::numeric()->get($oids)->values();

        return $mempools->each(function (Mempool $mempool) use ($data): void {
            $mempool->fillUsage(
                $data[(string) $mempool->mempool_used_oid] ?? null,
                $data[(string) $mempool->mempool_total_oid] ?? null,
                $data[(string) $mempool->mempool_free_oid] ?? null,
                $data[(string) $mempool->mempool_perc_oid] ?? null
            );
        });
    }

    public function discoverStorage(): Collection
    {
        if ($this->hasYamlDiscovery('storage')) {
            $storage = $this->discoverYamlStorage();
            if ($storage->isNotEmpty()) {
                return $storage;
            }
        }

        $storage = $this->discoverHrStorage();
        if ($storage->isNotEmpty()) {
            return $storage;
        }

        return $this->discoverUcdStorage();
    }

    /**
     * Sensors from the methods that have the DiscoversSensors attribute and one of the given classes, those of parent classes first,
     * then the legacy includes, the yaml sensors and the custom OIDs of the device. A sensor replaces earlier sensors of the same class, type and index.
     * Each sensor is tagged with its source, a source that fails returns its existing sensors so they are kept.
     *
     * @param  list<SensorType>  $types
     * @return Collection<int, Sensor>
     */
    public function discoverSensors(array $types): Collection
    {
        $sensors = new Collection;

        foreach (self::sensorDiscoveryMethods(static::class) as $method => $attribute) {
            $sourceTypes = array_values(array_filter($attribute->types ?: $types, fn (SensorType $type): bool => in_array($type, $types, true)));
            if ($sourceTypes === []) {
                continue;
            }

            foreach ($this->discoverSensorSource($attribute->source, $sourceTypes, $this->{$method}(...)) as $sensor) {
                if ($attribute->types === [] || in_array(SensorType::tryFrom((string) $sensor->sensor_class), $attribute->types, true)) {
                    $sensors->push($sensor);
                } else {
                    Log::error("$method() returned a $sensor->sensor_class sensor, which its DiscoversSensors attribute does not list");
                }
            }
        }

        return $sensors
            ->merge($this->discoverSensorSource('legacy', $types, fn (): Collection => $this->discoverLegacySensors($types)))
            ->merge($this->discoverSensorSource('yaml', $types, fn (): Collection => $this->discoverYamlSensors($types)))
            ->merge($this->discoverSensorSource(CustomSensors::SOURCE, $types, $this->discoverCustomSensors(...)));
    }

    /**
     * @return Collection<int, Sensor>
     */
    protected function discoverCustomSensors(): Collection
    {
        return new CustomSensors($this->getDevice())->discover();
    }

    /**
     * The sensors of a source tagged with its name. A source throws when its data would be partial, such as a walk that
     * timed out, then its existing sensors are returned instead, along with the legacy and untagged sensors of its classes,
     * those may be its sensors from before it was converted from a legacy include or before sensors had a source.
     *
     * @param  list<SensorType>  $types
     * @param  callable(): Collection<int, Sensor>  $discover
     * @return Collection<int, Sensor>
     */
    private function discoverSensorSource(string $source, array $types, callable $discover): Collection
    {
        try {
            return $discover()->each(fn (Sensor $sensor): string => $sensor->sensor_source = $source);
        } catch (SnmpConnectionException $e) {
            Log::warning("Device did not answer sensor source $source, keeping its sensors: " . $e->getMessage());
        } catch (Throwable $e) {
            Log::error("Sensor source $source failed, keeping its sensors: " . class_basename($e) . ' ' . $e->getMessage());
            report($e);
        }

        return $this->getDevice()->sensors()->with('translations')
            ->where('poller_type', 'snmp')
            ->whereIn('sensor_class', array_map(fn (SensorType $type) => $type->value, $types))
            ->where(fn ($query) => $query->whereIn('sensor_source', [$source, 'legacy'])->orWhereNull('sensor_source'))
            ->get()->toBase();
    }

    /**
     * The methods of the class that have the DiscoversSensors attribute, the methods of parent classes first.
     *
     * @param  class-string<OS>  $class
     * @return array<string, DiscoversSensors>
     */
    private static function sensorDiscoveryMethods(string $class): array
    {
        if (isset(self::$sensorDiscoveryMethods[$class])) {
            return self::$sensorDiscoveryMethods[$class];
        }

        $parent = get_parent_class($class);
        $methods = $parent ? self::sensorDiscoveryMethods($parent) : [];

        foreach (new ReflectionClass($class)->getMethods() as $method) {
            $attribute = $method->getAttributes(DiscoversSensors::class)[0] ?? null;
            if ($attribute !== null) {
                $methods[$method->getName()] = $attribute->newInstance();
            }
        }

        return self::$sensorDiscoveryMethods[$class] = $methods;
    }

    /**
     * The legacy pre-cache data is available to the yaml until the pre-cache includes are converted.
     */
    protected function walkSensorYaml(array $yaml): array
    {
        return $this->legacySensorPreCache() + YamlDiscoveryDefinition::walkAll($yaml, $this->yamlOids());
    }

    /**
     * @throws SnmpConnectionException when the device did not answer
     */
    public function pollSensors(EloquentCollection $sensors): array
    {
        $data = $this->getSensorOids($sensors);

        return $this->pollLegacySensors($sensors, $this->sensorValues($sensors, $data), $data);
    }

    /**
     * Custom OIDs are recorded as the user defined them, without the adjustments an OS makes to its own sensors
     *
     * @param  EloquentCollection<int, Sensor>  $sensors
     * @return array<int, string> raw values by sensor_id
     *
     * @throws SnmpConnectionException when the device did not answer
     */
    public function pollCustomSensors(EloquentCollection $sensors): array
    {
        return $this->sensorValues($sensors, $this->getSensorOids($sensors));
    }

    /**
     * @param  EloquentCollection<int, Sensor>  $sensors
     * @return array<string, mixed> values by oid
     *
     * @throws SnmpConnectionException when the device did not answer
     */
    private function getSensorOids(EloquentCollection $sensors): array
    {
        $oids = $sensors->pluck('sensor_oid')->filter()->unique()->values()->all();
        if (empty($oids)) {
            return [];
        }

        return \SnmpQuery::options(new SnmpQueryOptions(
            oidFormat: SnmpOidOutput::Numeric,
            numericEnums: true,
            numericTimeticks: true,
            printUnits: false,
            stringFormat: SnmpStringOutput::Ascii, // strings as ascii, some devices end numbers with a null byte
            quickPrint: SnmpQuickPrint::Equals,
        ))->get($oids)->throwIfConnectionError()->values();
    }

    /**
     * Some devices answer for the oid with .0 appended
     *
     * @param  EloquentCollection<int, Sensor>  $sensors
     * @param  array<string, mixed>  $data
     * @return array<int, string> raw values by sensor_id
     */
    private function sensorValues(EloquentCollection $sensors, array $data): array
    {
        $values = [];

        foreach ($sensors as $sensor) {
            $value = $data[$sensor->sensor_oid] ?? $data["$sensor->sensor_oid.0"] ?? null;
            if ($value !== null) {
                $values[$sensor->sensor_id] = trim(str_replace('"', '', (string) $value));
            }
        }

        return $values;
    }

    public function getDiscovery($module = null)
    {
        if (! array_key_exists('dynamic_discovery', $this->device)) {
            $file = resource_path('definitions/os_discovery/' . $this->getName() . '.yaml');
            if (file_exists($file)) {
                $this->device['dynamic_discovery'] = \Symfony\Component\Yaml\Yaml::parse(file_get_contents($file));
            }
        }

        if ($module) {
            return $this->device['dynamic_discovery']['modules'][$module] ?? [];
        }

        return $this->device['dynamic_discovery'] ?? [];
    }

    public function hasYamlDiscovery(?string $module = null): bool
    {
        return $module ? isset($this->getDiscovery()['modules'][$module]) : ! empty($this->getDiscovery());
    }

    /**
     * Most devices support LLDP. OS that support other protocols should merge their neighbors in.
     *
     * @inheritDoc
     */
    public function discoverNeighbors(): Collection
    {
        return $this->discoverLldpNeighbors();
    }

    public function discoverVlans(): Collection
    {
        $vlans = $this->discoverIetfQBridgeMibVlans();
        if ($vlans->isNotEmpty()) {
            return $vlans;
        }

        return $this->discoverIeeeQBridgeMibVlans();
    }

    /**
     * @inheritDoc
     */
    public function discoverVlanPorts(Collection $vlans): Collection
    {
        $vlans = $this->discoverIetfQBridgeMibPorts();
        if ($vlans->isNotEmpty()) {
            return $vlans;
        }

        return $this->discoverIeeeQBridgeMibPorts();
    }
}
