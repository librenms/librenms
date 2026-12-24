<?php

declare(strict_types=1);

namespace App\Data\Graphing;

use App\Models\AlertLog;
use App\Models\DeviceRelatedModel;
use App\Models\Eventlog;
use App\Models\Syslog;

enum GraphAnnotationSource: string
{
    case Eventlog = 'eventlog';
    case Syslog = 'syslog';
    case AlertLog = 'alert_log';

    /** @return class-string<DeviceRelatedModel> */
    public function model(): string
    {
        return match ($this) {
            self::Eventlog => Eventlog::class,
            self::Syslog => Syslog::class,
            self::AlertLog => AlertLog::class,
        };
    }
}
