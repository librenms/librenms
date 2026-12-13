<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\AlertSchedule;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Enum\MaintenanceBehavior;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;

final class MaintenanceScheduleApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/maintenance-schedules';

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00', 'UTC')); // a Monday
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function schedule(array $attributes = []): AlertSchedule
    {
        return AlertSchedule::factory()->create([
            'start' => Carbon::now()->subHour(),
            'end' => Carbon::now()->addHour(),
            'behavior' => MaintenanceBehavior::SkipAlerts,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recurringSchedule(?string $days, string $start, string $end, array $attributes = []): AlertSchedule
    {
        return $this->schedule([
            'recurring' => 1,
            'recurring_day' => $days,
            'start' => Carbon::parse($start, 'UTC'),
            'end' => Carbon::parse($end, 'UTC'),
            ...$attributes,
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        foreach (['api.access', ...$permissions] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    private function ids(string $query): array
    {
        return array_column($this->getJson(self::URI . $query)->assertOk()->json('data'), 'id');
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $schedule = $this->schedule([
            'title' => 'Core switch upgrade',
            'notes' => 'Replace the line cards',
            'behavior' => MaintenanceBehavior::MuteAlerts,
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $schedule->schedule_id)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertJsonPath('data.id', (string) $schedule->schedule_id)
            ->assertJsonPath('data.type', 'maintenance-schedules')
            ->assertJsonPath('data.attributes.title', 'Core switch upgrade')
            ->assertJsonPath('data.attributes.notes', 'Replace the line cards')
            ->assertJsonPath('data.attributes.behavior', 'muteAlerts')
            ->assertJsonPath('data.attributes.status', 'active')
            ->assertJsonPath('data.attributes.isRecurring', false)
            ->assertJsonPath('data.attributes.startAt', '2026-06-15T11:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', '2026-06-15T13:00:00.000000Z')
            ->assertJsonPath('data.attributes.recurringDays', null)
            ->assertJsonPath('data.attributes.recurringStartTime', null)
            ->assertJsonPath('data.attributes.recurringEndTime', null)
            ->assertJsonPath('data.attributes.timezone', 'UTC')
            ->assertJsonMissingPath('data.attributes.schedule_id')
            ->assertJsonPath('data.links.self', route('api.v1.maintenance-schedules.show', $schedule->schedule_id))
            ->assertJsonPath('data.relationships.devices.links.related', route('api.v1.maintenance-schedules.devices', $schedule->schedule_id))
            ->assertJsonMissingPath('data.relationships.devices.data');
    }

    public function testRecurringSchedule(): void
    {
        $schedule = $this->recurringSchedule('1,3', '2026-06-01 22:00', '2026-12-31 06:00');
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $schedule->schedule_id)
            ->assertOk()
            ->assertJsonPath('data.attributes.isRecurring', true)
            ->assertJsonPath('data.attributes.status', 'scheduled')
            ->assertJsonPath('data.attributes.startAt', '2026-06-01T22:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', '2026-12-31T06:00:00.000000Z')
            ->assertJsonPath('data.attributes.recurringDays', ['monday', 'wednesday'])
            ->assertJsonPath('data.attributes.recurringStartTime', '22:00')
            ->assertJsonPath('data.attributes.recurringEndTime', '06:00');
    }

    public function testRecurringScheduleWithoutEndDateOrDays(): void
    {
        // the web UI stores no days as null, which the scheduler treats as every day
        $schedule = $this->recurringSchedule(null, '2026-06-01 09:00', '9000-09-09 17:00');
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $schedule->schedule_id)
            ->assertOk()
            ->assertJsonPath('data.attributes.endAt', null)
            ->assertJsonPath('data.attributes.status', 'active')
            ->assertJsonPath('data.attributes.recurringDays', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);
    }

    public function testIndexIsSortedAndPaginated(): void
    {
        $b = $this->schedule(['title' => 'bbb']);
        $a = $this->schedule(['title' => 'aaa']);
        $c = $this->schedule(['title' => 'ccc']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->schedule_id,$b->schedule_id,$c->schedule_id";
        $this->assertSame([(string) $a->schedule_id, (string) $b->schedule_id, (string) $c->schedule_id], $this->ids("?$ids&sort=title"));
        $this->assertSame([(string) $c->schedule_id, (string) $b->schedule_id, (string) $a->schedule_id], $this->ids("?$ids&sort=-title"));

        $this->getJson(self::URI . "?$ids&page[size]=2&page[number]=2")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.page.total', 3);
    }

    public function testSortByStart(): void
    {
        $later = $this->schedule(['start' => Carbon::now()->addDay(), 'end' => Carbon::now()->addDays(2)]);
        $earlier = $this->schedule(['start' => Carbon::now()->subDay(), 'end' => Carbon::now()->addDay()]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame(
            [(string) $earlier->schedule_id, (string) $later->schedule_id],
            $this->ids("?filter[id][in]=$later->schedule_id,$earlier->schedule_id&sort=startAt"),
        );
    }

    public function testFilterByStatus(): void
    {
        $active = $this->schedule();
        $lapsed = $this->schedule(['start' => Carbon::now()->subDays(3), 'end' => Carbon::now()->subDays(2)]);
        $scheduled = $this->schedule(['start' => Carbon::now()->addDay(), 'end' => Carbon::now()->addDays(2)]);
        $recurringActive = $this->recurringSchedule('1', '2026-06-01 09:00', '9000-09-09 17:00');
        $recurringScheduled = $this->recurringSchedule('2', '2026-06-01 09:00', '9000-09-09 17:00');
        $recurringNotStarted = $this->recurringSchedule('1', '2026-06-22 09:00', '9000-09-09 17:00');
        $recurringEveryDay = $this->recurringSchedule(null, '2026-06-01 09:00', '9000-09-09 17:00');
        Sanctum::actingAs(User::factory()->admin()->create());

        $statuses = [
            'active' => [$active, $recurringActive, $recurringEveryDay],
            'lapsed' => [$lapsed],
            'scheduled' => [$scheduled, $recurringScheduled, $recurringNotStarted],
        ];
        $ids = 'filter[id][in]=' . implode(',', array_map(fn (AlertSchedule $schedule) => $schedule->schedule_id, array_merge(...array_values($statuses))));
        $expect = function (AlertSchedule ...$schedules): array {
            $ids = array_map(fn (AlertSchedule $schedule): string => (string) $schedule->schedule_id, $schedules);
            sort($ids);

            return $ids;
        };
        $actual = function (string $query): array {
            $ids = $this->ids($query);
            sort($ids);

            return $ids;
        };

        foreach ($statuses as $status => $schedules) {
            $this->assertSame($expect(...$schedules), $actual("?$ids&filter[status]=$status"), "filter[status]=$status");

            // the status attribute agrees with the filter
            foreach ($schedules as $schedule) {
                $this->getJson(self::URI . '/' . $schedule->schedule_id)->assertJsonPath('data.attributes.status', $status);
            }
        }

        $this->assertSame($expect(...$statuses['lapsed'], ...$statuses['scheduled']), $actual("?$ids&filter[status][neq]=active"));
        $this->assertSame($expect(...$statuses['active'], ...$statuses['lapsed']), $actual("?$ids&filter[status][in]=active,lapsed"));
    }

    public function testFilterByBehaviorAndRecurring(): void
    {
        $muted = $this->schedule(['behavior' => MaintenanceBehavior::MuteAlerts]);
        $skipped = $this->schedule(['behavior' => MaintenanceBehavior::SkipAlerts]);
        $recurring = $this->recurringSchedule('1', '2026-06-01 09:00', '9000-09-09 17:00', ['behavior' => MaintenanceBehavior::RunAlerts]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$muted->schedule_id,$skipped->schedule_id,$recurring->schedule_id";
        $this->assertSame([(string) $muted->schedule_id], $this->ids("?$ids&filter[behavior]=muteAlerts"));
        $this->assertSame([(string) $skipped->schedule_id, (string) $recurring->schedule_id], $this->ids("?$ids&filter[behavior][in]=skipAlerts,runAlerts"));
        $this->assertSame([(string) $recurring->schedule_id], $this->ids("?$ids&filter[isRecurring]=true"));
    }

    public function testSearchMatchesTitleAndNotes(): void
    {
        $byTitle = $this->schedule(['title' => 'Firewall upgrade', 'notes' => '']);
        $byNotes = $this->schedule(['title' => 'Change 42', 'notes' => 'firewall cluster']);
        $this->schedule(['title' => 'Switch upgrade', 'notes' => '']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->assertSame(
            [(string) $byTitle->schedule_id, (string) $byNotes->schedule_id],
            $this->ids('?filter[search][contains]=firewall'),
        );
    }

    public function testInvalidFilterValuesAreBadRequests(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '?filter[status]=sometimes')->assertBadRequest();
        $this->getJson(self::URI . '?filter[behavior]=ignoreAlerts')->assertBadRequest();
        $this->getJson(self::URI . '?filter[behavior][in]=muteAlerts,ignoreAlerts')->assertBadRequest();
        $this->getJson(self::URI . '?filter[status][gt]=active')->assertBadRequest();
    }

    public function testDevicesRelationshipListsTheScheduleDevices(): void
    {
        $schedule = $this->schedule();
        $attached = Device::factory()->create();
        Device::factory()->create();
        $schedule->devices()->attach($attached);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . "/$schedule->schedule_id/devices")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'devices')
            ->assertJsonPath('data.0.id', (string) $attached->device_id);
    }

    public function testDeviceGroupsAndLocationsRelationships(): void
    {
        $schedule = $this->schedule();
        $group = DeviceGroup::factory()->create();
        $location = Location::factory()->create();
        DeviceGroup::factory()->create();
        Location::factory()->create();
        $schedule->deviceGroups()->attach($group);
        $schedule->locations()->attach($location);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . "/$schedule->schedule_id")
            ->assertOk()
            ->assertJsonPath('data.relationships.deviceGroups.links.related', route('api.v1.maintenance-schedules.deviceGroups', $schedule->schedule_id))
            ->assertJsonPath('data.relationships.locations.links.related', route('api.v1.maintenance-schedules.locations', $schedule->schedule_id));

        $this->getJson(self::URI . "/$schedule->schedule_id/device-groups")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'device-groups')
            ->assertJsonPath('data.0.id', (string) $group->id);

        $this->getJson(self::URI . "/$schedule->schedule_id/locations")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'locations')
            ->assertJsonPath('data.0.id', (string) $location->id);
    }

    public function testDevicesRelationshipOnlyListsAccessibleDevices(): void
    {
        $schedule = $this->schedule();
        $visible = Device::factory()->create();
        $hidden = Device::factory()->create();
        $schedule->devices()->attach([$visible->device_id, $hidden->device_id]);

        $user = $this->userWithPermissions(['alert-schedule.view']);
        $user->assignRole('user');
        $user->devicesOwned()->attach($visible->device_id);
        Sanctum::actingAs($user);

        $this->getJson(self::URI . "/$schedule->schedule_id/devices")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $visible->device_id);
    }

    public function testViewPermissionIsRequired(): void
    {
        $schedule = $this->schedule();
        // create both users first, acting as one switches the default guard used for new permissions
        $withoutPermission = $this->userWithPermissions([]);
        $withPermission = $this->userWithPermissions(['alert-schedule.view']);

        Sanctum::actingAs($withoutPermission);
        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $schedule->schedule_id)->assertForbidden();

        Sanctum::actingAs($withPermission);
        $this->getJson(self::URI)->assertOk();
        $this->getJson(self::URI . '/' . $schedule->schedule_id)->assertOk();
    }

    public function testDevicesRelationshipRequiresAccessToTheSchedule(): void
    {
        $schedule = $this->schedule();
        $device = Device::factory()->create();
        $schedule->devices()->attach($device);

        $user = $this->userWithPermissions([]);
        $user->assignRole('user');
        $user->devicesOwned()->attach($device->device_id);
        Sanctum::actingAs($user);

        $this->getJson(self::URI . "/$schedule->schedule_id/devices")->assertForbidden();
    }

    public function testWritesAreNotAllowed(): void
    {
        $schedule = $this->schedule(['title' => 'unchanged']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, [])->assertStatus(405);
        $this->putJson(self::URI . '/' . $schedule->schedule_id, [])->assertStatus(405);
        $this->patchJson(self::URI . '/' . $schedule->schedule_id, [])->assertStatus(405);
        $this->deleteJson(self::URI . '/' . $schedule->schedule_id)->assertStatus(405);

        $this->assertDatabaseHas('alert_schedule', ['schedule_id' => $schedule->schedule_id, 'title' => 'unchanged']);
    }

    /**
     * The document shape clients rely on. Adding to it is fine, changing or removing anything
     * needs a new API version once v1 is out of beta, see doc/Developing/API-v1.md.
     */
    public function testDocumentShapeIsFrozen(): void
    {
        $schedule = $this->schedule();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $schedule->schedule_id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame([
            'title',
            'notes',
            'behavior',
            'status',
            'isRecurring',
            'startAt',
            'endAt',
            'recurringDays',
            'recurringStartTime',
            'recurringEndTime',
            'timezone',
        ], array_keys($data['attributes']));
        $this->assertSame(['devices', 'deviceGroups', 'locations'], array_keys($data['relationships']));
    }
}
