<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, string> */
    private const array TYPE_MAP = [
        'f5-ltm-vs' => 'virtual_server',
        'f5-ltm-pool' => 'pool',
        'f5-ltm-poolmember' => 'pool_member',
        'f5-ltm-bwc' => 'bandwidth_controller',
        'f5-gtm-wide' => 'wide_ip',
        'f5-gtm-pool' => 'gslb_pool',
        'f5-cert' => 'certificate',
        'acos-slb-vs' => 'virtual_server',
        'acos-slb-vport' => 'virtual_service',
        'acos-slb-pool' => 'pool',
        'acos-slb-member' => 'pool_member',
        'acos-slb-server' => 'real_server',
    ];

    /** @var array<int, string> */
    private const array F5_POOL_ACTIONS = [
        0 => 'Unused',
        1 => 'Reboot',
        2 => 'Restart',
        3 => 'Failover',
        4 => 'Failover and Restart',
        5 => 'Go Active',
        6 => 'None',
    ];

    public function up(): void
    {
        Schema::create('loadbalancers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('device_id');
            $table->foreign('device_id')->references('device_id')->on('devices')->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('lb_index', 512);
            $table->string('name');
            $table->string('status', 32)->default('unknown');
            $table->string('status_message')->nullable();
            $table->string('address', 64)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('pool')->nullable();
            $table->text('extra')->nullable();
            $table->boolean('disabled')->default(false);
            $table->boolean('ignore')->default(false);

            $table->index(['device_id', 'type']);
        });

        $this->migrateLegacyComponents();
    }

    public function down(): void
    {
        Schema::dropIfExists('loadbalancers');
    }

    private function migrateLegacyComponents(): void
    {
        if (! Schema::hasTable('component') || ! Schema::hasTable('component_prefs')) {
            return;
        }

        $legacyTypes = [...array_keys(self::TYPE_MAP), 'bigip', 'loadbalancers'];

        DB::table('component')
            ->whereIn('type', array_keys(self::TYPE_MAP))
            ->whereIn('device_id', DB::table('devices')->select('device_id'))
            ->orderBy('id')
            ->chunkById(500, function ($components): void {
                $ids = $components->pluck('id')->all();
                $prefsByComponent = DB::table('component_prefs')
                    ->whereIn('component', $ids)
                    ->get()
                    ->groupBy('component')
                    ->map(fn ($rows): array => $rows->pluck('value', 'attribute')->all());

                $rows = [];
                foreach ($components as $component) {
                    $legacyType = (string) $component->type;
                    $type = self::TYPE_MAP[$legacyType] ?? null;
                    if ($type === null) {
                        continue;
                    }

                    $prefs = $prefsByComponent->get($component->id, []);
                    $uid = (string) ($prefs['UID'] ?? '');
                    if ($uid === '') {
                        continue;
                    }

                    $rows[] = $this->mapComponentRow($component, $legacyType, $type, $uid, $prefs);
                }

                if ($rows !== []) {
                    DB::table('loadbalancers')->insert($rows);
                }
            });

        $legacyIds = DB::table('component')->whereIn('type', $legacyTypes)->pluck('id');
        foreach ($legacyIds->chunk(500) as $chunk) {
            DB::table('component_prefs')->whereIn('component', $chunk)->delete();
            if (Schema::hasTable('component_statuslog')) {
                DB::table('component_statuslog')->whereIn('component_id', $chunk)->delete();
            }
            DB::table('component')->whereIn('id', $chunk)->delete();
        }
    }

    /**
     * @param  array<string, string>  $prefs
     * @return array<string, mixed>
     */
    private function mapComponentRow(object $component, string $legacyType, string $type, string $uid, array $prefs): array
    {
        $label = (string) ($component->label ?? '');
        $error = ($component->error ?? '') !== '' ? (string) $component->error : null;

        $status = match ((int) $component->status) {
            0 => 'ok',
            1 => str_contains((string) $error, 'Disabled') ? 'disabled' : 'warning',
            2 => 'error',
            default => 'unknown',
        };

        $name = $label;
        $address = null;
        $port = null;
        $pool = null;
        $extra = [];

        if ($legacyType === 'f5-ltm-vs') {
            $address = ($prefs['IP'] ?? '') !== '' ? $prefs['IP'] : null;
            $port = isset($prefs['port']) && $prefs['port'] !== '' ? (int) $prefs['port'] : null;
            $pool = ($prefs['pool'] ?? '') !== '' ? $prefs['pool'] : null;
        } elseif ($legacyType === 'f5-ltm-pool') {
            $extra = array_filter([
                'monitor' => $prefs['monitor'] ?? null,
                'active_members' => isset($prefs['currentup']) && $prefs['currentup'] !== '' ? (int) $prefs['currentup'] : null,
                'minimum_members' => isset($prefs['minup']) && $prefs['minup'] !== '' ? (int) $prefs['minup'] : null,
                'min_up_enabled' => isset($prefs['minupstatus']) && $prefs['minupstatus'] !== '' ? (int) $prefs['minupstatus'] : null,
                'pool_down_action' => isset($prefs['minupaction']) && $prefs['minupaction'] !== '' ? (self::F5_POOL_ACTIONS[(int) $prefs['minupaction']] ?? null) : null,
                'lb_mode' => isset($prefs['mode']) && $prefs['mode'] !== '' ? (int) $prefs['mode'] : null,
            ], fn (mixed $v): bool => $v !== null && $v !== '');
        } elseif ($legacyType === 'f5-ltm-poolmember') {
            $name = ($prefs['nodename'] ?? '') !== '' ? $prefs['nodename'] : $label;
            $address = ($prefs['IP'] ?? '') !== '' ? $prefs['IP'] : null;
            $port = isset($prefs['port']) && $prefs['port'] !== '' ? (int) $prefs['port'] : null;
            $pool = $label !== '' ? $label : null;
            $extra = array_filter([
                'ratio' => isset($prefs['ratio']) && $prefs['ratio'] !== '' ? (int) $prefs['ratio'] : null,
                'weight' => isset($prefs['weight']) && $prefs['weight'] !== '' ? (int) $prefs['weight'] : null,
                'priority' => isset($prefs['priority']) && $prefs['priority'] !== '' ? (int) $prefs['priority'] : null,
            ], fn (mixed $v): bool => $v !== null);
        } elseif ($legacyType === 'f5-cert') {
            $extra = array_filter([
                'expires_at' => isset($prefs['raw']) && $prefs['raw'] !== '' ? (int) $prefs['raw'] : null,
                'days_left' => isset($prefs['daysLeft']) && $prefs['daysLeft'] !== '' ? (int) $prefs['daysLeft'] : null,
            ], fn (mixed $v): bool => $v !== null);
        } elseif ($legacyType === 'acos-slb-vs') {
            $address = ($prefs['address'] ?? '') !== '' ? $prefs['address'] : null;
            if (isset($prefs['displaystatus']) && $prefs['displaystatus'] !== '') {
                $extra['display_status'] = (int) $prefs['displaystatus'];
            }
        } elseif ($legacyType === 'acos-slb-vport') {
            $address = ($prefs['address'] ?? '') !== '' ? $prefs['address'] : null;
            $port = isset($prefs['port']) && $prefs['port'] !== '' ? (int) $prefs['port'] : null;
            $pool = ($prefs['servicegroup'] ?? '') !== '' ? $prefs['servicegroup'] : null;
            $extra = array_filter([
                'vs_name' => $prefs['vsname'] ?? null,
                'port_type' => isset($prefs['porttype']) && $prefs['porttype'] !== '' ? (int) $prefs['porttype'] : null,
                'enabled' => isset($prefs['enabled']) && $prefs['enabled'] !== '' ? (int) $prefs['enabled'] : null,
            ], fn (mixed $v): bool => $v !== null && $v !== '');
        } elseif ($legacyType === 'acos-slb-pool') {
            $extra = array_filter([
                'group_type' => isset($prefs['grouptype']) && $prefs['grouptype'] !== '' ? (int) $prefs['grouptype'] : null,
                'lb_algorithm' => isset($prefs['lbalgorithm']) && $prefs['lbalgorithm'] !== '' ? (int) $prefs['lbalgorithm'] : null,
            ], fn (mixed $v): bool => $v !== null);
        } elseif ($legacyType === 'acos-slb-member') {
            $name = ($prefs['servername'] ?? '') !== '' ? $prefs['servername'] : $label;
            $port = isset($prefs['port']) && $prefs['port'] !== '' ? (int) $prefs['port'] : null;
            $pool = ($prefs['poolname'] ?? '') !== '' ? $prefs['poolname'] : null;
            if (isset($prefs['priority']) && $prefs['priority'] !== '') {
                $extra['priority'] = (int) $prefs['priority'];
            }
        } elseif ($legacyType === 'acos-slb-server') {
            $address = ($prefs['address'] ?? '') !== '' ? $prefs['address'] : null;
            $extra = array_filter([
                'health_monitor' => $prefs['healthmonitor'] ?? null,
                'enabled' => isset($prefs['enabledstate']) && $prefs['enabledstate'] !== '' ? (int) $prefs['enabledstate'] : null,
                'weight' => isset($prefs['weight']) && $prefs['weight'] !== '' ? (int) $prefs['weight'] : null,
            ], fn (mixed $v): bool => $v !== null && $v !== '');
        }

        return [
            'device_id' => $component->device_id,
            'type' => $type,
            'lb_index' => substr($uid, 0, 512),
            'name' => substr($name, 0, 255),
            'status' => $status,
            'status_message' => $error !== null ? substr($error, 0, 255) : null,
            'address' => $address !== null ? substr($address, 0, 64) : null,
            'port' => $port,
            'pool' => $pool !== null ? substr($pool, 0, 255) : null,
            'extra' => $extra !== [] ? json_encode($extra) : null,
            'disabled' => (bool) $component->disabled,
            'ignore' => (bool) $component->ignore,
        ];
    }
};
