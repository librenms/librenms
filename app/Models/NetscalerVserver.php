<?php

declare(strict_types=1);

namespace App\Models;

class NetscalerVserver extends DeviceRelatedModel
{
    protected $primaryKey = 'vsvr_id';
    public $timestamps = false;
}
