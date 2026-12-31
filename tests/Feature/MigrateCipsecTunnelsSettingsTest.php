<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\AlertRule;
use App\Models\Device;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use LibreNMS\Tests\DBTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class MigrateCipsecTunnelsSettingsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testDisabledModulesStayDisabledForDiscoveryAndPolling(): void
    {
        $device = Device::factory()->create();
        DB::table('config')->insert([
            ['config_name' => 'poller_modules.cipsec-tunnels', 'config_value' => 'false'], // supported OSes were on anyway
            ['config_name' => 'os.asa.poller_modules.cipsec-tunnels', 'config_value' => 'false'],
        ]);
        DB::table('devices_attribs')->insert(['device_id' => $device->device_id, 'attrib_type' => 'poll_cipsec-tunnels', 'attrib_value' => '0']);

        $this->migrate();

        $this->assertSame([
            'os.asa.discovery_modules.vpn-tunnels' => 'false',
            'os.asa.poller_modules.vpn-tunnels' => 'false',
        ], DB::table('config')->where('config_name', 'like', '%-tunnels')->orderBy('config_name')->pluck('config_value', 'config_name')->all());
        $this->assertSame([
            'discover_vpn-tunnels' => '0',
            'poll_vpn-tunnels' => '0',
        ], DB::table('devices_attribs')->where('device_id', $device->device_id)->orderBy('attrib_type')->pluck('attrib_value', 'attrib_type')->all());
    }

    public function testAlertRulesFollowTheRenamedTableAndStatuses(): void
    {
        $condition = fn (string $table, string $value): array => ['id' => "$table.tunnel_status", 'field' => "$table.tunnel_status", 'type' => 'string', 'input' => 'text', 'operator' => 'equal', 'value' => $value];
        $builder = fn (string $table, string $down, string $idle): array => ['condition' => 'AND', 'rules' => [
            $condition($table, $down),
            ['condition' => 'OR', 'rules' => [$condition($table, $idle), $condition($table, 'active')]],
        ], 'valid' => true];
        $query = fn (string $table, string $down): string => "SELECT * FROM devices,$table WHERE (devices.device_id = ? AND devices.device_id = $table.device_id) AND $table.tunnel_status = \"$down\"";

        $rule = AlertRule::factory()->create([
            'builder' => $builder('ipsec_tunnels', 'destroy', 'waiting'),
            'query' => $query('ipsec_tunnels', 'destroy'),
        ]);

        $this->migrate();

        $rule->refresh();
        $this->assertSame($builder('vpn_tunnels', 'down', 'idle'), $rule->builder);
        $this->assertSame($query('vpn_tunnels', 'down'), $rule->query);
    }

    #[TestWith(["`ipsec_tunnels`.`tunnel_status` = 'destroy'", "`vpn_tunnels`.`tunnel_status` = 'down'"])]
    #[TestWith(["ipsec_tunnels.tunnel_status NOT IN ('active', \"waiting\") AND devices.notes = 'waiting'", "vpn_tunnels.tunnel_status NOT IN ('active', \"idle\") AND devices.notes = 'waiting'"])]
    #[TestWith(["ipsec_tunnels.tunnel_status REGEXP 'destroy|reconnect-wait'", "vpn_tunnels.tunnel_status REGEXP 'down|down'"])]
    public function testCustomQueriesFollowTheRenamedTableAndStatuses(string $old, string $new): void
    {
        $rule = AlertRule::factory()->create(['builder' => [], 'query' => $old]);

        $this->migrate();

        $this->assertSame($new, $rule->refresh()->query);
    }

    public function testDeviceGroupsWithAListOfStatusesAreMigrated(): void
    {
        $rules = fn (string $table, string $value): array => ['condition' => 'AND', 'rules' => [
            ['field' => "$table.tunnel_status", 'operator' => 'in', 'value' => $value],
        ]];
        $id = DB::table('device_groups')->insertGetId(['name' => 'vpn', 'type' => 'dynamic', 'rules' => json_encode($rules('ipsec_tunnels', 'waiting,destroy'))]);

        $this->migrate();

        $this->assertSame($rules('vpn_tunnels', 'idle,down'), json_decode((string) DB::table('device_groups')->where('id', $id)->value('rules'), true));
    }

    private function migrate(): void
    {
        $migration = require base_path('database/migrations/2026_12_22_000001_migrate_cipsec_tunnels_settings.php');
        $migration->up();
    }
}
