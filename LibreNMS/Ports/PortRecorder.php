<?php

namespace LibreNMS\Ports;

use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use Brick\Math\BigInteger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\Severity;
use LibreNMS\Interfaces\Data\DataStorageInterface;
use LibreNMS\RRD\RrdDefinition;
use LibreNMS\RRD\RrdNaming;

/**
 * Records what a poll measured: the link of each port, its counters with their rates and the time series.
 */
final readonly class PortRecorder
{
    // These counters live on ports, the others on ports_statistics.
    private const array BASE_COUNTERS = ['ifInOctets', 'ifOutOctets', 'ifInErrors', 'ifOutErrors', 'ifInUcastPkts', 'ifOutUcastPkts'];

    private RrdDefinition $rrdDefinition;

    public function __construct(
        private Device $device,
        private DataStorageInterface $datastore,
    ) {
        $this->rrdDefinition = RrdDefinition::make();
        foreach (PortSample::COUNTERS as $field) {
            $this->rrdDefinition->addDataset(strtoupper(substr($field, 2)), 'DERIVE', 0, 12500000000);
        }
    }

    /**
     * @param  Collection<int, Port>  $ports  Keyed by ifIndex, with their statistics
     * @param  array<int, PortSample>  $samples  Keyed by ifIndex
     * @return list<Port> The ports whose RRD needs its speed limit set
     */
    public function record(Collection $ports, array $samples, int $time): array
    {
        $tune = [];
        foreach (DB::transaction(fn (): array => $this->saveToDatabase($ports, $samples, $time)) as $index => $counters) {
            $port = $ports[$index];
            $this->writeToDatastore($port, $counters, $samples[$index]->drops);
            // The first sample created the RRD.
            if ($port->poll_time === null || ($port->isDirty('ifSpeed') && $port->ifSpeed > $port->ifSpeed_prev)) {
                $tune[] = $port;
            }
        }

        return $tune;
    }

    /**
     * @param  Collection<int, Port>  $ports
     * @param  array<int, PortSample>  $samples
     * @return array<int, array<string, float|int|string|null>> The saved counters of each port
     */
    private function saveToDatabase(Collection $ports, array $samples, int $time): array
    {
        $existing = $this->device->ports()->pluck('port_id')->flip();
        $base = [];
        $extended = [];
        $recorded = [];
        foreach ($ports as $index => $port) {
            $sample = $samples[$index] ?? null;
            if (! $sample || ! $existing->has($port->port_id) || $port->poll_time >= $time) {
                continue;
            }
            $link = $this->updatePortState($port, $sample);
            if ($sample->counters === []) {
                if ($link !== []) {
                    $base[] = ['port_id' => $port->port_id] + $link;
                }
                continue;
            }
            [$main, $statistics] = $this->calculateRates($port, $sample->counters, $time);
            $base[] = ['port_id' => $port->port_id] + $link + $main;
            $extended[] = ['port_id' => $port->port_id] + $statistics;
            $recorded[$index] = $main + $statistics;
        }
        foreach (['ports' => $base, 'ports_statistics' => $extended] as $table => $rows) {
            // An upsert takes its columns from the first row.
            foreach (collect($rows)->groupBy(fn (array $row): string => implode(',', array_keys($row))) as $group) {
                foreach ($group->chunk(200) as $chunk) {
                    DB::table($table)->upsert($chunk->values()->all(), ['port_id']);
                }
            }
        }

        return $recorded;
    }

    /**
     * Apply the reported link to the port and log its changes.
     *
     * @return array<string, mixed> The changed columns, as stored
     */
    private function updatePortState(Port $port, PortSample $sample): array
    {
        $data = array_filter([
            'ifOperStatus' => $sample->ifOperStatus,
            'ifAdminStatus' => $sample->ifAdminStatus,
            'ifLastChange' => $sample->ifLastChange,
            'ifSpeed' => $sample->ifSpeed,
        ], fn (\LibreNMS\Enum\IfOperStatus|int|null $value): bool => $value !== null);
        $port->fill($data);
        // The _prev values hold the previous poll, so alert rules see a change for one poll.
        foreach (['ifOperStatus', 'ifAdminStatus', 'ifSpeed'] as $field) {
            if (isset($data[$field])) {
                $port->{$field . '_prev'} = $port->getRawOriginal($field) ?? $data[$field];
            }
        }
        foreach (array_intersect_key($port->getDirty(), $data) as $field => $value) {
            Eventlog::log("$field: " . ($port->getRawOriginal($field) ?? 'NULL') . ' -> ' . ($value ?? 'NULL'), $this->device, 'interface', Severity::Notice, $port->port_id);
        }

        return $port->getDirty();
    }

    /**
     * Build the main and extended counter rows from the last committed sample.
     *
     * @param  array<string, numeric-string>  $counters
     * @return array{array<string, float|int|string|null>, array<string, float|int|string|null>}
     */
    private function calculateRates(Port $port, array $counters, int $time): array
    {
        $period = $port->poll_time ? $time - $port->poll_time : null;
        $previous = $port->getRawOriginal() + ($port->statistics?->getRawOriginal() ?? []);
        $base = ['poll_time' => $time, 'poll_prev' => $port->poll_time, 'poll_period' => $period];
        $extended = [];
        foreach (PortSample::COUNTERS as $field) {
            $current = $counters[$field] ?? null;
            $old = $previous[$field] ?? null;
            $delta = null;
            if ($period > 0 && $old !== null && $current !== null) {
                // Counter64 values can exceed PHP_INT_MAX. A reset starts a new baseline.
                $difference = BigInteger::of($current)->minus((string) $old);
                $delta = $difference->isNegative() ? '0' : (string) $difference;
            }
            $values = [
                $field => $current,
                $field . '_prev' => $old,
                $field . '_delta' => $delta,
                $field . '_rate' => $delta === null ? null : round((float) $delta / $period),
            ];
            if (in_array($field, self::BASE_COUNTERS, true)) {
                $base += $values;
            } else {
                $extended += $values;
            }
        }

        return [$base, $extended];
    }

    /**
     * @param  array<string, float|int|string|null>  $counters
     * @param  array<string, int|string|null>  $drops
     */
    private function writeToDatastore(Port $port, array $counters, array $drops): void
    {
        $fields = [];
        foreach (PortSample::COUNTERS as $field) {
            $fields[strtoupper(substr($field, 2))] = $counters[$field];
        }
        foreach (self::BASE_COUNTERS as $field) {
            $fields[$field . '_rate'] = $counters[$field . '_rate'];
        }
        foreach (['In', 'Out'] as $direction) {
            $delta = $counters["if{$direction}Octets_delta"];
            $fields["if{$direction}Bits_rate"] = $delta === null ? null : round(8 * $delta / $counters['poll_period']);
        }

        $this->datastore->put($this->device, 'ports', $port->only(['ifName', 'ifAlias', 'ifIndex', 'port_descr_type']) + [
            'rrd_name' => RrdNaming::portName($port->port_id), 'rrd_def' => $this->rrdDefinition,
        ], $fields);

        if ($drops !== []) {
            $definition = RrdDefinition::make();
            foreach (array_keys($drops) as $field) {
                $definition->addDataset($field, 'DERIVE', 0);
            }
            $this->datastore->put($this->device, 'drops', [
                'ifName' => $port->ifName, 'rrd_name' => RrdNaming::portName($port->port_id, 'cie'), 'rrd_def' => $definition,
            ], $drops);
        }
    }
}
