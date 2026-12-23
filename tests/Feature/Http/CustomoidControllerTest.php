<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Customoid;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Store\Rrd as RrdStore;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;

final class CustomoidControllerTest extends TestCase
{
    use DatabaseTransactions;

    private const array FORM = [
        'name' => 'Queue depth',
        'oid' => '.1.3.6.1.4.1.9999.1.0',
        'class' => 'count',
        'datatype' => 'GAUGE',
        'unit' => 'msgs',
        'limit' => 100,
        'alerts' => 'on',
        'passed' => 'on',
    ];

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        $this->actingAs(User::factory()->create(['enabled' => 1])->assignRole('admin'));
        $this->device = Device::factory()->create();
    }

    public function testSensorFollowsTheCustomOid(): void
    {
        $this->postJson(route('customoid.store'), ['device_id' => $this->device->device_id] + self::FORM)->assertJson(['status' => 'ok']);

        $sensor = $this->device->sensors()->sole();
        $this->assertSame('Queue depth (msgs)', $sensor->sensor_descr);
        $this->assertEquals(100, $sensor->sensor_limit);
        $this->assertEquals(1, $sensor->sensor_alert);

        $customoid = $this->device->customoids()->sole();
        $this->putJson(route('customoid.update', $customoid), ['name' => 'Queue', 'limit' => null, 'alerts' => 'off'] + self::FORM)->assertJson(['status' => 'ok']);

        $updated = $this->device->sensors()->sole();
        $this->assertSame($sensor->sensor_id, $updated->sensor_id);
        $this->assertSame('Queue (msgs)', $updated->sensor_descr);
        $this->assertNull($updated->sensor_limit);
        $this->assertEquals(0, $updated->sensor_alert);

        $this->deleteJson(route('customoid.destroy', $customoid))->assertJson(['status' => 'ok']);
        $this->assertSame(0, $this->device->sensors()->count());
    }

    public function testChangingTheTypeKeepsTheSensorAndItsHistory(): void
    {
        $this->postJson(route('customoid.store'), ['device_id' => $this->device->device_id] + self::FORM)->assertJson(['status' => 'ok']);
        $sensor = $this->device->sensors()->sole();
        $customoid = $this->device->customoids()->sole();

        $rrd = $this->partialMock(RrdStore::class);
        $rrd->shouldReceive('renameFile')->once()->withArgs(fn (Device $device, array $old, array $new): bool => $old === ['sensor', 'count', 'custom', (string) $customoid->customoid_id]
            && $new === ['sensor', 'load', 'custom', (string) $customoid->customoid_id])->andReturnTrue();

        $this->putJson(route('customoid.update', $customoid), ['class' => 'load'] + self::FORM)->assertJson(['status' => 'ok']);

        $updated = $this->device->sensors()->sole();
        $this->assertSame($sensor->sensor_id, $updated->sensor_id);
        $this->assertSame('load', $updated->sensor_class);
    }

    #[TestWith(['oid', 'NO-SUCH-MIB::value.0'])]
    #[TestWith(['user_func', 'phpinfo'])]
    #[TestWith(['class', 'state'])]
    #[TestWith(['class', 'string'])]
    public function testUnsupportedValuesAreRefused(string $field, string $value): void
    {
        $this->postJson(route('customoid.store'), [$field => $value, 'device_id' => $this->device->device_id] + self::FORM)->assertJsonValidationErrorFor($field);

        $this->assertSame(0, Customoid::where('device_id', $this->device->device_id)->count());
    }
}
