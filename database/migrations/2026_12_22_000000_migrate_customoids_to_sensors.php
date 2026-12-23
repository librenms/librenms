<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Alerting\QueryBuilderParser;

return new class extends Migration
{
    /** Columns of custom OIDs that are now only stored on their sensor */
    private const array MOVED = [
        'customoid_current' => 'sensor_current',
        'customoid_prev' => 'sensor_prev',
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
        Schema::table('customoids', function (Blueprint $table): void {
            $table->string('customoid_class', 64)->default('count')->after('customoid_oid');
        });

        DB::transaction(function (): void {
            $this->migrateWidgets($this->createSensors());
            $this->migrateAlertRules();
            $this->migrateAlertTemplates();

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
        DB::table('sensors')->where('sensor_source', 'custom')->delete();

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

            $sensors[$customoid->customoid_id] = DB::table('sensors')->insertGetId([
                'poller_type' => 'snmp',
                'sensor_class' => $class,
                'device_id' => $customoid->device_id,
                'sensor_oid' => $this->numericOid((string) $customoid->customoid_oid),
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

    private function numericOid(string $oid): string
    {
        try {
            return SnmpQuery::numeric()->translate($oid) ?: $oid;
        } catch (Throwable) {
            return $oid; // discovery translates it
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
     * Rules with an SQL query written by hand can not be converted.
     */
    private function migrateAlertRules(): void
    {
        foreach (DB::table('alert_rules')->where('builder', 'like', '%customoids.%')->get() as $rule) {
            $override = json_decode((string) $rule->extra, true)['options']['override_query'] ?? false;
            $builder = json_decode((string) $rule->builder, true);
            if ($override === true || $override === 'on' || ! isset($builder['condition'], $builder['rules'])) {
                continue;
            }

            $converted = $this->convertRules($builder);
            if ($converted === $builder) {
                continue;
            }

            $converted = [
                'condition' => 'AND',
                'rules' => [
                    ...($converted['condition'] === 'AND' ? $converted['rules'] : [['condition' => $converted['condition'], 'rules' => $converted['rules']]]),
                    $this->equalRule('sensors.sensor_type', 'custom'),
                    $this->equalRule('sensors.sensor_index', '`customoids.customoid_id`'),
                ],
                'valid' => true,
            ];

            DB::table('alert_rules')->where('id', $rule->id)->update([
                'builder' => json_encode($converted),
                'query' => QueryBuilderParser::fromJson($converted)->toSql(),
            ]);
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
