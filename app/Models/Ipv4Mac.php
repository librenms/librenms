<?php

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use LibreNMS\Interfaces\Models\Keyable;
use LibreNMS\Util\Mac;

class Ipv4Mac extends PortRelatedModel implements Keyable
{
    use Filterable;
    use HasFactory;

    protected $table = 'ipv4_mac';

    /**
     * Columns the v1 API may filter on, see App\Http\Controllers\Api\V1\ArpEntryController.
     *
     * @var list<string>
     */
    protected array $filterable = [
        'id',
        'device_id',
        'port_id',
        'mac_address',
        'ipv4_address',
        'context_name',
        'search',
    ];
    public $timestamps = false;
    protected $fillable = [
        'port_id',
        'device_id',
        'mac_address',
        'ipv4_address',
        'context_name',
    ];

    // ---- Define Relationships ----
    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Port, $this>
     */
    public function port(): BelongsTo
    {
        return $this->belongsTo(Port::class, 'port_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Ipv4Address, $this>
     */
    public function ipv4Address(): BelongsTo
    {
        return $this->belongsTo(Ipv4Address::class, 'ipv4_address', 'ipv4_address');
    }

    // Ports in NMS with a matching MAC address and IP address.
    // This can match multiple ports if you have multiple sub-interfaces with the same
    // IP address (e.g. different VRFs, or multiple point to point links on Mikrotik)
    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasManyThrough<\App\Models\Port, Ipv4Mac, $this>
     */
    public function remote_ports_maybe(): HasManyThrough
    {
        // Join onto this class first because we need both the mac_address and ipv4_address columns
        return $this->hasManyThrough(Port::class, Ipv4Mac::class, 'id', 'ifPhysAddress', 'id', 'mac_address')
            ->join('ipv4_addresses', function ($j): void {
                $j->on('ipv4_mac.ipv4_address', 'ipv4_addresses.ipv4_address');
                $j->on('ports.port_id', 'ipv4_addresses.port_id');
            })
            ->whereNotIn('mac_address', ['000000000000', 'ffffffffffff']);
    }

    public function getCompositeKey(): string
    {
        return $this->getAttribute('port_id') . '_' . $this->getAttribute('ipv4_address');
    }

    /**
     * The v1 API search filter: IP address, or MAC address in any common notation.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $normalize = fn (mixed $mac): mixed => is_string($mac) ? Mac::searchHex($mac) : $mac;
        $mac = is_array($value) ? array_map($normalize, $value) : $normalize($value);
        // dotted decimal is (part of) an IP address, without its dots it would match unrelated MAC addresses
        $isIp = is_string($value) && preg_match('/^\.?\d{1,3}(\.\d{1,3}){0,3}\.?$/', $value) && str_contains($value, '.');
        $boolean = ($config['not'] ?? false) ? 'and' : 'or';

        $query->where(function (Builder $q) use ($value, $mac, $isIp, $config, $boolean): void {
            $this->applyQueryLogic($q, $this->qualifyColumn('ipv4_address'), $value, $config, $boolean);
            if ($mac !== '' && ! $isIp) {
                $this->applyQueryLogic($q, $this->qualifyColumn('mac_address'), $mac, $config, $boolean);
            }
        });
    }
}
