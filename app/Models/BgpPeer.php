<?php

/**
 * BgpPeer.php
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
 */

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use LibreNMS\Interfaces\Models\HasSyncProtectedAttributes;
use LibreNMS\Interfaces\Models\Keyable;

class BgpPeer extends DeviceRelatedModel implements Keyable, HasSyncProtectedAttributes
{
    use Filterable;
    use HasFactory;

    public $timestamps = false;
    protected $table = 'bgpPeers';
    protected $primaryKey = 'bgpPeer_id';

    /**
     * @var list<string>
     */
    protected array $filterable = [
        'bgpPeer_id',
        'device_id',
        'bgpPeerIdentifier',
        'bgpPeerRemoteAddr',
        'bgpPeerRemoteAs',
        'bgpPeerState',
        'bgpPeerAdminStatus',
        'context_name',
        'search',
    ];
    protected $fillable = [
        'vrf_id',
        'bgpPeerIdentifier',
        'bgpPeerRemoteAs',
        'bgpPeerState',
        'bgpPeerAdminStatus',
        'bgpPeerLastErrorCode',
        'bgpPeerLastErrorSubCode',
        'bgpPeerLastErrorText',
        'bgpLocalAddr',
        'bgpPeerRemoteAddr',
        'bgpPeerInUpdates',
        'bgpPeerOutUpdates',
        'bgpPeerInTotalMessages',
        'bgpPeerOutTotalMessages',
        'bgpPeerFsmEstablishedTime',
        'bgpPeerInUpdateElapsedTime',
        'bgpPeerDescr',
        'bgpPeerIface',
        'astext',
        'context_name',
    ];

    /**
     * Session state is updated by polling, so state changes are seen there
     */
    private const array POLLED_ATTRIBUTES = [
        'bgpPeerState',
        'bgpPeerAdminStatus',
        'bgpPeerLastErrorCode',
        'bgpPeerLastErrorSubCode',
        'bgpPeerLastErrorText',
        'bgpPeerIface',
        'bgpLocalAddr',
        'bgpPeerInUpdates',
        'bgpPeerOutUpdates',
        'bgpPeerInTotalMessages',
        'bgpPeerOutTotalMessages',
        'bgpPeerFsmEstablishedTime',
        'bgpPeerInUpdateElapsedTime',
    ];

    public function getCompositeKey(): string
    {
        return "$this->bgpPeerIdentifier|$this->context_name|$this->vrf_id";
    }

    public function getSyncProtectedAttributes(): array
    {
        return self::POLLED_ATTRIBUTES;
    }

    /**
     * The v1 API search filter: peer identifier, remote address, description or AS name.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['bgpPeerIdentifier', 'bgpPeerRemoteAddr', 'bgpPeerDescr', 'astext'], $query, $value, $config);
    }

    // ---- Query scopes ----

    protected function scopeInAlarm(Builder $query)
    {
        return $query->where(function (Builder $query): void {
            $query->where('bgpPeerAdminStatus', 'start')
                ->orWhere('bgpPeerAdminStatus', 'running');
        })->where('bgpPeerState', '!=', 'established');
    }
}
