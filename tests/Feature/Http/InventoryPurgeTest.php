<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\EntPhysical;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class InventoryPurgeTest extends TestCase
{
    use DatabaseTransactions;

    public function testPurgeOnlyAcceptsDeleteRequests(): void
    {
        $orphan = EntPhysical::factory()->create(['device_id' => Device::max('device_id') + 1000]);
        $kept = EntPhysical::factory()->for(Device::factory())->create();
        $admin = User::factory()->create(['enabled' => 1])->assignRole(Role::findOrCreate('admin'));

        $this->actingAs($admin)->get(route('inventory'))
            ->assertOk()->assertSee('action="' . route('inventory.purge') . '"', false)->assertSee('name="_method" value="DELETE"', false);
        $this->get('inventory/purge')->assertMethodNotAllowed();
        $this->assertModelExists($orphan);

        $this->from(route('inventory'))->delete(route('inventory.purge'))->assertRedirect(route('inventory'));
        $this->assertModelMissing($orphan);
        $this->assertModelExists($kept);
    }
}
