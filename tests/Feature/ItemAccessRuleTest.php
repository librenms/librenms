<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\Permissions;
use App\Models\AlertRule;
use App\Models\BgpPeer;
use App\Models\CustomMap;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Ipv4Address;
use App\Models\Ipv4Mac;
use App\Models\Ipv4Network;
use App\Models\IsisAdjacency;
use App\Models\Link;
use App\Models\Location;
use App\Models\Port;
use App\Models\PortGroup;
use App\Models\PortsFdb;
use App\Models\Sensor;
use App\Models\SslCertificate;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use LibreNMS\Tests\DBTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The item access rule, see doc/Extensions/Authorization.md:
 * x.viewAll sees every x, x.view sees the x on the devices and ports the user can access.
 * A device or port is accessible when it is granted to the user, or the user has device.viewAll or
 * port.viewAll. Access to a device gives access to its ports, access to a port does not give its device.
 *
 * Lists (the hasAccess scope) and single items (the view policy) must both follow it.
 * Update requires the update permission and view of the item.
 *
 * Items reached through devices and ports (locations, groups, maps, ...) follow the same rule: x.view sees
 * the ones tied to a reachable device or port. Containers need any of their devices or ports, items that
 * show other devices (maps, links) need all of them. Empty items have nothing to hide.
 */
final class ItemAccessRuleTest extends DBTestCase
{
    use DatabaseTransactions;

    /** @var array<string, Device> */
    private array $devices;

    /** @var array<string, Port> */
    private array $ports;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('user');
        Role::findOrCreate('global-read');
        foreach (['device', 'port', 'routing', 'sensor', 'location', 'device-group', 'port-group', 'custom-map', 'link', 'alert-rule', 'ssl-certificate'] as $prefix) {
            Permission::findOrCreate("$prefix.view");
            Permission::findOrCreate("$prefix.viewAll");
        }
        Permission::findOrCreate('sensor.update');

        $this->devices = ['a' => Device::factory()->create(), 'b' => Device::factory()->create()];
        $this->ports = [
            'a1' => Port::factory()->for($this->devices['a'])->create(),
            'b1' => Port::factory()->for($this->devices['b'])->create(),
            'b2' => Port::factory()->for($this->devices['b'])->create(),
        ];
    }

    /**
     * Models with their permission prefix and what their items belong to.
     *
     * @return array<string, array{class-string<Device|Port|Sensor|BgpPeer|PortsFdb|Ipv4Mac|IsisAdjacency>, string, 'device'|'port'}>
     */
    public static function models(): array
    {
        return [
            'Device' => [Device::class, 'device', 'device'],
            'Port' => [Port::class, 'port', 'port'],
            'Sensor' => [Sensor::class, 'sensor', 'device'],
            'BgpPeer' => [BgpPeer::class, 'routing', 'device'],
            'PortsFdb' => [PortsFdb::class, 'port', 'port'],
            'Ipv4Mac' => [Ipv4Mac::class, 'port', 'port'],
            'IsisAdjacency' => [IsisAdjacency::class, 'routing', 'port'],
        ];
    }

    /**
     * @param  class-string<Device|Port|Sensor|BgpPeer|PortsFdb|Ipv4Mac|IsisAdjacency>  $model
     * @param  'device'|'port'  $belongsTo
     */
    #[DataProvider('models')]
    public function testListsAndPoliciesFollowTheRule(string $model, string $prefix, string $belongsTo): void
    {
        $items = $this->createItems($model);

        // each case: the user, then the devices and ports it can access, '*' for all, or true when it sees every item
        $cases = [
            'device grant' => [$this->user(["$prefix.view"], devices: ['a']), ['a'], []],
            'port grant' => [$this->user(["$prefix.view"], ports: ['b1']), [], ['b1']],
            'user role with a device grant' => [$this->user([], devices: ['a'], role: 'user'), ['a'], []],
            'device.viewAll' => [$this->user(["$prefix.view", 'device.viewAll']), '*', []],
            'port.viewAll' => [$this->user(["$prefix.view", 'port.viewAll']), [], '*'],
            "$prefix.viewAll" => [$this->user(["$prefix.viewAll"]), true, []],
            'global-read' => [$this->user([], role: 'global-read'), true, []],
            "$prefix.view without grants" => [$this->user(["$prefix.view"]), [], []],
            "device grant without $prefix.view" => [$this->user([], devices: ['a']), [], []],
            "device.viewAll without $prefix.view" => [$this->user(['device.viewAll']), $prefix === 'device' ? true : [], []],
        ];
        Permissions::invalidateCache();

        foreach ($cases as $case => [$user, $devices, $ports]) {
            $expected = array_keys(array_filter($items, fn (array $item): bool => $devices === true
                || $this->accessible($devices, $item['device'])
                || ($belongsTo === 'port' && $this->accessible($ports, $item['port']))));

            $listed = $model::query()->hasAccess($user)->whereKey(array_column($items, 'id'))->pluck($items[array_key_first($items)]['model']->getKeyName())->all();
            $listedNames = array_keys(array_filter($items, fn (array $item): bool => in_array($item['id'], $listed)));
            $viewable = array_keys(array_filter($items, fn (array $item): bool => Gate::forUser($user)->allows('view', $item['model'])));

            $this->assertSame($expected, $listedNames, "$case: list");
            $this->assertSame($expected, $viewable, "$case: view");
        }
    }

    /**
     * Models reached through devices and ports: permission prefix, whether the user role can view them, the fixture.
     *
     * @return array<string, array{string, bool, string}>
     */
    public static function derivedModels(): array
    {
        return [
            'Location' => ['location', true, 'locations'],
            'DeviceGroup' => ['device-group', true, 'deviceGroups'],
            'PortGroup' => ['port-group', true, 'portGroups'],
            'CustomMap' => ['custom-map', true, 'customMaps'],
            'Link' => ['link', true, 'links'],
            'AlertRule' => ['alert-rule', true, 'alertRules'],
            'SslCertificate' => ['ssl-certificate', true, 'sslCertificates'],
            'Ipv4Address' => ['port', true, 'ipv4Addresses'],
            'Ipv4Network' => ['port', true, 'ipv4Networks'],
        ];
    }

    #[DataProvider('derivedModels')]
    public function testDerivedItemsFollowTheRule(string $prefix, bool $userRoleViews, string $fixture): void
    {
        /** @var array<string, array{model: Location|DeviceGroup|PortGroup|CustomMap|Link|AlertRule|SslCertificate|Ipv4Address|Ipv4Network, visible: Closure(list<string>, list<string>): bool}> $items */
        $items = $this->{$fixture}();
        $model = array_first($items)['model']::class;

        // each case: permissions, granted devices, granted ports, role
        $cases = [
            'device grant' => [["$prefix.view"], ['a'], [], null],
            'port grant' => [["$prefix.view"], [], ['b1'], null],
            'user role with a device grant' => [[], ['a'], [], 'user'],
            'device.viewAll' => [["$prefix.view", 'device.viewAll'], [], [], null],
            'port.viewAll' => [["$prefix.view", 'port.viewAll'], [], [], null],
            "$prefix.viewAll" => [["$prefix.viewAll"], [], [], null],
            'global-read' => [[], [], [], 'global-read'],
            "$prefix.view without grants" => [["$prefix.view"], [], [], null],
            "device grant without $prefix.view" => [[], ['a'], [], null],
        ];
        $users = array_map(fn (array $case): User => $this->user($case[0], $case[1], $case[2], $case[3]), $cases);
        Permissions::invalidateCache();

        foreach ($cases as $case => [$permissions, $devices, $ports, $role]) {
            $user = $users[$case];
            $expected = array_keys(array_filter($items, function (array $item) use ($prefix, $userRoleViews, $permissions, $devices, $ports, $role): bool {
                if (in_array("$prefix.viewAll", $permissions, true) || $role === 'global-read') {
                    return true;
                }
                if (! in_array("$prefix.view", $permissions, true) && ! ($role === 'user' && $userRoleViews)) {
                    return false;
                }

                $reachableDevices = in_array('device.viewAll', $permissions, true) ? array_keys($this->devices) : $devices;
                $reachablePorts = in_array('port.viewAll', $permissions, true) || in_array('device.viewAll', $permissions, true)
                    ? array_keys($this->ports)
                    : array_values(array_unique([...$ports, ...array_keys(array_filter($this->ports, fn (Port $port): bool => in_array($this->deviceName($port), $reachableDevices, true)))]));

                return $item['visible']($reachableDevices, $reachablePorts);
            }));

            $ids = array_map(fn (array $item): int => (int) $item['model']->getKey(), $items);
            $listed = $model::query()->hasAccess($user)->whereKey($ids)->pluck((new $model)->getKeyName())->all();
            $listedNames = array_keys(array_filter($ids, fn (int $id): bool => in_array($id, $listed)));
            $viewable = array_keys(array_filter($items, fn (array $item): bool => Gate::forUser($user)->allows('view', $item['model'])));

            $this->assertSame($expected, $listedNames, "$case: list");
            $this->assertSame($expected, $viewable, "$case: view");
        }
    }

    /**
     * @return array<string, array{model: Location, visible: Closure(list<string>, list<string>): bool}>
     */
    private function locations(): array
    {
        $items = [];
        foreach ($this->devices as $name => $device) {
            $location = Location::factory()->create();
            $device->update(['location_id' => $location->id]);
            $items["location-$name"] = ['model' => $location, 'visible' => fn (array $devices): bool => in_array($name, $devices, true)];
        }
        $items['location-empty'] = ['model' => Location::factory()->create(), 'visible' => fn (): bool => true];

        return $items;
    }

    /**
     * @return array<string, array{model: DeviceGroup, visible: Closure(list<string>, list<string>): bool}>
     */
    private function deviceGroups(): array
    {
        $items = [];
        foreach (['a' => ['a'], 'ab' => ['a', 'b'], 'empty' => []] as $name => $members) {
            $group = DeviceGroup::factory()->create(['type' => 'static']);
            $group->devices()->attach(array_map(fn (string $device): int => $this->devices[$device]->device_id, $members));
            $items["group-$name"] = ['model' => $group, 'visible' => fn (array $devices): bool => $members === [] || array_intersect($members, $devices) !== []];
        }

        return $items;
    }

    /**
     * @return array<string, array{model: PortGroup, visible: Closure(list<string>, list<string>): bool}>
     */
    private function portGroups(): array
    {
        $items = [];
        foreach (['a1' => ['a1'], 'b1' => ['b1'], 'empty' => []] as $name => $members) {
            $group = PortGroup::factory()->create();
            $group->ports()->attach(array_map(fn (string $port): int => $this->ports[$port]->port_id, $members));
            $items["group-$name"] = ['model' => $group, 'visible' => fn (array $devices, array $ports): bool => $members === [] || array_intersect($members, $ports) !== []];
        }

        return $items;
    }

    /**
     * @return array<string, array{model: CustomMap, visible: Closure(list<string>, list<string>): bool}>
     */
    private function customMaps(): array
    {
        $items = [];
        foreach (['a' => ['a'], 'ab' => ['a', 'b'], 'empty' => [null]] as $name => $nodes) {
            $map = new CustomMap;
            $map->forceFill(['name' => "map-$name", 'width' => '800px', 'height' => '600px', 'options' => [], 'newnodeconfig' => [], 'newedgeconfig' => []])->save();
            foreach ($nodes as $node) {
                $map->nodes()->forceCreate([
                    'device_id' => $node === null ? null : $this->devices[$node]->device_id,
                    'label' => 'node', 'style' => 'box', 'size' => 25, 'border_width' => 1,
                    'text_face' => 'arial', 'text_size' => 14, 'text_colour' => '#000000', 'x_pos' => 0, 'y_pos' => 0,
                ]);
            }
            $members = array_filter($nodes);
            $items["map-$name"] = ['model' => $map, 'visible' => fn (array $devices): bool => array_diff($members, $devices) === []];
        }

        return $items;
    }

    /**
     * @return array<string, array{model: Link, visible: Closure(list<string>, list<string>): bool}>
     */
    private function links(): array
    {
        $items = [];
        foreach (['a1-b1' => ['a1', 'b1'], 'a1-unknown' => ['a1', null], 'b1-unknown' => ['b1', null]] as $name => [$local, $remote]) {
            $link = Link::factory()->create([
                'local_port_id' => $this->ports[$local]->port_id,
                'local_device_id' => $this->ports[$local]->device_id,
                'remote_port_id' => $remote === null ? null : $this->ports[$remote]->port_id,
                'remote_device_id' => $remote === null ? 0 : $this->ports[$remote]->device_id,
            ]);
            $items["link-$name"] = ['model' => $link, 'visible' => fn (array $devices, array $ports): bool => in_array($local, $ports, true) && ($remote === null || in_array($remote, $ports, true))];
        }

        return $items;
    }

    /**
     * @return array<string, array{model: AlertRule, visible: Closure(list<string>, list<string>): bool}>
     */
    private function alertRules(): array
    {
        $location = Location::factory()->create();
        $this->devices['a']->update(['location_id' => $location->id]);
        $group = DeviceGroup::factory()->create(['type' => 'static']);
        $group->devices()->attach($this->devices['b']->device_id);

        $byDevice = AlertRule::factory()->create();
        $byDevice->devices()->attach($this->devices['a']->device_id);
        $byGroup = AlertRule::factory()->create();
        $byGroup->groups()->attach($group->id);
        $byLocation = AlertRule::factory()->create();
        $byLocation->locations()->attach($location->id);

        return [
            'rule-device-a' => ['model' => $byDevice, 'visible' => fn (array $devices): bool => in_array('a', $devices, true)],
            'rule-group-b' => ['model' => $byGroup, 'visible' => fn (array $devices): bool => in_array('b', $devices, true)],
            'rule-location-a' => ['model' => $byLocation, 'visible' => fn (array $devices): bool => in_array('a', $devices, true)],
            // unmapped rules apply to every device, the fixture devices are all of them only with device.viewAll
            'rule-unmapped' => ['model' => AlertRule::factory()->create(), 'visible' => fn (array $devices): bool => count($devices) === count($this->devices)],
        ];
    }

    /**
     * @return array<string, array{model: SslCertificate, visible: Closure(list<string>, list<string>): bool}>
     */
    private function sslCertificates(): array
    {
        $items = [];
        foreach (['a', 'b', null] as $name) {
            $certificate = new SslCertificate;
            $certificate->forceFill(['host' => 'example.com', 'port' => 443, 'device_id' => $name === null ? null : $this->devices[$name]->device_id])->save();
            $items['certificate-' . ($name ?? 'no-device')] = ['model' => $certificate, 'visible' => fn (array $devices): bool => $name === null || in_array($name, $devices, true)];
        }

        return $items;
    }

    /**
     * @return array<string, array{model: Ipv4Address, visible: Closure(list<string>, list<string>): bool}>
     */
    private function ipv4Addresses(): array
    {
        $items = [];
        foreach ($this->ports as $name => $port) {
            $items["address-$name"] = [
                'model' => Ipv4Address::factory()->create(['port_id' => $port->port_id, 'ipv4_network_id' => Ipv4Network::factory()->create()->ipv4_network_id]),
                'visible' => fn (array $devices, array $ports): bool => in_array($name, $ports, true),
            ];
        }

        return $items;
    }

    /**
     * @return array<string, array{model: Ipv4Network, visible: Closure(list<string>, list<string>): bool}>
     */
    private function ipv4Networks(): array
    {
        $items = [];
        foreach (['a1', 'b1'] as $name) {
            $network = Ipv4Network::factory()->create();
            Ipv4Address::factory()->create(['port_id' => $this->ports[$name]->port_id, 'ipv4_network_id' => $network->ipv4_network_id]);
            $items["network-$name"] = ['model' => $network, 'visible' => fn (array $devices, array $ports): bool => in_array($name, $ports, true)];
        }
        $items['network-empty'] = ['model' => Ipv4Network::factory()->create(), 'visible' => fn (): bool => true];

        return $items;
    }

    public function testUpdateRequiresViewOfTheItem(): void
    {
        $sensor = Sensor::factory()->create(['device_id' => $this->devices['a']->device_id]);

        $cases = [
            'update with a device grant, no view' => [$this->user(['sensor.update'], devices: ['a']), false],
            'update and view with a device grant' => [$this->user(['sensor.update', 'sensor.view'], devices: ['a']), true],
            'update and view without grants' => [$this->user(['sensor.update', 'sensor.view']), false],
            'update and viewAll without grants' => [$this->user(['sensor.update', 'sensor.viewAll']), true],
            'update and view with device.viewAll' => [$this->user(['sensor.update', 'sensor.view', 'device.viewAll']), true],
        ];
        Permissions::invalidateCache();

        foreach ($cases as $case => [$user, $expected]) {
            $this->assertSame($expected, Gate::forUser($user)->allows('update', $sensor), $case);
        }
    }

    /**
     * @param  list<string>|'*'  $granted
     */
    private function accessible(array|string $granted, ?string $name): bool
    {
        return $name !== null && ($granted === '*' || in_array($name, $granted, true));
    }

    /**
     * One item per device, or per port, named after it.
     *
     * @param  class-string<Device|Port|Sensor|BgpPeer|PortsFdb|Ipv4Mac|IsisAdjacency>  $model
     * @return array<string, array{model: Model, id: int, device: string, port: string|null}>
     */
    private function createItems(string $model): array
    {
        $items = [];

        if ($model === Device::class) {
            foreach ($this->devices as $name => $device) {
                $items[$name] = ['model' => $device, 'id' => $device->device_id, 'device' => $name, 'port' => null];
            }

            return $items;
        }

        if ($model === Port::class) {
            foreach ($this->ports as $name => $port) {
                $items[$name] = ['model' => $port, 'id' => $port->port_id, 'device' => $this->deviceName($port), 'port' => $name];
            }

            return $items;
        }

        if (in_array($model, [Sensor::class, BgpPeer::class], true)) {
            foreach ($this->devices as $name => $device) {
                $item = $model::factory()->create(['device_id' => $device->device_id]);
                $items[$name] = ['model' => $item, 'id' => $item->getKey(), 'device' => $name, 'port' => null];
            }

            return $items;
        }

        foreach ($this->ports as $name => $port) {
            $item = $model::factory()->create(['device_id' => $port->device_id, 'port_id' => $port->port_id, ...($model === IsisAdjacency::class ? ['ifIndex' => $port->ifIndex] : [])]);
            $items[$name] = ['model' => $item, 'id' => $item->getKey(), 'device' => $this->deviceName($port), 'port' => $name];
        }

        return $items;
    }

    private function deviceName(Port $port): string
    {
        return (string) array_search($port->device_id, array_map(fn (Device $device): int => $device->device_id, $this->devices), true);
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $devices  names of granted devices
     * @param  list<string>  $ports  names of granted ports
     */
    private function user(array $permissions, array $devices = [], array $ports = [], ?string $role = null): User
    {
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole($role);
        }
        $user->givePermissionTo($permissions);
        foreach ($devices as $name) {
            $user->devicesOwned()->attach($this->devices[$name]->device_id);
        }
        foreach ($ports as $name) {
            $user->portsOwned()->attach($this->ports[$name]->port_id);
        }

        return $user;
    }
}
