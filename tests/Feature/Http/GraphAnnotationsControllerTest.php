<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use App\Models\Syslog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\AlertLogState;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class GraphAnnotationsControllerTest extends TestCase
{
    use RefreshDatabase;

    private const int FROM = 1700000000;
    private const int TO = 1700003600;

    public function testAnnotationsUseTheGraphedDeviceAndRequestedTimeRange(): void
    {
        DB::statement("SET time_zone = '+00:00'");
        $device = Device::factory()->create();
        $other = Device::factory()->create();
        $port = Port::factory()->for($device)->create();
        Eventlog::factory()->for($device)->create(['datetime' => date('Y-m-d H:i:s', self::FROM), 'message' => 'Interface came up']);
        Eventlog::factory()->for($device)->create(['datetime' => date('Y-m-d H:i:s', self::FROM - 1)]);
        Eventlog::factory()->for($other)->create(['datetime' => date('Y-m-d H:i:s', self::FROM)]);
        Syslog::factory()->for($device)->create(['timestamp' => date('Y-m-d H:i:s', self::TO), 'program' => 'bgpd', 'msg' => '<peer> established']);
        $rule = AlertRule::factory()->create(['name' => 'Link down']);
        AlertLog::factory()->for($device)->for($rule, 'rule')->create([
            'time_logged' => date('Y-m-d H:i:s', self::FROM + 300),
            'state' => AlertLogState::Recovered,
        ]);

        $this->actingAs(User::factory()->create(['enabled' => 1])->assignRole(Role::findOrCreate('admin')))
            ->getJson($this->annotationsUrl('port_bits', ['id' => $port->port_id], ['eventlog', 'syslog', 'alert_log']))
            ->assertOk()
            ->assertJsonCount(3, 'annotations')
            ->assertJsonPath('annotations.0.source', 'syslog')
            ->assertJsonPath('annotations.0.time', self::TO)
            ->assertJsonPath('annotations.0.message', 'bgpd: <peer> established')
            ->assertJsonPath('annotations.1.source', 'alert_log')
            ->assertJsonPath('annotations.1.message', 'Link down (Recovered)')
            ->assertJsonPath('annotations.2.time', self::FROM)
            ->assertJsonPath('annotations.2.message', 'Interface came up')
            ->assertJsonPath('limited', false);
    }

    public function testPortAccessDoesNotGrantAccessToDeviceLogs(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create();
        Eventlog::factory()->for($device)->create(['datetime' => date('Y-m-d H:i:s', self::FROM)]);
        $user = User::factory()->create(['enabled' => 1])->assignRole(Role::findOrCreate('user'));
        $user->portsOwned()->attach($port);

        $this->actingAs($user)->getJson($this->annotationsUrl('port_bits', ['id' => $port->port_id], ['eventlog']))
            ->assertOk()
            ->assertJsonCount(0, 'annotations');

        $this->getJson($this->annotationsUrl('device_netstat_ip', ['device' => $device->device_id], ['eventlog']))
            ->assertForbidden();
    }

    public function testOnlySourcesAvailableToTheViewerCanBeRequested(): void
    {
        $device = Device::factory()->create();
        $user = User::factory()->create(['enabled' => 1]);
        $user->devicesOwned()->attach($device);

        $this->actingAs($user)->getJson($this->annotationsUrl('device_netstat_ip', ['device' => $device->device_id], ['syslog']))
            ->assertForbidden();
    }

    /**
     * @param  array<string, int>  $entity
     * @param  list<string>  $sources
     */
    private function annotationsUrl(string $type, array $entity, array $sources): string
    {
        return route('graph.annotations', [
            'type' => $type,
            ...$entity,
            'from' => self::FROM,
            'to' => self::TO,
            'sources' => $sources,
        ]);
    }
}
