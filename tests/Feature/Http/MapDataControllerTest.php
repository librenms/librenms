<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\Link;
use App\Models\Port;
use App\Models\User;
use App\Http\Controllers\Maps\MapDataController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Tests\TestCase;

final class MapDataControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function testFdbEndpointIncludesPopupPortAndEndpointMetadata(): void
    {
        $device = Device::factory()->create(['type' => 'network']);
        $port = Port::factory()->create([
            'device_id' => $device->device_id,
            'ifOperStatus' => IfOperStatus::Up,
        ]);
        $link = Link::forceCreate([
            'local_device_id' => $device->device_id,
            'local_port_id' => $port->port_id,
            'remote_device_id' => 0,
            'remote_port_id' => null,
            'protocol' => 'fdb',
            'remote_hostname' => '192.0.2.12',
            'remote_port' => 'fe:ed:00:00:00:04',
            'remote_version' => '',
        ]);
        $edgeId = 'fdb-' . $link->id;

        $data = $this->getMapLinks($this->admin(), ['device' => $device->device_id, 'link_types' => ['fdb']]);

        $this->assertSame('fdb-endpoint-' . $link->id, $data[$edgeId]['rdev']);
        $this->assertSame($port->port_id, $data[$edgeId]['port_id']);
        $this->assertSame('192.0.2.12', $data[$edgeId]['endpoint']['label']);
        $this->assertSame('FDB-inferred endpoint; not necessarily directly connected. MAC: fe:ed:00:00:00:04', $data[$edgeId]['endpoint']['title']);
    }

    public function testFdbEdgeReplacesDuplicateXdpEdgeAndKeepsInferredStyle(): void
    {
        $device = Device::factory()->create(['type' => 'network']);
        $remote = Device::factory()->create(['type' => 'network']);
        $localPort = Port::factory()->create([
            'device_id' => $device->device_id,
            'ifName' => 'Gi0/1',
            'ifOperStatus' => IfOperStatus::Up,
        ]);
        $remotePort = Port::factory()->create([
            'device_id' => $remote->device_id,
            'ifName' => 'Gi0/2',
            'ifOperStatus' => IfOperStatus::Up,
        ]);
        Link::forceCreate([
            'local_device_id' => $device->device_id,
            'local_port_id' => $localPort->port_id,
            'remote_device_id' => $remote->device_id,
            'remote_port_id' => $remotePort->port_id,
            'protocol' => 'fdb',
            'remote_hostname' => $remote->hostname,
            'remote_port' => $remotePort->ifName,
            'remote_version' => '',
        ]);
        $edgeId = min($localPort->port_id, $remotePort->port_id) . '.' . max($localPort->port_id, $remotePort->port_id);

        $data = $this->getMapLinks($this->admin(), [
            'device' => $device->device_id,
            'link_types' => ['xdp', 'fdb'],
        ]);

        $this->assertCount(1, $data);
        $this->assertSame($localPort->port_id, $data[$edgeId]['port_id']);
        $this->assertSame([4, 6], $data[$edgeId]['style']['dashes']);
        $this->assertSame('#8a6d3b', $data[$edgeId]['style']['color']['border']);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function getMapLinks(User $user, array $input): array
    {
        $this->actingAs($user);
        $request = Request::create('/maps/getdevicelinks', 'POST', $input);
        $request->setUserResolver(fn (): User => $user);

        return app(MapDataController::class)->getDeviceLinks($request)->getData(true);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['enabled' => true]);
    }
}
