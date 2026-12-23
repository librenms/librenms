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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Enum\MaintenanceBehavior;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;

final class MaintenanceScheduleWriteApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/maintenance-schedules';

    /**
     * Now is Monday 15 June 2026, 12:00 UTC.
     */
    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
        $this->travelTo(Carbon::parse('2026-06-15 12:00:00', 'UTC'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function send(string $method, string $uri, array $data): TestResponse
    {
        return $this->json($method, $uri, ['data' => $data], ['Content-Type' => 'application/vnd.api+json']);
    }

    /**
     * @param  list<int>  $ids
     * @return array{data: list<array{type: string, id: string}>}
     */
    private function identifiers(string $type, array $ids): array
    {
        return ['data' => array_map(fn (int $id): array => ['type' => $type, 'id' => (string) $id], $ids)];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $relationships
     * @return array{type: string, attributes: array<string, mixed>, relationships: array<string, mixed>}
     */
    private function document(array $attributes = [], ?array $relationships = null): array
    {
        return [
            'type' => 'maintenance-schedules',
            'attributes' => [
                'title' => 'Fibre works',
                'startAt' => '2026-06-20T01:00:00Z',
                'endAt' => '2026-06-20T05:00:00Z',
                ...$attributes,
            ],
            'relationships' => $relationships ?? ['devices' => $this->identifiers('devices', [Device::factory()->create()->device_id])],
        ];
    }

    private function schedule(): AlertSchedule
    {
        $schedule = AlertSchedule::factory()->create([
            'title' => 'Existing',
            'notes' => 'Some notes',
            'behavior' => MaintenanceBehavior::MuteAlerts,
            'start' => Carbon::parse('2026-06-20 01:00:00', 'UTC'),
            'end' => Carbon::parse('2026-06-20 05:00:00', 'UTC'),
        ]);
        $schedule->devices()->attach(Device::factory()->create());

        return $schedule;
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
     * @param  TestResponse<Response>  $response
     * @return list<string>
     */
    private function errorPointers(TestResponse $response): array
    {
        return array_values(array_unique(array_column(array_column($response->json('errors'), 'source'), 'pointer')));
    }

    public function testCreateOneTimeSchedule(): void
    {
        $device = Device::factory()->create();
        $group = DeviceGroup::factory()->create();
        $location = Location::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document(['notes' => 'Ref CHG123', 'behavior' => 'runAlerts'], [
            'devices' => $this->identifiers('devices', [$device->device_id]),
            'deviceGroups' => $this->identifiers('device-groups', [$group->id]),
            'locations' => $this->identifiers('locations', [$location->id]),
        ]))->assertCreated();

        $schedule = AlertSchedule::findOrFail($response->json('data.id'));
        $response->assertHeader('Location', route('api.v1.maintenance-schedules.show', $schedule->schedule_id))
            ->assertHeader('Content-Type', 'application/vnd.api+json')
            ->assertJsonPath('data.type', 'maintenance-schedules')
            ->assertJsonPath('data.attributes.title', 'Fibre works')
            ->assertJsonPath('data.attributes.notes', 'Ref CHG123')
            ->assertJsonPath('data.attributes.behavior', 'runAlerts')
            ->assertJsonPath('data.attributes.status', 'scheduled')
            ->assertJsonPath('data.attributes.isRecurring', false)
            ->assertJsonPath('data.attributes.startAt', '2026-06-20T01:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', '2026-06-20T05:00:00.000000Z');

        $this->assertSame([$device->device_id], $schedule->devices()->pluck('devices.device_id')->all());
        $this->assertSame([$group->id], $schedule->deviceGroups()->pluck('device_groups.id')->all());
        $this->assertSame([$location->id], $schedule->locations()->pluck('locations.id')->all());
    }

    public function testCreateUsesDefaultsForLeftOutAttributes(): void
    {
        LibrenmsConfig::set('alert.scheduled_maintenance_default_behavior', MaintenanceBehavior::MuteAlerts->value);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('POST', self::URI, $this->document())
            ->assertCreated()
            ->assertJsonPath('data.attributes.notes', '')
            ->assertJsonPath('data.attributes.behavior', 'muteAlerts')
            ->assertJsonPath('data.attributes.isRecurring', false);
    }

    public function testTimesWithAnOffsetAreConverted(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('POST', self::URI, $this->document(['startAt' => '2026-06-20T13:00:00+12:00', 'endAt' => '2026-06-20T17:00:00+12:00']))
            ->assertCreated()
            ->assertJsonPath('data.attributes.startAt', '2026-06-20T01:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', '2026-06-20T05:00:00.000000Z');
    }

    public function testCreateRecurringSchedule(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document([
            'isRecurring' => true,
            'startAt' => '2026-06-15',
            'endAt' => null,
            'recurringDays' => ['saturday', 'sunday'],
            'recurringStartTime' => '22:00',
            'recurringEndTime' => '02:00',
        ]))->assertCreated()
            ->assertJsonPath('data.attributes.isRecurring', true)
            ->assertJsonPath('data.attributes.startAt', '2026-06-15T22:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', null)
            ->assertJsonPath('data.attributes.recurringDays', ['saturday', 'sunday'])
            ->assertJsonPath('data.attributes.recurringStartTime', '22:00')
            ->assertJsonPath('data.attributes.recurringEndTime', '02:00');

        $schedule = AlertSchedule::findOrFail($response->json('data.id'));
        $this->assertSame(['Sa', 'Su'], $schedule->recurring_day);
        $this->assertSame(9000, $schedule->end->year);
    }

    public function testRecurringScheduleWithEndDateAndEveryDay(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('POST', self::URI, $this->document([
            'isRecurring' => true,
            'startAt' => '2026-06-15T09:30:00Z',
            'endAt' => '2026-06-30',
            'recurringStartTime' => '01:00',
            'recurringEndTime' => '03:00',
        ]))->assertCreated()
            ->assertJsonPath('data.attributes.startAt', '2026-06-15T01:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', '2026-06-30T03:00:00.000000Z')
            ->assertJsonPath('data.attributes.recurringDays', ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']);
    }

    public function testValidationErrorsPointToAttributes(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document([
            'title' => '',
            'behavior' => 'sleepAlerts',
            'endAt' => '2026-06-19T05:00:00Z',
        ]))->assertUnprocessable();

        $this->assertEqualsCanonicalizing(
            ['/data/attributes/title', '/data/attributes/behavior', '/data/attributes/endAt'],
            $this->errorPointers($response),
        );
        $this->assertSame('422', $response->json('errors.0.status'));
    }

    public function testDatesMustBeIso8601(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document(['startAt' => 'next monday', 'endAt' => '20/06/2026']))
            ->assertUnprocessable();

        $this->assertEqualsCanonicalizing(['/data/attributes/startAt', '/data/attributes/endAt'], $this->errorPointers($response));
    }

    public function testRecurringScheduleNeedsTimesAndAValidEndDate(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document([
            'isRecurring' => true,
            'startAt' => '2026-06-15',
            'endAt' => '2026-06-14',
            'recurringDays' => ['funday'],
        ]))->assertUnprocessable();

        $this->assertEqualsCanonicalizing(
            ['/data/attributes/recurringDays/0', '/data/attributes/recurringStartTime', '/data/attributes/recurringEndTime', '/data/attributes/endAt'],
            $this->errorPointers($response),
        );
    }

    public function testUnknownAttributesAreRejected(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document(['color' => 'red']))->assertUnprocessable();

        $this->assertSame(['/data/attributes'], $this->errorPointers($response));
    }

    public function testAtLeastOneTargetIsRequired(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document(relationships: []))->assertUnprocessable();
        $this->assertSame(['/data/relationships'], $this->errorPointers($response));

        $response = $this->send('POST', self::URI, $this->document(relationships: ['devices' => ['data' => []]]))->assertUnprocessable();
        $this->assertSame(['/data/relationships'], $this->errorPointers($response));
    }

    public function testRelatedRecordsMustExistAndBeVisible(): void
    {
        $hidden = Device::factory()->create();
        $user = $this->userWithPermissions(['alert-schedule.create']);
        $user->assignRole('user');
        Sanctum::actingAs($user);

        $response = $this->send('POST', self::URI, $this->document(relationships: [
            'devices' => $this->identifiers('devices', [$hidden->device_id, 999999]),
        ]))->assertUnprocessable();

        $this->assertSame(['/data/relationships/devices/data/0/id', '/data/relationships/devices/data/1/id'], $this->errorPointers($response));
        $this->assertSame(0, AlertSchedule::where('title', 'Fibre works')->count());
    }

    public function testRelatedTypesMustMatch(): void
    {
        $location = Location::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $response = $this->send('POST', self::URI, $this->document(relationships: [
            'locations' => ['data' => [['type' => 'devices', 'id' => (string) $location->id]]],
        ]))->assertUnprocessable();

        $this->assertSame(['/data/relationships/locations/data/0/type'], $this->errorPointers($response));
    }

    public function testDocumentConflicts(): void
    {
        $schedule = $this->schedule();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('POST', self::URI, ['type' => 'devices', 'attributes' => []])
            ->assertStatus(409)
            ->assertJsonPath('errors.0.status', '409');

        $this->send('PATCH', self::URI . "/$schedule->schedule_id", ['type' => 'maintenance-schedules', 'id' => '999999', 'attributes' => []])
            ->assertStatus(409);

        $this->send('POST', self::URI, [...$this->document(), 'id' => '123'])
            ->assertForbidden();
    }

    public function testUnsupportedIncludesAreBadRequests(): void
    {
        $schedule = $this->schedule();
        $count = AlertSchedule::query()->count();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('POST', self::URI . '?include=devices', $this->document())
            ->assertStatus(400)
            ->assertJsonPath('errors.0.status', '400')
            ->assertJsonPath('errors.0.source.parameter', 'include');

        $this->send('PATCH', self::URI . "/$schedule->schedule_id?include=devices", ['type' => 'maintenance-schedules', 'id' => (string) $schedule->schedule_id])
            ->assertStatus(400)
            ->assertJsonPath('errors.0.source.parameter', 'include');

        $this->send('POST', self::URI . '?include[]=devices', $this->document())
            ->assertStatus(400)
            ->assertJsonPath('errors.0.source.parameter', 'include');

        $this->assertSame($count, AlertSchedule::query()->count());
    }

    public function testUpdateOnlyChangesWhatIsSent(): void
    {
        $schedule = $this->schedule();
        $devices = $schedule->devices()->pluck('devices.device_id')->all();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . "/$schedule->schedule_id", [
            'type' => 'maintenance-schedules',
            'id' => (string) $schedule->schedule_id,
            'attributes' => ['title' => 'Renamed'],
        ])->assertOk()
            ->assertJsonPath('data.attributes.title', 'Renamed')
            ->assertJsonPath('data.attributes.notes', 'Some notes')
            ->assertJsonPath('data.attributes.behavior', 'muteAlerts')
            ->assertJsonPath('data.attributes.startAt', '2026-06-20T01:00:00.000000Z')
            ->assertJsonPath('data.attributes.endAt', '2026-06-20T05:00:00.000000Z');

        $this->assertSame($devices, $schedule->devices()->pluck('devices.device_id')->all());
    }

    public function testUpdateReplacesSentRelationships(): void
    {
        $schedule = $this->schedule();
        $location = Location::factory()->create();
        $schedule->locations()->attach($location);
        $device = Device::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . "/$schedule->schedule_id", [
            'type' => 'maintenance-schedules',
            'id' => (string) $schedule->schedule_id,
            'relationships' => ['devices' => $this->identifiers('devices', [$device->device_id])],
        ])->assertOk();

        $this->assertSame([$device->device_id], $schedule->devices()->pluck('devices.device_id')->all());
        $this->assertSame([$location->id], $schedule->locations()->pluck('locations.id')->all());
    }

    public function testEndingAScheduleNow(): void
    {
        $schedule = $this->schedule();
        $schedule->start = Carbon::now()->subHour();
        $schedule->save();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . "/$schedule->schedule_id", [
            'type' => 'maintenance-schedules',
            'id' => (string) $schedule->schedule_id,
            'attributes' => ['endAt' => Carbon::now()->toIso8601ZuluString()],
        ])->assertOk()
            ->assertJsonPath('data.attributes.endAt', '2026-06-15T12:00:00.000000Z');
    }

    public function testFetchedScheduleCanBeSentBack(): void
    {
        $schedule = $this->schedule();
        Sanctum::actingAs(User::factory()->admin()->create());

        $fetched = $this->getJson(self::URI . "/$schedule->schedule_id")->assertOk()->json('data');
        unset($fetched['links'], $fetched['relationships']);

        $this->send('PATCH', self::URI . "/$schedule->schedule_id", $fetched)
            ->assertOk()
            ->assertJsonPath('data.attributes', $fetched['attributes']);
    }

    public function testSwitchingToRecurring(): void
    {
        $schedule = $this->schedule();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->send('PATCH', self::URI . "/$schedule->schedule_id", [
            'type' => 'maintenance-schedules',
            'id' => (string) $schedule->schedule_id,
            'attributes' => ['isRecurring' => true, 'endAt' => null, 'recurringStartTime' => '01:00', 'recurringEndTime' => '05:00'],
        ])->assertOk()
            ->assertJsonPath('data.attributes.isRecurring', true)
            ->assertJsonPath('data.attributes.endAt', null)
            ->assertJsonPath('data.attributes.recurringStartTime', '01:00');
    }

    public function testDelete(): void
    {
        $schedule = $this->schedule();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->delete(self::URI . "/$schedule->schedule_id")->assertNoContent();

        $this->assertDatabaseMissing('alert_schedule', ['schedule_id' => $schedule->schedule_id]);
        $this->assertDatabaseMissing('alert_schedulables', ['schedule_id' => $schedule->schedule_id]);
    }

    public function testWritesNeedTheirPermission(): void
    {
        $schedule = $this->schedule();
        // create the users first, acting as one switches the default guard used for new permissions
        $viewer = $this->userWithPermissions(['alert-schedule.view']);
        $editor = $this->userWithPermissions(['alert-schedule.view', 'alert-schedule.create', 'alert-schedule.update', 'alert-schedule.delete']);
        $editor->assignRole('user');
        $device = Device::factory()->create();
        $editor->devicesOwned()->attach($device->device_id);
        $document = $this->document(relationships: ['devices' => $this->identifiers('devices', [$device->device_id])]);

        Sanctum::actingAs($viewer);
        $this->send('POST', self::URI, $document)->assertForbidden();
        $this->send('PATCH', self::URI . "/$schedule->schedule_id", ['type' => 'maintenance-schedules', 'id' => (string) $schedule->schedule_id])->assertForbidden();
        $this->delete(self::URI . "/$schedule->schedule_id")->assertForbidden();

        Sanctum::actingAs($editor);
        $this->send('POST', self::URI, $document)->assertCreated();
        $this->send('PATCH', self::URI . "/$schedule->schedule_id", ['type' => 'maintenance-schedules', 'id' => (string) $schedule->schedule_id])->assertOk();
        $this->delete(self::URI . "/$schedule->schedule_id")->assertNoContent();
    }
}
