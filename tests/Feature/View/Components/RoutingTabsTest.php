<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\View\Components;

use App\Http\Controllers\Device\Tabs\RoutingController;
use App\Models\BgpPeer;
use App\Models\Device;
use App\Models\User;
use App\View\Components\Device\RoutingTabs;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Tests\DBTestCase;

final class RoutingTabsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testRoutingTabsBatchesCountsIntoOneQueryAndVisibleReusesIt(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        Gate::allows('routing.view');

        $device = Device::factory()->create();
        BgpPeer::factory()->count(2)->for($device)->create();

        DB::enableQueryLog();
        DB::flushQueryLog();

        $tabs = RoutingTabs::getRoutingTabs($device);
        $hasRouting = (new RoutingController)->visible($device);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(['bgp' => 2], $tabs);
        $this->assertTrue($hasRouting);
        $this->assertCount(1, $queries);
    }

    public function testRoutingVisibleUsesSingleExistsQuery(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        Gate::allows('routing.view');

        $device = Device::factory()->create();
        BgpPeer::factory()->for($device)->create();

        DB::enableQueryLog();
        DB::flushQueryLog();

        $firstTab = RoutingTabs::firstTab($device);
        $visible = (new RoutingController)->visible($device);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('bgp', $firstTab);
        $this->assertTrue($visible);
        $this->assertCount(1, $queries);
    }
}
