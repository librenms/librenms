<?php

namespace Database\Seeders;

use App\Models\Device;
use App\Models\Port;
use App\Models\PortPoe;
use Illuminate\Database\Seeder;

class PortPoeSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }

        $device = Device::factory()->create(['os' => 'ios']);
        foreach (range(1, 4) as $index) {
            $port = Port::factory()->for($device)->create(['ifIndex' => $index, 'ifName' => "Gi1/0/$index"]);
            PortPoe::factory()->for($port)->create($index === 4 ? ['consumption_mw' => 0] : []);
        }
    }
}
