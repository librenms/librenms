<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Api\V1;

use App\Facades\LibrenmsConfig;
use App\Models\AlertRule;
use App\Models\AlertTemplate;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Tests\DBTestCase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class AlertTemplateApiTest extends DBTestCase
{
    use DatabaseTransactions;

    private const string URI = '/api/v1/alert-templates';

    protected function setUp(): void
    {
        parent::setUp();

        LibrenmsConfig::set('api.v1.enabled', true);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('api-test'));
        foreach (['api.access', ...$permissions] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission));
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    private function listIds(string $query, string $uri = self::URI): array
    {
        return array_column($this->getJson($uri . '?' . $query)->assertOk()->json('data'), 'id');
    }

    public function testShowIsAJsonApiDocument(): void
    {
        $template = AlertTemplate::factory()->create([
            'name' => 'Default',
            'template' => '{{ $alert->title }}',
            'title' => 'Alert',
            'title_rec' => 'Recovered',
        ]);
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(self::URI . '/' . $template->id)
            ->assertOk()
            ->assertJsonPath('data.id', (string) $template->id)
            ->assertJsonPath('data.type', 'alert-templates')
            ->assertJsonPath('data.attributes.name', 'Default')
            ->assertJsonPath('data.attributes.template', '{{ $alert->title }}')
            ->assertJsonPath('data.attributes.title', 'Alert')
            ->assertJsonPath('data.attributes.recoveryTitle', 'Recovered')
            ->assertJsonMissingPath('data.attributes.title_rec')
            ->assertJsonPath('data.links.self', route('api.v1.alert-templates.show', $template->id))
            ->assertJsonPath('data.relationships.alertRules.links.related', route('api.v1.alert-templates.alertRules', $template->id))
            ->assertJsonMissingPath('data.relationships.alertRules.data');
    }

    public function testFilterAndSort(): void
    {
        $b = AlertTemplate::factory()->create(['name' => 'B template']);
        $a = AlertTemplate::factory()->create(['name' => 'A template']);
        Sanctum::actingAs(User::factory()->admin()->create());

        $ids = "filter[id][in]=$a->id,$b->id";
        $this->assertSame([(string) $a->id], $this->listIds("$ids&filter[name]=A%20template"));
        $this->assertSame([(string) $b->id], $this->listIds("$ids&filter[search]=b%20temp"));
        $this->assertSame([(string) $a->id, (string) $b->id], $this->listIds("$ids&sort=name"));
        $this->assertSame([(string) $b->id, (string) $a->id], $this->listIds("$ids&sort=-name"));
        $this->getJson(self::URI . '?sort=title')->assertStatus(400);
        $this->getJson(self::URI . '?filter[template]=x')->assertStatus(400);
    }

    public function testViewPermissionIsRequired(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions([]));

        $this->getJson(self::URI)->assertForbidden();
        $this->getJson(self::URI . '/' . $template->id)->assertForbidden();
    }

    public function testViewPermissionListsEveryTemplate(): void
    {
        $a = AlertTemplate::factory()->create();
        $b = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-template.view']));

        $this->assertEqualsCanonicalizing([(string) $a->id, (string) $b->id], $this->listIds("filter[id][in]=$a->id,$b->id"));
        $this->getJson(self::URI . '/' . $a->id)->assertOk();
    }

    public function testOtherTemplatePermissionsListNothing(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-template.update']));

        $this->assertSame([], $this->listIds("filter[id]=$template->id"));
        $this->getJson(self::URI . '/' . $template->id)->assertForbidden();
    }

    public function testRulesRelationshipOnlyListsAccessibleRules(): void
    {
        $template = AlertTemplate::factory()->create();
        $device = Device::factory()->create();
        $visible = AlertRule::factory()->create();
        $visible->devices()->attach($device->device_id);
        $hidden = AlertRule::factory()->create();
        $other = AlertRule::factory()->create();
        $other->devices()->attach($device->device_id);
        $template->alertRules()->attach([$visible->id, $hidden->id]);

        $user = $this->userWithPermissions(['alert-template.view', 'alert-rule.view']);
        $user->devicesOwned()->attach($device->device_id);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->assertEqualsCanonicalizing([(string) $visible->id, (string) $hidden->id], $this->listIds('', self::URI . "/$template->id/alert-rules"));

        Sanctum::actingAs($user);
        $this->assertSame([(string) $visible->id], $this->listIds('', self::URI . "/$template->id/alert-rules"));
    }

    public function testRulesRelationshipRequiresAccessToTheTemplate(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['alert-rule.viewAll']));

        $this->getJson(self::URI . "/$template->id/alert-rules")->assertForbidden();
    }

    public function testWritesAreNotAllowed(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson(self::URI, [])->assertStatus(405);
        $this->putJson(self::URI . '/' . $template->id, [])->assertStatus(405);
        $this->patchJson(self::URI . '/' . $template->id, [])->assertStatus(405);
        $this->deleteJson(self::URI . '/' . $template->id)->assertStatus(405);

        $this->assertModelExists($template);
    }

    public function testListQueriesDoNotGrowWithTemplates(): void
    {
        $ids = AlertTemplate::factory()->count(5)->create()->pluck('id')->implode(',');
        Sanctum::actingAs(User::factory()->admin()->create());

        $queries = function (int $pageSize) use ($ids): int {
            DB::flushQueryLog();
            $this->getJson(self::URI . "?filter[id][in]=$ids&page[size]=$pageSize")->assertOk();

            return count(DB::getQueryLog());
        };

        DB::enableQueryLog();
        $queries(1); // warm up user and permission caches
        $this->assertSame($queries(1), $queries(5));
    }

    /**
     * The document shape clients rely on. Adding to it is fine, changing or removing anything
     * needs a new API version once v1 is out of beta, see doc/Developing/API-v1.md.
     */
    public function testDocumentShapeIsFrozen(): void
    {
        $template = AlertTemplate::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());

        $data = $this->getJson(self::URI . '/' . $template->id)->assertOk()->json('data');

        $this->assertSame(['id', 'type', 'attributes', 'relationships', 'links'], array_keys($data));
        $this->assertSame(['name', 'template', 'title', 'recoveryTitle'], array_keys($data['attributes']));
        $this->assertSame(['alertRules'], array_keys($data['relationships']));
    }
}
