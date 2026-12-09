<?php

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LibreNMS\Interfaces\Models\Keyable;
use LibreNMS\Util\Mac;

/**
 * @property-read int|null $mac_count
 */
class PortsFdb extends PortRelatedModel implements Keyable
{
    use HasFactory, Filterable;

    /**
     * Columns that may be filtered on, see App\Http\Controllers\Api\V1\FdbEntryController for the v1 API.
     *
     * @var list<string>
     */
    protected array $filterable = [
        'ports_fdb_id',
        'device_id',
        'port_id',
        'mac_address',
        'vlan',
        'search',
    ];
    protected $table = 'ports_fdb';
    protected $primaryKey = 'ports_fdb_id';
    public $timestamps = true;
    protected $fillable = [
        'port_id',
        'mac_address',
        'vlan',
        'device_id',
    ];

    public function getCompositeKey(): string
    {
        return "$this->vlan-$this->mac_address";
    }

    // ---- Define Relationships ----
    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'device_id', 'device_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Models\Ipv4Mac, $this>
     */
    public function ipv4Addresses(): HasMany
    {
        return $this->hasMany(Ipv4Mac::class, 'mac_address', 'mac_address');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<\App\Models\Ipv6Nd, $this>
     */
    public function ipv6Addresses(): HasMany
    {
        return $this->hasMany(Ipv6Nd::class, 'mac_address', 'mac_address');
    }

    /**
     * The v1 API search filter: MAC address in any common notation.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $normalize = fn (mixed $mac): mixed => is_string($mac) ? Mac::searchHex($mac) : $mac;
        $mac = is_array($value) ? array_map($normalize, $value) : $normalize($value);

        $this->applyFilterSearch(['mac_address'], $query, $mac, $config);
    }
}
