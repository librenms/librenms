<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\Port;
use App\Models\PortVlan;
use App\Models\User;
use App\Models\Vlan;
use App\Models\Vminfo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class VmAndVlanTablesTest extends TestCase
{
    use DatabaseTransactions;

    private const string PAYLOAD = '<b>x</b>';
    private const string ESCAPED = '&lt;b&gt;x&lt;/b&gt;';

    public function testVminfoTableEscapesDeviceSuppliedFields(): void
    {
        $device = Device::factory()->create(['sysName' => self::PAYLOAD]);
        Vminfo::factory()->for($device)->create([
            'vmwVmDisplayName' => self::PAYLOAD,
            'vmwVmGuestOS' => self::PAYLOAD,
            'vm_type' => self::PAYLOAD,
        ]);

        $row = $this->actingAs($this->admin())->postJson(route('table.vminfo'))->assertOk()->json('rows.0');

        $this->assertSame(self::ESCAPED, $row['vmwVmDisplayName']);
        $this->assertSame(self::ESCAPED, $row['vmwVmGuestOS']);
        $this->assertSame(self::ESCAPED, $row['vm_type']);
        $this->assertSame(self::ESCAPED, $row['sysname']);
    }

    public function testVlanTablesEscapeDeviceSuppliedFields(): void
    {
        $device = Device::factory()->create();
        Vlan::factory()->for($device)->create(['vlan_vlan' => 42, 'vlan_name' => self::PAYLOAD, 'vlan_type' => self::PAYLOAD]);
        $port = Port::factory()->for($device)->create();
        PortVlan::factory()->create(['device_id' => $device->device_id, 'port_id' => $port->port_id, 'vlan' => 42, 'state' => self::PAYLOAD]);

        $this->actingAs($this->admin());
        $device_row = $this->postJson(route('table.vlan-devices'), ['vlan' => 42])->assertOk()->json('rows.0');
        $port_row = $this->postJson(route('table.vlan-ports'), ['vlan' => 42])->assertOk()->json('rows.0');

        $this->assertSame(self::ESCAPED, $device_row['name']);
        $this->assertSame(self::ESCAPED, $device_row['type']);
        $this->assertSame(self::ESCAPED, $port_row['state']);
    }

    private function admin(): User
    {
        return User::factory()->create(['enabled' => 1])->assignRole(Role::findOrCreate('admin'));
    }
}
