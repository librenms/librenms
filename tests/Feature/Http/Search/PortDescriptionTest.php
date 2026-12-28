<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http\Search;

use App\Facades\LibrenmsConfig;
use App\Models\Ipv4Mac;
use App\Models\Port;
use App\Models\PortsFdb;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\View;
use RuntimeException;

final class PortDescriptionTest extends SearchTestCase
{
    public function testPortsWithoutHostsAreFoundByDescription(): void
    {
        [$ios] = $this->describedPort('Uplink to zzport-core A', ['os' => 'ios']);
        [$junos, $port] = $this->describedPort('zzport-core spare', ['os' => 'junos']);

        $response = $this->results(['q' => 'ZZPORT-core'])->assertJson(['mode' => 'ports', 'ports' => ['total' => 2]]);

        $html = $response->json('ports.html');
        $this->assertStringContainsString('Uplink to zzport-core A', $html);
        $this->assertStringContainsString(route('device.port', ['device' => $junos->device_id, 'port' => $port->port_id]), $html);
        $this->assertStringNotContainsString(route('ports') . '?', $html);

        $this->results(['q' => 'to zzport-core'])->assertJson(['mode' => 'ports', 'ports' => ['total' => 1]]);
        $this->assertNotSame($ios->device_id, $junos->device_id);
    }

    public function testPortsAreAddedToHostResults(): void
    {
        [$device, $port] = $this->describedPort('zzport to 192.0.2.171');
        Ipv4Mac::factory()->create(['device_id' => $device->device_id, 'port_id' => $port->port_id, 'mac_address' => '02c1c1c1c001', 'ipv4_address' => '192.0.2.171']);

        $this->results(['q' => '192.0.2.171'])->assertJson(['mode' => 'host', 'ports' => ['total' => 1]])
            ->assertJsonPath('ports.html', fn ($html): bool => str_contains($html, 'zzport to 192.0.2.171'));
        $this->results(['q' => '192.0.2.'])->assertJson(['mode' => 'list', 'total' => 1, 'ports' => ['total' => 1]]);
        $this->results(['q' => '192.0.2.171', 'view' => 'locations'])->assertJsonMissingPath('ports');
    }

    public function testAnAddressThatWasNotSeenStillSaysSo(): void
    {
        $this->describedPort('zzport reserved for 192.0.2.172');

        $response = $this->results(['q' => '192.0.2.172'])->assertJson(['mode' => 'not_found', 'ports' => ['total' => 1]]);

        $this->assertStringContainsString(__('search.not_found.title'), $response->json('html'));
        $this->assertStringNotContainsString('port description', $response->json('html'));
        $this->assertStringContainsString('zzport reserved for 192.0.2.172', $response->json('ports.html'));
    }

    public function testFiltersApplyToPorts(): void
    {
        [$first] = $this->describedPort('zzport one');
        $this->describedPort('zzport two');

        $this->results(['q' => 'zzport'])->assertJson(['ports' => ['total' => 2]]);
        $this->results(['q' => 'zzport', 'filter' => ['device_id' => ['eq' => $first->device_id]]])->assertJson(['ports' => ['total' => 1]]);
        $this->results(['q' => 'zzport', 'filter' => ['source' => ['eq' => 'port']]])->assertJson(['ports' => ['total' => 2]]);
        $this->results(['q' => 'zzport', 'filter' => ['source' => ['eq' => 'fdb']]])->assertJsonPath('mode', 'not_found');
        $this->results(['q' => 'zzport', 'filter' => ['vlan' => ['eq' => 5]]])->assertJsonPath('mode', 'not_found');
        $this->results(['filter' => ['ifAlias' => ['contains' => 'zzport two']]])->assertJson(['mode' => 'ports', 'ports' => ['total' => 1]]);
        $this->results([])->assertJsonMissingPath('ports');
    }

    public function testPortsHaveTheirOwnPages(): void
    {
        [$device] = $this->describedPort('zzport_many 00');
        foreach (range(1, 11) as $number) {
            Port::factory()->for($device)->create(['ifAlias' => sprintf('zzport_many %02d', $number)]);
        }
        $this->describedPort('zzportXmany');

        $first = $this->results(['q' => 'zzport_many', 'per_page' => 10])->assertJson(['ports' => ['total' => 12]])->json('ports.html');
        $this->assertSame(10, substr_count($first, 'highlightText('));
        $this->assertStringContainsString(e(route('search', ['q' => 'zzport_many', 'per_page' => 10, 'ports_page' => 2])), $first);

        $second = $this->results(['q' => 'zzport_many', 'per_page' => 10, 'page' => 5, 'ports_page' => 2])->json('ports.html');
        $this->assertSame(2, substr_count($second, 'highlightText('));
        $this->assertStringContainsString('zzport_many 11', $second);
    }

    public function testExport(): void
    {
        [$device, $port] = $this->describedPort('zzexport 00');
        $port->update(['ifAdminStatus' => 'up', 'ifOperStatus' => 'up']);
        foreach (range(1, 11) as $number) {
            Port::factory()->for($device)->create(['ifAlias' => sprintf('zzexport %02d', $number)]);
        }
        [$other] = $this->describedPort('=zzexport');

        $all = $this->exported(['q' => 'zzexport', 'export' => 'all', 'page' => 2, 'perPage' => 10]);
        $this->assertCount(13, $all);
        $this->assertSame([$other->display, 'port-name', "'=zzexport", '', '', '', '0', ''], $all[0]);
        $this->assertSame([$device->display, 'port-name', 'zzexport 00', '', '', '', '0', 'Up'], $all[1]);

        $page = $this->exported(['q' => 'zzexport', 'export' => 'page', 'page' => 2, 'perPage' => 10]);
        $this->assertSame(['zzexport 09', 'zzexport 10', 'zzexport 11'], array_column($page, 2));

        $this->assertCount(1, $this->exported(['q' => 'zzexport', 'filter' => ['device_id' => ['eq' => $other->device_id]]]));

        $user = User::factory()->create(['enabled' => 1]);
        $this->actingAs($user)->get(route('search.export.ports'))->assertForbidden();
        $user->assignRole('user');
        $this->assertSame([], $this->exported(['q' => 'zzexport'], $user->fresh()));
    }

    public function testExportKeepsQuotesInOneColumn(): void
    {
        $description = 'zzquote \" ,=1+1,tail';
        $this->describedPort($description);

        $rows = $this->exported(['q' => 'zzquote']);

        $this->assertCount(8, $rows[0]);
        $this->assertSame($description, $rows[0][2]);
    }

    public function testExportIsCompleteWhenPortsChangeMeanwhile(): void
    {
        [$device, $first] = $this->describedPort('zzstable 000');
        foreach (range(1, 149) as $number) {
            Port::factory()->for($device)->create(['ifAlias' => sprintf('zzstable %03d', $number)]);
        }

        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $first): void {
            if (! $changed && str_contains($query->sql, 'ROW_NUMBER')) {
                $changed = true;
                $first->update(['ifAlias' => 'renamed']);
            }
        });
        $descriptions = array_column($this->exported(['q' => 'zzstable']), 2);

        $this->assertTrue($changed);
        $this->assertSame(array_map(fn (int $number): string => sprintf('zzstable %03d', $number), range(0, 149)), $descriptions);
    }

    public function testHostsAreShownWhenThePortsFail(): void
    {
        [$device, $port] = $this->describedPort('zzport to 192.0.2.173');
        Ipv4Mac::factory()->create(['device_id' => $device->device_id, 'port_id' => $port->port_id, 'mac_address' => '02c1c1c1c003', 'ipv4_address' => '192.0.2.173']);
        Exceptions::fake();
        View::composer('search.ports', fn (): never => throw new RuntimeException('ports failed'));

        $this->results(['q' => '192.0.2.173'])->assertJson(['mode' => 'host', 'ports_failed' => true])->assertJsonMissingPath('ports');

        Exceptions::assertReported(RuntimeException::class);
    }

    public function testExportLimitsTheMacsOfAPortAndShowsTheTotal(): void
    {
        [$device, $port] = $this->describedPort('zztrunk');
        PortsFdb::insert(array_map(fn (int $number): array => ['device_id' => $device->device_id, 'port_id' => $port->port_id, 'mac_address' => sprintf('02c2c2c2%04x', $number), 'vlan' => 1], range(1, 103)));

        $rows = $this->exported(['q' => 'zztrunk']);

        $this->assertCount(100, $rows);
        $this->assertSame(['103'], array_values(array_unique(array_column($rows, 6))));
    }

    public function testHostsOnThePortAreShown(): void
    {
        LibrenmsConfig::set('mac_oui.enabled', true);
        DB::table('vendor_ouis')->insert(['oui' => 'f0f0f1', 'vendor' => 'Zzvendor Wireless']);
        [$router, $routerPort] = $this->portOn('router-vlan');
        [$switch, $port] = $this->describedPort('zzhosts AP');
        foreach (['f0f0f1000001', 'f0f0f1000002', 'f0f0f1000003', 'f0f0f1000004', 'ffffffffffff'] as $mac) {
            foreach ([10, 20] as $vlan) {
                PortsFdb::factory()->create(['device_id' => $switch->device_id, 'port_id' => $port->port_id, 'mac_address' => $mac, 'vlan' => $vlan]);
            }
        }
        Ipv4Mac::factory()->create(['device_id' => $router->device_id, 'port_id' => $routerPort->port_id, 'mac_address' => 'f0f0f1000004', 'ipv4_address' => '10.60.1.4']);

        $html = $this->results(['q' => 'zzhosts'])->assertJson(['ports' => ['total' => 1]])->json('ports.html');

        preg_match_all("/highlightMac\\('([^']+)'\\)/", $html, $macs);
        $this->assertSame(['f0f0f1000004', 'f0f0f1000001', 'f0f0f1000002'], $macs[1]);
        $this->assertContains('10.60.1.4', $this->listedIps($html));
        $this->assertStringContainsString('Zzvendor Wireless', $html);
        $this->assertStringContainsString(__('search.host.more', ['count' => 1]), $html);

        $rows = $this->exported(['q' => 'zzhosts']);
        $this->assertCount(4, $rows);
        $this->assertSame(['10.60.1.4', 'f0:f0:f1:00:00:04', 'Zzvendor Wireless'], array_slice($rows[0], 3, 3));

        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');
        $user->devicesOwned()->attach($switch->device_id);
        $this->assertStringNotContainsString('10.60.1.4', $this->results(['q' => 'zzhosts'], $user)->json('ports.html'));
    }

    public function testDeletedAndInaccessiblePortsAreHidden(): void
    {
        [$visible] = $this->describedPort('zzport visible');
        $this->describedPort('zzport hidden');
        Port::factory()->for($visible)->create(['ifAlias' => 'zzport deleted', 'deleted' => 1]);

        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');
        $user->devicesOwned()->attach($visible->device_id);

        $html = $this->results(['q' => 'zzport'], $user)->assertJson(['ports' => ['total' => 1]])->json('ports.html');
        $this->assertStringContainsString('zzport visible', $html);
        $this->results(['q' => 'zzport'])->assertJson(['ports' => ['total' => 2]]);
    }

    public function testPortStatusIsShown(): void
    {
        foreach ([['up', 'up', 'Up'], ['up', 'down', 'Down'], ['down', 'down', 'Shutdown'], [null, null, '-']] as $index => [$admin, $oper, $expected]) {
            [, $port] = $this->describedPort("zzstatus$index");
            $port->update(['ifAdminStatus' => $admin, 'ifOperStatus' => $oper]);

            $this->assertMatchesRegularExpression("#<td rowspan=\"1\">\\s*$expected\\s*</td>#", $this->results(['q' => "zzstatus$index"])->json('ports.html'));
        }
    }

    public function testDescriptionsAreEscaped(): void
    {
        $this->describedPort('zzport <script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $this->results(['q' => 'zzport'])->json('ports.html'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<list<string|null>>
     */
    private function exported(array $params, ?User $user = null): array
    {
        $content = $this->actingAs($user ?? $this->admin())->get(route('search.export.ports', $params))->assertOk()->streamedContent();

        return array_slice(array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim($content))), 1);
    }

    /**
     * @param  array<string, mixed>  $device
     * @return array{\App\Models\Device, Port}
     */
    private function describedPort(string $description, array $device = []): array
    {
        [$device, $port] = $this->portOn('port-name', $device);
        $port->update(['ifAlias' => $description]);

        return [$device, $port];
    }
}
