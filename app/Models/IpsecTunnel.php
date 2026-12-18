<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

/**
 * @property int $tunnel_id
 * @property int $device_id
 * @property int $tunnel_index
 * @property string|null $peer_addr
 * @property string|null $local_addr
 * @property string|null $tunnel_name
 * @property string|null $tunnel_status
 */
class IpsecTunnel extends DeviceRelatedModel
{
    use HasFactory;
    protected $table = 'ipsec_tunnels';
    protected $primaryKey = 'tunnel_id';
    public $timestamps = false;
    protected $fillable = [
        'device_id',
        'tunnel_index',
        'peer_port',
        'peer_addr',
        'local_addr',
        'local_port',
        'tunnel_name',
        'tunnel_status',
    ];

    protected $casts = [
        'tunnel_index' => 'integer',
    ];

    /**
     * RRD name parts, the single source for polling and graphing.
     * tunnel_index 0 (Cisco, Firebrick) keeps the plain peer address.
     *
     * @return array{0: string, 1: string}
     */
    public function rrdName(): array
    {
        return ['ipsectunnel', $this->tunnel_index > 0 ? $this->peer_addr . '_' . $this->tunnel_index : (string) $this->peer_addr];
    }
}
