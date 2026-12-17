<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\Route;
use App\Models\Sensor;
use App\Models\SensorToStateIndex;
use App\Models\StateIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\TestCase;

final class SensorAndRouteTablesTest extends TestCase
{
    use DatabaseTransactions;

    private const string PAYLOAD = '<b>x</b>';
    private const string ESCAPED = '&lt;b&gt;x&lt;/b&gt;';

    public function testStateSensorValueIsEscaped(): void
    {
        $sensor = Sensor::factory()->for(Device::factory())->create(['sensor_class' => 'state', 'sensor_current' => 1]);
        $stateIndex = StateIndex::create(['state_name' => 'xss-test']);
        $stateIndex->translations()->create(['state_descr' => self::PAYLOAD, 'state_draw_graph' => 0, 'state_value' => 1, 'state_generic_value' => 0]);
        SensorToStateIndex::create(['sensor_id' => $sensor->sensor_id, 'state_index_id' => $stateIndex->state_index_id]);

        $current = $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->post(route('table.sensors'), ['class' => 'state'])->assertOk()->json('rows.0.sensor_current');

        $this->assertStringContainsString(self::ESCAPED, (string) $current);
        $this->assertStringNotContainsString(self::PAYLOAD, (string) $current);
    }

    public function testUnparsableRouteNextHopIsEscaped(): void
    {
        $device = Device::factory()->create();
        Route::factory()->create(['device_id' => $device->device_id, 'port_id' => 0, 'inetCidrRouteNextHop' => self::PAYLOAD, 'inetCidrRouteDest' => self::PAYLOAD]);

        $row = $this->actingAs(User::factory()->admin()->create(['enabled' => 1]))
            ->post(route('table.routes'), ['device_id' => $device->device_id, 'showAllRoutes' => 'true', 'showProtocols' => 'all'])->assertOk()->json('rows.0');

        $this->assertSame(self::ESCAPED, $row['inetCidrRouteNextHop']);
        $this->assertSame(self::ESCAPED, $row['inetCidrRouteDest']);
    }
}
