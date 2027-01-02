<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Mempool;
use App\Models\Port;
use App\Models\Processor;
use App\Models\Storage;
use Illuminate\Support\Carbon;
use LibreNMS\Alert\AlertRules;
use LibreNMS\Alert\AlertUtil;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\Severity;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AlertRulesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->dbSetUp();
    }

    protected function tearDown(): void
    {
        $this->dbTearDown();
        parent::tearDown();
    }

    public function testRunRulesSkipsUnderMaintenance(): void
    {
        $device = Device::factory()->create();

        $schedule = \App\Models\AlertSchedule::forceCreate([
            'title' => 'Maintenance',
            'notes' => '',
            'start' => \Carbon\Carbon::now()->subHour(),
            'end' => \Carbon\Carbon::now()->addHour(),
            'recurring' => 0,
            'behavior' => 1, // SkipAlerts
        ]);
        $schedule->devices()->attach($device->device_id);

        $alertRules = new AlertRules($device);
        $result = $alertRules->run();

        $this->assertFalse($result);
    }

    public function testRunRulesDisableAlerting(): void
    {
        $device = Device::factory()->create(['disable_notify' => 1]);
        $rule = AlertRule::factory()->create();

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'info' => [],
        ]);

        $alertRules = new AlertRules($device);
        $result = $alertRules->run();

        $this->assertFalse($result);
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::CLEAR,
            'open' => 0,
        ]);
    }

    public function testRunRulesTriggersAlert(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
        ]);

        $this->assertDatabaseHas('alert_log', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);

        // The alert_log entry must be linked to the fault it was raised for. Guards against
        // fault_id being silently dropped by mass-assignment protection (missing from $fillable).
        $fault = AlertFault::query()
            ->where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->first();
        $this->assertNotNull($fault, 'A fault should be created for the triggered alert');

        $log = AlertLog::query()
            ->where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::ACTIVE)
            ->latest('id')
            ->first();
        $this->assertNotNull($log, 'An alert_log entry should be created for the triggered alert');
        $this->assertNotNull($log->fault_id, 'alert_log.fault_id should be populated');
        $this->assertSame($fault->id, $log->fault_id, 'alert_log should be linked to the fault via fault_id');
    }

    public function testRunRulesUpdatesExistingAlert(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        // Pre-existing recovered alert
        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => 0,
            'info' => [],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRunRulesNoChangeOnActiveAlert(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'info' => ['open_fault_count' => 1],
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'details' => ['old' => 'data'],
        ]);

        $logCount = AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->count();

        $alertRules = new AlertRules($device);
        $alertRules->run();

        // State should still be ACTIVE
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);

        $this->assertEquals($logCount, AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->count());

        $problem = AlertFault::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->first();
        $this->assertArrayHasKey('contacts', $problem->details);
        $this->assertArrayHasKey('rule', $problem->details);
    }

    public function testRunRulesKeepsAcknowledgedAlertUntilClearWhenUnchanged(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $this->acknowledgeOpenFaults($rule, $device, untilClear: true);

        $activeLogs = AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::ACTIVE)
            ->count();

        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACKNOWLEDGED,
        ]);
        $this->assertEquals($activeLogs, AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::ACTIVE)
            ->count());
        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACKNOWLEDGED,
            'open' => 1,
        ]);
    }

    public function testRunRulesKeepsAcknowledgedUntilChangeWhenUnchanged(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $this->acknowledgeOpenFaults($rule, $device, untilClear: false);

        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACKNOWLEDGED,
        ]);
        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACKNOWLEDGED,
            'open' => 1,
        ]);
    }

    public function testRunRulesRecordsRecoveryWhileAcknowledgedUntilClear(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $this->acknowledgeOpenFaults($rule, $device, untilClear: true);

        $device->status = 1;
        $device->save();
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
        $this->assertDatabaseHas('alert_log', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
    }

    public function testRunRulesRecordsNewEntityWhileAcknowledgedUntilClear(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);
        $acked = Processor::factory()->for($device)->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $ackedFault = $this->faultForProcessor($rule, $device, $acked);
        $this->acknowledgeOpenFaults($rule, $device, untilClear: true);

        Processor::factory()->for($device)->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 97,
        ]);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::WORSE,
        ]);
        $this->assertSame(AlertState::ACKNOWLEDGED, $ackedFault->fresh()->state);
        $this->assertEquals(1, AlertFault::query()
            ->where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::ACTIVE)
            ->where('open', 1)
            ->count());
    }

    public function testRunRulesUnacknowledgesWhenUntilClearIsFalseAndWorse(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);
        $acked = Processor::factory()->for($device)->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $ackedFault = $this->faultForProcessor($rule, $device, $acked);
        $this->acknowledgeOpenFaults($rule, $device, untilClear: false);

        Processor::factory()->for($device)->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 97,
        ]);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::WORSE,
        ]);
        $this->assertSame(AlertState::ACTIVE, $ackedFault->fresh()->state);
        $this->assertEquals(2, AlertFault::query()
            ->where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::ACTIVE)
            ->where('open', 1)
            ->count());
    }

    public function testRunRulesUnacknowledgesWhenUntilClearIsFalseAndBetter(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);
        $keep = Processor::factory()->for($device)->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recover = Processor::factory()->for($device)->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $keepFault = $this->faultForProcessor($rule, $device, $keep);
        $recoverFault = $this->faultForProcessor($rule, $device, $recover);
        $this->acknowledgeOpenFaults($rule, $device, untilClear: false);

        $recover->processor_usage = 10;
        $recover->save();
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::BETTER,
        ]);
        $this->assertSame(AlertState::RECOVERED, $recoverFault->fresh()->state);
        $this->assertSame(AlertState::ACTIVE, $keepFault->fresh()->state);
    }

    public function testRunRulesUnacknowledgesWhenUntilClearIsFalseAndChanged(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);
        $keep = Processor::factory()->for($device)->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recover = Processor::factory()->for($device)->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $keepFault = $this->faultForProcessor($rule, $device, $keep);
        $this->acknowledgeOpenFaults($rule, $device, untilClear: false);

        $recover->processor_usage = 10;
        $recover->save();
        Processor::factory()->for($device)->create([
            'processor_index' => '3',
            'processor_type' => 'hr',
            'processor_usage' => 99,
        ]);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::CHANGED,
        ]);
        $this->assertSame(AlertState::ACTIVE, $keepFault->fresh()->state);
        $this->assertEquals(1, AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::CHANGED)
            ->count());
    }

    /**
     * @return iterable<string, array{list<int>, list<int>, bool, int, bool, bool}>
     */
    public static function acknowledgementModes(): iterable
    {
        $changes = [
            'unchanged per entity' => [[0], [0], true, 1, true],
            'unchanged grouped' => [[0], [0], false, 1, true],
            'per entity addition at limit' => [[0], [0, 1], true, 2, true],
            'per entity removal' => [[0, 1], [0], true, 2, true],
            'per entity replacement' => [[0, 1], [0, 2], true, 2, true],
            'grouped addition' => [[0], [0, 1], false, 2, false],
            'grouped removal' => [[0, 1], [0], false, 2, false],
            'grouped replacement' => [[0, 1], [0, 2], false, 2, false],
            'cross into grouped' => [[0, 1], [0, 1, 2], true, 2, false],
            'cross back into per entity' => [[0, 1, 2], [0, 1], true, 2, false],
            'stay above limit' => [[0, 1, 2], [0, 1], true, 1, false],
        ];

        foreach ($changes as $name => [$before, $after, $perEntity, $limit, $preserve]) {
            foreach ([false, true] as $untilClear) {
                yield $name . ($untilClear ? ' until clear' : ' until change') => [
                    $before, $after, $perEntity, $limit, $untilClear, $preserve || $untilClear,
                ];
            }
        }
    }

    /**
     * @param  list<int>  $before
     * @param  list<int>  $after
     */
    #[DataProvider('acknowledgementModes')]
    public function testFaultAcknowledgementsFollowEffectiveMode(
        array $before,
        array $after,
        bool $perEntity,
        int $limit,
        bool $untilClear,
        bool $preserve
    ): void {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM ports WHERE device_id = ? AND ifOperStatus = "down"',
            'notify_per_entity' => $perEntity,
            'max_entities' => $limit,
        ]);
        $ports = [];
        for ($i = 0; $i < 3; $i++) {
            $ports[$i] = Port::factory()->for($device)->create([
                'ifOperStatus' => in_array($i, $before, true) ? 'down' : 'up',
            ]);
        }

        $rules = new AlertRules($device);
        $rules->run();
        $this->acknowledgeOpenFaults($rule, $device, $untilClear);
        AlertFault::query()->where('rule_id', $rule->id)->update(['alerted' => AlertState::ACKNOWLEDGED]);
        $unchanged = AlertFault::query()->where('entity_id', $ports[0]->port_id)->firstOrFail();
        $timestamp = $unchanged->timestamp;

        foreach ($ports as $i => $port) {
            $port->update(['ifOperStatus' => in_array($i, $after, true) ? 'down' : 'up']);
        }
        $rules->run();

        foreach ($ports as $i => $port) {
            if (! in_array($i, $before, true) && ! in_array($i, $after, true)) {
                continue;
            }
            $fault = AlertFault::query()->where('rule_id', $rule->id)
                ->where('entity_id', $port->port_id)->firstOrFail();
            $recovered = ! in_array($i, $after, true);
            $added = ! in_array($i, $before, true);
            $expected = $recovered ? AlertState::RECOVERED
                : ($preserve && ! $added ? AlertState::ACKNOWLEDGED : AlertState::ACTIVE);
            $this->assertSame($expected, (int) $fault->state);
            $this->assertSame($recovered || ($preserve && ! $added) ? AlertState::ACKNOWLEDGED : 0, (int) $fault->alerted);
            $this->assertSame($recovered ? [AlertState::ACTIVE, AlertState::RECOVERED] : [AlertState::ACTIVE],
                AlertLog::query()->where('fault_id', $fault->id)->orderBy('id')->toBase()->pluck('state')->all());
        }

        $this->assertEquals($timestamp, $unchanged->fresh()->timestamp);
        $this->assertSame(count($after), AlertUtil::openEntityCountForRuleDevice($rule->id, $device->device_id));
        // A repeat poll must not add history.
        $logCount = AlertLog::query()->count();
        $rules->run();
        $this->assertSame($logCount, AlertLog::query()->count());
    }

    public function testPendingRecoveriesDoNotCountTowardsAcknowledgementMode(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM ports WHERE device_id = ? AND ifOperStatus = "down"',
            'notify_per_entity' => true,
            'max_entities' => 2,
        ]);
        $a = Port::factory()->for($device)->create(['ifOperStatus' => 'down']);
        $b = Port::factory()->for($device)->create(['ifOperStatus' => 'down']);
        $c = Port::factory()->for($device)->create(['ifOperStatus' => 'up']);
        $rules = new AlertRules($device);
        $rules->run();
        $b->update(['ifOperStatus' => 'up']);
        $rules->run();
        $this->acknowledgeOpenFaults($rule, $device, untilClear: false);

        // B remains open waiting for dispatch, while C brings the active count to the limit.
        $c->update(['ifOperStatus' => 'down']);
        $rules->run();
        $this->assertSame(AlertState::ACKNOWLEDGED, (int) AlertFault::query()
            ->where('rule_id', $rule->id)->where('entity_id', $a->port_id)->value('state'));
        $this->assertSame(3, AlertFault::query()->where('rule_id', $rule->id)->where('open', 1)->count());
        $this->assertSame(2, AlertUtil::openEntityCountForRuleDevice($rule->id, $device->device_id));
    }

    public function testAcknowledgementModeIsScopedToRuleAndDevice(): void
    {
        $a = Device::factory()->create();
        $b = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM ports WHERE device_id = ? AND ifOperStatus = "down"',
            'notify_per_entity' => true,
            'max_entities' => 1,
        ]);
        Port::factory()->for($a)->create(['ifOperStatus' => 'down']);
        $bPort = Port::factory()->for($b)->create(['ifOperStatus' => 'down']);
        $aRules = new AlertRules($a);
        $bRules = new AlertRules($b);
        $aRules->run();
        $bRules->run();
        $this->acknowledgeOpenFaults($rule, $a, untilClear: false);
        $this->acknowledgeOpenFaults($rule, $b, untilClear: false);
        AlertFault::query()->where('rule_id', $rule->id)->update(['alerted' => AlertState::ACKNOWLEDGED]);

        // Only A crosses into grouped mode. B's count must not contribute to that decision.
        Port::factory()->for($a)->create(['ifOperStatus' => 'down']);
        $aRules->run();
        $bRules->run();
        $this->assertSame(2, AlertFault::query()->where('device_id', $a->device_id)
            ->where('rule_id', $rule->id)->where('state', AlertState::ACTIVE)->count());
        $this->assertDatabaseHas('alert_faults', [
            'rule_id' => $rule->id,
            'device_id' => $b->device_id,
            'entity_id' => $bPort->port_id,
            'state' => AlertState::ACKNOWLEDGED,
            'alerted' => AlertState::ACKNOWLEDGED,
        ]);

        $otherRule = AlertRule::factory()->create([
            'query' => $rule->query,
            'notify_per_entity' => true,
            'max_entities' => 2,
        ]);
        $aRules->run();
        $this->acknowledgeOpenFaults($otherRule, $a, untilClear: false);
        $aRules->run();
        $this->assertSame(2, AlertFault::query()->where('rule_id', $otherRule->id)
            ->where('state', AlertState::ACKNOWLEDGED)->count());
    }

    public function testRunRulesReNotifiesWhenEntitiesReplacedWhileAlreadyChanged(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);
        $a = Processor::factory()->for($device)->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $a->processor_usage = 10;
        $a->save();
        $b = Processor::factory()->for($device)->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::CHANGED,
        ]);

        // Dispatcher has already notified the first CHANGED.
        Alert::query()
            ->where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->update(['alerted' => AlertState::CHANGED]);

        $b->processor_usage = 10;
        $b->save();
        Processor::factory()->for($device)->create([
            'processor_index' => '3',
            'processor_type' => 'hr',
            'processor_usage' => 99,
        ]);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::CHANGED,
            'open' => 1,
            'alerted' => 0,
        ]);
        $this->assertEquals(2, AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::CHANGED)
            ->count(), 'A second same-count replacement must log another CHANGED transition');
    }

    public function testSyncAlertStateForRuleMarksAcknowledgedWhenAllFaultsAcked(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'info' => ['open_fault_count' => 1],
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => 'device|' . $device->device_id,
            'state' => AlertState::ACKNOWLEDGED,
            'open' => 1,
            'alerted' => 0,
            'details' => ['rule' => []],
        ]);

        new AlertRules($device)->syncAlertState($rule);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACKNOWLEDGED,
        ]);
    }

    public function testSyncAlertStateLogsWorseTransitionWhenRequested(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        // Rule was already alerting on a single fault.
        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'info' => ['open_fault_count' => 1],
        ]);

        // Two open faults now exist -> escalation (worse) versus the recorded count of 1.
        foreach (['a', 'b'] as $i => $key) {
            AlertFault::create([
                'rule_id' => $rule->id,
                'device_id' => $device->device_id,
                'entity_key' => 'entity|' . $key,
                'state' => AlertState::ACTIVE,
                'open' => 1,
                'alerted' => 0,
                'details' => ['rule' => [['id' => $i + 1, 'entity' => $key]]],
            ]);
        }

        new AlertRules($device)->syncAlertState($rule, logStateChange: true);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::WORSE,
        ]);

        $log = AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::WORSE)
            ->latest('id')
            ->first();

        $this->assertNotNull($log, 'A rule-level worse alert_log entry should be created');
        $this->assertNull($log->fault_id, 'Rule-level history entries are not tied to a single fault');
        $this->assertCount(2, $log->details['rule'] ?? [], 'Worse entry should snapshot all open fault rows');
    }

    public function testSyncAlertStateDoesNotLogWorseTransitionByDefault(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'info' => ['open_fault_count' => 1],
        ]);

        foreach (['a', 'b'] as $key) {
            AlertFault::create([
                'rule_id' => $rule->id,
                'device_id' => $device->device_id,
                'entity_key' => 'entity|' . $key,
                'state' => AlertState::ACTIVE,
                'open' => 1,
                'alerted' => 0,
                'details' => ['rule' => [['entity' => $key]]],
            ]);
        }

        // Default (no flag): the dispatch/API recompute path must not create history rows.
        new AlertRules($device)->syncAlertState($rule);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::WORSE,
        ]);

        $this->assertEquals(0, AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('state', AlertState::WORSE)
            ->count(), 'No rule-level worse entry should be logged without the flag');
    }

    public function testSyncAlertStateRetainsAlertedOnRecoverySoRecoveryNotifies(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        // Rule had an active, already-notified alert (dispatcher advanced alerted to ACTIVE).
        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'info' => ['open_fault_count' => 1],
        ]);

        // The only fault has recovered (still open, pending the recovery notification).
        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => 0,
            'details' => ['rule' => []],
        ]);

        new AlertRules($device)->syncAlertState($rule);

        // RECOVERED shares value 0 with the "reset alerted" sentinel. alerted must be left at its
        // previous (active) value so the dispatcher sees alerted != state and sends the recovery;
        // zeroing it would make runAlerts skip the recovery notification.
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'alerted' => AlertState::ACTIVE,
        ]);
    }

    public function testSyncAlertStateRestoresAlertedOnRecoveryAfterBetterReset(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::BETTER,
            'open' => 1,
            'alerted' => 0,
            'info' => ['open_fault_count' => 1],
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => 'entity|a',
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::WORSE,
            'details' => ['rule' => []],
        ]);

        new AlertRules($device)->syncAlertState($rule);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'alerted' => AlertState::WORSE,
            'open' => 1,
        ]);
    }

    public function testSyncAlertStateDoesNotRestoreAlertedWhenProblemWasNeverNotified(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::BETTER,
            'open' => 1,
            'alerted' => 0,
            'info' => ['open_fault_count' => 1],
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => 'entity|a',
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => 0,
            'details' => ['rule' => []],
        ]);

        new AlertRules($device)->syncAlertState($rule);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'alerted' => 0,
        ]);
    }

    public function testRunRulesClearsAlert(): void
    {
        $device = Device::factory()->create(['status' => 1]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'info' => ['open_fault_count' => 1],
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'details' => ['old' => 'data'],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);

        $this->assertDatabaseHas('alert_log', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);

        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'alerted' => 0,
        ]);
    }

    public function testStickyRuleKeepsFaultActiveAfterConditionClears(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();
        $alertRules->run();

        $fault = AlertFault::query()->where('rule_id', $rule->id)->where('device_id', $device->device_id)->sole();
        $this->assertSame(AlertState::ACTIVE, (int) $fault->state);
        $this->assertSame(1, (int) $fault->open);
        $this->assertNotEmpty($fault->info['condition_cleared_at'] ?? null);
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
        $this->assertDatabaseMissing('alert_log', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
    }

    public function testStickyRuleKeepsOriginalClearedTimeOnLaterRuns(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00'));
        $alertRules->run();
        $clearedAt = AlertFault::query()->where('rule_id', $rule->id)->sole()->info['condition_cleared_at'];

        Carbon::setTestNow(Carbon::parse('2026-12-13 10:30:00'));
        $alertRules->run();
        Carbon::setTestNow();

        $this->assertSame($clearedAt, AlertFault::query()->where('rule_id', $rule->id)->sole()->info['condition_cleared_at']);
    }

    public function testStickyRuleRecoversOnceAcknowledgedAfterConditionClears(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();
        $alertRules->run();

        $this->acknowledgeOpenFaults($rule, $device, untilClear: true);
        $alertRules->run();

        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
    }

    public function testStickyRuleRecoversNormallyWhenAcknowledgedBeforeConditionClears(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();
        $this->acknowledgeOpenFaults($rule, $device, untilClear: true);

        $device->status = 1;
        $device->save();
        $alertRules->run();

        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
    }

    public function testStickyRuleForgetsClearedTimeWhenConditionReturns(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();
        $alertRules->run();

        $device->status = 0;
        $device->save();
        $alertRules->run();

        $fault = AlertFault::query()->where('rule_id', $rule->id)->where('device_id', $device->device_id)->sole();
        $this->assertSame(AlertState::ACTIVE, (int) $fault->state);
        $this->assertArrayNotHasKey('condition_cleared_at', (array) $fault->info);
    }

    public function testStickyRuleForgetsClearedTimeWhenRecoveredFaultReturns(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();
        $alertRules->run();

        // Recovered, but still open because the recovery was not dispatched yet.
        $this->acknowledgeOpenFaults($rule, $device, untilClear: true);
        $alertRules->run();
        $recovered = AlertFault::query()->where('rule_id', $rule->id)->sole();
        $this->assertSame(AlertState::RECOVERED, (int) $recovered->state);
        $this->assertSame(1, (int) $recovered->open);

        $device->status = 0;
        $device->save();
        $alertRules->run();

        $fault = AlertFault::query()->where('rule_id', $rule->id)->sole();
        $this->assertSame($recovered->id, $fault->id);
        $this->assertSame(AlertState::ACTIVE, (int) $fault->state);
        $this->assertArrayNotHasKey('condition_cleared_at', (array) $fault->info);
    }

    public function testStickyRuleKeepsAcknowledgementSavedDuringRun(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();
        $alertRules->run();

        $device->status = 0;
        $device->save();

        // Acknowledge right after the rule run has loaded the fault.
        $acknowledged = false;
        AlertFault::retrieved(function (AlertFault $fault) use (&$acknowledged): void {
            if (! $acknowledged) {
                $acknowledged = true;
                AlertFault::query()->whereKey($fault->id)->update([
                    'state' => AlertState::ACKNOWLEDGED,
                    'info' => json_encode([...$fault->info, 'until_clear' => false]),
                ]);
            }
        });
        $alertRules->run();

        $this->assertTrue($acknowledged);
        $fault = AlertFault::query()->where('rule_id', $rule->id)->sole();
        $this->assertSame(AlertState::ACKNOWLEDGED, (int) $fault->state);
        $this->assertSame(['until_clear' => false], $fault->info);
    }

    public function testStickyRuleKeepsFirstClearedTimeWhenRunsOverlap(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['sticky' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $device->status = 1;
        $device->save();

        // Another rule run stores the cleared time right after this one has loaded the fault.
        $clearedAt = '2026-12-13T10:00:00+00:00';
        $stored = false;
        AlertFault::retrieved(function (AlertFault $fault) use (&$stored, $clearedAt): void {
            if (! $stored) {
                $stored = true;
                AlertFault::query()->whereKey($fault->id)->update(['info' => json_encode(['condition_cleared_at' => $clearedAt])]);
            }
        });
        $alertRules->run();

        $this->assertTrue($stored);
        $this->assertSame($clearedAt, AlertFault::query()->where('rule_id', $rule->id)->sole()->info['condition_cleared_at']);
        $this->assertSame(0, Eventlog::query()->where('device_id', $device->device_id)
            ->where('message', 'like', '%condition cleared%')->count());
    }

    public function testStickyFaultsCountTowardsAcknowledgementMode(): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM ports WHERE device_id = ? AND ifOperStatus = "down"',
            'extra' => ['sticky' => true],
            'notify_per_entity' => true,
            'max_entities' => 2,
        ]);
        $a = Port::factory()->for($device)->create(['ifOperStatus' => 'down']);
        $b = Port::factory()->for($device)->create(['ifOperStatus' => 'up']);
        $c = Port::factory()->for($device)->create(['ifOperStatus' => 'up']);
        $rules = new AlertRules($device);
        $rules->run();
        $this->acknowledgeOpenFaults($rule, $device, untilClear: false);

        $b->update(['ifOperStatus' => 'down']);
        $rules->run();

        // B is latched, so C is the third open fault although only two ports match.
        $b->update(['ifOperStatus' => 'up']);
        $c->update(['ifOperStatus' => 'down']);
        $rules->run();

        $this->assertSame(3, AlertUtil::openEntityCountForRuleDevice($rule->id, $device->device_id));
        $this->assertSame(AlertState::ACTIVE, (int) AlertFault::query()
            ->where('rule_id', $rule->id)->where('entity_id', $a->port_id)->value('state'));
    }

    public function testRunRulesPreservesFaultAlertedOnRecovery(): void
    {
        $device = Device::factory()->create(['status' => 1]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'info' => ['open_fault_count' => 1],
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'details' => ['old' => 'data'],
        ]);

        new AlertRules($device)->run();

        $this->assertDatabaseHas('alert_faults', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
        ]);
    }

    public function testRunRulesReactivatesOpenRecoveredFaultWhenEntityReturns(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'info' => ['open_fault_count' => 0],
        ]);

        $fault = AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'details' => ['rule' => []],
        ]);

        new AlertRules($device)->run();

        $this->assertSame(1, AlertFault::query()
            ->where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->where('open', 1)
            ->count(), 'Must reuse the open recovered row, not insert a second fault');
        $this->assertSame(AlertState::ACTIVE, (int) $fault->fresh()->state);
        $this->assertSame(0, (int) $fault->fresh()->alerted);
        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRunRulesInvertsResult(): void
    {
        $device = Device::factory()->create(['status' => 1]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 1',
            'extra' => ['invert' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        // status=1 matches query, but invert=true, so doalert=false
        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRunRulesHandlesQueryError(): void
    {
        $device = Device::factory()->create();
        AlertRule::factory()->create([
            'query' => 'SELECT invalid_column FROM devices WHERE device_id = ?',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('eventlog', [
            'device_id' => $device->device_id,
            'type' => 'alert',
            'severity' => Severity::Error,
        ]);
    }

    public function testRulesFiltering(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $otherDevice = Device::factory()->create(['status' => 0]);

        // 1. Rule mapped to this device - should trigger
        $ruleMapped = AlertRule::factory()->create([
            'name' => 'Mapped Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);
        $ruleMapped->devices()->attach($device->device_id);

        // 2. Rule mapped to OTHER device - should NOT trigger
        $ruleOtherMapped = AlertRule::factory()->create([
            'name' => 'Other Mapped Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);
        $ruleOtherMapped->devices()->attach($otherDevice->device_id);

        // 3. Global rule - should trigger
        $ruleGlobal = AlertRule::factory()->create([
            'name' => 'Global Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $ruleMapped->id,
            'state' => AlertState::ACTIVE,
        ]);

        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $ruleOtherMapped->id,
        ]);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $ruleGlobal->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRulesFilteringInverted(): void
    {
        $device = Device::factory()->create(['status' => 0]);

        // 1. Rule mapped to this device, BUT inverted - should NOT trigger
        $ruleInvertedMapped = AlertRule::factory()->create([
            'name' => 'Inverted Mapped Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'invert_map' => 1,
        ]);
        $ruleInvertedMapped->devices()->attach($device->device_id);

        // 2. Rule mapped to OTHER device, inverted - should trigger
        $otherDevice = Device::factory()->create();
        $ruleInvertedOtherMapped = AlertRule::factory()->create([
            'name' => 'Inverted Other Mapped Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'invert_map' => 1,
        ]);
        $ruleInvertedOtherMapped->devices()->attach($otherDevice->device_id);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $ruleInvertedMapped->id,
        ]);

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $ruleInvertedOtherMapped->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRulesFilteringGroups(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        [$group, $otherGroup] = \App\Models\DeviceGroup::factory()->count(2)->create();
        $group->devices()->attach($device->device_id);

        $rule = AlertRule::factory()->create([
            'name' => 'Group Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);
        $rule->groups()->attach($group->id);

        $otherRule = AlertRule::factory()->create([
            'name' => 'Other Group Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);
        $otherRule->groups()->attach($otherGroup->id);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);

        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $otherRule->id,
        ]);
    }

    public function testRulesFilteringLocations(): void
    {
        $location = \App\Models\Location::factory()->create();
        $device = Device::factory()->create(['status' => 0, 'location_id' => $location->id]);

        $rule = AlertRule::factory()->create([
            'name' => 'Location Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);
        $rule->locations()->attach($location->id);

        $otherLocation = \App\Models\Location::factory()->create();
        $otherRule = AlertRule::factory()->create([
            'name' => 'Other Location Rule',
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);
        $otherRule->locations()->attach($otherLocation->id);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);

        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $otherRule->id,
        ]);
    }

    public function testRunRulesHandlesWorseStateAsNoChange(): void
    {
        $this->runActiveStateTest(AlertState::WORSE);
    }

    public function testRunRulesHandlesBetterStateAsNoChange(): void
    {
        $this->runActiveStateTest(AlertState::BETTER);
    }

    public function testRunRulesHandlesChangedStateAsNoChange(): void
    {
        $this->runActiveStateTest(AlertState::CHANGED);
    }

    private function faultForProcessor(AlertRule $rule, Device $device, Processor $processor): AlertFault
    {
        $fault = AlertFault::query()
            ->where('rule_id', $rule->id)
            ->where('device_id', $device->device_id)
            ->where('entity_key', AlertUtil::faultKeyForRow($processor->toArray()))
            ->first();

        $this->assertNotNull($fault, 'Expected a fault for processor ' . $processor->processor_id);

        return $fault;
    }

    private function acknowledgeOpenFaults(AlertRule $rule, Device $device, bool $untilClear): void
    {
        $faults = AlertFault::query()
            ->where('rule_id', $rule->id)
            ->where('device_id', $device->device_id)
            ->where('open', 1)
            ->where('state', '!=', AlertState::RECOVERED)
            ->get();

        $this->assertNotEmpty($faults, 'Expected open faults to acknowledge');

        foreach ($faults as $fault) {
            $info = is_array($fault->info) ? $fault->info : [];
            $info['until_clear'] = $untilClear;
            $fault->info = $info;
            $fault->state = AlertState::ACKNOWLEDGED;
            $fault->save();
        }

        new AlertRules($device)->syncAlertState($rule);
    }

    private function runActiveStateTest(int $state): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $initialTimestamp = \Carbon\Carbon::now()->subHour();

        // Pre-existing alert in given state
        $alert = Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => $state,
            'open' => 1,
            'alerted' => 1,
            'info' => ['open_fault_count' => 1],
            'timestamp' => $initialTimestamp,
        ]);

        AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'details' => ['old' => 'data'],
        ]);

        $logCount = AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->count();

        $alertRules = new AlertRules($device);
        $alertRules->run();

        // State should still be the same, not reset to ACTIVE
        $alert->refresh();
        $this->assertEquals($state, $alert->state, "Alert state was reset from $state to ACTIVE");

        // Timestamp should NOT have changed
        $actual = $alert->timestamp instanceof Carbon ? $alert->timestamp->toDateTimeString() : $alert->timestamp;
        $this->assertEquals($initialTimestamp->toDateTimeString(), $actual, 'Alert timestamp was reset');

        $this->assertEquals($logCount, AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->count());

        $problem = AlertFault::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->first();
        $this->assertArrayHasKey('contacts', $problem->details);
    }

    public function testRunRulesWithDeviceId(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device->device_id);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRunRulesSkipsDisabledRule(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'disabled' => 1,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
        ]);
    }

    public function testRunRulesUsesQueryBuilderJson(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $builderJson = [
            'condition' => 'AND',
            'rules' => [
                [
                    'field' => 'devices.status',
                    'operator' => 'equal',
                    'value' => '0',
                ],
            ],
        ];
        $rule = AlertRule::factory()->create([
            'query' => '',
            'builder' => $builderJson,
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    public function testRunRulesSkipsEmptySql(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => '',
            'builder' => [],
        ]);

        $alertRules = new AlertRules($device);
        $result = $alertRules->run();

        $this->assertTrue($result);
        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
        ]);
    }

    public function testRunRulesConvertsBinaryIp(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        // MySQL INET6_ATON converts string to binary
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT INET6_ATON("192.0.2.1") AS ip FROM devices WHERE device_id = ?',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $updatedLog = AlertLog::where('device_id', $device->device_id)
            ->where('rule_id', $rule->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($updatedLog);
        $details = $updatedLog->details;
        $this->assertEquals('192.0.2.1', $details['rule'][0]['ip']);
    }

    public function testRunRulesRecoveryWithoutPreExistingAlert(): void
    {
        $device = Device::factory()->create(['status' => 1]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::RECOVERED,
        ]);
    }

    public function testRunRulesNoChangeOnActiveAlertWithoutLog(): void
    {
        $device = Device::factory()->create(['status' => 0]);
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
        ]);

        Alert::create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 0,
            'info' => [],
        ]);

        // Note: No AlertLog is created in DB for this rule.

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
        // AlertLog was not created beforehand, and shouldn't cause errors.
    }

    public function testRunRulesInvertsResultToTriggerAlert(): void
    {
        $device = Device::factory()->create(['status' => 1]);
        // The query returns empty for status = 0.
        // With invert = true, empty means trigger alert (do_alert = true).
        $rule = AlertRule::factory()->create([
            'query' => 'SELECT * FROM devices WHERE device_id = ? AND status = 0',
            'extra' => ['invert' => true],
        ]);

        $alertRules = new AlertRules($device);
        $alertRules->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }

    /**
     * @return array<string, array{class-string<Processor|Mempool|Storage>, string, string, string}>
     */
    public static function warnThresholdModels(): array
    {
        return [
            'processor' => [Processor::class, 'processors', 'processor_usage', 'processor_perc_warn'],
            'mempool' => [Mempool::class, 'mempools', 'mempool_perc', 'mempool_perc_warn'],
            'storage' => [Storage::class, 'storage', 'storage_perc', 'storage_perc_warn'],
        ];
    }

    /**
     * @param  class-string<Processor|Mempool|Storage>  $modelClass
     */
    #[DataProvider('warnThresholdModels')]
    public function testWarnThresholdRuleRespectsNullThreshold(string $modelClass, string $table, string $percentField, string $warnField): void
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create([
            'query' => '',
            'builder' => [
                'condition' => 'AND',
                'rules' => [
                    [
                        'id' => "$table.$percentField",
                        'field' => "$table.$percentField",
                        'type' => 'string',
                        'input' => 'text',
                        'operator' => 'greater_or_equal',
                        'value' => "`$table.$warnField`",
                    ],
                ],
                'valid' => true,
            ],
        ]);

        $model = $modelClass::factory()->for($device)->createQuietly([$percentField => 95, $warnField => null]);

        new AlertRules($device)->run();

        $this->assertDatabaseMissing('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);

        $model->forceFill([$warnField => 90])->saveQuietly();

        new AlertRules($device)->run();

        $this->assertDatabaseHas('alerts', [
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'state' => AlertState::ACTIVE,
        ]);
    }
}
