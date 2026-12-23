<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->migrateModuleSettings();
        $this->migrateDeviceModules();
        $this->migrateRules('alert_rules', 'builder', 'query');
        $this->migrateRules('device_groups', 'rules', 'pattern');
    }

    /**
     * The module was only discovered while polling and is now enabled by default.
     * It used to be off globally and on for the supported OSes, so the global setting did not turn it off for them.
     */
    private function migrateModuleSettings(): void
    {
        $settings = DB::table('config')->where('config_name', 'like', '%poller_modules.cipsec-tunnels');

        foreach ($settings->pluck('config_value', 'config_name') as $name => $value) {
            $scope = substr((string) $name, 0, -strlen('poller_modules.cipsec-tunnels'));
            if ($scope !== '' && json_decode((string) $value) === false) {
                DB::table('config')->updateOrInsert(['config_name' => $scope . 'poller_modules.vpn-tunnels'], ['config_value' => 'false']);
                DB::table('config')->updateOrInsert(['config_name' => $scope . 'discovery_modules.vpn-tunnels'], ['config_value' => 'false']);
            }
        }

        $settings->delete();
    }

    private function migrateDeviceModules(): void
    {
        $overrides = DB::table('devices_attribs')->where('attrib_type', 'poll_cipsec-tunnels');

        foreach ($overrides->pluck('attrib_value', 'device_id') as $deviceId => $value) {
            foreach (['poll_vpn-tunnels', 'discover_vpn-tunnels'] as $attribute) {
                DB::table('devices_attribs')->insert(['device_id' => $deviceId, 'attrib_type' => $attribute, 'attrib_value' => $value]);
            }
        }

        $overrides->delete();
    }

    private function migrateRules(string $table, string $rulesColumn, string $queryColumn): void
    {
        $rows = DB::table($table)->where($rulesColumn, 'like', '%ipsec_tunnels%')->orWhere($queryColumn, 'like', '%ipsec_tunnels%')->get();

        foreach ($rows as $row) {
            $update = [];

            if ($row->$queryColumn) {
                $query = preg_replace('/\bipsec_tunnels\b/', 'vpn_tunnels', $row->$queryColumn);
                $update[$queryColumn] = preg_replace_callback(
                    '/(vpn_tunnels\.tunnel_status\s*!?=\s*["\'])([^"\']*)/',
                    fn (array $matches): string => $matches[1] . $this->status($matches[2]),
                    $query,
                );
            }

            $rules = json_decode(preg_replace('/\bipsec_tunnels\b/', 'vpn_tunnels', (string) $row->$rulesColumn), true);
            if (is_array($rules)) {
                $update[$rulesColumn] = json_encode($this->migrateNode($rules));
            }

            DB::table($table)->where('id', $row->id)->update($update);
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function migrateNode(array $node): array
    {
        if (isset($node['rules'])) {
            $node['rules'] = array_map($this->migrateNode(...), $node['rules']);
        } elseif (($node['field'] ?? null) === 'vpn_tunnels.tunnel_status' && is_string($node['value'] ?? null)) {
            $node['value'] = $this->status($node['value']);
        }

        return $node;
    }

    private function status(string $status): string
    {
        return match ($status) {
            'destroy', 'badconfig', 'lingering', 'reconnect-wait', 'closing' => 'down',
            'waiting', 'ondemand' => 'idle',
            'initiating-eap', 'initiating-auth', 'initial', 'childless' => 'negotiating',
            default => $status,
        };
    }

    public function down(): void
    {
        //
    }
};
