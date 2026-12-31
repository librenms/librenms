<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Interfaces\Models\HasSyncProtectedAttributes;
use LibreNMS\Interfaces\Models\Keyable;

class Loadbalancer extends DeviceRelatedModel implements HasSyncProtectedAttributes, Keyable
{
    /** @use HasFactory<\Database\Factories\LoadbalancerFactory> */
    use HasFactory;

    protected $table = 'loadbalancers';
    public $timestamps = false;

    protected $fillable = [
        'device_id',
        'type',
        'lb_index',
        'name',
        'status',
        'status_message',
        'address',
        'port',
        'pool',
        'extra',
        'disabled',
        'ignore',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LoadBalancerType::class,
            'status' => LoadBalancerStatus::class,
            'port' => 'integer',
            'extra' => 'array',
            'disabled' => 'boolean',
            'ignore' => 'boolean',
        ];
    }

    public function getCompositeKey(): string
    {
        return $this->type->value . '|' . $this->lb_index;
    }

    /**
     * @return list<string>
     */
    public function getSyncProtectedAttributes(): array
    {
        return ['disabled', 'ignore'];
    }

    public function hash(): string
    {
        return hash('crc32', $this->lb_index);
    }

    public function extra(string $key, mixed $default = null): mixed
    {
        return $this->extra[$key] ?? $default;
    }
}
