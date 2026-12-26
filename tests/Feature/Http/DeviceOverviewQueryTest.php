<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Http\Controllers\Device\Tabs\OverviewController;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LibreNMS\Tests\DBTestCase;

final class DeviceOverviewQueryTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testOverviewControllerSkipsEmptyEventPortAndPoeQueriesWhenDeviceHasNoPorts(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $device = Device::factory()->create(['os' => 'ping']);

        $request = Request::create("/device/{$device->device_id}", 'GET');
        $request->setUserResolver(static fn () => $admin);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $data = (new OverviewController)->data($device, $request);

        $sqls = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertTrue($data['activePorts']->isEmpty());
        $this->assertTrue($data['eventPorts']->isEmpty());
        $this->assertSame(0, $data['poeSummary']['portCount']);

        foreach ($sqls as $sql) {
            $this->assertStringNotContainsString('where 0 = 1', (string) $sql);
            $this->assertStringNotContainsString('`ports_poe`', (string) $sql);
            $this->assertStringNotContainsString('`state_translations`', (string) $sql);
        }
    }
}
