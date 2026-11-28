<?php

namespace LibreNMS\Ports;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Collection;
use LibreNMS\Util\StringHelpers;

final class PortIdentity
{
    /**
     * @param  array<string, mixed>  $row
     * @return array{ifName: string, ifDescr: string, ifAlias: string}
     */
    public static function normalize(array $row): array
    {
        $identity = [];
        foreach (['ifName', 'ifDescr', 'ifAlias'] as $field) {
            $identity[$field] = trim(StringHelpers::inferEncoding($row[$field] ?? '') ?? '');
        }

        return $identity;
    }

    /**
     * @param  array{ifName: string, ifDescr: string, ifAlias: string}  $identity
     * @return array{ifName: string, ifDescr: string, ifAlias: string}
     */
    public static function withFallbacks(array $identity): array
    {
        if ($identity['ifName'] === '') {
            $identity['ifName'] = $identity['ifDescr'];
        }
        if ($identity['ifDescr'] === '') {
            $identity['ifDescr'] = $identity['ifName'];
        }
        if ($identity['ifAlias'] === '') {
            $identity['ifAlias'] = $identity['ifDescr'];
        }

        return $identity;
    }

    /**
     * @param  Collection<array-key, Port>  $portsByName
     * @return array{?string, ?string} The effective local alias and the configured override.
     */
    public static function localAlias(Device $device, string $name, Collection $portsByName, ?Port $preserveAliasFrom): array
    {
        $override = $device->getAttrib("ifName:$name");
        $override = $override === null ? null : (string) $override;
        $alias = $override === '1' ? $portsByName->get($name)?->ifAlias : $override;

        return [$alias ?? $preserveAliasFrom?->ifAlias, $override];
    }
}
