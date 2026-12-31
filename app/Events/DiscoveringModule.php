<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Device;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

readonly class DiscoveringModule
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Device $device,
        public string $module,
    ) {
    }
}
