<?php

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use App\Models\VpnTunnel;

class MaintenanceCleanupVpnTunnels extends LnmsCommand
{
    protected $name = 'maintenance:cleanup-vpn-tunnels';

    public function handle(): int
    {
        $days = (int) LibrenmsConfig::get('vpn_tunnels_purge');

        if ($days <= 0) {
            $this->warn(__('commands.maintenance:cleanup-vpn-tunnels.disabled'));

            return 0;
        }

        $count = VpnTunnel::onlyTrashed()->where('deleted_at', '<', now()->subDays($days))->forceDelete();
        $this->line(__('commands.maintenance:cleanup-vpn-tunnels.delete', ['days' => $days, 'count' => $count]));

        return 0;
    }
}
