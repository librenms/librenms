<?php

namespace LibreNMS\Tests\Feature\Http;

use App\Models\AlertRule;
use App\Models\AlertSchedule;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\User;
use App\Models\UserPref;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\MaintenanceBehavior;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class AlertScheduleControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        Role::findOrCreate('user');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function user(): User
    {
        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');

        return $user;
    }

    public function testAdminCanStartDeviceMaintenance(): void
    {
        Carbon::setTestNow('2026-10-02 12:00:00');
        $device = Device::factory()->create();

        $response = $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Device maintenance',
                'notes' => 'Swapping PSU',
                'behavior' => MaintenanceBehavior::MuteAlerts->value,
                'recurring' => 0,
                'start' => Carbon::now()->toIso8601String(),
                'duration' => '1:30',
                'maps' => [$device->device_id],
            ])
            ->assertCreated()
            ->assertJsonStructure(['message', 'schedule_id']);

        $schedule = AlertSchedule::findOrFail($response->json('schedule_id'));
        $this->assertSame('Device maintenance', $schedule->title);
        $this->assertSame('Swapping PSU', $schedule->notes);
        $this->assertSame(MaintenanceBehavior::MuteAlerts, $schedule->behavior);
        $this->assertEquals(0, $schedule->recurring);
        $this->assertTrue($schedule->start->equalTo(Carbon::now()));
        $this->assertTrue($schedule->end->equalTo(Carbon::now()->addMinutes(90)));
        $this->assertEquals([$device->device_id], $schedule->devices()->pluck('devices.device_id')->all());
        $this->assertTrue($device->alertSchedules()->isActive()->exists());
    }

    public function testStoreMapsDevicesGroupsAndLocations(): void
    {
        $device = Device::factory()->create();
        $group = DeviceGroup::factory()->create();
        $location = Location::factory()->create();

        $response = $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Mixed',
                'notes' => '',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'start' => '2026-10-02 12:00',
                'end' => '2026-10-02 14:00',
                'maps' => [(string) $device->device_id, 'g' . $group->id, 'l' . $location->id],
            ])
            ->assertCreated();

        $schedule = AlertSchedule::findOrFail($response->json('schedule_id'));
        $this->assertEquals([$device->device_id], $schedule->devices()->pluck('devices.device_id')->all());
        $this->assertEquals([$group->id], $schedule->deviceGroups()->pluck('device_groups.id')->all());
        $this->assertEquals([$location->id], $schedule->locations()->pluck('locations.id')->all());
    }

    public function testStoreLimitsScheduleToAlertRules(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();

        $response = $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Cellular works',
                'behavior' => MaintenanceBehavior::MuteAlerts->value,
                'start' => '2026-10-02 12:00',
                'end' => '2026-10-02 14:00',
                'maps' => [$device->device_id],
                'rules' => [$rule->id],
            ])
            ->assertCreated();

        $schedule = AlertSchedule::findOrFail($response->json('schedule_id'));
        $this->assertEquals([$rule->id], $schedule->alertRules()->pluck('alert_rules.id')->all());
        $this->assertEquals([$device->device_id], $schedule->devices()->pluck('devices.device_id')->all());

        $this->actingAs($this->admin())
            ->getJson(route('alert-schedule.edit', $schedule))
            ->assertOk()
            ->assertJsonPath('rules.0.id', $rule->id)
            ->assertJsonPath('rules.0.text', $rule->name);
    }

    public function testUpdateWithoutRulesAppliesToAllRules(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();
        $schedule = AlertSchedule::factory()->create();
        $schedule->devices()->attach($device);
        $schedule->alertRules()->attach($rule);

        $this->actingAs($this->admin())
            ->putJson(route('alert-schedule.update', $schedule), [
                'title' => 'All rules',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'start' => '2026-10-02 12:00',
                'end' => '2026-10-02 14:00',
                'maps' => [$device->device_id],
                'rules' => [],
            ])
            ->assertOk();

        $this->assertTrue($schedule->alertRules()->doesntExist());
    }

    public function testStoreRejectsUnknownAlertRule(): void
    {
        $device = Device::factory()->create();

        $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Bad rule',
                'behavior' => MaintenanceBehavior::MuteAlerts->value,
                'start' => '2026-10-02 12:00',
                'end' => '2026-10-02 14:00',
                'maps' => [$device->device_id],
                'rules' => [999999],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rules.0');
    }

    public function testStoreRecurringSchedule(): void
    {
        $device = Device::factory()->create();

        $response = $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Nightly',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'recurring' => 1,
                'start_recurring_dt' => '2026-10-02',
                'start_recurring_hr' => '23:00',
                'end_recurring_hr' => '01:00',
                'recurring_day' => [1, 3, 5],
                'maps' => [$device->device_id],
            ])
            ->assertCreated();

        $schedule = AlertSchedule::findOrFail($response->json('schedule_id'));
        $this->assertEquals(1, $schedule->recurring);
        $this->assertSame('2026-10-02', $schedule->start_recurring_dt);
        $this->assertSame('23:00', $schedule->start_recurring_hr);
        $this->assertNull($schedule->end_recurring_dt);
        $this->assertSame('01:00', $schedule->end_recurring_hr);
        $this->assertSame(['Mo', 'We', 'Fr'], $schedule->recurring_day);
    }

    public function testStoreAppendsNoteToDevicesWhenPreferenceEnabled(): void
    {
        Carbon::setTestNow('2026-10-02 12:00:00');
        $admin = $this->admin();
        UserPref::setPref($admin, 'add_schedule_note_to_device', 1);
        $device = Device::factory()->create(['notes' => 'existing']);

        $this->actingAs($admin)
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Noted',
                'notes' => 'Upgrading firmware',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'start' => '2026-10-02T12:00:00Z',
                'duration' => '0:30',
                'maps' => [$device->device_id],
            ])
            ->assertCreated();

        $this->assertSame("existing\n2026-10-02 12:00 Alerts delayed: Upgrading firmware", $device->fresh()->notes);
    }

    public function testStoreValidatesInput(): void
    {
        $schedule_count = AlertSchedule::count();
        $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'behavior' => 9,
                'start' => 'not a date',
                'maps' => ['x1'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'behavior', 'start', 'end', 'maps.0']);

        $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Recurring',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'recurring' => 1,
                'maps' => [1],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_recurring_dt', 'start_recurring_hr', 'end_recurring_hr'])
            ->assertJsonMissingValidationErrors(['start', 'end']);

        $this->assertSame($schedule_count, AlertSchedule::count());
    }

    public function testUserCannotStartMaintenance(): void
    {
        $schedule_count = AlertSchedule::count();
        $device = Device::factory()->create();

        $this->actingAs($this->user())
            ->postJson(route('alert-schedule.store'), [
                'title' => 'Nope',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'start' => '2026-10-02T12:00:00Z',
                'duration' => '0:30',
                'maps' => [$device->device_id],
            ])
            ->assertForbidden();

        $this->assertSame($schedule_count, AlertSchedule::count());
    }

    public function testAdminCanEndMaintenance(): void
    {
        Carbon::setTestNow('2026-10-02 12:00:00');
        $device = Device::factory()->create();
        $schedule = AlertSchedule::factory()->create([
            'start' => '2026-10-02 11:00:00',
            'end' => '2026-10-02 14:00:00',
        ]);
        $schedule->devices()->attach($device);
        $this->assertTrue($device->alertSchedules()->isActive()->exists());

        $this->actingAs($this->admin())
            ->postJson(route('alert-schedule.end', $schedule))
            ->assertOk()
            ->assertJson(['message' => 'Maintenance has been ended']);

        $this->assertTrue($schedule->fresh()->end->equalTo(Carbon::now()));
    }

    public function testUserCannotEndMaintenance(): void
    {
        $schedule = AlertSchedule::factory()->create();

        $this->actingAs($this->user())
            ->postJson(route('alert-schedule.end', $schedule))
            ->assertForbidden();
    }

    public function testShowReturnsScheduleWithTargets(): void
    {
        $device = Device::factory()->create();
        $group = DeviceGroup::factory()->create(['name' => 'Core']);
        $location = Location::factory()->create(['location' => 'Rack 1']);
        $schedule = AlertSchedule::factory()->create([
            'title' => 'Weekly',
            'recurring' => 1,
            'start' => '2026-10-02 23:00:00',
            'end' => '9000-09-09 01:00:00',
            'recurring_day' => '1,7',
        ]);
        $schedule->devices()->attach($device);
        $schedule->deviceGroups()->attach($group);
        $schedule->locations()->attach($location);

        $this->actingAs($this->admin())
            ->getJson(route('alert-schedule.show', $schedule))
            ->assertOk()
            ->assertJson([
                'title' => 'Weekly',
                'recurring' => 1,
                'recurring_day' => ['Mo', 'Su'],
                'start_recurring_hr' => '23:00',
                'end_recurring_dt' => null,
                'targets' => [
                    ['id' => $device->device_id, 'text' => $device->display],
                    ['id' => 'g' . $group->id, 'text' => 'Core'],
                    ['id' => 'l' . $location->id, 'text' => 'Rack 1'],
                ],
            ]);
    }

    public function testUserCannotShowSchedule(): void
    {
        $schedule = AlertSchedule::factory()->create();

        $this->actingAs($this->user())
            ->getJson(route('alert-schedule.show', $schedule))
            ->assertForbidden();
    }

    public function testEditAndShowUseTheirOwnPermissions(): void
    {
        $schedule = AlertSchedule::factory()->create();
        $editor = $this->user()->givePermissionTo(Permission::findOrCreate('alert-schedule.update'));
        $viewer = $this->user()->givePermissionTo(Permission::findOrCreate('alert-schedule.view'));

        $this->actingAs($editor)->getJson(route('alert-schedule.edit', $schedule))
            ->assertOk()
            ->assertJsonPath('schedule_id', $schedule->schedule_id);
        $this->getJson(route('alert-schedule.show', $schedule))->assertForbidden();

        $this->actingAs($viewer)->getJson(route('alert-schedule.show', $schedule))->assertOk();
        $this->getJson(route('alert-schedule.edit', $schedule))->assertForbidden();
    }

    public function testAdminCanUpdateSchedule(): void
    {
        $schedule_count = AlertSchedule::count();
        $old_device = Device::factory()->create();
        $new_device = Device::factory()->create();
        $schedule = AlertSchedule::factory()->create([
            'title' => 'Old',
            'recurring' => 1,
            'recurring_day' => '1',
        ]);
        $schedule->devices()->attach($old_device);

        $this->actingAs($this->admin())
            ->putJson(route('alert-schedule.update', $schedule), [
                'title' => 'New',
                'notes' => 'changed',
                'behavior' => MaintenanceBehavior::RunAlerts->value,
                'start' => '2026-10-02 12:00',
                'end' => '2026-10-02 14:00',
                'maps' => [$new_device->device_id],
            ])
            ->assertOk()
            ->assertJson(['schedule_id' => $schedule->schedule_id]);

        $schedule->refresh();
        $this->assertSame('New', $schedule->title);
        $this->assertSame('changed', $schedule->notes);
        $this->assertSame(MaintenanceBehavior::RunAlerts, $schedule->behavior);
        $this->assertEquals(0, $schedule->recurring);
        $this->assertSame([], $schedule->recurring_day);
        $this->assertEquals([$new_device->device_id], $schedule->devices()->pluck('devices.device_id')->all());
        $this->assertSame($schedule_count + 1, AlertSchedule::count()); // updated in place, not duplicated
    }

    public function testUserCannotUpdateSchedule(): void
    {
        $schedule = AlertSchedule::factory()->create(['title' => 'Old']);

        $this->actingAs($this->user())
            ->putJson(route('alert-schedule.update', $schedule), [
                'title' => 'New',
                'behavior' => MaintenanceBehavior::SkipAlerts->value,
                'start' => '2026-10-02 12:00',
                'end' => '2026-10-02 14:00',
                'maps' => [1],
            ])
            ->assertForbidden();

        $this->assertSame('Old', $schedule->fresh()->title);
    }

    public function testAdminCanDeleteSchedule(): void
    {
        $device = Device::factory()->create();
        $schedule = AlertSchedule::factory()->create();
        $schedule->devices()->attach($device);

        $this->actingAs($this->admin())
            ->deleteJson(route('alert-schedule.destroy', $schedule))
            ->assertOk();

        $this->assertNull(AlertSchedule::find($schedule->schedule_id));
        $this->assertSame(0, DB::table('alert_schedulables')->where('schedule_id', $schedule->schedule_id)->count());
    }

    public function testUserCannotDeleteSchedule(): void
    {
        $schedule = AlertSchedule::factory()->create();

        $this->actingAs($this->user())
            ->deleteJson(route('alert-schedule.destroy', $schedule))
            ->assertForbidden();

        $this->assertNotNull($schedule->fresh());
    }

    public function testIndexPageRendersScheduleTable(): void
    {
        $this->actingAs($this->admin())
            ->get(route('alert-schedule.index'))
            ->assertOk()
            ->assertSee('id="alert-schedule"', false)
            ->assertSee('data-url="' . route('table.alert-schedule') . '"', false)
            ->assertSee(__('Schedule maintenance'));
    }

    public function testUserCannotViewIndexPage(): void
    {
        $this->actingAs($this->user())
            ->get(route('alert-schedule.index'))
            ->assertForbidden();
    }

    public function testDeviceEditPageRendersMaintenanceButton(): void
    {
        $device = Device::factory()->create();

        $this->actingAs($this->admin())
            ->get(route('device.edit', $device))
            ->assertOk()
            ->assertSee('id="maintenance"', false)
            ->assertSee("route('alert-schedule.end'", false)
            ->assertDontSee('<maintenance-mode', false);
    }

    public function testTableShowsBehaviorLabel(): void
    {
        AlertSchedule::factory()->create([
            'title' => 'Muted window',
            'behavior' => MaintenanceBehavior::MuteAlerts,
        ]);

        $this->actingAs($this->admin())
            ->postJson('/ajax/table/alert-schedule', ['searchPhrase' => 'Muted window'])
            ->assertOk()
            ->assertJsonPath('rows.0.title', 'Muted window')
            ->assertJsonPath('rows.0.behavior', MaintenanceBehavior::MuteAlerts->descr());
    }

    public function testTableShowsRuleCountForLimitedSchedules(): void
    {
        $schedule = AlertSchedule::factory()->create([
            'title' => 'Cellular works',
            'behavior' => MaintenanceBehavior::MuteAlerts,
        ]);
        $schedule->alertRules()->attach([
            AlertRule::factory()->create(['name' => 'Cellular BGP down'])->id,
            AlertRule::factory()->create(['name' => 'Cellular <signal>'])->id,
        ]);

        $behavior = $this->actingAs($this->admin())
            ->postJson('/ajax/table/alert-schedule', ['searchPhrase' => 'Cellular works'])
            ->assertOk()
            ->json('rows.0.behavior');

        $this->assertStringStartsWith(MaintenanceBehavior::MuteAlerts->descr(), $behavior);
        $this->assertStringContainsString('(2 rules)', $behavior);
        $this->assertStringContainsString('Cellular BGP down, Cellular &lt;signal&gt;', $behavior);
    }
}
