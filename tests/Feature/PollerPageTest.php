<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\PollerCluster;
use App\Models\PollerClusterStat;
use App\Models\PollerGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LibreNMS\Tests\TestCase;
use Spatie\Permission\Models\Permission;

class PollerPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_small_cluster_expands_jobs_by_default_and_hides_unnecessary_filters(): void
    {
        $poller = PollerCluster::factory()->create([
            'poller_name' => 'single-poller.example.com',
            'poller_groups' => '0',
            'last_report' => now(),
        ]);
        PollerClusterStat::factory()->create([
            'parent_poller' => $poller->id,
            'poller_type' => 'poller',
            'workers' => 16,
            'frequency' => 300,
            'worker_seconds' => 1200,
        ]);
        PollerClusterStat::factory()->create([
            'parent_poller' => $poller->id,
            'poller_type' => 'discovery',
            'workers' => 4,
            'frequency' => 21600,
            'worker_seconds' => 600,
        ]);

        $response = $this->actingAs(User::factory()->admin()->create(['enabled' => true]))
            ->get(route('poller.index'))
            ->assertOk()
            ->assertViewHas('default_expanded', true)
            ->assertSee('single-poller.example.com')
            ->assertSee(__('General'))
            ->assertSee('1200 / 4800')
            ->assertSee('discovery')
            ->assertDontSee(__('All Poller Groups'))
            ->assertDontSee(__('Search poller name or node ID...'))
            ->assertDontSee(__('Show All Jobs'));

        $this->assertSame(1, $response->viewData('healthy_count'));
    }

    public function test_large_multi_group_cluster_shows_filters_and_multi_group_node(): void
    {
        $na = PollerGroup::factory()->create(['group_name' => 'NA']);
        $cloud = PollerGroup::factory()->create(['group_name' => 'Cloud']);
        Device::factory()->create(['poller_group' => $na->id]);
        Device::factory()->create(['poller_group' => $cloud->id]);

        $multi = PollerCluster::factory()->create([
            'poller_name' => 'multi-group.example.com',
            'poller_groups' => "$na->id,$cloud->id",
            'last_report' => now(),
        ]);
        PollerCluster::factory()->create([
            'poller_name' => 'na-only.example.com',
            'poller_groups' => (string) $na->id,
            'last_report' => now(),
        ]);
        PollerCluster::factory()->create([
            'poller_name' => 'cloud-only.example.com',
            'poller_groups' => (string) $cloud->id,
            'last_report' => now(),
        ]);

        PollerClusterStat::factory()->create([
            'parent_poller' => $multi->id,
            'poller_type' => 'poller',
            'workers' => 8,
            'frequency' => 300,
            'worker_seconds' => 300,
        ]);
        PollerClusterStat::factory()->create([
            'parent_poller' => $multi->id,
            'poller_type' => 'discovery',
            'workers' => 2,
            'frequency' => 21600,
            'worker_seconds' => 100,
        ]);

        $response = $this->actingAs(User::factory()->admin()->create(['enabled' => true]))
            ->get(route('poller.index'))
            ->assertOk()
            ->assertViewHas('default_expanded', false)
            ->assertSee('NA, Cloud')
            ->assertSee(__('All Nodes'))
            ->assertSee(__('All Poller Groups'))
            ->assertSee(__('Search poller name or node ID...'))
            ->assertSee(__('Show All Jobs'));

        $meta = $response->viewData('cluster_meta');
        $this->assertSame([$na->id, $cloud->id], $meta[$multi->id]['groupIds']);
    }

    public function test_marginally_overloaded_poller_is_marked_warning(): void
    {
        $poller = PollerCluster::factory()->create([
            'poller_name' => 'overloaded.example.com',
            'last_report' => now(),
        ]);
        $stat = PollerClusterStat::factory()->create([
            'parent_poller' => $poller->id,
            'poller_type' => 'poller',
            'workers' => 24,
            'frequency' => 300,
            'worker_seconds' => 7201,
        ]);

        $this->assertSame(7200, $stat->maxSeconds());
        $this->assertSame(100, $stat->utilizationPercent());
        $this->assertTrue($stat->isOverloaded());

        $response = $this->actingAs(User::factory()->admin()->create(['enabled' => true]))
            ->get(route('poller.index'))
            ->assertOk()
            ->assertViewHas('healthy_count', 0);

        $meta = $response->viewData('cluster_meta');
        $this->assertSame('warning', $meta[$poller->id]['rowClass']);
    }

    public function test_stale_poller_delete_button_respects_delete_permission(): void
    {
        PollerCluster::factory()->create([
            'poller_name' => 'stale.example.com',
            'last_report' => now()->subHours(2),
        ]);

        $viewer = User::factory()->create(['enabled' => true]);
        Permission::findOrCreate('poller.view');
        $viewer->givePermissionTo('poller.view');

        $this->actingAs($viewer)
            ->get(route('poller.index'))
            ->assertOk()
            ->assertViewHas('can_delete_any', false)
            ->assertDontSee('delete-cluster-poller');

        $this->actingAs(User::factory()->admin()->create(['enabled' => true]))
            ->get(route('poller.index'))
            ->assertOk()
            ->assertViewHas('can_delete_any', true)
            ->assertSee('delete-cluster-poller');
    }

    public function test_poller_cluster_model_helpers(): void
    {
        LibrenmsConfig::set('distributed_poller_group', '2,3');

        $poller = PollerCluster::factory()->create([
            'poller_groups' => '',
            'last_report' => now(),
        ]);
        $discovery = PollerClusterStat::factory()->create([
            'parent_poller' => $poller->id,
            'poller_type' => 'discovery',
            'workers' => 2,
            'frequency' => 300,
            'worker_seconds' => 100,
        ]);
        $poller->load('stats');

        $this->assertSame([2, 3], $poller->groupIds());
        $this->assertCount(1, $poller->orderedStats());
        $this->assertTrue($poller->orderedStats()->first()?->is($discovery));

        $primary = PollerClusterStat::factory()->create([
            'parent_poller' => $poller->id,
            'poller_type' => 'poller',
            'workers' => 4,
            'frequency' => 300,
            'worker_seconds' => 100,
        ]);
        $poller->load('stats');

        $ordered = $poller->orderedStats();
        $this->assertCount(2, $ordered);
        $this->assertTrue($ordered->first()?->is($primary));
        $this->assertTrue($ordered->last()?->is($discovery));
    }
}
