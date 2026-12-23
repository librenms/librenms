<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\ServiceTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Js;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Role;

final class DeviceGroupControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        Role::findOrCreate('user');
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['enabled' => 1]);
        $admin->assignRole('admin');

        return $admin;
    }

    private function user(): User
    {
        $user = User::factory()->create(['enabled' => 1]);
        $user->assignRole('user');

        return $user;
    }

    public function testIndexRendersAlpineActions(): void
    {
        $group = DeviceGroup::factory()->create();

        $this->actingAs($this->admin())
            ->get(route('device-groups.index'))
            ->assertOk()
            ->assertSee('rediscover(', false)
            ->assertSee('destroy($el', false)
            ->assertSee(Js::from(route('device-groups.rediscover', $group->id))->toHtml(), false)
            ->assertDontSee('ajax_form.php', false);
    }

    public function testIndexRendersCidrRulePattern(): void
    {
        $group = DeviceGroup::factory()->create(['type' => 'dynamic']);
        $group->rules = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.0/24'],
            ['field' => 'devices.ip', 'operator' => 'not_in_cidr', 'value' => '149.217.130.0/24'],
        ]];
        $group->save();

        $this->actingAs($this->admin())
            ->get(route('device-groups.index'))
            ->assertOk()
            ->assertSee('IN CIDR &quot;149.217.128.0/24&quot;', false)
            ->assertSee('NOT IN CIDR', false);
    }

    public function testIndexFiltersGroupsByServiceTemplate(): void
    {
        $template = ServiceTemplate::factory()->create();
        $matchingGroup = DeviceGroup::factory()->create(['name' => 'Template member group']);
        DeviceGroup::factory()->create();
        $matchingGroup->serviceTemplates()->attach($template);

        $response = $this->actingAs($this->admin())
            ->get('/device-groups?serviceTemplates=' . $template->id);

        $response->assertOk();
        $this->assertSame([$matchingGroup->id], $response->viewData('device_groups')->modelKeys());
    }

    public function testAdminCanRediscoverGroup(): void
    {
        $group = DeviceGroup::factory()->create(['name' => 'Core <b>']);
        $members = Device::factory()->count(2)->create(['last_discovered' => '2026-01-01 00:00:00']);
        $other = Device::factory()->create(['last_discovered' => '2026-01-01 00:00:00']);
        $group->devices()->attach($members->pluck('device_id'));

        $this->actingAs($this->admin())
            ->postJson(route('device-groups.rediscover', $group))
            ->assertOk()
            ->assertJson(['message' => 'Devices of group Core &lt;b&gt; will be rediscovered']);

        foreach ($members as $member) {
            $this->assertNull($member->fresh()->last_discovered);
        }
        $this->assertNotNull($other->fresh()->last_discovered);
    }

    public function testUserCannotRediscoverGroup(): void
    {
        $group = DeviceGroup::factory()->create();
        $device = Device::factory()->create(['last_discovered' => '2026-01-01 00:00:00']);
        $group->devices()->attach($device);

        $this->actingAs($this->user())
            ->postJson(route('device-groups.rediscover', $group))
            ->assertForbidden();

        $this->assertNotNull($device->fresh()->last_discovered);
    }

    public function testAdminCanDeleteGroup(): void
    {
        $group = DeviceGroup::factory()->create(['name' => 'Edge']);

        $this->actingAs($this->admin())
            ->deleteJson(route('device-groups.destroy', $group))
            ->assertOk()
            ->assertJson(['message' => 'Device Group Edge deleted']);

        $this->assertNull(DeviceGroup::find($group->id));
    }

    public function testDeleteIsRejectedWhileServiceTemplatesUseGroup(): void
    {
        $group = DeviceGroup::factory()->create();
        $template = ServiceTemplate::factory()->create();
        $group->serviceTemplates()->attach($template);

        $this->actingAs($this->admin())
            ->deleteJson(route('device-groups.destroy', $group))
            ->assertUnprocessable()
            ->assertJsonStructure(['message']);

        $this->assertNotNull(DeviceGroup::find($group->id));
    }

    public function testUserCannotDeleteGroup(): void
    {
        $group = DeviceGroup::factory()->create();

        $this->actingAs($this->user())
            ->deleteJson(route('device-groups.destroy', $group))
            ->assertForbidden();

        $this->assertNotNull(DeviceGroup::find($group->id));
    }

    public function testDynamicGroupWithCidrRuleSyncsMembers(): void
    {
        $in_network = Device::factory()->create(['ip' => '149.217.128.23']);
        $out_network = Device::factory()->create(['ip' => '149.217.129.1']);
        $no_ip = Device::factory()->create(['ip' => null]);

        $this->actingAs($this->admin())
            ->postJson(route('device-groups.store'), [
                'name' => 'cidr-members',
                'type' => 'dynamic',
                'rules' => json_encode(['condition' => 'AND', 'rules' => [
                    ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.0/24'],
                ]]),
            ])
            ->assertRedirect(route('device-groups.index'));

        $group = DeviceGroup::where('name', 'cidr-members')->firstOrFail();
        $this->assertTrue($group->devices()->whereKey($in_network->device_id)->exists());
        $this->assertFalse($group->devices()->whereKey($out_network->device_id)->exists());
        $this->assertFalse($group->devices()->whereKey($no_ip->device_id)->exists());
    }

    public function testDynamicGroupWithNotInCidrRuleSyncsMembers(): void
    {
        $in_network = Device::factory()->create(['ip' => '149.217.128.23']);
        $out_network = Device::factory()->create(['ip' => '149.217.129.1']);
        $no_ip = Device::factory()->create(['ip' => null]);

        $this->actingAs($this->admin())
            ->postJson(route('device-groups.store'), [
                'name' => 'cidr-outside',
                'type' => 'dynamic',
                'rules' => json_encode(['condition' => 'AND', 'rules' => [
                    ['field' => 'devices.ip', 'operator' => 'not_in_cidr', 'value' => '149.217.128.0/24'],
                ]]),
            ])
            ->assertRedirect(route('device-groups.index'));

        $group = DeviceGroup::where('name', 'cidr-outside')->firstOrFail();
        $this->assertFalse($group->devices()->whereKey($in_network->device_id)->exists());
        $this->assertTrue($group->devices()->whereKey($out_network->device_id)->exists());
        $this->assertFalse($group->devices()->whereKey($no_ip->device_id)->exists());
    }

    public function testDynamicGroupWithIpRangeRuleSyncsMembers(): void
    {
        $in_range = Device::factory()->create(['ip' => '149.217.128.23']);
        $out_range = Device::factory()->create(['ip' => '149.217.129.1']);

        $this->actingAs($this->admin())
            ->postJson(route('device-groups.store'), [
                'name' => 'ip-range-members',
                'type' => 'dynamic',
                'rules' => json_encode(['condition' => 'AND', 'rules' => [
                    ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.20-149.217.128.30'],
                ]]),
            ])
            ->assertRedirect(route('device-groups.index'));

        $group = DeviceGroup::where('name', 'ip-range-members')->firstOrFail();
        $this->assertTrue($group->devices()->whereKey($in_range->device_id)->exists());
        $this->assertFalse($group->devices()->whereKey($out_range->device_id)->exists());
    }

    public function testCidrRuleValidationRejectsInvalidNetwork(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('device-groups.store'), [
                'name' => 'bad-cidr',
                'type' => 'dynamic',
                'rules' => json_encode(['condition' => 'AND', 'rules' => [
                    ['condition' => 'OR', 'rules' => [
                        ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.0/33'],
                    ]],
                ]]),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rules');

        $this->assertDatabaseMissing('device_groups', ['name' => 'bad-cidr']);
    }

    public function testCidrRuleValidationRejectsInvalidRange(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('device-groups.store'), [
                'name' => 'bad-range',
                'type' => 'dynamic',
                'rules' => json_encode(['condition' => 'AND', 'rules' => [
                    ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.10-2001:db8::1'],
                ]]),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rules');

        $this->assertDatabaseMissing('device_groups', ['name' => 'bad-range']);
    }

    public function testCidrRuleValidationRejectsUnsupportedField(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('device-groups.store'), [
                'name' => 'cidr-wrong-field',
                'type' => 'dynamic',
                'rules' => json_encode(['condition' => 'AND', 'rules' => [
                    ['field' => 'devices.hostname', 'operator' => 'in_cidr', 'value' => '10.0.0.0/8'],
                ]]),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rules');

        $this->assertDatabaseMissing('device_groups', ['name' => 'cidr-wrong-field']);
    }
}
