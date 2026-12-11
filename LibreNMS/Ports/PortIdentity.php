<?php

namespace LibreNMS\Ports;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Collection;
use LibreNMS\Util\StringHelpers;

final class PortIdentity
{
    /**
     * The reported names, trimmed and in UTF-8. A null alias was not reported.
     *
     * @return array{ifName: string, ifDescr: string, ifAlias: ?string}
     */
    public static function reported(Port|PortSample $port): array
    {
        return [
            'ifName' => self::text($port->ifName) ?? '',
            'ifDescr' => self::text($port->ifDescr) ?? '',
            'ifAlias' => self::text($port->ifAlias),
        ];
    }

    /** @param array{ifName: string, ifDescr: string, ifAlias: ?string} $identity */
    public static function isEmpty(array $identity): bool
    {
        return $identity['ifName'] === '' && $identity['ifDescr'] === '' && ($identity['ifAlias'] ?? '') === '';
    }

    /**
     * Fill a missing name from the other and apply the local alias.
     * An alias that was not reported keeps the stored alias of the port with the same name.
     *
     * @param  array{ifName: string, ifDescr: string, ifAlias: ?string}  $identity
     * @param  Collection<array-key, Port>  $portsByName
     * @return array{ifName: string, ifDescr: string, ifAlias: string}
     */
    public static function resolve(Device $device, array $identity, Collection $portsByName): array
    {
        $ifName = $identity['ifName'] !== '' ? $identity['ifName'] : $identity['ifDescr'];
        $ifDescr = $identity['ifDescr'] !== '' ? $identity['ifDescr'] : $identity['ifName'];
        $override = $device->getAttrib("ifName:$ifName");
        $stored = $portsByName->get($ifName)?->ifAlias;
        // An override of 1 keeps the stored alias.
        $alias = $override === null ? null : ((string) $override === '1' ? $stored : (string) $override);
        if ($identity['ifAlias'] === null) {
            $alias ??= $stored;
        }

        return [
            'ifName' => $ifName,
            'ifDescr' => $ifDescr,
            'ifAlias' => $alias ?? (($identity['ifAlias'] ?? '') !== '' ? $identity['ifAlias'] : $ifDescr),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return $value === null ? null : trim(StringHelpers::inferEncoding((string) $value) ?? '');
    }
}
