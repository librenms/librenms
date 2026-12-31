<?php

/**
 * Ipv4Address.php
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 * @author     Peca Nesovanovic <peca.nesovanovic@sattrakt.com>
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use LibreNMS\Interfaces\Models\Keyable;

class Ipv4Address extends PortRelatedModel implements Keyable
{
    use HasFactory;

    public $timestamps = false;
    protected $primaryKey = 'ipv4_address_id';
    protected $fillable = [
        'ipv4_address',
        'ipv4_prefixlen',
        'ipv4_network_id',
        'port_id',
        'context_name',
    ];

    /**
     * @return BelongsTo<Ipv4Network, $this>
     */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Ipv4Network::class, 'ipv4_network_id', 'ipv4_network_id');
    }

    /**
     * This is not a standard relationship it is a shortcut to generate an aggregate for sorting.
     * Use port.device nested relationship to access device.
     *
     * @return HasOneThrough<Device, Port, $this>
     */
    public function deviceViaPort(): HasOneThrough
    {
        return $this->hasOneThrough(Device::class, Port::class, 'port_id', 'device_id', 'port_id', 'device_id');
    }

    /**
     * Addresses on ports the user can reach, see applyAccessRule().
     *
     * @param  Builder<Ipv4Address>  $query
     * @return Builder<Ipv4Address>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => \Permissions::canAccessAllPorts($user) ? $query : $query
            ->whereIn($this->qualifyColumn('port_id'), Port::query()->reachableBy($user)->select('ports.port_id')));
    }

    public function getCompositeKey(): string
    {
        return "$this->ipv4_address-$this->ipv4_prefixlen-$this->port_id-$this->context_name";
    }
}
