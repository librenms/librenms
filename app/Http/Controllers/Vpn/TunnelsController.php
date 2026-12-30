<?php

namespace App\Http\Controllers\Vpn;

use App\Http\Controllers\Controller;
use App\Models\VpnTunnel;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use LibreNMS\Enum\VpnTunnelStatus;

class TunnelsController extends Controller
{
    public function __invoke(Request $request): View
    {
        $request->validate([
            'status' => ['nullable', Rule::enum(VpnTunnelStatus::class)],
            'graph' => 'nullable|in:bits,pkts',
        ]);

        $status = $request->query('status');
        $graph = $request->query('graph');
        $link = fn (array $params): string => route('vpn.tunnels', array_filter(array_merge(['status' => $status, 'graph' => $graph], $params)));

        $statusOptions = ['all' => ['text' => __('All'), 'link' => $link(['status' => null])]];
        foreach (VpnTunnelStatus::cases() as $case) {
            $statusOptions[$case->value] = ['text' => $case->label(), 'link' => $link(['status' => $case->value])];
        }

        return view('vpn.tunnels', [
            'status' => $status ?? 'all',
            'graph' => $graph,
            'status_options' => $statusOptions,
            'graph_options' => [
                'none' => ['text' => __('None'), 'link' => $link(['graph' => null])],
                'bits' => ['text' => __('Bits'), 'link' => $link(['graph' => 'bits'])],
                'pkts' => ['text' => __('Packets'), 'link' => $link(['graph' => 'pkts'])],
            ],
            'tunnels' => VpnTunnel::hasAccess($request->user())
                ->select('vpn_tunnels.*')
                ->join('devices', 'devices.device_id', '=', 'vpn_tunnels.device_id')
                ->when($status, fn ($query) => $query->where('tunnel_status', $status))
                ->with('device')
                ->orderBy('devices.hostname')
                ->orderBy('tunnel_name')
                ->orderBy('peer_addr')
                ->get(),
        ]);
    }
}
