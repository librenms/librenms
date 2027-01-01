<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Device;
use App\Models\Loadbalancer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Tests\TestCase;

final class CreateLoadbalancersTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function testMigrationMovesF5AndAcosComponentsPreservingLongValuesUtf8AndUnrelatedComponents(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $acos = Device::factory()->create(['os' => 'acos']);

        $longUid = str_repeat('10.20.30.', 80); // 720 chars (>512)
        $utf8NodeName = str_repeat('日本語', 100); // 300 multibyte chars (>255)
        $errorMsg = 'Pool Member is Down: Monitor failed on backend node';

        $f5PoolId = DB::table('component')->insertGetId([
            'device_id' => $device->device_id,
            'type' => 'f5-ltm-pool',
            'label' => '/Common/pool-web',
            'status' => 2,
            'disabled' => 0,
            'ignore' => 0,
            'error' => 'Minimum Pool Members not met',
        ]);
        DB::table('component_prefs')->insert([
            ['component' => $f5PoolId, 'attribute' => 'UID', 'value' => '1.10'],
            ['component' => $f5PoolId, 'attribute' => 'minupaction', 'value' => '5'],
            ['component' => $f5PoolId, 'attribute' => 'currentup', 'value' => '1'],
            ['component' => $f5PoolId, 'attribute' => 'minup', 'value' => '2'],
        ]);

        $f5MemberId = DB::table('component')->insertGetId([
            'device_id' => $device->device_id,
            'type' => 'f5-ltm-poolmember',
            'label' => '/Common/pool-web',
            'status' => 1,
            'disabled' => 0,
            'ignore' => 0,
            'error' => $errorMsg,
        ]);
        DB::table('component_prefs')->insert([
            ['component' => $f5MemberId, 'attribute' => 'UID', 'value' => $longUid],
            ['component' => $f5MemberId, 'attribute' => 'nodename', 'value' => $utf8NodeName],
            ['component' => $f5MemberId, 'attribute' => 'IP', 'value' => '192.0.2.10'],
            ['component' => $f5MemberId, 'attribute' => 'port', 'value' => '443'],
        ]);

        $acosVsId = DB::table('component')->insertGetId([
            'device_id' => $acos->device_id,
            'type' => 'acos-slb-vs',
            'label' => 'vs-web',
            'status' => 0,
            'disabled' => 0,
            'ignore' => 0,
            'error' => '',
        ]);
        DB::table('component_prefs')->insert([
            ['component' => $acosVsId, 'attribute' => 'UID', 'value' => '2.1'],
            ['component' => $acosVsId, 'attribute' => 'address', 'value' => '10.0.0.5'],
        ]);

        $unrelatedId = DB::table('component')->insertGetId([
            'device_id' => $device->device_id,
            'type' => 'bgp-peer',
            'label' => 'unrelated',
            'status' => 0,
            'disabled' => 0,
            'ignore' => 0,
            'error' => '',
        ]);
        DB::table('component_prefs')->insert([
            ['component' => $unrelatedId, 'attribute' => 'UID', 'value' => 'keep-me'],
        ]);

        $migration = require base_path('database/migrations/2026_12_31_000001_create_loadbalancers_table.php');
        Schema::dropIfExists('loadbalancers');
        $migration->up();

        $pool = Loadbalancer::where('device_id', $device->device_id)->where('type', LoadBalancerType::Pool)->sole();
        $this->assertSame('/Common/pool-web', $pool->name);
        $this->assertSame(LoadBalancerStatus::Error, $pool->status);
        $this->assertSame('None', $pool->extra('pool_down_action'));

        $member = Loadbalancer::where('device_id', $device->device_id)->where('type', LoadBalancerType::PoolMember)->sole();
        $this->assertSame($longUid, $member->lb_index);
        $this->assertSame(255, mb_strlen($member->name));
        $this->assertTrue(mb_check_encoding($member->name, 'UTF-8'));
        $this->assertSame($errorMsg, $member->status_message);
        $this->assertSame('/Common/pool-web', $member->pool);
        $this->assertSame(443, $member->port);

        // status_message is text and accepts messages longer than 255 characters
        $longStatus = str_repeat('Monitor failed; ', 25);
        $member->update(['status_message' => $longStatus]);
        $this->assertSame($longStatus, $member->fresh()->status_message);

        $vs = Loadbalancer::where('device_id', $acos->device_id)->where('type', LoadBalancerType::VirtualServer)->sole();
        $this->assertSame('vs-web', $vs->name);
        $this->assertSame('10.0.0.5', $vs->address);

        $this->assertSame(0, DB::table('component')->whereIn('id', [$f5PoolId, $f5MemberId, $acosVsId])->count());
        $this->assertSame(0, DB::table('component_prefs')->whereIn('component', [$f5PoolId, $f5MemberId, $acosVsId])->count());
        $this->assertSame(1, DB::table('component')->where('id', $unrelatedId)->count());
        $this->assertSame(1, DB::table('component_prefs')->where('component', $unrelatedId)->count());
    }
}
