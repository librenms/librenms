<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\Loadbalancer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Enum\LoadBalancerStatus;
use LibreNMS\Enum\LoadBalancerType;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class LoadBalancerTabTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
    }

    public function testTabOnlyShownWithLoadBalancerData(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $tabLink = 'href="' . route('device.loadbalancer', ['device' => $device]) . '"';

        $this->actingAs($this->admin())
            ->get(route('device.notes', ['device' => $device]))
            ->assertOk()
            ->assertDontSee($tabLink, false);

        $this->createLoadbalancer($device, LoadBalancerType::Certificate, 'default.crt');
        $this->app->forgetScopedInstances(); // a new request, the controller is scoped

        $this->actingAs($this->admin())
            ->get(route('device.notes', ['device' => $device]))
            ->assertOk()
            ->assertSee($tabLink, false);
    }

    public function testTabWorksForAnyOsWithLoadBalancerRows(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);
        $vs = $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'generic-vs', [
            'address' => '192.0.2.50',
            'port' => 443,
        ]);

        $this->actingAs($this->admin())
            ->get(route('device.notes', ['device' => $device]))
            ->assertOk()
            ->assertSee('href="' . route('device.loadbalancer', ['device' => $device]) . '"', false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device]))
            ->assertOk()
            ->assertSee('Virtual Servers (1)')
            ->assertSee('generic-vs')
            ->assertSee('192.0.2.50:443')
            ->assertSee('type=virtual-servers&amp;id=' . $vs->id, false)
            ->assertSee('type=device_loadbalancer_conns', false);
    }

    public function testF5VirtualServersListLinksDefaultPool(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $pool = $this->createLoadbalancer($device, LoadBalancerType::Pool, 'Pool <1>');
        $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'VS <1>', [
            'address' => '192.0.2.1',
            'port' => 443,
            'pool' => 'Pool <1>',
            'status' => LoadBalancerStatus::Error,
            'status_message' => 'Offline',
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'VS 2', [
            'pool' => 'Missing Pool',
            'status' => LoadBalancerStatus::Warning,
            'status_message' => 'Degraded',
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device]))
            ->assertOk()
            ->assertSeeInOrder(['Virtual Servers (2)', 'Pools (1)'])
            ->assertSee('VS &lt;1&gt;', false)
            ->assertSee('192.0.2.1:443')
            ->assertSee('Missing Pool')
            ->assertSee('type=pools&amp;id=' . $pool->id, false)
            ->assertSee('type=device_loadbalancer_conns', false)
            ->assertSee('lb_type=virtual_server', false)
            ->assertSee('graph=loadbalancer_conns', false);

        $this->assertLabel('label-danger', 'Offline', (string) $response->getContent());
        $this->assertLabel('label-warning', 'Degraded', (string) $response->getContent());
    }

    public function testF5VirtualServerRowGraphs(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $vs = $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'VS 1');

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'graph' => 'loadbalancer_bits']))
            ->assertOk()
            ->assertSee('type=loadbalancer_bits&legend=yes')
            ->assertSee('id=' . $vs->id, false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'graph' => 'not_a_graph']))
            ->assertOk()
            ->assertDontSee('type=not_a_graph', false);
    }

    public function testF5PoolDetailShowsOnlyItsMembers(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $pool = $this->createLoadbalancer($device, LoadBalancerType::Pool, 'Pool 1', [
            'extra' => ['minimum_members' => 2, 'active_members' => 1, 'pool_down_action' => 'Failover', 'monitor' => 'http'],
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::Pool, 'Pool 10');
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'Node <A>', [
            'pool' => 'Pool 1',
            'address' => '192.0.2.5',
            'port' => 80,
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'Other Node', [
            'pool' => 'Pool 10',
        ]);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pools', 'id' => $pool->id]))
            ->assertOk()
            ->assertSee('Pool Down Action')
            ->assertSee('Failover')
            ->assertSee('Pool Members (1)')
            ->assertSee('Node &lt;A&gt;', false)
            ->assertSee('192.0.2.5:80')
            ->assertDontSee('Other Node')
            ->assertSee('type=loadbalancer_conns', false)
            ->assertSee('id=' . $pool->id, false);
    }

    public function testF5PoolMembersSectionLinksPools(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $pool = $this->createLoadbalancer($device, LoadBalancerType::Pool, 'Pool 1');
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'Node A', [
            'pool' => 'Pool 1',
            'address' => '192.0.2.5',
            'port' => 80,
            'status' => LoadBalancerStatus::Error,
            'status_message' => 'Offline',
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'Pool 1', [
            'pool' => 'Pool 1',
            'address' => '192.0.2.6',
            'port' => 80,
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pool-members']))
            ->assertOk()
            ->assertSee('Pool Members (2)')
            ->assertSee('Node A')
            ->assertSeeInOrder(['192.0.2.6:80', 'type=pools'], false)
            ->assertSee('>Pool 1</a></td>', false)
            ->assertSee('type=pools&amp;id=' . $pool->id, false);

        $this->assertLabel('label-danger', 'Offline', (string) $response->getContent());
    }

    public function testF5SectionWithoutDetailsShowsItemGraphs(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $wide = $this->createLoadbalancer($device, LoadBalancerType::WideIp, 'www.example.com');

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device]))
            ->assertOk()
            ->assertSee('Wide IPs (1)')
            ->assertSee('type=wide-ips&amp;id=' . $wide->id, false)
            ->assertSee('type=device_loadbalancer_requests', false)
            ->assertSee('lb_type=wide_ip', false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'wide-ips', 'id' => $wide->id]))
            ->assertOk()
            ->assertSee('www.example.com')
            ->assertSee('type=loadbalancer_requests', false)
            ->assertDontSee('type=device_loadbalancer_requests', false);
    }

    public function testNetscalerVirtualServers(): void
    {
        $device = Device::factory()->create(['os' => 'netscaler']);
        $vsvr = $this->createNetscalerVserver($device, 'web <vs>', [
            'status' => LoadBalancerStatus::Disabled,
            'status_message' => 'Out of Service',
            'extra' => ['protocol' => 'http'],
        ]);
        $this->createNetscalerVserver($device, 'ipv6-vs', [
            'address' => '2001:db8::1',
            'port' => 443,
            'extra' => ['protocol' => 'ssl'],
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'graph' => 'loadbalancer_conns']))
            ->assertOk()
            ->assertSee('Virtual Servers (2)')
            ->assertSee('web &lt;vs&gt;', false)
            ->assertSee('192.0.2.10:80')
            ->assertSee('[2001:db8::1]:443')
            ->assertSee('http')
            ->assertSee('type=loadbalancer_conns&legend=yes')
            ->assertSee('type=device_loadbalancer_bits', false)
            ->assertDontSee('type=loadbalancer_bits', false);

        $this->assertLabel('label-warning', 'Out of Service', (string) $response->getContent());

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'id' => $vsvr->id]))
            ->assertOk()
            ->assertSee('http')
            ->assertSee('type=loadbalancer_bits', false)
            ->assertSee('type=loadbalancer_currconns', false);
    }

    public function testListSortsByAnyColumn(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        foreach ([
            'alpha' => [9, LoadBalancerStatus::Ok, null],
            'beta' => [100, LoadBalancerStatus::Error, 'Down'],
            'gamma' => [2, LoadBalancerStatus::Disabled, 'Disabled'],
        ] as $name => [$active, $status, $message]) {
            $this->createLoadbalancer($device, LoadBalancerType::Pool, $name, [
                'status' => $status,
                'status_message' => $message,
                'extra' => ['active_members' => $active, 'minimum_members' => 1],
            ]);
        }
        $list = ['device' => $device, 'type' => 'pools'];

        // numeric columns compare by value (100 > 9 > 2), not lexicographically
        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', $list + ['sort' => 'active_members', 'order' => 'desc']))
            ->assertOk()
            ->assertSeeInOrder(['beta', 'alpha', 'gamma'])
            ->assertSee('sort=active_members&amp;order=asc', false)
            ->assertSee('fa-sort-down', false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', $list + ['sort' => 'status', 'order' => 'desc']))
            ->assertOk()
            ->assertSeeInOrder(['beta', 'gamma', 'alpha']);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', $list + ['sort' => 'name', 'order' => 'desc', 'graph' => 'loadbalancer_bits']))
            ->assertOk()
            ->assertSeeInOrder(['gamma', 'beta', 'alpha'])
            ->assertSee('graph=loadbalancer_bits&amp;sort=active_members&amp;order=asc', false);

        // empty values arrive as null (ConvertEmptyStringsToNull) and fall back to the defaults
        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', $list) . '&sort=&order=')
            ->assertOk()
            ->assertSeeInOrder(['alpha', 'beta', 'gamma'])
            ->assertSee('fa-sort-up', false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', $list + ['sort' => 'not-a-column']))
            ->assertOk()
            ->assertSeeInOrder(['alpha', 'beta', 'gamma'])
            ->assertDontSee('fa-sort-', false);
    }

    public function testColumnsKeepTheirKeysWhenTranslated(): void
    {
        // titles without ascii letters used to become empty sort keys and collide
        app('translator')->addLines(['*.Active Members' => '活动成员', '*.Minimum Members' => '最小成员'], 'zh-CN');
        $device = Device::factory()->create(['os' => 'f5']);
        $this->createLoadbalancer($device, LoadBalancerType::Pool, 'alpha', ['extra' => ['active_members' => 10, 'minimum_members' => 1]]);
        $this->createLoadbalancer($device, LoadBalancerType::Pool, 'beta', ['extra' => ['active_members' => 30, 'minimum_members' => 1]]);

        $this->actingAs($this->admin())
            ->withSession(['preferences' => ['locale' => 'zh-CN']])
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pools', 'sort' => 'active_members', 'order' => 'desc']))
            ->assertOk()
            ->assertSeeInOrder(['活动成员', '最小成员', 'beta', 'alpha'])
            ->assertSee('sort=active_members&amp;order=asc', false)
            ->assertSee('sort=minimum_members&amp;order=asc', false);
    }

    public function testSectionCountsAreQueriedOnce(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'VS 1');

        DB::enableQueryLog();
        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device]))
            ->assertOk()
            ->assertSee('Virtual Servers (1)');

        $countQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'count(*) as total'));
        $this->assertCount(1, $countQueries);
    }

    public function testUnknownSectionAndItemFallBack(): void
    {
        $device = Device::factory()->create(['os' => 'acsw']);
        $vs = $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'vip-1');

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'certificates', 'id' => 999999]))
            ->assertOk()
            ->assertSee('vip-1')
            ->assertSee('graph=loadbalancer_bits', false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'virtual-servers', 'id' => $vs->id]))
            ->assertOk()
            ->assertSee('vip-1')
            ->assertSee('type=loadbalancer_bits', false)
            ->assertDontSee('graph=loadbalancer_bits', false);
    }

    public function testUserWithoutAccessIsForbidden(): void
    {
        $device = Device::factory()->create(['os' => 'f5']);
        $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'VS 1');

        $this->actingAs(User::factory()->create(['enabled' => 1]))
            ->get(route('device.loadbalancer', ['device' => $device]))
            ->assertForbidden();
    }

    public function testOptionsComeFromTheQueryString(): void
    {
        $device = Device::factory()->create(['os' => 'acsw']);
        $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'vip-1');
        $this->createLoadbalancer($device, LoadBalancerType::Pool, 'farm-1');

        // legacy /key=value path segments redirect to the query string
        $this->actingAs($this->admin())
            ->get("/device/device=$device->device_id/tab=loadbalancer/type=pools/")
            ->assertRedirect(route('device.loadbalancer', ['device' => $device, 'type' => 'pools']))
            ->assertStatus(301);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pools']))
            ->assertOk()
            ->assertSee('farm-1')
            ->assertDontSee('vip-1');

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'id' => 'abc', 'order' => 'sideways']))
            ->assertSessionHasErrors(['id', 'order']);
    }

    public function testCiscoAceSectionsAndGraphs(): void
    {
        $device = Device::factory()->create(['os' => 'acsw']);
        $vs = $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'vip <a>', [
            'address' => '10.0.0.10',
            'port' => 443,
            'extra' => ['policy_map' => 'policy-prod'],
        ]);
        $pool = $this->createLoadbalancer($device, LoadBalancerType::Pool, 'farm-1', [
            'status' => LoadBalancerStatus::Error,
            'status_message' => 'Server Farm is Inactive',
            'extra' => ['predictor' => 'Least Connections', 'description' => 'Web tier'],
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'web1', [
            'address' => '10.1.0.1',
            'port' => 8080,
            'pool' => 'farm-1',
            'status' => LoadBalancerStatus::Error,
            'status_message' => 'Health probe failed',
            'extra' => ['weight' => 8],
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::RealServer, 'web1', [
            'address' => '10.1.0.1',
            'extra' => ['weight' => 10, 'description' => 'Primary node'],
        ]);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'graph' => 'loadbalancer_conns']))
            ->assertOk()
            ->assertSeeInOrder(['Virtual Servers (1)', 'Pools (1)', 'Pool Members (1)', 'Real Servers (1)'])
            ->assertSee('vip &lt;a&gt;', false)
            ->assertSee('10.0.0.10:443')
            ->assertSee('policy-prod')
            ->assertSee('type=loadbalancer_conns', false)
            ->assertSee('type=device_loadbalancer_bits', false)
            ->assertSee('id=' . $vs->id, false);

        $response = $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pools']))
            ->assertOk()
            ->assertSee('farm-1')
            ->assertSee('Least Connections')
            ->assertSee('graph=loadbalancer_currconns', false)
            ->assertDontSee('graph=loadbalancer_bits', false);

        $this->assertLabel('label-danger', 'Server Farm is Inactive', (string) $response->getContent());

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pools', 'id' => $pool->id]))
            ->assertOk()
            ->assertSee('Web tier')
            ->assertSee('Pool Members (1)')
            ->assertSee('web1')
            ->assertSee('10.1.0.1:8080')
            ->assertSee('type=loadbalancer_currconns', false)
            ->assertDontSee('type=loadbalancer_bits', false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'real-servers']))
            ->assertOk()
            ->assertSee('web1')
            ->assertSee('10.1.0.1')
            ->assertSee('type=device_loadbalancer_currconns', false)
            ->assertDontSee('type=device_loadbalancer_bits', false);
    }

    public function testAcosSectionsListSlbObjects(): void
    {
        $device = Device::factory()->create(['os' => 'acos']);
        $vs = $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, 'vs <web>', [
            'address' => '10.0.0.10',
            'status' => LoadBalancerStatus::Error,
            'status_message' => 'Virtual Server is Down',
        ]);
        $pool = $this->createLoadbalancer($device, LoadBalancerType::Pool, 'sg-web');
        $this->createLoadbalancer($device, LoadBalancerType::VirtualService, 'vs <web>:80', [
            'address' => '10.0.0.10',
            'port' => 80,
            'pool' => 'sg-web',
            'extra' => ['vs_name' => 'vs <web>'],
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'web1', [
            'port' => 80,
            'pool' => 'sg-web',
            'extra' => ['priority' => 1],
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::RealServer, 'web1', [
            'address' => '10.1.0.1',
            'extra' => ['health_monitor' => 'ping'],
        ]);

        $response = $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device]))
            ->assertOk()
            ->assertSeeInOrder(['Virtual Servers (1)', 'Virtual Services (1)', 'Pools (1)', 'Pool Members (1)', 'Real Servers (1)'])
            ->assertSee('vs &lt;web&gt;', false)
            ->assertSee('10.0.0.10')
            ->assertSee('type=device_loadbalancer_currconns', false)
            ->assertSee('lb_type=virtual_server', false)
            ->assertSee('graph=loadbalancer_currconns', false);

        $this->assertLabel('label-danger', 'Virtual Server is Down', (string) $response->getContent());

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'virtual-services']))
            ->assertOk()
            ->assertSee('10.0.0.10:80')
            ->assertSee('type=pools&amp;id=' . $pool->id, false);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'real-servers']))
            ->assertOk()
            ->assertSee('Health Monitor')
            ->assertSee('10.1.0.1')
            ->assertSee('ping');

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'virtual-servers', 'id' => $vs->id]))
            ->assertOk()
            ->assertSee('type=loadbalancer_bits', false)
            ->assertSee('id=' . $vs->id, false);
    }

    public function testAcosPoolDetailShowsOnlyItsMembers(): void
    {
        $device = Device::factory()->create(['os' => 'acos']);
        $pool = $this->createLoadbalancer($device, LoadBalancerType::Pool, 'sg-web');
        $this->createLoadbalancer($device, LoadBalancerType::Pool, 'sg-web2');
        $this->createLoadbalancer($device, LoadBalancerType::RealServer, 'web1', ['address' => '10.1.0.1']);
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'web1', [
            'port' => 80,
            'pool' => 'sg-web',
            'status' => LoadBalancerStatus::Error,
            'status_message' => 'Pool Member is Down',
            'extra' => ['priority' => 2],
        ]);
        $this->createLoadbalancer($device, LoadBalancerType::PoolMember, 'other', [
            'port' => 80,
            'pool' => 'sg-web2',
        ]);

        $this->actingAs($this->admin())
            ->get(route('device.loadbalancer', ['device' => $device, 'type' => 'pools', 'id' => $pool->id]))
            ->assertOk()
            ->assertSee('Pool Members (1)')
            ->assertSee('web1')
            ->assertSee('10.1.0.1:80')
            ->assertSee('Pool Member is Down')
            ->assertDontSee('other')
            ->assertSee('type=loadbalancer_currconns', false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createLoadbalancer(Device $device, LoadBalancerType $type, string $name, array $attributes = []): Loadbalancer
    {
        return Loadbalancer::factory()->for($device)->create($attributes + [
            'type' => $type,
            'name' => $name,
            'address' => null,
            'port' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createNetscalerVserver(Device $device, string $name, array $attributes = []): Loadbalancer
    {
        return $this->createLoadbalancer($device, LoadBalancerType::VirtualServer, $name, $attributes + [
            'address' => '192.0.2.10',
            'port' => 80,
            'extra' => ['protocol' => 'http'],
        ]);
    }

    private function assertLabel(string $class, string $text, string $html): void
    {
        $this->assertMatchesRegularExpression('/class="label ' . $class . '">\s*' . preg_quote($text, '/') . '\s*</', $html);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');

        return $admin;
    }
}
