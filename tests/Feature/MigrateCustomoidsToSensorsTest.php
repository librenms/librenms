<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use App\Models\AlertRule;
use App\Models\Device;
use Illuminate\Support\Facades\DB;
use LibreNMS\Alerting\QueryBuilderParser;
use LibreNMS\Tests\InMemoryDbTestCase;

final class MigrateCustomoidsToSensorsTest extends InMemoryDbTestCase
{
    private Device $device;

    /** @var object{up: callable, down: callable} */
    private object $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = Device::factory()->create();
        $this->migration = require database_path('migrations/2026_12_22_000000_migrate_customoids_to_sensors.php');
        $this->migration->down();
    }

    public function testCustomOidsBecomeSensors(): void
    {
        $this->customoid('Inlet', ['customoid_unit' => 'C', 'customoid_current' => 21.5, 'customoid_limit' => 30, 'customoid_alert' => 1]);
        $this->customoid('Outlet', ['customoid_unit' => 'F', 'user_func' => 'celsius_to_fahrenheit']);
        $this->customoid('Queue', ['customoid_unit' => 'msgs', 'customoid_datatype' => 'COUNTER', 'user_func' => 'unknown']);
        $this->customoid('Untested', ['customoid_passed' => 0]);

        $this->migration->up();

        $sensors = $this->device->sensors()->orderBy('sensor_id')->get();
        $this->assertSame(['Inlet', 'Outlet (F)', 'Queue (msgs)'], $sensors->pluck('sensor_descr')->all());
        $this->assertSame(['temperature', 'count', 'count'], $sensors->pluck('sensor_class')->all());
        $this->assertSame([null, 'celsius_to_fahrenheit', null], $sensors->pluck('user_func')->all());
        $this->assertSame(['GAUGE', 'GAUGE', 'COUNTER'], $sensors->pluck('rrd_type')->all());
        $this->assertSame([21.5, 30.0, 1], [$sensors[0]->sensor_current, $sensors[0]->sensor_limit, $sensors[0]->sensor_alert]);
        $this->assertEquals(0, $sensors[1]->sensor_alert);
    }

    public function testAlertRuleFiresForTheSameCustomOid(): void
    {
        $this->customoid('Hot', ['customoid_current' => 40, 'customoid_limit' => 30]);
        $this->customoid('Cool', ['customoid_current' => 20, 'customoid_limit' => 30]);
        $builder = ['condition' => 'OR', 'rules' => [
            ['id' => 'customoids.customoid_current', 'field' => 'customoids.customoid_current', 'type' => 'string', 'input' => 'text', 'operator' => 'greater', 'value' => '`customoids.customoid_limit`'],
            ['id' => 'customoids.customoid_descr', 'field' => 'customoids.customoid_descr', 'type' => 'string', 'input' => 'text', 'operator' => 'equal', 'value' => 'Other'],
        ], 'valid' => true];
        $rule = AlertRule::factory()->create(['builder' => $builder, 'query' => 'old']);
        $override = AlertRule::factory()->create(['builder' => $builder, 'name' => 'Handmade', 'query' => 'SELECT customoid_current', 'extra' => ['options' => ['override_query' => true]]]);

        $this->expectOutputRegex('/Handmade/');
        $this->migration->up();

        $matches = DB::select($rule->refresh()->query, [$this->device->device_id]);
        $this->assertSame(['Hot'], array_column($matches, 'sensor_descr'));
        $this->assertSame('SELECT customoid_current', $override->refresh()->query);
    }

    public function testAlertRuleOnlyUsingMovedColumnsFires(): void
    {
        $this->customoid('Hot', ['customoid_current' => 90]);
        $this->customoid('Cool', ['customoid_current' => 20]);
        $rule = AlertRule::factory()->create(['query' => 'old', 'builder' => ['condition' => 'AND', 'rules' => [
            ['id' => 'customoids.customoid_current', 'field' => 'customoids.customoid_current', 'type' => 'string', 'input' => 'text', 'operator' => 'greater', 'value' => '80'],
            ['id' => 'customoids.customoid_deleted', 'field' => 'customoids.customoid_deleted', 'type' => 'string', 'input' => 'text', 'operator' => 'equal', 'value' => '0'],
        ], 'valid' => true]]);

        $this->migration->up();

        $this->assertSame(['Hot'], array_column(DB::select($rule->refresh()->query, [$this->device->device_id]), 'sensor_descr'));
    }

    public function testAlertRuleWithMacroOnMovedColumnIsReported(): void
    {
        LibrenmsConfig::set('alert.macros.rule.oid_high', '%customoids.customoid_current > 80');
        $macro = ['id' => 'macros.oid_high', 'field' => 'macros.oid_high', 'type' => 'integer', 'input' => 'radio', 'operator' => 'equal', 'value' => '1'];
        $moved = ['id' => 'customoids.customoid_prev', 'field' => 'customoids.customoid_prev', 'type' => 'string', 'input' => 'text', 'operator' => 'greater', 'value' => '80'];
        foreach (['Only macro' => [$macro], 'Mixed' => [$macro, $moved]] as $name => $rules) {
            $builder = ['condition' => 'AND', 'rules' => $rules, 'valid' => true];
            AlertRule::factory()->create(['name' => $name, 'builder' => $builder, 'query' => QueryBuilderParser::fromJson($builder)->toSql()]);
        }

        $this->expectOutputRegex('/Only macro.*Mixed/s');
        $this->migration->up();
    }

    public function testNamesAreTranslatedWithTheMibsOfTheOs(): void
    {
        $this->device->update(['os' => 'geist-watchdog']);
        $this->customoid('Units', ['customoid_oid' => 'GEIST-V4-MIB::temperatureUnits.0']);
        $this->customoid('Broken', ['customoid_oid' => 'NO-SUCH-MIB::value.0']);

        $this->expectOutputRegex('/Broken/');
        $this->migration->up();

        $this->assertSame(['.1.3.6.1.4.1.21239.5.1.1.7.0'], $this->device->sensors()->pluck('sensor_oid')->all());
    }

    public function testWidgetShowsTheSensor(): void
    {
        $id = $this->customoid('Inlet');
        $widget = DB::table('users_widgets')->insertGetId([
            'user_id' => 1, 'widget' => 'generic-graph', 'col' => 1, 'row' => 1, 'size_x' => 1, 'size_y' => 1, 'title' => '', 'refresh' => 60, 'dashboard_id' => 1,
            'settings' => json_encode(['title' => null, 'graph_type' => 'customoid_customoid', 'graph_customoid' => (string) $id]),
        ], 'user_widget_id');

        $this->migration->up();

        $settings = json_decode((string) DB::table('users_widgets')->where('user_widget_id', $widget)->value('settings'), true);
        $this->assertEquals(['title' => 'Inlet', 'graph_type' => 'sensors', 'graph_sensors' => [$this->device->sensors()->sole()->sensor_id]], $settings);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function customoid(string $description, array $values = []): int
    {
        return DB::table('customoids')->insertGetId($values + [
            'device_id' => $this->device->device_id,
            'customoid_descr' => $description,
            'customoid_oid' => '.1.3.6.1.4.1.9999.1.0',
            'customoid_passed' => 1,
        ], 'customoid_id');
    }
}
