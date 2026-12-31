<?php

declare(strict_types=1);

namespace App\Models;

class UcdDiskio extends DeviceRelatedModel
{
    public $timestamps = false;
    protected $primaryKey = 'diskio_id';
    protected $table = 'ucd_diskio';
}
