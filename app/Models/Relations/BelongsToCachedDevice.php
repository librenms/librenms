<?php

namespace App\Models\Relations;

use App\Facades\DeviceCache;
use App\Models\Device;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A device relationship that lazy loads from the device cache, many models usually share one device.
 * Eager and automatic loading still query, so a collection loads its devices at once.
 *
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<Device, TDeclaringModel>
 */
class BelongsToCachedDevice extends BelongsTo
{
    public function getResults(): ?Device
    {
        $device = DeviceCache::get($this->getForeignKeyFrom($this->child));

        return $device->exists ? $device : null;
    }
}
