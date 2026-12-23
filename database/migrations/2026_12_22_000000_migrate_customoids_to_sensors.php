<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Alerting\QueryBuilderParser;
use LibreNMS\Util\Oid;

return new class extends Migration
{
    /** Columns of custom OIDs that are now only stored on their sensor */
    private const array MOVED = [
        'customoid_current' => 'sensor_current',
        'customoid_prev' => 'sensor_prev',
        'customoid_deleted' => 'sensor_deleted',
        'lastupdate' => 'lastupdate',
    ];

    private const array UNIT_CLASSES = [
        'temperature' => ['c', '°c', 'degc', 'deg c', 'degrees c', 'celsius'],
        'voltage' => ['v', 'vac', 'vdc', 'volt', 'volts'],
        'current' => ['a', 'amp', 'amps', 'ampere', 'amperes'],
        'power' => ['w', 'watt', 'watts'],
        'power_consumed' => ['kwh'],
        'frequency' => ['hz', 'hertz'],
        'humidity' => ['%rh', '% rh', 'rh'],
        'percent' => ['%', 'percent'],
        'fanspeed' => ['rpm'],
        'dbm' => ['dbm'],
        'tv_signal' => ['dbmv'],
        'bitrate' => ['bps', 'bit/s', 'bits/s'],
        'pressure' => ['kpa'],
        'airflow' => ['cfm'],
        'waterflow' => ['l/m', 'l/min'],
        'runtime' => ['min', 'mins', 'minutes'],
    ];

    private const array USER_FUNCS = ['celsius_to_fahrenheit', 'fahrenheit_to_celsius', 'kelvin_to_celsius', 'uw_to_dbm'];

    public function up(): void
    {
        if (! Schema::hasColumn('customoids', 'customoid_class')) { // exists when an earlier attempt failed
            Schema::table('customoids', function (Blueprint $table): void {
                $table->string('customoid_class', 64)->default('count')->after('customoid_oid');
            });
        }

        DB::transaction(function (): void {
            $this->migrateWidgets($this->createSensors());
            $this->migrateAlertRules();
            $this->migrateAlertTemplates();
            $this->warnAboutDisabledSensors();

            DB::table('config')->whereIn('config_name', ['poller_modules.customoid', 'graph_types.device.customoid'])->delete();
            DB::table('devices_attribs')->where('attrib_type', 'poll_customoid')->delete();
            DB::table('device_graphs')->where('graph', 'customoid')->delete();
        });

        Schema::table('customoids', function (Blueprint $table): void {
            $table->dropColumn(['customoid_deleted', 'customoid_current', 'customoid_prev', 'lastupdate']);
        });
    }

    public function down(): void
    {
        if (DB::table('sensors')->where('sensor_source', 'custom')->delete() > 0) {
            echo 'Alert rules, alert templates and dashboard widgets of custom OIDs are not converted back, change them by hand or restore a backup' . PHP_EOL;
        }

        Schema::table('customoids', function (Blueprint $table): void {
            $table->dropColumn('customoid_class');
            $table->tinyInteger('customoid_deleted')->default(0);
            $table->double('customoid_current')->nullable();
            $table->double('customoid_prev')->nullable();
            $table->timestamp('lastupdate')->useCurrent()->useCurrentOnUpdate();
        });
    }

    /**
     * @return array<int, int> sensor id by custom OID id
     */
    private function createSensors(): array
    {
        $sensors = [];
        $devices = DB::table('devices')->pluck('device_id')->flip();

        foreach (DB::table('customoids')->orderBy('customoid_id')->get() as $customoid) {
            $unit = trim((string) $customoid->customoid_unit);
            $class = $this->classOf($unit);
            $userFunc = in_array($customoid->user_func, self::USER_FUNCS) ? $customoid->user_func : null; // others were ignored
            if ($userFunc === 'celsius_to_fahrenheit') {
                $class = 'count'; // temperature sensors are celsius
            }

            DB::table('customoids')->where('customoid_id', $customoid->customoid_id)->update([
                'customoid_class' => $class,
                'user_func' => $userFunc,
            ]);

            if (! $customoid->customoid_passed || ! $devices->has($customoid->device_id)) {
                continue;
            }

            $oid = $this->numericOid($customoid->device_id, (string) $customoid->customoid_oid);
            if ($oid === null) {
                echo "Custom OID $customoid->customoid_descr of device $customoid->device_id is no longer polled, unable to translate $customoid->customoid_oid" . PHP_EOL;

                continue;
            }

            $sensors[$customoid->customoid_id] = DB::table('sensors')->insertGetId([
                'poller_type' => 'snmp',
                'sensor_class' => $class,
                'device_id' => $customoid->device_id,
                'sensor_oid' => $oid,
                'sensor_index' => (string) $customoid->customoid_id,
                'sensor_type' => 'custom',
                'sensor_source' => 'custom',
                'sensor_descr' => $customoid->customoid_descr . ($class === 'count' && $unit !== '' ? " ($unit)" : ''),
                'sensor_divisor' => $customoid->customoid_divisor,
                'sensor_multiplier' => $customoid->customoid_multiplier,
                'sensor_current' => $customoid->customoid_current,
                'sensor_prev' => $customoid->customoid_prev,
                'sensor_limit' => $customoid->customoid_limit,
                'sensor_limit_warn' => $customoid->customoid_limit_warn,
                'sensor_limit_low' => $customoid->customoid_limit_low,
                'sensor_limit_low_warn' => $customoid->customoid_limit_low_warn,
                'sensor_alert' => $customoid->customoid_alert,
                'user_func' => $userFunc,
                'rrd_type' => $customoid->customoid_datatype === 'COUNTER' ? 'COUNTER' : 'GAUGE',
            ], 'sensor_id');
        }

        return $sensors;
    }

    private function classOf(string $unit): string
    {
        foreach (self::UNIT_CLASSES as $class => $units) {
            if (in_array(mb_strtolower($unit), $units, true)) {
                return $class;
            }
        }

        return 'count';
    }

    private function numericOid(int $deviceId, string $oid): ?string
    {
        // the MIB may be one of the OS
        $numeric = SnmpQuery::device(DeviceCache::get($deviceId))->numeric()->translate($oid);

        return Oid::of($numeric)->isNumeric() ? $numeric : null;
    }

    private function warnAboutDisabledSensors(): void
    {
        $disabled = DB::table('devices_attribs')->where('attrib_type', 'poll_sensors')->where('attrib_value', '0')
            ->whereIn('device_id', DB::table('customoids')->select('device_id'))->pluck('device_id');

        if (DB::table('config')->where('config_name', 'poller_modules.sensors')->value('config_value') === 'false') {
            echo 'Custom OIDs are now polled by the sensors module, which is disabled' . PHP_EOL;
        }
        if ($disabled->isNotEmpty()) {
            echo 'Custom OIDs are now polled by the sensors module, which is disabled for devices: ' . $disabled->implode(', ') . PHP_EOL;
        }
    }

    /**
     * @param  array<int, int>  $sensors
     */
    private function migrateWidgets(array $sensors): void
    {
        foreach (DB::table('users_widgets')->where('settings', 'like', '%"customoid%')->get() as $widget) {
            $settings = json_decode((string) $widget->settings, true);
            if (! is_array($settings) || ! str_starts_with((string) ($settings['graph_type'] ?? ''), 'customoid_')) {
                continue;
            }

            $id = (int) ($settings['graph_customoid'] ?? 0);
            unset($settings['graph_customoid']);
            $settings['graph_type'] = 'sensors';
            $settings['graph_sensors'] = isset($sensors[$id]) ? [$sensors[$id]] : [];
            $settings['title'] = ($settings['title'] ?? null) ?: DB::table('customoids')->where('customoid_id', $id)->value('customoid_descr');

            DB::table('users_widgets')->where('user_widget_id', $widget->user_widget_id)->update(['settings' => json_encode($settings)]);
        }
    }

    /**
     * Rules get the moved values from the sensor of the custom OID, the other columns are still in customoids.
     * Queries written by hand and macros can not be converted.
     */
    private function migrateAlertRules(): void
    {
        foreach (DB::table('alert_rules')->where('builder', 'like', '%customoid%')->orWhere('query', 'like', '%customoid%')->get() as $rule) {
            $override = json_decode((string) $rule->extra, true)['options']['override_query'] ?? false;
            $builder = json_decode((string) $rule->builder, true);
            $convertible = $override !== true && $override !== 'on' && isset($builder['condition'], $builder['rules']);
            $converted = $convertible ? $this->convertRules($builder) : $builder;
            $query = (string) $rule->query;

            if ($converted !== $builder) {
                $converted = [
                    'condition' => 'AND',
                    'rules' => [
                        ...($converted['condition'] === 'AND' ? $converted['rules'] : [['condition' => $converted['condition'], 'rules' => $converted['rules']]]),
                        $this->equalRule('sensors.sensor_type', 'custom'),
                        $this->equalRule('customoids.customoid_id', '`sensors.sensor_index`'),
                    ],
                    'valid' => true,
                ];
                $query = (string) QueryBuilderParser::fromJson($converted)->toSql();

                DB::table('alert_rules')->where('id', $rule->id)->update(['builder' => json_encode($converted), 'query' => $query]);
            }

            if (preg_match('/customoid_(current|prev|deleted)|customoids\.lastupdate/', $query)) {
                echo "Alert rule $rule->name must be changed by hand, it uses columns that moved from customoids to sensors" . PHP_EOL;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function convertRules(array $node): array
    {
        if (isset($node['rules'])) {
            $node['rules'] = array_map($this->convertRules(...), $node['rules']);

            return $node;
        }

        foreach (['id', 'field', 'value'] as $key) {
            foreach (self::MOVED as $column => $sensorColumn) {
                // values are only columns when quoted with backticks
                $quote = $key === 'value' ? '`' : '';
                if (($node[$key] ?? null) === "{$quote}customoids.$column$quote") {
                    $node[$key] = "{$quote}sensors.$sensorColumn$quote";
                }
            }
        }

        return $node;
    }

    /**
     * @return array<string, string>
     */
    private function equalRule(string $field, string $value): array
    {
        return ['id' => $field, 'field' => $field, 'type' => 'string', 'input' => 'text', 'operator' => 'equal', 'value' => $value];
    }

    private function migrateAlertTemplates(): void
    {
        foreach (DB::table('alert_templates')->get() as $template) {
            $columns = ['template' => $template->template, 'title' => $template->title, 'title_rec' => $template->title_rec];
            $converted = array_map(fn (?string $text): ?string => $text === null ? null : str_replace(['customoid_current', 'customoid_prev'], ['sensor_current', 'sensor_prev'], $text), $columns);

            if ($converted !== $columns) {
                DB::table('alert_templates')->where('id', $template->id)->update($converted);
            }
        }
    }
};
