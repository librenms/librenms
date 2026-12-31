<?php

namespace App\Models;

use App\Data\TimeSeries\MetricIdentity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use LibreNMS\Enum\VpnTunnelStatus;
use LibreNMS\Interfaces\Models\HasMetrics;
use LibreNMS\Interfaces\Models\Keyable;

class VpnTunnel extends DeviceRelatedModel implements HasMetrics, Keyable
{
    /** @use HasFactory<\Database\Factories\VpnTunnelFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $primaryKey = 'tunnel_id';
    public $timestamps = false;

    protected $fillable = [
        'tunnel_index',
        'tunnel_name',
        'tunnel_status',
        'local_addr',
        'local_port',
        'peer_addr',
        'peer_port',
    ];

    protected $hidden = ['deleted_at'];

    protected function casts(): array
    {
        return [
            'tunnel_status' => VpnTunnelStatus::class,
            'local_port' => 'integer',
            'peer_port' => 'integer',
        ];
    }

    public function displayName(): string
    {
        return $this->tunnel_name ?: $this->peer_addr ?: $this->tunnel_index;
    }

    public function getCompositeKey(): string
    {
        return (string) $this->tunnel_index;
    }

    public function metricIdentity(string $measurement): MetricIdentity
    {
        return new MetricIdentity($measurement, [
            'hostname' => (string) $this->device?->hostname,
            'index' => $this->tunnel_index,
        ], [
            'name' => $this->tunnel_name,
        ]);
    }
}
