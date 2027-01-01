<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\AlertRule;
use App\Models\AlertSchedule;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Role;

final class MaintenanceRuleScopeTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testDeletingLastRuleRemovesSchedule(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();
        $schedule = AlertSchedule::factory()->create();
        $schedule->devices()->attach($device);
        $schedule->alertRules()->attach($rule);

        $rule->delete();

        // left behind it would apply to all rules
        $this->assertNull(AlertSchedule::find($schedule->schedule_id));
        $this->assertSame(0, DB::table('alert_schedulables')->where('schedule_id', $schedule->schedule_id)->count());
    }

    public function testDeletingOneOfSeveralRulesKeepsSchedule(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();
        $other = AlertRule::factory()->create();
        $schedule = AlertSchedule::factory()->create();
        $schedule->devices()->attach($device);
        $schedule->alertRules()->attach([$rule->id, $other->id]);

        $rule->delete();

        $this->assertNotNull(AlertSchedule::find($schedule->schedule_id));
        $this->assertEquals([$other->id], $schedule->alertRules()->pluck('alert_rules.id')->all());
        $this->assertEquals([$device->device_id], $schedule->devices()->pluck('devices.device_id')->all());
    }

    public function testDeletingRuleLeavesUnscopedSchedulesAlone(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();
        $schedule = AlertSchedule::factory()->create();
        $schedule->devices()->attach($device);

        $rule->delete();

        $this->assertNotNull(AlertSchedule::find($schedule->schedule_id));
    }

    public function testApiDeviceGroupMaintenanceLimitedToRules(): void
    {
        $group = DeviceGroup::factory()->create(['name' => 'carrier-works', 'type' => 'static']);
        $rule = AlertRule::factory()->create();

        $this->json('POST', '/api/v0/devicegroups/carrier-works/maintenance', [
            'title' => 'Carrier works',
            'duration' => '2:00',
            'behavior' => 2,
            'rules' => [$rule->id],
        ], $this->adminHeaders())->assertStatus(201);

        $schedule = AlertSchedule::where('title', 'Carrier works')->firstOrFail();
        $this->assertEquals([$group->id], $schedule->deviceGroups()->pluck('device_groups.id')->all());
        $this->assertEquals([$rule->id], $schedule->alertRules()->pluck('alert_rules.id')->all());
    }

    public function testApiDeviceMaintenanceWithoutRulesAppliesToAllRules(): void
    {
        $device = Device::factory()->create();

        $this->json('POST', "/api/v0/devices/$device->hostname/maintenance", [
            'title' => 'All rules',
            'duration' => '1:00',
        ], $this->adminHeaders())->assertStatus(201);

        $schedule = AlertSchedule::where('title', 'All rules')->firstOrFail();
        $this->assertTrue($schedule->alertRules()->doesntExist());
    }

    public function testApiMaintenanceRejectsUnknownRule(): void
    {
        $device = Device::factory()->create();
        $count = AlertSchedule::count();

        $this->json('POST', "/api/v0/devices/$device->hostname/maintenance", [
            'duration' => '1:00',
            'rules' => [999999],
        ], $this->adminHeaders())->assertStatus(400);

        $this->json('POST', "/api/v0/devices/$device->hostname/maintenance", [
            'duration' => '1:00',
            'rules' => ['cellular'],
        ], $this->adminHeaders())->assertStatus(400);

        $this->json('POST', "/api/v0/devices/$device->hostname/maintenance", [
            'duration' => '1:00',
            'rules' => true,
        ], $this->adminHeaders())->assertStatus(400);

        $this->assertSame($count, AlertSchedule::count());
    }

    /**
     * @return array<string, string>
     */
    private function adminHeaders(): array
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');

        return ['X-Auth-Token' => $admin->createToken('test')->plainTextToken];
    }
}
