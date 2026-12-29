<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class Process extends DeviceRelatedModel
{
    use HasFactory;

    public $timestamps = false;
}
