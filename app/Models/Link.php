<?php

namespace App\Models;

use App\Facades\Permissions;
use App\Models\Traits\DeletesDeviceOrphans;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LibreNMS\Interfaces\Models\Keyable;

class Link extends BaseModel implements Keyable
{
    use DeletesDeviceOrphans;
    use HasFactory;

    public $timestamps = false;
    protected $fillable = [
        'local_port_id',
        'local_device_id',
        'remote_port_id',
        'active',
        'protocol',
        'remote_hostname',
        'remote_device_id',
        'remote_port',
        'remote_platform',
        'remote_version',
    ];

    public function getCompositeKey(): string
    {
        return $this->local_port_id . '|' . $this->protocol . '|' . $this->remote_hostname . '|' . $this->remote_port;
    }

    /**
     * Links where both ends are on ports or devices the user can reach, see applyAccessRule().
     * A link shows both of its ends, so both must be reachable. A link to an unknown device has no remote end.
     *
     * @param  Builder<Link>  $query
     * @return Builder<Link>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => Permissions::canAccessAllPorts($user) ? $query : $query
            ->where(fn (Builder $query): Builder => static::wherePortReachable($query, $user, 'links.local_port_id', 'links.local_device_id'))
            ->where(fn (Builder $query): Builder => $query->where('links.remote_device_id', 0)
                ->orWhere(fn (Builder $query): Builder => static::wherePortReachable($query, $user, 'links.remote_port_id', 'links.remote_device_id'))));
    }

    // ---- Define Relationships ----
    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Device, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class, 'local_device_id', 'device_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\App\Models\Port, $this>
     */
    public function port(): BelongsTo
    {
        return $this->belongsTo(Port::class, 'local_port_id', 'port_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<\App\Models\Device, $this>
     */
    public function remoteDevice(): HasOne
    {
        return $this->hasOne(Device::class, 'device_id', 'remote_device_id');
    }

    /**
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<\App\Models\Port, $this>
     */
    public function remotePort(): HasOne
    {
        return $this->hasOne(Port::class, 'port_id', 'remote_port_id');
    }
}
