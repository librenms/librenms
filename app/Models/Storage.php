<?php

namespace App\Models;

use App\Data\TimeSeries\MetricIdentity;
use App\Observers\StorageObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Log;
use LibreNMS\Exceptions\InsufficientDataException;
use LibreNMS\Interfaces\Models\HasSyncProtectedAttributes;
use LibreNMS\Interfaces\Models\Keyable;
use LibreNMS\Util\Number;

#[ObservedBy([StorageObserver::class])]
class Storage extends DeviceRelatedModel implements HasSyncProtectedAttributes, Keyable
{
    use HasFactory;

    protected $table = 'storage';
    protected $primaryKey = 'storage_id';
    public $timestamps = false;
    protected $fillable = [
        'type',
        'storage_index',
        'storage_type',
        'storage_descr',
        'storage_size',
        'storage_size_oid',
        'storage_units',
        'storage_used',
        'storage_used_oid',
        'storage_free',
        'storage_free_oid',
        'storage_perc',
        'storage_perc_oid',
        'storage_perc_warn',
    ];

    /**
     * Warn threshold is only set from discovery on create so users can override it
     *
     * @return string[]
     */
    public function getSyncProtectedAttributes(): array
    {
        return ['storage_perc_warn'];
    }

    public function getCompositeKey(): string
    {
        return "$this->type-$this->storage_index";
    }

    public function fillUsage($used = null, $total = null, $free = null, $percent = null): self
    {
        try {
            [$this->storage_size, $this->storage_used, $this->storage_free, $this->storage_perc]
                = array_map(intval(...), Number::fillMissingRatio($total, $used, $free, $percent, 0, $this->storage_units));
        } catch (InsufficientDataException $insufficientDataException) {
            Log::debug($insufficientDataException->getMessage());

            return $this; //
        }

        return $this;
    }

    public function isValid(string $os): bool
    {
        // filter by mounts ignores
        foreach (\App\Facades\LibrenmsConfig::getCombined($os, 'ignore_mount') as $im) {
            if ($im == $this->storage_descr) {
                Log::debug("ignored $this->storage_descr\n");

                return false;
            }
        }

        foreach (\App\Facades\LibrenmsConfig::getCombined($os, 'ignore_mount_string') as $ims) {
            if (str_contains($this->storage_descr, $ims)) {
                Log::debug("ignored $this->storage_descr (matched: $ims)\n");

                return false;
            }
        }

        foreach (\App\Facades\LibrenmsConfig::getCombined($os, 'ignore_mount_regexp') as $imr) {
            if (preg_match($imr, $this->storage_descr)) {
                Log::debug("ignored $this->storage_descr (matched: $imr)\n");

                return false;
            }
        }

        // filter by type
        foreach (\App\Facades\LibrenmsConfig::getCombined($os, 'ignore_mount_type') as $imt) {
            if ($imt == $this->storage_type) {
                Log::debug("ignored type $this->storage_type\n");

                return false;
            }
        }

        return true;
    }

    /**
     * Identity used when storing and reading a measurement of this storage
     */
    public function metricIdentity(string $measurement): MetricIdentity
    {
        return new MetricIdentity($measurement, ['hostname' => (string) $this->device?->hostname, 'type' => $this->type, 'descr' => $this->storage_descr]);
    }

    /**
     * Only the percent used is known, the stored used and free add up to 100 times the storage units
     */
    public function isPercentOnly(): bool
    {
        return $this->storage_size == 100 * ($this->storage_units ?: 1);
    }
}
