<?php

declare(strict_types=1);

namespace App\Graphs\Global;

use App\Graphs\AbstractSeriesGraph;
use App\Graphs\GraphAccess;
use App\Models\Device;
use Illuminate\Support\Facades\Gate;

/**
 * A graph of all devices, viewable by users who can view all devices
 */
abstract class GlobalGraph extends AbstractSeriesGraph
{
    protected function isAuthorized(): bool
    {
        return app(GraphAccess::class)->guestAllowed() || Gate::allows('viewAll', Device::class);
    }
}
