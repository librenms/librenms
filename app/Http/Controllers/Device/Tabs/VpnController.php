<?php

namespace App\Http\Controllers\Device\Tabs;

use App\Http\Controllers\Controller;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\View\View;
use LibreNMS\Interfaces\UI\DeviceTab;

class VpnController extends Controller implements DeviceTab
{
    public function visible(Device $device): bool
    {
        return $device->vpnTunnels()->exists();
    }

    public function slug(): string
    {
        return 'vpn';
    }

    public function icon(): string
    {
        return 'fa-lock';
    }

    public function name(): string
    {
        return __('VPN');
    }

    /**
     * @return array<string, mixed>
     */
    public function data(Device $device, Request $request): array
    {
        return [];
    }

    public function index(Device $device, Request $request): View
    {
        $this->authorize('view', $device);

        $request->validate([
            'graph' => 'nullable|in:bits,pkts',
        ]);

        return view('device.tabs.vpn', [
            'device' => $device,
            'graph' => $request->query('graph'),
            'graph_options' => [
                'none' => ['text' => __('None'), 'link' => route('device.vpn', ['device' => $device])],
                'bits' => ['text' => __('Bits'), 'link' => route('device.vpn', ['device' => $device, 'graph' => 'bits'])],
                'pkts' => ['text' => __('Packets'), 'link' => route('device.vpn', ['device' => $device, 'graph' => 'pkts'])],
            ],
            'tunnels' => $device->vpnTunnels()
                ->orderBy('tunnel_name')
                ->orderBy('peer_addr')
                ->get(),
        ]);
    }
}
