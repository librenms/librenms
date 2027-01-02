<?php

declare(strict_types=1);

/**
 * AlertOperationRunAlertsTest.php
 *
 * End-to-end tests that drive RunAlerts::runAlerts() against real database rows
 * (device, rule, operation, segments, transports, alert state) and assert which
 * transports get notified and that per-segment timer state is persisted.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 LibreNMS
 */

namespace LibreNMS\Tests\Feature\Alert;

use App\Models\Alert;
use App\Models\AlertFault;
use App\Models\AlertLog;
use App\Models\AlertOperation;
use App\Models\AlertRule;
use App\Models\AlertSchedule;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Eventlog;
use App\Models\Port;
use App\Models\Processor;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\AlertRules;
use LibreNMS\Alert\AlertUtil;
use LibreNMS\Alert\RunAlerts;
use LibreNMS\Alert\Transport;
use LibreNMS\Enum\AlertState;
use LibreNMS\Enum\MaintenanceBehavior;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;

final class AlertOperationRunAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function testLiveIcmpAlertKeepsDeliveringAfterAWebhookFailure(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://alerts.example.test/slack' => Http::response('unavailable', 503),
            'https://alerts.example.test/api*' => Http::response(),
            'https://alerts.example.test/jsm' => Http::response(),
        ]);

        $context = $this->makeActiveAlert([
            ['type' => 'slack'],
            ['type' => 'api'],
            ['type' => 'jsm'],
        ]);
        $device = $context['device'];
        $device->pollingMethods()->updateOrCreate(['method_type' => PollingMethodType::Icmp], ['enabled' => true]);
        $pingTime = now()->startOfSecond();
        $device->stats()->updateOrCreate([], ['ping_last_timestamp' => $pingTime, 'ping_rtt_last' => 2.5]);
        $context['segments'][0]['transport']->update(['transport_config' => ['slack-url' => 'https://alerts.example.test/slack']]);
        $context['segments'][1]['transport']->update(['transport_config' => [
            'api-url' => 'https://alerts.example.test/api',
            'api-method' => 'post',
            'api-auth-username' => '',
            'api-auth-password' => '',
            'api-body' => '{{ hostname }}',
            'api-options' => 'device={{ device_id }}',
        ]]);
        $context['segments'][2]['transport']->update(['transport_config' => ['jsm-url' => 'https://alerts.example.test/jsm']]);

        (new RunAlerts)->runAlerts();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://alerts.example.test/api?device=' . $device->device_id
            && $request->body() === $device->hostname);
        [$request] = Http::recorded(fn (Request $request): bool => $request->url() === 'https://alerts.example.test/jsm')->sole();
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($device->hostname, $payload['alert']['hostname']);
        $this->assertSame($pingTime->toJSON(), $payload['ping_timestamp']);
        $this->assertArrayNotHasKey('ping_min', $payload);
        $this->assertArrayNotHasKey('diff', $payload);

        $failure = Eventlog::query()->where('device_id', $device->device_id)->where('type', 'error')->sole();
        $this->assertStringContainsString('Transport delivery failed with 503', $failure->message);
    }

    public function testCustomArrayTransportReceivesLegacyPayload(): void
    {
        $transport = new class extends Transport
        {
            public static array $payload = [];

            public function deliverAlert(array $alert_data): bool
            {
                self::$payload = $alert_data;

                return true;
            }

            public static function configTemplate(): array
            {
                return [];
            }
        };
        class_alias($transport::class, Transport::getClass('legacyArrayTest'));
        $device = Device::factory()->create();
        $alert = new AlertData([
            'device_id' => $device->device_id,
            'hostname' => $device->hostname,
            'state' => AlertState::ACTIVE,
        ]);

        (new RunAlerts)->extTransports($alert, [
            ['transport_id' => null, 'transport_type' => 'legacyArrayTest', 'transport_name' => 'Legacy transport'],
        ]);

        $this->assertSame($device->hostname, $transport::$payload['hostname']);
        $this->assertSame($device->hostname, $transport::$payload['alert']->hostname);
        $this->assertArrayHasKey('msg', $transport::$payload);
        $this->assertArrayHasKey('template', $transport::$payload);
    }

    public function testActiveAlertIssuesDueSegmentTransportAndRespectsTimer(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        // Run twice in quick succession: the segment is due immediately (start_in = 0) on the
        // first run, but its 3600s repeat means the second run must not fire again.
        $captured = $this->runAlertsCapturing(2);

        $this->assertCount(1, $captured, 'Segment should fire once, then be held off by its timer');
        $this->assertSame(
            ['api'],
            array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]),
            "The due segment's transport should be notified"
        );

        // alerts.alerted is advanced to the active state
        $alerted = DB::table('alerts')
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->value('alerted');
        $this->assertEquals(AlertState::ACTIVE, $alerted);

        // Per-segment timer state is persisted in alert_log details
        $segmentId = $context['segments'][0]['segment']->id;
        $details = $this->latestAlertLogDetails($context['rule']->id);
        $this->assertArrayHasKey('op_seg', $details);
        $this->assertSame(1, (int) ($details['op_seg'][(string) $segmentId]['fires'] ?? 0));
    }

    public function testStaleDispatcherPassDoesNotResendInitialNotification(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 1200, 'dur' => 3600],
        ]);

        $this->assertCount(0, $this->runAlertsCapturing(), 'The initial delay has not elapsed');

        $log = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
        $details = $log->details;
        $details['op_anchor'] = time() - 1300;
        $log->details = $details;
        $log->save();

        $captured = [];
        $created = false;
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('isParentDown')->andReturnUsing(function () use ($context, &$created): bool {
            if (! $created) {
                $created = true;
                $latest = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
                AlertLog::create([
                    'rule_id' => $context['rule']->id,
                    'device_id' => $context['device']->device_id,
                    'fault_id' => null,
                    'state' => AlertState::BETTER,
                    'details' => $latest->details,
                ]);
            }

            return false;
        });
        $runAlerts->shouldReceive('issueAlert')->andReturnUsing(function ($alert, $transports = null) use (&$captured): bool {
            $captured[] = $transports ?? [];

            return true;
        });

        $runAlerts->runAlerts();
        $this->assertCount(1, $captured);

        $runAlerts->runAlerts();
        $this->assertCount(1, $captured, 'A stale dispatcher pass must not resend the initial notification');
    }

    public function testStaleDispatcherPassDoesNotPromoteTimerAcrossRecoveryBoundary(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 1200, 'dur' => 3600],
        ]);

        $this->assertCount(0, $this->runAlertsCapturing(), 'The initial delay has not elapsed');

        $log = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
        $details = $log->details;
        $details['op_anchor'] = time() - 1300;
        $log->details = $details;
        $log->save();

        $captured = [];
        $newLog = null;
        $created = false;
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('isParentDown')->andReturnUsing(function () use ($context, &$created, &$newLog): bool {
            if (! $created) {
                $created = true;
                $recovery = AlertLog::create([
                    'rule_id' => $context['rule']->id,
                    'device_id' => $context['device']->device_id,
                    'fault_id' => null,
                    'state' => AlertState::RECOVERED,
                    'details' => ['rule' => [], 'contacts' => []],
                ]);
                $newLog = AlertLog::create([
                    'rule_id' => $context['rule']->id,
                    'device_id' => $context['device']->device_id,
                    'fault_id' => null,
                    'state' => AlertState::ACTIVE,
                    'details' => ['rule' => [], 'contacts' => []],
                ]);
                Alert::query()
                    ->where('rule_id', $context['rule']->id)
                    ->where('device_id', $context['device']->device_id)
                    ->update([
                        'state' => AlertState::ACTIVE,
                        'alerted' => 0,
                        'open' => 1,
                        'info' => ['open_fault_count' => 1, 'recovered_log_id' => $recovery->id],
                    ]);
            }

            return false;
        });
        $runAlerts->shouldReceive('issueAlert')->andReturnUsing(function ($alert, $transports = null) use (&$captured): bool {
            $captured[] = $transports ?? [];

            return true;
        });

        $runAlerts->runAlerts();

        $this->assertCount(0, $captured, 'A stale pass from a recovered incident must be discarded');
        $this->assertNotNull($newLog);
        $newDetails = $newLog->fresh()->details;
        $this->assertArrayNotHasKey('op_anchor', $newDetails);
        $this->assertArrayNotHasKey('op_seg', $newDetails);
        $this->assertArrayNotHasKey('op_sent', $newDetails);

        $runAlerts->runAlerts();
        $this->assertCount(0, $captured, 'The new incident must start its own delay');
    }

    public function testStaleDispatcherPassDoesNotPromoteSentTimerIntoNewTransition(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
        ]);

        $this->assertCount(1, $this->runAlertsCapturing(), 'The initial notification is sent');

        $captured = [];
        $newLog = null;
        $created = false;
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('isParentDown')->andReturnUsing(function () use ($context, &$created, &$newLog): bool {
            if (! $created) {
                $created = true;
                $newLog = AlertLog::create([
                    'rule_id' => $context['rule']->id,
                    'device_id' => $context['device']->device_id,
                    'fault_id' => null,
                    'state' => AlertState::WORSE,
                    'details' => ['rule' => [], 'contacts' => []],
                ]);
                Alert::query()
                    ->where('rule_id', $context['rule']->id)
                    ->where('device_id', $context['device']->device_id)
                    ->update([
                        'state' => AlertState::WORSE,
                        'alerted' => 0,
                        'open' => 1,
                    ]);
            }

            return false;
        });
        $runAlerts->shouldReceive('issueAlert')->andReturnUsing(function ($alert, $transports = null) use (&$captured): bool {
            $captured[] = $transports ?? [];

            return true;
        });

        $runAlerts->runAlerts();

        $this->assertNotNull($newLog);
        $newDetails = $newLog->fresh()->details;
        $this->assertArrayNotHasKey('op_anchor', $newDetails);
        $this->assertArrayNotHasKey('op_seg', $newDetails);
        $this->assertArrayNotHasKey('op_sent', $newDetails);

        $runAlerts->runAlerts();
        $this->assertCount(1, $captured, 'The transition after a sent notification must still be delivered');
    }

    public function testStaleDispatcherPassDoesNotPromotePostNotificationTimerIntoNextTransition(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
        ]);

        $this->assertCount(1, $this->runAlertsCapturing(), 'The initial notification is sent');

        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => null,
            'state' => AlertState::WORSE,
            'details' => ['rule' => [], 'contacts' => []],
        ]);
        Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update([
                'state' => AlertState::WORSE,
                'alerted' => 0,
                'open' => 1,
            ]);

        $captured = [];
        $betterLog = null;
        $created = false;
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('isParentDown')->andReturnUsing(function () use ($context, &$created, &$betterLog): bool {
            if (! $created) {
                $created = true;
                $betterLog = AlertLog::create([
                    'rule_id' => $context['rule']->id,
                    'device_id' => $context['device']->device_id,
                    'fault_id' => null,
                    'state' => AlertState::BETTER,
                    'details' => ['rule' => [], 'contacts' => []],
                ]);
                Alert::query()
                    ->where('rule_id', $context['rule']->id)
                    ->where('device_id', $context['device']->device_id)
                    ->update([
                        'state' => AlertState::BETTER,
                        'alerted' => 0,
                        'open' => 1,
                    ]);
            }

            return false;
        });
        $runAlerts->shouldReceive('issueAlert')->andReturnUsing(function ($alert, $transports = null) use (&$captured): bool {
            $captured[] = $transports ?? [];

            return true;
        });

        $runAlerts->runAlerts();
        $this->assertCount(1, $captured, 'The WORSE transition is notified');
        $this->assertNotNull($betterLog);
        $betterDetails = $betterLog->fresh()->details;
        $this->assertArrayNotHasKey('op_anchor', $betterDetails);
        $this->assertArrayNotHasKey('op_seg', $betterDetails);
        $this->assertArrayNotHasKey('op_sent', $betterDetails);

        $runAlerts->runAlerts();
        $this->assertCount(2, $captured, 'The BETTER transition after a sent notification must still notify');
    }

    public function testOperationLockTimeoutSkipsOnlyAffectedAlert(): void
    {
        $blocked = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);
        $this->makeActiveAlert([
            ['type' => 'mail', 'start' => 0, 'dur' => 3600],
        ]);

        $lock = Cache::lock(AlertUtil::operationLockKey($blocked['rule']->id, $blocked['device']->device_id), 10);
        $this->assertTrue($lock->get());

        $captured = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('issueAlert')->andReturnUsing(function ($alert, $transports = null) use (&$captured): bool {
            $captured[] = $transports ?? [];

            return true;
        });

        try {
            $runAlerts->runAlerts();
        } finally {
            $lock->release();
        }

        $this->assertCount(1, $captured, 'Only the unaffected alert should be sent');
        $this->assertSame(['mail'], array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]));
    }

    public function testOnlyDueSegmentsAreNotified(): void
    {
        // Two independent segments: one due now, one not due for a long time.
        $this->makeActiveAlert([
            ['type' => 'mail', 'start' => 0, 'dur' => 3600],
            ['type' => 'slack', 'start' => 99999, 'dur' => 3600],
        ]);

        $captured = $this->runAlertsCapturing(1);

        $this->assertCount(1, $captured);
        $this->assertSame(
            ['mail'],
            array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]),
            'Only the segment whose timer is due should be notified'
        );
    }

    public function testMultipleDueSegmentsNotifyUnionOfTransports(): void
    {
        // Two independent segments both due at the same time => union of their transports.
        $this->makeActiveAlert([
            ['type' => 'mail', 'start' => 0, 'dur' => 3600],
            ['type' => 'slack', 'start' => 0, 'dur' => 3600],
        ]);

        $captured = $this->runAlertsCapturing(1);

        $this->assertCount(1, $captured);
        $this->assertEqualsCanonicalizing(
            ['mail', 'slack'],
            array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]),
            'Both due segments should be notified in a single cycle'
        );
    }

    public function testRuleWithoutOperationIsMuted(): void
    {
        $this->makeActiveAlert([], assignOperation: false);

        $captured = $this->runAlertsCapturing(1);

        $this->assertCount(0, $captured, 'A rule with no operation assigned should not notify');
    }

    public function testSuppressedOperationIsMuted(): void
    {
        $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], suppressed: true);

        $captured = $this->runAlertsCapturing(1);

        $this->assertCount(0, $captured, 'A suppressed operation should not notify');
    }

    public function testAcknowledgedAlertIssuesAcknowledgementNotification(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });

        $runAlerts->runAlerts();
        $this->assertContains(AlertState::ACTIVE, $this->issuedStates($objs));

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('open', 1)
            ->update(['state' => AlertState::ACKNOWLEDGED]);
        new AlertRules($context['device']->device_id)->syncAlertState($context['rule']);

        $objs = [];
        $runAlerts->runAlerts();
        $runAlerts->runAcks();

        $this->assertContains(
            AlertState::ACKNOWLEDGED,
            $this->issuedStates($objs),
            'Acknowledging must send an acknowledgement notification'
        );
        $alerted = DB::table('alerts')
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->value('alerted');
        $this->assertEquals(AlertState::ACKNOWLEDGED, $alerted);
    }

    public function testAcknowledgementNotificationIncludesFaultNotes(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });

        $runAlerts->runAlerts();

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('open', 1)
            ->update(['state' => AlertState::ACKNOWLEDGED, 'note' => '2026-01-01 - Ack (admin) Planned maintenance']);
        new AlertRules($context['device']->device_id)->syncAlertState($context['rule']);

        $objs = [];
        $runAlerts->runAlerts();
        $runAlerts->runAcks();

        $acks = array_values(array_filter($objs, static fn (AlertData $obj): bool => $obj->state === AlertState::ACKNOWLEDGED));
        $this->assertNotEmpty($acks, 'An acknowledgement notification must be sent');
        $this->assertStringContainsString('Planned maintenance', $acks[0]->alert_notes);
    }

    public function testAcknowledgementWithoutNoteStillNotifies(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });

        $runAlerts->runAlerts();

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('open', 1)
            ->update(['state' => AlertState::ACKNOWLEDGED, 'note' => null]);
        new AlertRules($context['device']->device_id)->syncAlertState($context['rule']);

        $objs = [];
        $runAlerts->runAlerts();
        $runAlerts->runAcks();

        $this->assertContains(AlertState::ACKNOWLEDGED, $this->issuedStates($objs), 'Ack without a note must still notify');
    }

    public function testAcknowledgedFaultsSendWhileAggregateStillActive(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });

        $runAlerts->runAlerts();

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('open', 1)
            ->update(['state' => AlertState::ACKNOWLEDGED]);

        $objs = [];
        $runAlerts->runAlerts();

        $this->assertContains(
            AlertState::ACKNOWLEDGED,
            $this->issuedStates($objs),
            'All-ack remaining faults must notify even if the alerts row is still ACTIVE'
        );
    }

    public function testPerEntityAcknowledgementIssuesItsOwnNotification(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'notify_per_entity' => true,
            'max_entities' => 10,
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        new AlertRules($context['device'])->run();

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update(['alerted' => AlertState::ACTIVE]);

        $acked = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('open', 1)
            ->orderBy('id')
            ->firstOrFail();
        $acked->state = AlertState::ACKNOWLEDGED;
        $acked->save();

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $this->assertContains(
            AlertState::ACKNOWLEDGED,
            $this->issuedStates($objs),
            'Per-entity acknowledge must send an acknowledgement for the acked fault'
        );
        $this->assertSame(AlertState::ACKNOWLEDGED, (int) $acked->fresh()->alerted);
        $this->assertContains(AlertState::ACTIVE, $this->issuedStates($objs));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function acknowledgedPortRecoveries(): iterable
    {
        foreach ([false, true] as $untilClear) {
            foreach ([false, true] as $recoverA) {
                yield ($untilClear ? 'until clear' : 'until change') . ($recoverA ? ' A recovers' : ' B recovers') => [$untilClear, $recoverA];
            }
        }
    }

    #[DataProvider('acknowledgedPortRecoveries')]
    public function testPerEntityAcknowledgementSurvivesOtherPortChanges(bool $untilClear, bool $recoverA): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $device = $context['device'];
        $rule = $context['rule'];
        $rule->update([
            'notify_per_entity' => true,
            'max_entities' => 2,
            'query' => 'SELECT * FROM ports WHERE device_id = ? AND ifOperStatus = "down"',
        ]);
        $a = Port::factory()->for($device)->create(['ifOperStatus' => 'down']);
        $b = Port::factory()->for($device)->create(['ifOperStatus' => 'up']);
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');
        $this->actingAs($admin);

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $rules = new AlertRules($device);
        $rules->run();
        $runAlerts->runAlerts();
        $this->assertCount(1, $objs);
        $faultA = AlertFault::query()->where('rule_id', $rule->id)->where('entity_id', $a->port_id)->firstOrFail();
        $this->postJson(route('fault.ack', $faultA), [
            'state' => AlertState::ACTIVE,
            'ack_until_clear' => $untilClear ? '1' : '0',
            'ack_msg' => 'Investigating port A',
        ])->assertOk()->assertJson(['status' => 'ok']);
        $runAlerts->runAcks();
        $marker = (int) $faultA->fresh()->alerted;
        $this->assertSame(AlertState::ACKNOWLEDGED, $marker);
        $note = $faultA->fresh()->note;

        $b->update(['ifOperStatus' => 'down']);
        $rules->run();
        $faultB = AlertFault::query()->where('rule_id', $rule->id)->where('entity_id', $b->port_id)->firstOrFail();
        $this->assertSame(AlertState::ACKNOWLEDGED, (int) $faultA->fresh()->state);
        $this->assertSame($marker, (int) $faultA->fresh()->alerted);
        $this->assertSame($note, $faultA->fresh()->note);
        $this->assertSame(AlertState::ACTIVE, (int) $faultB->state);
        $this->assertSame(0, (int) $faultB->alerted);
        $objs = [];
        $runAlerts->runAlerts();
        $this->assertSame([AlertState::ACTIVE], $this->issuedStates($objs));
        $this->assertSame([$b->port_id], $this->issuedPortIds($objs));
        $this->assertSame(AlertState::WORSE, (int) $faultB->fresh()->alerted);
        $runAlerts->runAlerts();
        $this->assertCount(1, $objs, 'Neither the acknowledged fault nor the new problem should be sent twice');

        // Acknowledging B must leave A's acknowledgement options and note alone.
        $this->postJson(route('fault.ack', $faultB), [
            'state' => AlertState::ACTIVE,
            'ack_until_clear' => $untilClear ? '0' : '1',
        ])->assertOk()->assertJson(['status' => 'ok']);
        $runAlerts->runAcks();
        $this->assertSame($untilClear, $faultA->fresh()->info['until_clear']);
        $this->assertSame($note, $faultA->fresh()->note);

        $recoveringPort = $recoverA ? $a : $b;
        $recoveringFault = $recoverA ? $faultA : $faultB;
        $remainingFault = $recoverA ? $faultB : $faultA;
        $recoveringPort->update(['ifOperStatus' => 'up']);
        $rules->run();
        $this->assertSame(AlertState::RECOVERED, (int) $recoveringFault->fresh()->state);
        $this->assertSame(AlertState::ACKNOWLEDGED, (int) $remainingFault->fresh()->state);
        $objs = [];
        $runAlerts->runAcks();
        $this->assertSame([AlertState::RECOVERED], $this->issuedStates($objs));
        $this->assertSame(0, (int) $recoveringFault->fresh()->open);

        // A new incident for the recovered port must alert again and retain the old history.
        $recoveringPort->update(['ifOperStatus' => 'down']);
        $rules->run();
        $objs = [];
        $runAlerts->runAlerts();
        $this->assertSame([AlertState::ACTIVE], $this->issuedStates($objs));
        $this->assertSame([$recoveringPort->port_id], $this->issuedPortIds($objs));
        $this->assertSame(AlertState::ACKNOWLEDGED, (int) $remainingFault->fresh()->state);
        $this->assertSame([AlertState::ACTIVE, AlertState::RECOVERED], AlertLog::query()
            ->where('fault_id', $recoveringFault->id)->orderBy('id')->toBase()->pluck('state')->all());
        $this->assertSame(2, AlertFault::query()->where('rule_id', $rule->id)
            ->where('entity_id', $recoveringPort->port_id)->count());
    }

    public function testCrossingEntityLimitRetainsGroupedChangeNotifications(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $device = $context['device'];
        $rule = $context['rule'];
        $rule->update([
            'notify_per_entity' => true,
            'max_entities' => 1,
            'query' => 'SELECT * FROM ports WHERE device_id = ? AND ifOperStatus = "down"',
        ]);
        $a = Port::factory()->for($device)->create(['ifOperStatus' => 'down']);
        $b = Port::factory()->for($device)->create(['ifOperStatus' => 'up']);
        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $rules = new AlertRules($device);
        $rules->run();
        $runAlerts->runAlerts();
        $faultA = AlertFault::query()->where('rule_id', $rule->id)->firstOrFail();
        $faultA->update(['state' => AlertState::ACKNOWLEDGED, 'info' => ['until_clear' => false]]);
        $rules->syncAlertState($rule);
        $runAlerts->runAcks();

        $b->update(['ifOperStatus' => 'down']);
        $rules->run();
        $objs = [];
        $runAlerts->runAlerts();
        $this->assertSame([AlertState::WORSE], $this->issuedStates($objs));
        $this->assertEqualsCanonicalizing([$a->port_id, $b->port_id], $this->issuedPortIds($objs));
        $this->assertSame(AlertState::ACTIVE, (int) $faultA->fresh()->state);

        // A grouped acknowledgement expires on a set change, even when the new count is per-entity.
        AlertFault::query()->where('rule_id', $rule->id)->update([
            'state' => AlertState::ACKNOWLEDGED,
            'info' => ['until_clear' => false],
        ]);
        $rules->syncAlertState($rule);
        $runAlerts->runAcks();
        $b->update(['ifOperStatus' => 'up']);
        $rules->run();
        $this->assertDatabaseHas('alerts', ['rule_id' => $rule->id, 'state' => AlertState::BETTER]);
        $objs = [];
        $runAlerts->runAlerts();
        $this->assertSame([AlertState::ACTIVE, AlertState::RECOVERED], $this->issuedStates($objs));
        $this->assertSame([$a->port_id, $b->port_id], $this->issuedPortIds($objs));
        $this->assertSame(AlertState::ACTIVE, (int) $faultA->fresh()->state);
        $this->assertSame(1, AlertFault::query()->where('rule_id', $rule->id)->where('open', 1)->count());
    }

    public function testGroupedPartialRecoveryDoesNotSendRecovery(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        $keepProcessor = Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recoverProcessor = Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($context['device']);
        $alertRules->run();

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update(['alerted' => AlertState::ACTIVE]);

        $recoverProcessor->processor_usage = 10;
        $recoverProcessor->save();
        $alertRules->run();

        $recovered = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('state', AlertState::RECOVERED)
            ->firstOrFail();
        $recoveredLog = AlertLog::query()
            ->where('fault_id', $recovered->id)
            ->where('state', AlertState::RECOVERED)
            ->orderByDesc('id')
            ->firstOrFail();
        $betterLog = AlertLog::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->whereNull('fault_id')
            ->where('state', AlertState::BETTER)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertGreaterThan(
            $recoveredLog->id,
            $betterLog->id,
            'syncAlertState must write the rule-level BETTER log after the fault RECOVERED log'
        );

        $objs = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $this->assertContains(AlertState::BETTER, array_column($objs, 'state'));
        $this->assertNotContains(
            AlertState::RECOVERED,
            $this->issuedStates($objs),
            'Grouped rules must not send a recovery until every entity has recovered'
        );
        $this->assertSame(0, (int) $recovered->fresh()->open, 'The recovered fault must still be closed');
        $keep = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('state', AlertState::ACTIVE)
            ->first();
        $this->assertNotNull($keep);
        $this->assertSame($keepProcessor->processor_id, (int) $keep->entity_id);
        $this->assertSame(AlertState::BETTER, (int) $keep->alerted, 'Remaining faults must be marked alerted when the problem notification is sent');
    }

    public function testBetterWorseRepeatsAsActiveUntilCountChangesAgain(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recover = Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($context['device']);
        $alertRules->run();

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();
        $this->assertContains(AlertState::ACTIVE, $this->issuedStates($objs));

        $recover->processor_usage = 10;
        $recover->save();
        $alertRules->run();

        $objs = [];
        $runAlerts->runAlerts();
        $this->assertSame([AlertState::BETTER], $this->issuedStates($objs));
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::BETTER,
            'alerted' => AlertState::BETTER,
        ]);

        $this->expireProblemSegmentTimers($context['rule']->id);

        $objs = [];
        $runAlerts->runAlerts();
        $this->assertSame([AlertState::ACTIVE], $this->issuedStates($objs), 'Repeats after BETTER must be a normal ACTIVE alert');
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::BETTER,
            'alerted' => AlertState::BETTER,
        ]);

        $recover->processor_usage = 96;
        $recover->save();
        $alertRules->run();

        $objs = [];
        $runAlerts->runAlerts();
        $this->assertContains(AlertState::WORSE, $this->issuedStates($objs), 'A further count change must send WORSE again');
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::WORSE,
        ]);
    }

    public function testPerEntityPartialRecoveryIssuesRecoveryAndClosesRecoveredFault(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'notify_per_entity' => true,
            'max_entities' => 10,
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        $keepProcessor = Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recoverProcessor = Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($context['device']);
        $alertRules->run();

        AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update(['alerted' => AlertState::ACTIVE]);

        $recoverProcessor->processor_usage = 10;
        $recoverProcessor->save();
        $alertRules->run();

        $recovered = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('state', AlertState::RECOVERED)
            ->firstOrFail();
        $recoveredActiveLog = AlertLog::query()
            ->where('fault_id', $recovered->id)
            ->where('state', AlertState::ACTIVE)
            ->orderBy('id')
            ->firstOrFail();
        $recoveredLog = AlertLog::query()
            ->where('fault_id', $recovered->id)
            ->where('state', AlertState::RECOVERED)
            ->orderByDesc('id')
            ->firstOrFail();

        $objs = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $recovery = collect($objs)->first(fn (AlertData $obj): bool => $obj->state === AlertState::RECOVERED);
        $this->assertNotNull($recovery, 'Per-entity rules send a recovery as each entity clears');
        $this->assertSame($recoveredLog->id, $recovery->uid, 'Recovery must use the fault RECOVERED log, not a later BETTER log');
        $this->assertSame($recoveredActiveLog->id, $recovery->id, "elapsed/previousLog must be the recovered fault's prior incident");
        $this->assertSame(0, (int) $recovered->fresh()->open, 'The recovered fault must be closed after delivery');
        $keep = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->where('state', AlertState::ACTIVE)
            ->first();
        $this->assertNotNull($keep);
        $this->assertSame($keepProcessor->processor_id, (int) $keep->entity_id);
    }

    public function testPendingRecoveryIsSkippedWhenProblemWasNeverNotified(): void
    {
        // First problem segment is delayed; the entity recovers before that timer is due.
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 300, 'dur' => 3600],
        ]);

        $recovered = AlertFault::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'entity_key' => 'entity|recovered',
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => 0,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
        ]);

        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => $recovered->id,
            'state' => AlertState::ACTIVE,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
            'time_logged' => now()->subMinutes(2),
        ]);
        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => $recovered->id,
            'state' => AlertState::RECOVERED,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
        ]);
        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => null,
            'state' => AlertState::BETTER,
            'details' => ['rule' => [['entity' => 'keep']], 'contacts' => []],
        ]);

        Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->firstOrFail()
            ->update([
                'state' => AlertState::BETTER,
                'alerted' => AlertState::CLEAR,
                'open' => 1,
                'info' => ['open_fault_count' => 1],
            ]);

        $objs = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $this->assertEmpty(
            array_filter($objs, fn (AlertData $obj): bool => $obj->state === AlertState::RECOVERED),
            'A recovered entity must not get a recovery notification when its problem was never sent'
        );
        $this->assertSame(0, (int) $recovered->fresh()->open, 'The unnotified recovered fault must still be closed');
    }

    public function testOrphanedOperationIdDoesNotSendRecovery(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);
        $context['rule']->update(['alert_operation_id' => 2147483647]);

        $recovered = AlertFault::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'entity_key' => 'entity|recovered',
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
        ]);
        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => $recovered->id,
            'state' => AlertState::RECOVERED,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
        ]);
        Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update([
                'state' => AlertState::BETTER,
                'alerted' => AlertState::CLEAR,
                'open' => 1,
                'info' => ['open_fault_count' => 1],
            ]);

        $this->assertTrue(AlertUtil::operationNotificationsSuppressed($context['rule']->id));
        $this->assertFalse(AlertUtil::shouldSendRecovery($context['rule']->id, $context['device']->device_id));

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $this->assertEmpty($objs, 'An orphaned alert_operation_id must be treated as suppressed');
        $this->assertSame(0, (int) $recovered->fresh()->open);
    }

    public function testFullRecoveryIgnoresLegacyRuleTimingAndNotifiesOnce(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);
        $context['rule']->update(['extra' => ['count' => 1, 'delay' => 3600, 'interval' => 3600]]);

        $fault = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->firstOrFail();
        $fault->update([
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
        ]);

        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => $fault->id,
            'state' => AlertState::RECOVERED,
            'details' => ['rule' => [], 'contacts' => [], 'interval' => time()],
        ]);

        Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->firstOrFail()
            ->update([
                'state' => AlertState::RECOVERED,
                'alerted' => AlertState::ACTIVE,
                'open' => 1,
                'info' => ['open_fault_count' => 0],
            ]);

        $objs = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $this->assertCount(1, $objs);
        $this->assertSame(AlertState::RECOVERED, $objs[0]->state);
        $this->assertSame(0, (int) $fault->fresh()->open);
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 0,
            'alerted' => AlertState::RECOVERED,
        ]);

        $runAlerts->runAlerts();
        $this->assertCount(1, $objs);
    }

    public function testRecoveredAlertWithZeroedAlertedStillSendsWhenFaultWasNotified(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        $fault = AlertFault::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->firstOrFail();
        $fault->update([
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
        ]);
        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => $fault->id,
            'state' => AlertState::RECOVERED,
            'details' => ['rule' => [], 'contacts' => []],
        ]);
        Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update([
                'state' => AlertState::RECOVERED,
                'alerted' => 0,
                'open' => 1,
                'info' => ['open_fault_count' => 0],
            ]);

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        $this->assertContains(
            AlertState::RECOVERED,
            $this->issuedStates($objs),
            'alerted == state (both 0) must not drop recovery when the problem was notified'
        );
        $this->assertSame(0, (int) $fault->fresh()->open);
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 0,
        ]);
    }

    public function testFullRecoveryAfterBetterStillSendsRecovery(): void
    {
        // Problem fires, then entities recover across polls. BETTER zeros alerts.alerted;
        // the last entity recovering must still dispatch the recovery transport (0 == 0
        // must not be treated as "already issued").
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        $keep = Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recover = Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($context['device']);
        $alertRules->run();

        $objs = [];
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();
        $this->assertContains(AlertState::ACTIVE, $this->issuedStates($objs));

        $recover->processor_usage = 10;
        $recover->save();
        $alertRules->run();
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::BETTER,
            'alerted' => 0,
        ]);

        $objs = [];
        $runAlerts->runAlerts();
        $this->assertNotContains(AlertState::RECOVERED, $this->issuedStates($objs), 'A repeat is not due yet, so BETTER must not send recovery for the remaining problem');

        $keep->processor_usage = 10;
        $keep->save();
        $alertRules->run();
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 1,
        ]);
        $this->assertNotSame(
            0,
            (int) Alert::query()
                ->where('rule_id', $context['rule']->id)
                ->where('device_id', $context['device']->device_id)
                ->value('alerted'),
            'alerted must not stay at 0 across a notified full recovery'
        );

        $objs = [];
        $runAlerts->runAlerts();
        $this->assertContains(
            AlertState::RECOVERED,
            $this->issuedStates($objs),
            'Full recovery after a BETTER cycle must still send the recovery notification'
        );
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 0,
        ]);
    }

    public function testParentDownSuppressesAlertWithoutAdvancingSegmentTimers(): void
    {
        // Parent is down; child has an active, unnotified alert.
        $parent = Device::factory()->create(['status' => 0, 'ignore' => 0, 'disabled' => 0]);
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        DB::table('device_relationships')->insert([
            'parent_device_id' => $parent->device_id,
            'child_device_id' => $context['device']->device_id,
        ]);

        // Run several times while parent is down.
        // The alert must be suppressed and segment timer state must NOT advance.
        $captured = $this->runAlertsCapturing(3);
        $this->assertCount(0, $captured, 'No alert should fire while parent is down');
        $this->assertSame(
            1,
            Eventlog::query()
                ->where('device_id', $context['device']->device_id)
                ->where('message', 'Skipped alerts because all parent devices are down')
                ->count(),
            'Parent-down skip must be eventlogged once, not every cycle'
        );

        $segmentId = $context['segments'][0]['segment']->id;
        $details = $this->latestAlertLogDetails($context['rule']->id);
        $fires = (int) ($details['op_seg'][(string) $segmentId]['fires'] ?? 0);
        $this->assertSame(0, $fires, 'Segment timer must not advance while parent is suppressing the alert');

        // Bring parent back up.  The child alert must fire immediately on the next cycle.
        DB::table('devices')
            ->where('device_id', $parent->device_id)
            ->update(['status' => 1]);

        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(1, $captured, 'Alert must fire as soon as parent recovers with child still down');
        $this->assertSame(
            ['api'],
            array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]),
            'The correct transport should be notified on the first unsuppressed cycle'
        );

        $alerted = DB::table('alerts')
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->value('alerted');
        $this->assertEquals(AlertState::ACTIVE, $alerted, 'alerts.alerted must be advanced after the notification fires');
    }

    public function testParentDownPreservesConcurrentRecoveryBoundary(): void
    {
        $parent = Device::factory()->create(['status' => 0, 'ignore' => 0, 'disabled' => 0]);
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);
        DB::table('device_relationships')->insert([
            'parent_device_id' => $parent->device_id,
            'child_device_id' => $context['device']->device_id,
        ]);

        $calls = 0;
        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('isParentDown')->andReturnUsing(function () use ($context, &$calls): bool {
            $calls++;
            $info = ['open_fault_count' => 1, 'recovered_log_id' => $calls === 1 ? 111 : 222];
            if ($calls === 2) {
                $info['parent_down_logged'] = 1;
            }
            Alert::query()
                ->where('rule_id', $context['rule']->id)
                ->where('device_id', $context['device']->device_id)
                ->update(['info' => $info]);

            return $calls === 1;
        });
        $runAlerts->shouldReceive('issueAlert')->andReturn(true);

        $runAlerts->runAlerts();

        $info = Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->firstOrFail()
            ->info;
        $this->assertSame(111, $info['recovered_log_id'] ?? null, 'Parent-down info writes must not erase a concurrent recovery boundary');
        $this->assertSame(1, $info['parent_down_logged'] ?? null);

        DB::table('devices')
            ->where('device_id', $parent->device_id)
            ->update(['status' => 1]);

        $runAlerts->runAlerts();

        $info = Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->firstOrFail()
            ->info;
        $this->assertSame(222, $info['recovered_log_id'] ?? null, 'Clearing parent-down state must preserve the latest recovery boundary');
        $this->assertArrayNotHasKey('parent_down_logged', $info);
    }

    public function testParentDownClosesRecoveriesWithoutRetry(): void
    {
        $parent = Device::factory()->create(['status' => 0, 'ignore' => 0, 'disabled' => 0]);
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 0, 'dur' => 3600],
        ]);

        DB::table('device_relationships')->insert([
            'parent_device_id' => $parent->device_id,
            'child_device_id' => $context['device']->device_id,
        ]);

        $recovered = AlertFault::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'entity_key' => 'entity|recovered',
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
        ]);
        AlertLog::create([
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'fault_id' => $recovered->id,
            'state' => AlertState::RECOVERED,
            'details' => ['rule' => [['entity' => 'recovered']], 'contacts' => []],
        ]);

        Alert::query()
            ->where('rule_id', $context['rule']->id)
            ->where('device_id', $context['device']->device_id)
            ->update([
                'state' => AlertState::BETTER,
                'alerted' => AlertState::CLEAR,
                'open' => 1,
                'info' => ['open_fault_count' => 1],
            ]);

        $objs = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();
        $runAlerts->runAlerts();

        $this->assertSame(0, (int) $recovered->fresh()->open, 'Parent-down recoveries must be closed, not retried');
        $this->assertCount(
            0,
            collect($objs)->where('state', AlertState::RECOVERED),
            'No recovery notification while the parent is down'
        );

        DB::table('devices')
            ->where('device_id', $parent->device_id)
            ->update(['status' => 1]);

        $runAlerts->runAlerts();

        $this->assertCount(
            0,
            collect($objs)->where('state', AlertState::RECOVERED),
            'Closed parent-down recoveries must not burst when the parent returns'
        );
    }

    public function testOneStepOperationFiresOnceAfterMuteWindowWhenNeverNotified(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
        ]);

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::MuteAlerts);

        $captured = $this->runAlertsCapturing(3);
        $this->assertCount(0, $captured, 'No alert should fire while the device is in a mute alerts maintenance window');

        $segmentId = $context['segments'][0]['segment']->id;
        $details = $this->latestAlertLogDetails($context['rule']->id);
        $this->assertSame(1, (int) ($details['op_seg'][(string) $segmentId]['fires'] ?? 0), 'The step timeline keeps running through the window');

        $this->endMaintenance($schedule);

        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(1, $captured, 'A step missed during the window must fire once when the window ends if nothing was ever sent');
        $this->assertSame(['api'], array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]));

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(0, $captured, 'The catch-up must only fire once');
    }

    public function testOneStepOperationFiresOnceAfterSkipWindowWhenNeverNotified(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
        ]);

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::SkipAlerts);

        $captured = $this->runAlertsCapturing(3);
        $this->assertCount(0, $captured, 'No alert should fire while the device is in a skip alerts maintenance window');

        $this->endMaintenance($schedule);

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(1, $captured, 'A step missed during the window must fire once when the window ends if nothing was ever sent');
    }

    public function testNoCatchUpAfterWindowWhenAlreadyNotified(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'from' => 1, 'to' => 2, 'start' => 0, 'dur' => 300],
        ]);

        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(1, $captured, 'First step fires before the window');

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::MuteAlerts);
        $this->expireProblemSegmentTimers($context['rule']->id);

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(0, $captured, 'Second step lands in the window and is not sent');

        $this->endMaintenance($schedule);

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(0, $captured, 'Nothing is caught up when the alert was already notified before the window');
    }

    public function testMissedStepIsSentWithStepDueRightAfterWindow(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
            ['type' => 'mail', 'to' => 1, 'start' => 600, 'dur' => 3600],
        ]);

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::MuteAlerts);

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(0, $captured);

        $this->endMaintenance($schedule);

        $log = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->first();
        $details = $log->details;
        $details['op_anchor'] = time() - 700;
        $log->details = $details;
        $log->save();

        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(1, $captured);
        $types = array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]);
        sort($types);
        $this->assertSame(['api', 'mail'], $types, 'The missed step goes out together with the step that is due after the window');
    }

    public function testCatchUpWaitsWhileRuleIsMuted(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
        ]);

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::MuteAlerts);
        $this->runAlertsCapturing(2);
        $this->endMaintenance($schedule);

        $context['rule']->update(['extra' => ['mute' => true]]);
        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(0, $captured, 'Nothing is sent while the rule is muted');

        $context['rule']->update(['extra' => ['mute' => false]]);
        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(1, $captured, 'The catch-up is not used up by a muted rule');
    }

    public function testNoCatchUpFromPreviousOperationAfterRuleIsReassigned(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 0, 'dur' => 3600],
        ]);

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::MuteAlerts);

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(0, $captured);

        $replacement = $this->makeActiveAlert([
            ['type' => 'mail', 'to' => 1, 'start' => 3600, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update(['alert_operation_id' => $replacement['operation']->id]);

        $this->endMaintenance($schedule);

        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(0, $captured, 'Steps missed under the previous operation must not be caught up after the rule is reassigned');
    }

    public function testNoCatchUpWhenNoStepWasDueDuringWindow(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'to' => 1, 'start' => 300, 'dur' => 3600],
        ]);

        $schedule = $this->startMaintenance($context['device'], MaintenanceBehavior::MuteAlerts);

        $captured = $this->runAlertsCapturing(2);
        $this->assertCount(0, $captured);

        $this->endMaintenance($schedule);

        $captured = $this->runAlertsCapturing(1);
        $this->assertCount(0, $captured, 'The start delay still applies when no step was missed during the window');
    }

    public function testInitialOperationDelaySurvivesFaultSetChanges(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 1200, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $recover = Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);

        $alertRules = new AlertRules($context['device']);
        $alertRules->run();

        $this->assertCount(0, $this->runAlertsCapturing(), 'The initial delay has not elapsed');

        $anchor = time() - 1300;
        $log = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
        $details = $log->details;
        $details['op_anchor'] = $anchor;
        $log->details = $details;
        $log->save();

        $recover->processor_usage = 10;
        $recover->save();
        $alertRules->run();

        $better = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
        $this->assertNull($better->fault_id);
        $this->assertDatabaseHas('alert_log', ['id' => $better->id, 'state' => AlertState::BETTER]);
        $this->assertSame($anchor, $better->details['op_anchor'] ?? null, 'The pending initial notification anchor must survive a BETTER transition');

        $captured = $this->runAlertsCapturing();
        $this->assertCount(1, $captured, 'The initial notification becomes due at the original anchor, not a reset one');
        $this->assertSame(['api'], array_map(static fn (array $t): mixed => $t['transport_type'], $captured[0]));
    }

    public function testNewIncidentDoesNotInheritPreviousOperationAnchorAfterFullRecovery(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 1200, 'dur' => 3600],
        ], seedAlert: false);
        $context['rule']->update([
            'query' => 'SELECT * FROM processors WHERE device_id = ? AND processor_usage >= 90',
        ]);

        $first = Processor::factory()->for($context['device'])->create([
            'processor_index' => '1',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);

        $alertRules = new AlertRules($context['device']);
        $alertRules->run();
        $this->assertCount(0, $this->runAlertsCapturing(), 'The first incident has not notified yet');

        $oldAnchor = time() - 1300;
        $log = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
        $details = $log->details;
        $details['op_anchor'] = $oldAnchor;
        $log->details = $details;
        $log->save();

        $first->processor_usage = 10;
        $first->save();
        $alertRules->run();

        Processor::factory()->for($context['device'])->create([
            'processor_index' => '2',
            'processor_type' => 'hr',
            'processor_usage' => 95,
        ]);
        $alertRules->run();

        Processor::factory()->for($context['device'])->create([
            'processor_index' => '3',
            'processor_type' => 'hr',
            'processor_usage' => 96,
        ]);
        $alertRules->run();

        $newIncidentLog = AlertLog::query()->where('rule_id', $context['rule']->id)->orderByDesc('id')->firstOrFail();
        $this->assertDatabaseHas('alert_log', ['id' => $newIncidentLog->id, 'state' => AlertState::WORSE]);
        $this->assertArrayNotHasKey('op_anchor', $newIncidentLog->details, 'A new incident must not inherit the previous incident timer');
        $this->assertCount(0, $this->runAlertsCapturing(), 'The new incident must wait for its own initial delay');
    }

    public function testGroupedRuleSendsRecoveryWhenFaultRecoversBeforeDispatcherReachesAlert(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 300, 'dur' => 3600],
        ]);

        $objs = $this->runRecoveryRace($context['rule'], $context['device']);

        $this->assertCount(
            1,
            array_filter($this->issuedStates($objs), fn (int $state): bool => $state === AlertState::RECOVERED),
            'A grouped rule must send exactly one recovery when the fault recovers after the alerts snapshot was loaded'
        );
        $this->assertDatabaseHas('alerts', [
            'rule_id' => $context['rule']->id,
            'device_id' => $context['device']->device_id,
            'state' => AlertState::RECOVERED,
            'open' => 0,
        ]);
    }

    public function testPerEntityRuleRecoveryUnchangedWhenFaultRecoversBeforeDispatcher(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 300, 'dur' => 3600],
        ]);
        $context['rule']->update([
            'notify_per_entity' => true,
            'max_entities' => 10,
        ]);

        $objs = $this->runRecoveryRace($context['rule'], $context['device']);

        $this->assertCount(
            1,
            array_filter($this->issuedStates($objs), fn (int $state): bool => $state === AlertState::RECOVERED),
            'A per-entity rule must still send exactly one recovery'
        );
    }

    public function testGroupedRaceRecoveryNotSentForIgnoredDevice(): void
    {
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 300, 'dur' => 3600],
        ]);
        $context['device']->update(['ignore' => 1]);

        $objs = $this->runRecoveryRace($context['rule'], $context['device']);

        $this->assertNotContains(AlertState::RECOVERED, $this->issuedStates($objs), 'An ignored device must not get a recovery from the race path');
    }

    public function testGroupedRaceRecoveryNotSentWhenParentDown(): void
    {
        $parent = Device::factory()->create(['status' => 0, 'ignore' => 0, 'disabled' => 0]);
        $context = $this->makeActiveAlert([
            ['type' => 'api', 'start' => 300, 'dur' => 3600],
        ]);
        DB::table('device_relationships')->insert([
            'parent_device_id' => $parent->device_id,
            'child_device_id' => $context['device']->device_id,
        ]);

        $objs = $this->runRecoveryRace($context['rule'], $context['device']);

        $this->assertNotContains(AlertState::RECOVERED, $this->issuedStates($objs), 'A recovery must not be sent from the race path while the parent is down');
    }

    /**
     * Build a device + alert rule (optionally with an operation/segments/transports) and an
     * open, active alert ready for RunAlerts to process.
     *
     * @param  array<int, array{type?:string, from?:int, to?:int|null, start?:int, dur?:int}>  $segmentsConfig
     * @return array{device: Device, operation: AlertOperation|null, rule: AlertRule, segments: array<int, array{segment: \App\Models\AlertOperationSegment, transport: AlertTransport}>}
     */
    private function makeActiveAlert(array $segmentsConfig, bool $suppressed = false, bool $assignOperation = true, bool $seedAlert = true): array
    {
        $device = Device::factory()->create();

        $operation = null;
        $segments = [];

        if ($assignOperation) {
            $operation = AlertOperation::create([
                'name' => 'op ' . uniqid(),
                'default_operation_step_duration_seconds' => 300,
                'notifications_suppressed' => $suppressed,
            ]);

            foreach ($segmentsConfig as $i => $cfg) {
                $segment = $operation->segments()->create([
                    'position' => $i,
                    'operation_phase' => 'problem',
                    'escalation_step_from' => $cfg['from'] ?? 1,
                    'escalation_step_to' => $cfg['to'] ?? null,
                    'start_in_seconds' => $cfg['start'] ?? 0,
                    'step_duration_seconds' => $cfg['dur'] ?? 300,
                ]);

                $transport = AlertTransport::factory()->create([
                    'transport_type' => $cfg['type'] ?? 'api',
                    'transport_name' => ($cfg['type'] ?? 'api') . ' ' . uniqid(),
                ]);

                $segment->transportSingles()->syncWithPivotValues([$transport->transport_id], ['target_type' => 'single']);

                $segments[] = ['segment' => $segment, 'transport' => $transport];
            }
        }

        $rule = AlertRule::create([
            'name' => 'rule ' . uniqid(),
            'severity' => 'critical',
            'extra' => [],
            'disabled' => 0,
            'query' => 'SELECT * FROM devices WHERE device_id = ?',
            'builder' => ['condition' => 'AND', 'rules' => []],
            'proc' => null,
            'invert_map' => 0,
            'alert_operation_id' => $operation?->id,
        ]);

        if ($seedAlert) {
            DB::table('alerts')->insert([
                'device_id' => $device->device_id,
                'rule_id' => $rule->id,
                'state' => AlertState::ACTIVE,
                'alerted' => AlertState::CLEAR,
                'open' => 1,
                'info' => json_encode(['open_fault_count' => 1]),
            ]);

            $incident = ['id' => (int) $device->device_id, 'msg' => 'down'];
            $fault = AlertFault::create([
                'rule_id' => $rule->id,
                'device_id' => $device->device_id,
                'entity_key' => (string) $device->device_id,
                'state' => AlertState::ACTIVE,
                'open' => 1,
                'alerted' => 0,
                'details' => ['rule' => [$incident], 'contacts' => []],
            ]);

            DB::table('alert_log')->insert([
                'rule_id' => $rule->id,
                'device_id' => $device->device_id,
                'fault_id' => $fault->id,
                'state' => AlertState::ACTIVE,
                'details' => gzcompress((string) json_encode(['rule' => [$incident], 'contacts' => []]), 9),
                'time_logged' => date('Y-m-d H:i:s'),
            ]);
        }

        return ['device' => $device, 'operation' => $operation, 'rule' => $rule, 'segments' => $segments];
    }

    /**
     * Run the alerter $times, capturing the transport list passed to each issueAlert() call
     * (issueAlert is stubbed so no real delivery happens, but the full engine pipeline runs).
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function runAlertsCapturing(int $times = 1): array
    {
        $captured = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('issueAlert')->andReturnUsing(function ($alert, $transports = null) use (&$captured): bool {
            $captured[] = $transports ?? [];

            return true;
        });

        for ($i = 0; $i < $times; $i++) {
            $runAlerts->runAlerts();
        }

        return $captured;
    }

    private function startMaintenance(Device $device, MaintenanceBehavior $behavior): AlertSchedule
    {
        $schedule = AlertSchedule::factory()->create([
            'start' => Carbon::now()->subHour(),
            'end' => Carbon::now()->addHour(),
            'behavior' => $behavior,
        ]);
        $schedule->devices()->attach($device);
        $this->app->forgetScopedInstances();

        return $schedule;
    }

    private function endMaintenance(AlertSchedule $schedule): void
    {
        $schedule->end = Carbon::now()->subMinute();
        $schedule->save();
        $this->app->forgetScopedInstances();
    }

    /**
     * @return list<AlertData>
     */
    private function runRecoveryRace(AlertRule $rule, Device $device): array
    {
        $fault = AlertFault::query()
            ->where('rule_id', $rule->id)
            ->where('device_id', $device->device_id)
            ->firstOrFail();
        $fault->update([
            'state' => AlertState::RECOVERED,
            'open' => 1,
            'alerted' => AlertState::ACTIVE,
        ]);
        AlertLog::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'fault_id' => $fault->id,
            'state' => AlertState::RECOVERED,
            'details' => ['rule' => $fault->details['rule'] ?? [], 'contacts' => []],
        ]);
        Alert::query()
            ->where('rule_id', $rule->id)
            ->where('device_id', $device->device_id)
            ->update([
                'state' => AlertState::ACTIVE,
                'alerted' => AlertState::ACTIVE,
                'open' => 1,
            ]);

        $objs = [];

        /** @var RunAlerts&Mockery\MockInterface $runAlerts */
        $runAlerts = Mockery::mock(RunAlerts::class)->makePartial();
        $runAlerts->shouldReceive('extTransports')->andReturnUsing(function ($obj) use (&$objs): void {
            $objs[] = $obj;
        });
        $runAlerts->runAlerts();

        Alert::query()
            ->where('rule_id', $rule->id)
            ->where('device_id', $device->device_id)
            ->update(['state' => AlertState::RECOVERED]);

        $runAlerts->runAlerts();

        return $objs;
    }

    /**
     * @param  list<AlertData>  $objs
     * @return list<int>
     */
    private function issuedStates(array $objs): array
    {
        return array_map(static fn ($state): int => (int) $state, array_column($objs, 'state'));
    }

    /**
     * @param  list<AlertData>  $objs
     * @return list<int>
     */
    private function issuedPortIds(array $objs): array
    {
        $ids = [];
        foreach ($objs as $obj) {
            foreach ($obj->faults as $fault) {
                $ids[] = $fault['port_id'];
            }
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function latestAlertLogDetails(int $ruleId): array
    {
        $row = DB::table('alert_log')->where('rule_id', $ruleId)->orderByDesc('id')->first();
        if ($row === null || empty($row->details)) {
            return [];
        }

        return json_decode((string) gzuncompress($row->details), true) ?? [];
    }

    private function expireProblemSegmentTimers(int $ruleId): void
    {
        $log = AlertLog::query()->where('rule_id', $ruleId)->orderByDesc('id')->first();
        if ($log === null) {
            return;
        }

        $details = is_array($log->details) ? $log->details : [];
        foreach ($details['op_seg'] ?? [] as $segmentId => $state) {
            if (! is_array($state)) {
                continue;
            }
            $details['op_seg'][$segmentId]['last'] = 1;
        }
        $log->details = $details;
        $log->save();
    }
}
