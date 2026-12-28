<?php

namespace LibreNMS\Ports;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Collection;

/**
 * Pairs the interfaces a device reports with its stored ports, using the port association mode of the device.
 */
final readonly class PortMatcher
{
    private string $mode;

    /** @var Collection<array-key, Port> */
    private Collection $byName;

    /** @param Collection<array-key, Port> $stored When ports share an ifIndex, the last one is used */
    public function __construct(private Device $device, private Collection $stored)
    {
        $this->mode = $device->polling()->snmp()->portAssociationMode;
        // A name shared by several ports cannot tell whose alias to keep.
        $this->byName = $stored->groupBy('ifName')->filter(fn (Collection $ports): bool => $ports->count() === 1)->map->first();
    }

    public static function hasName(Port $port): bool
    {
        return "$port->ifName$port->ifDescr$port->ifAlias" !== '';
    }

    /**
     * The names to store: a missing name is filled from the other and the local alias replaces the reported one.
     * An alias that was not reported keeps the stored alias of the only port with the same name.
     *
     * @return array{ifName: string, ifDescr: string, ifAlias: string}
     */
    public function resolveNames(Port|PortSample $reported): array
    {
        $ifName = (string) $reported->ifName;
        $ifDescr = (string) $reported->ifDescr;
        if ($ifName === '') {
            $ifName = $ifDescr;
        } elseif ($ifDescr === '') {
            $ifDescr = $ifName;
        }
        $override = $this->device->getAttrib("ifName:$ifName");
        $stored = $this->byName->get($ifName)?->ifAlias;
        // An override of 1 keeps the stored alias.
        $alias = $override === null ? null : ((string) $override === '1' ? $stored : (string) $override);
        if ($reported->ifAlias === null) {
            $alias ??= $stored;
        }

        return [
            'ifName' => $ifName,
            'ifDescr' => $ifDescr,
            'ifAlias' => $alias ?? (($reported->ifAlias ?? '') !== '' ? $reported->ifAlias : $ifDescr),
        ];
    }

    /**
     * Find the stored port of each interface, null when there is none. A stored port is used once.
     *
     * @param  array<int, array{ifName: string, ifDescr: string, ifAlias: string}>  $interfaces  Names keyed by ifIndex
     * @return array<int, Port|null>
     */
    public function match(array $interfaces): array
    {
        $byIndex = $this->stored->keyBy('ifIndex');
        $byMode = $this->mode === 'ifIndex' ? new Collection : $this->stored->groupBy($this->mode)
            ->map(fn ($group) => $group->keyBy('ifIndex'));
        $matches = [];
        $claimed = [];
        foreach ($interfaces as $index => $names) {
            $key = $names[$this->mode] ?? '';
            $port = $key === '' ? $byIndex->get($index) : $this->pickMatch($byMode->get($key), $index, $key, $interfaces);
            $matches[$index] = $port && ! isset($claimed[$port->port_id]) ? $port : null;
            if ($port) {
                $claimed[$port->port_id] = true;
            }
        }

        return $matches;
    }

    /**
     * Whether the interface has a value for the port association mode.
     *
     * @param  array{ifName: string, ifDescr: string, ifAlias: string}  $names
     */
    public function canAssociate(array $names): bool
    {
        return $this->mode === 'ifIndex' || $names[$this->mode] !== '';
    }

    /**
     * Whether the sample is of this port. An ifIndex can be reused between discoveries.
     */
    public function matchesPort(Port $port, PortSample $sample): bool
    {
        return $this->mode === 'ifIndex' || $this->resolveNames($sample)[$this->mode] === (string) $port->getRawOriginal($this->mode);
    }

    /**
     * @param  Collection<int, Port>|null  $candidates  Stored ports with this key, by ifIndex
     * @param  array<int, array<string, string>>  $interfaces
     */
    private function pickMatch(?Collection $candidates, int $index, string $key, array $interfaces): ?Port
    {
        if (! $candidates instanceof Collection || $candidates->has($index)) {
            return $candidates?->get($index);
        }

        if ($candidates->count() > 1) {
            $candidates = $candidates->where('deleted', false);
        }
        if ($candidates->count() !== 1) {
            return null;
        }

        // The index moved. Reserve the original port if another interface still reports the key there.
        $port = $candidates->first();

        return ($interfaces[$port->ifIndex][$this->mode] ?? null) === $key ? null : $port;
    }
}
