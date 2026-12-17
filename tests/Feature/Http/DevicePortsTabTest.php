<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Ipv6Address;
use App\Models\Ipv6Nd;
use App\Models\Port;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class DevicePortsTabTest extends TestCase
{
    use DatabaseTransactions;

    public function test_neighbor_discovery_paginates_rows_and_batches_remote_address_lookups(): void
    {
        $device = Device::factory()->create();
        $port = Port::factory()->for($device)->create();
        $remotePort = Port::factory()->for(Device::factory())->create();
        Ipv6Address::factory()->for($remotePort)->create([
            'ipv6_address' => '2001:0db8:0000:0000:0000:0000:0000:0001',
            'ipv6_compressed' => '2001:db8::1',
            'context_name' => '',
        ]);
        Ipv6Nd::factory()->for($device)->for($port)->count(51)
            ->sequence(fn (Sequence $entry): array => ['ipv6_address' => '2001:db8::' . dechex($entry->index + 1)])
            ->create();
        $this->actingAs(User::factory()->admin()->create(['enabled' => true]));
        $table = route('table.ipv6-nd');
        $params = ['device_id' => $device->device_id, 'rowCount' => 50];

        $this->get(route('device.ports', ['device' => $device, 'view' => 'nd']))
            ->assertSee($table)
            ->assertDontSeeText('2001:db8::1');

        DB::enableQueryLog();
        try {
            $firstPage = $this->postJson($table, $params);
            $addressQueries = collect(DB::getQueryLog())->filter(
                fn (array $query): bool => str_contains($query['query'], 'from `ipv6_addresses`')
                    && str_contains($query['query'], '`context_name`'),
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $firstPage->assertOk()
            ->assertJsonPath('total', 51)
            ->assertJsonCount(50, 'rows')
            ->assertJsonPath('rows.0.ipv6_address', '2001:db8::1');
        $this->assertStringContainsString(
            route('device.port', ['device' => $remotePort->device_id, 'port' => $remotePort]),
            (string) $firstPage->json('rows.0.remote_interface'),
        );
        $this->assertCount(1, $addressQueries);

        $this->postJson($table, $params + ['current' => 2])
            ->assertOk()
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.ipv6_address', '2001:db8::33');
    }

    public function testEthernetErrorGraphsAreOfferedWhenTheModuleIsEnabled(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');
        LibrenmsConfig::set('poller_modules.ports-ethernet-stats', false);
        $disabled = Device::factory()->create();
        $enabled = Device::factory()->create();
        $enabled->setAttrib('poll_ports-ethernet-stats', true);

        $this->actingAs($admin)->get(route('device.ports', ['device' => $disabled->device_id]))
            ->assertOk()
            ->assertSee('type=errors', false)
            ->assertDontSee('type=etherlike', false);

        $this->actingAs($admin)->get(route('device.ports', ['device' => $enabled->device_id]))
            ->assertOk()
            ->assertSee('type=etherlike', false)
            ->assertSee('Ethernet Errors');
    }
}
