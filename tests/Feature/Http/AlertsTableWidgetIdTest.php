<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\AlertFault;
use App\Models\AlertLog;
use App\Models\AlertRule;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Enum\AlertState;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class AlertsTableWidgetIdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
    }

    public function testAlertsTableNamespacesIncidentIdsByWidgetId(): void
    {
        $fault = $this->makeFault();

        $rows = $this->actingAs($this->admin())
            ->postJson(route('table.alerts'), ['widget_id' => 47])
            ->assertOk()
            ->json('rows');

        $this->assertRowHasIncidentId($rows[0], 47, $fault->id);
    }

    public function testAlertsTableKeepsIncidentIdsWithoutWidgetId(): void
    {
        $fault = $this->makeFault();

        $rows = $this->actingAs($this->admin())
            ->postJson(route('table.alerts'))
            ->assertOk()
            ->json('rows');

        $this->assertRowHasIncidentId($rows[0], null, $fault->id);
    }

    public function testAlertlogTableNamespacesIncidentIdsByWidgetId(): void
    {
        $log = $this->makeAlertLog();

        $rows = $this->actingAs($this->admin())
            ->postJson(route('table.alertlog'), ['widget_id' => 47])
            ->assertOk()
            ->json('rows');

        $this->assertRowHasIncidentId($rows[0], 47, $log->id);
    }

    public function testAlertlogTableKeepsIncidentIdsWithoutWidgetId(): void
    {
        $log = $this->makeAlertLog();

        $rows = $this->actingAs($this->admin())
            ->postJson(route('table.alertlog'))
            ->assertOk()
            ->json('rows');

        $this->assertRowHasIncidentId($rows[0], null, $log->id);
    }

    public function testTablesRejectInvalidWidgetId(): void
    {
        $admin = $this->admin();

        foreach (['table.alerts', 'table.alertlog'] as $route) {
            foreach (['abc', '47abc', 0, -1] as $widgetId) {
                $this->actingAs($admin)
                    ->postJson(route($route), ['widget_id' => $widgetId])
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('widget_id');
            }
        }
    }

    public function testGroupedRowShowsClearedTimeOnlyWhenAllFaultsCleared(): void
    {
        $fault = $this->makeFault();
        $fault->update(['info' => ['condition_cleared_at' => '2026-12-13T10:00:00+00:00']]);
        $sibling = AlertFault::create([
            'rule_id' => $fault->rule_id,
            'device_id' => $fault->device_id,
            'entity_key' => 'sibling',
            'state' => AlertState::ACTIVE,
            'open' => 1,
        ]);
        $admin = $this->admin();
        $ruleCell = fn (): string => $this->actingAs($admin)
            ->postJson(route('table.alerts'))
            ->assertOk()
            ->json('rows.0.rule');

        $this->assertStringNotContainsString('Condition cleared', $ruleCell());

        $sibling->update(['info' => ['condition_cleared_at' => '2026-12-13T11:00:00+00:00']]);
        $this->assertStringContainsString('Condition cleared', $ruleCell());

        // The clock goes back in between, so the later time has the lower local hour.
        $fault->update(['info' => ['condition_cleared_at' => '2026-11-01T01:50:00-04:00']]);
        $sibling->update(['info' => ['condition_cleared_at' => '2026-11-01T01:10:00-05:00']]);
        $this->assertStringContainsString('Condition cleared 2026-11-01 01:10:00', $ruleCell());
    }

    public function testRecoveredRowDoesNotShowClearedTime(): void
    {
        $fault = $this->makeFault();
        $fault->rule->update(['notify_per_entity' => true]);
        $fault->update([
            'state' => AlertState::RECOVERED,
            'info' => ['condition_cleared_at' => '2026-12-13T10:00:00+00:00'],
        ]);

        $rows = $this->actingAs($this->admin())
            ->postJson(route('table.alerts'), ['state' => AlertState::RECOVERED])
            ->assertOk()
            ->json('rows');

        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString('Condition cleared', $rows[0]['rule']);
    }

    private function makeFault(): AlertFault
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();

        return AlertFault::create([
            'rule_id' => $rule->id,
            'device_id' => $device->device_id,
            'entity_key' => (string) $device->device_id,
            'state' => AlertState::ACTIVE,
            'open' => 1,
            'alerted' => 1,
            'details' => ['rule' => [['name' => 'test']]],
        ]);
    }

    private function makeAlertLog(): AlertLog
    {
        $device = Device::factory()->create();
        $rule = AlertRule::factory()->create();

        return AlertLog::factory()->create([
            'device_id' => $device->device_id,
            'rule_id' => $rule->id,
            'details' => ['rule' => [['name' => 'test']]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function assertRowHasIncidentId(array $row, ?int $widgetId, int $entityId): void
    {
        $incidentId = $widgetId !== null ? "incident{$widgetId}-{$entityId}" : "incident{$entityId}";

        $this->assertStringContainsString("data-target=\"#{$incidentId}\"", $row['details']);
        $this->assertStringContainsString("id=\"{$incidentId}\"", $row['hostname']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');

        return $admin;
    }
}
