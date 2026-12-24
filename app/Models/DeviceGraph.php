<?php

declare(strict_types=1);

namespace App\Models;

class DeviceGraph extends DeviceRelatedModel
{
    public $timestamps = false;
    protected $fillable = ['graph'];
}
