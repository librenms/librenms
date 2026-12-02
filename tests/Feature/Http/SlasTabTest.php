<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Facades\LibrenmsConfig;
use App\Facades\Rrd;
use App\Models\Device;
use App\Models\Sla;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use LibreNMS\Exceptions\RrdCachedConnectionException;
use LibreNMS\RRD\RrdNaming;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class SlasTabTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
    }

    public function testListFiltersByTypeAndStatus(): void
    {
        $device = Device::factory()->create();
        Sla::factory()->for($device)->create(['sla_nr' => 11, 'rtt_type' => 'jitter', 'tag' => 'Jitter <Tag>', 'opstatus' => 0]);
        Sla::factory()->for($device)->create(['sla_nr' => 12, 'rtt_type' => 'echo', 'tag' => 'Echo Tag', 'opstatus' => 2]);

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device]))
            ->assertOk()
            ->assertSee('Jitter &lt;Tag&gt;', false)
            ->assertSee('Echo Tag')
            ->assertSee('type=device_sla', false)
            ->assertSee('slas?view=jitter', false)
            ->assertSee('slas?opstatus=down', false);

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device, 'view' => 'jitter']))
            ->assertOk()
            ->assertSee('Jitter &lt;Tag&gt;', false)
            ->assertDontSee('Echo Tag');

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device, 'opstatus' => 'down']))
            ->assertOk()
            ->assertSee('Echo Tag')
            ->assertDontSee('Jitter &lt;Tag&gt;', false);
    }

    public function testDetailShowsTypeGraphs(): void
    {
        $device = Device::factory()->create();
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'jitter']);

        $this->actingAs($this->admin())
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertOk()
            ->assertSee('Round Trip Time')
            ->assertSee('Mean Opinion Score')
            ->assertSee('type=device_sla_jitter-mos', false);
    }

    public function testDetailLinkUsesSlaRoute(): void
    {
        $device = Device::factory()->create();
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'jitter']);

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device]))
            ->assertOk()
            ->assertSee(route('device.slas.show', ['device' => $device, 'sla' => $sla]), false);
    }

    public function testEmptyAndInvalidOptions(): void
    {
        $device = Device::factory()->create();

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device]) . '?view=&opstatus=')
            ->assertOk()
            ->assertViewHas('type', 'all')
            ->assertViewHas('status', 'all');

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device, 'opstatus' => 'sideways']))
            ->assertSessionHasErrors('opstatus');
    }

    public function testSlaOfAnotherDeviceIsNotFound(): void
    {
        $device = Device::factory()->create();
        $sla = Sla::factory()->for(Device::factory())->create();

        $this->actingAs($this->admin())
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertNotFound();
    }

    public function testDeletedSlaIsNotFound(): void
    {
        $device = Device::factory()->create();
        $sla = Sla::factory()->for($device)->create(['deleted' => 1]);

        $this->actingAs($this->admin())
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertNotFound();
    }

    public function testLegacyPathsRedirect(): void
    {
        $device = Device::factory()->create();
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'jitter']);

        $this->actingAs($this->admin())
            ->get("device/$device->device_id/slas/view=jitter/opstatus=up")
            ->assertStatus(301)
            ->assertRedirect(route('device.slas', ['device' => $device, 'view' => 'jitter', 'opstatus' => 'up']));

        $this->actingAs($this->admin())
            ->get("device/$device->device_id/slas/id=$sla->sla_id")
            ->assertStatus(301)
            ->assertRedirect(route('device.slas', ['device' => $device, 'id' => $sla->sla_id]));

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device, 'id' => $sla->sla_id]))
            ->assertStatus(301)
            ->assertRedirect(route('device.slas.show', ['device' => $device, 'sla' => $sla]));
    }

    public function testUnauthorizedUserIsForbidden(): void
    {
        $device = Device::factory()->create();
        $sla = Sla::factory()->for($device)->create();

        $user = User::factory()->create(['enabled' => 1]);

        $this->actingAs($user)->get(route('device.slas', ['device' => $device]))->assertForbidden();
        $this->actingAs($user)->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))->assertForbidden();
    }

    public function testJunosShowsGraphsForExistingRrdFiles(): void
    {
        $device = Device::factory()->create(['os' => 'junos']);
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'UdpEcho']);
        $this->fakeRrdFiles($sla, [$sla->rtt_type, 'jitter']);

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device]))
            ->assertOk()
            ->assertSee(route('device.slas.show', ['device' => $device, 'sla' => $sla]), false);

        $this->actingAs($this->admin())
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertOk()
            ->assertSee('Round Trip Time')
            ->assertSee('type=device_sla_loss', false)
            ->assertSee('Packet Loss')
            ->assertSee('type=device_sla_spread', false)
            ->assertSee('RTT Spread')
            ->assertSee('type=device_sla_jitter_rtt', false)
            ->assertSee('Jitter');
    }

    public function testJunosOnlyShowsGraphsWithData(): void
    {
        $device = Device::factory()->create(['os' => 'junos']);
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'UdpEcho']);
        $this->fakeRrdFiles($sla, ['jitter']);

        $this->actingAs($this->admin())
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertOk()
            ->assertSee('type=device_sla_jitter_rtt', false)
            ->assertDontSee('type=device_sla_loss', false)
            ->assertDontSee('type=device_sla_spread', false);
    }

    public function testJunosWithoutRrdFilesHasNoDetails(): void
    {
        $device = Device::factory()->create(['os' => 'junos']);
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'UdpEcho']);
        $this->fakeRrdFiles($sla, []);

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device]))
            ->assertOk()
            ->assertDontSee(route('device.slas.show', ['device' => $device, 'sla' => $sla]), false);

        $this->actingAs($this->admin())
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertOk()
            ->assertSee('Round Trip Time')
            ->assertDontSee('type=device_sla_loss', false)
            ->assertDontSee('type=device_sla_spread', false)
            ->assertDontSee('type=device_sla_jitter_rtt', false);
    }

    public function testNonJunosUnknownTypeHasNoDetails(): void
    {
        $device = Device::factory()->create(['os' => 'ios']);
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'UdpEcho']);
        $this->fakeRrdFiles($sla, ['UdpEcho', 'jitter']);

        $this->actingAs($this->admin())
            ->get(route('device.slas', ['device' => $device]))
            ->assertOk()
            ->assertDontSee(route('device.slas.show', ['device' => $device, 'sla' => $sla]), false);
    }

    public function testJunosRrdExceptionInCheckIsHandledGracefully(): void
    {
        $device = Device::factory()->create(['os' => 'junos']);
        $sla = Sla::factory()->for($device)->create(['rtt_type' => 'UdpEcho']);

        Rrd::partialMock();
        Rrd::shouldReceive('checkRrdExists')->andThrow(new RrdCachedConnectionException('rrdcached unavailable'));

        $admin = $this->admin();
        $this->actingAs($admin)
            ->get(route('device.slas', ['device' => $device]))
            ->assertOk()
            ->assertDontSee(route('device.slas.show', ['device' => $device, 'sla' => $sla]), false);

        $this->actingAs($admin)
            ->get(route('device.slas.show', ['device' => $device, 'sla' => $sla]))
            ->assertOk()
            ->assertSee('Round Trip Time')
            ->assertDontSee('type=device_sla_loss', false)
            ->assertDontSee('type=device_sla_spread', false)
            ->assertDontSee('type=device_sla_jitter_rtt', false);
    }

    /**
     * Point rrd_dir at a temporary directory holding exactly the given metric files of the SLA.
     *
     * @param  list<string>  $types
     */
    private function fakeRrdFiles(Sla $sla, array $types): void
    {
        $rrdDir = sys_get_temp_dir() . '/librenms-rrd-test-' . uniqid();
        $previous = LibrenmsConfig::get('rrd_dir');
        LibrenmsConfig::set('rrd_dir', $rrdDir);
        $this->beforeApplicationDestroyed(function () use ($rrdDir, $previous): void {
            LibrenmsConfig::set('rrd_dir', $previous);
            File::deleteDirectory($rrdDir);
        });

        $sla->setRelation('device', $sla->device()->first());
        foreach ($types as $type) {
            $path = RrdNaming::metricName($sla->metricIdentity($type))->fullPath();
            File::ensureDirectoryExists(dirname($path));
            touch($path);
        }
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');

        return $admin;
    }
}
