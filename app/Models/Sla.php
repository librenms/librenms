<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\TimeSeries\MetricIdentity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use LibreNMS\Interfaces\Models\Keyable;

class Sla extends DeviceRelatedModel implements Keyable
{
    use HasFactory;
    protected $table = 'slas';
    protected $primaryKey = 'sla_id';
    public $timestamps = false;
    protected $fillable = [
        'device_id',
        'sla_nr',
        'owner',
        'tag',
        'rtt_type',
        'rtt',
        'status',
        'opstatus',
        'deleted',
    ];
    protected $attributes = [ // default values
        'deleted' => 0,
    ];

    public function getCompositeKey(): string
    {
        return "$this->sla_nr-$this->owner-$this->tag";
    }

    /**
     * Identity used when storing and reading a measurement of this SLA, the round trip time when no type is given
     */
    public function metricIdentity(?string $type = null): MetricIdentity
    {
        $tags = ['hostname' => (string) $this->device?->hostname, 'nr' => $this->sla_nr];

        return new MetricIdentity('sla', $type === null ? $tags : [...$tags, 'type' => $type]);
    }
}
