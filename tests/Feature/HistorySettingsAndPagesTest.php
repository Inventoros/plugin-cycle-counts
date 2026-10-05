<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use Inventoros\Plugins\CycleCounts\Models\Reason;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Support\Settings;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

final class HistorySettingsAndPagesTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_history_per_sku_and_location_with_variance_figures(): void
    {
        foreach ([64093, 64090] as $counted) {
            $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
            $this->countAll($count, [$this->line($count, $this->nut)->id => $counted]);
            $this->giveReasons($count);
            $this->submit($count)->assertOk();
            $this->approve($count)->assertOk();
        }

        $this->app['auth']->forgetGuards();
        $props = $this->actingAs($this->reviewer)->get('/p/cycle-counts/history?product='.$this->nut->id)->assertOk()->viewData('page')['props'];

        $this->assertCount(2, $props['lines']);
        $this->assertSame(-3, $props['lines'][0]['variance'], 'newest first');
        $this->assertSame(2, $props['stats']['counts']);
        $this->assertSame(1, $props['stats']['exact']);
        $this->assertSame(50.0, $props['stats']['accuracy_percent']);
        $this->assertSame(-3, $props['stats']['net_variance']);
        $this->assertSame(1.5, $props['stats']['mean_absolute_variance']);

        $this->app['auth']->forgetGuards();
        $byBin = $this->actingAs($this->reviewer)->get('/p/cycle-counts/history?location='.$this->binB->id)->viewData('page')['props'];
        $this->assertSame([], $byBin['lines']);

        $this->app['auth']->forgetGuards();
        $all = $this->actingAs($this->reviewer)->get('/p/cycle-counts/history')->viewData('page')['props'];
        $this->assertSame($this->nut->id, $all['by_product'][0]['product']['id']);

        // Another organization sees none of it.
        $outsider = $this->worker([Permissions::REVIEW], $this->makeOrganization('Other'));
        $this->app['auth']->forgetGuards();
        $theirs = $this->actingAs($outsider)->get('/p/cycle-counts/history?product='.$this->nut->id)->viewData('page')['props'];
        $this->assertSame([], $theirs['lines']);
        $this->assertSame(0, $theirs['stats']['lines']);
    }

    public function test_settings_reasons_and_teams_are_managed_per_organization(): void
    {
        $this->act($this->reviewer, '/p/cycle-counts/actions/settings', ['tolerance_percent' => 3, 'require_second_counter' => true, 'max_recounts' => 1, 'blind_by_default' => true])->assertForbidden();

        $this->act($this->manager, '/p/cycle-counts/actions/settings', [
            'tolerance_percent' => 2.5, 'tolerance_value' => 100, 'require_second_counter' => false, 'max_recounts' => 2, 'blind_by_default' => false,
        ])->assertOk();
        $this->assertSame(2.5, Settings::for($this->organization->id)->get('tolerance_percent'));
        $this->assertFalse(Settings::for($this->organization->id)->get('blind_by_default'));

        $this->act($this->manager, '/p/cycle-counts/actions/reasons', ['label' => 'Supplier short shipped'])->assertOk();
        $reason = Reason::where('organization_id', $this->organization->id)->where('label', 'Supplier short shipped')->firstOrFail();
        $this->act($this->manager, "/p/cycle-counts/actions/reasons/{$reason->id}", ['label' => 'Supplier short', 'is_active' => false])->assertOk();
        $this->assertFalse($reason->fresh()->is_active);

        $outsider = $this->makeUser($this->makeOrganization('Other'), 'member');
        $this->act($this->manager, '/p/cycle-counts/actions/teams', ['name' => 'Days', 'member_ids' => [$this->counter->id, $outsider->id]])->assertOk();
        $team = Team::where('organization_id', $this->organization->id)->firstOrFail();
        $this->assertSame([$this->counter->id], $team->members()->pluck('users.id')->all(), 'people from other organizations are ignored');

        $other = $this->worker([Permissions::MANAGE, 'create_stock_audits'], $outsider->organization()->first());
        $this->act($other, "/p/cycle-counts/actions/teams/{$team->id}/delete")->assertNotFound();
        $this->act($other, "/p/cycle-counts/actions/reasons/{$reason->id}", ['label' => 'x', 'is_active' => true])->assertNotFound();
    }

    public function test_every_page_renders_for_the_people_it_is_for(): void
    {
        $count = $this->locationCount();

        $pages = [
            ['/p/cycle-counts', $this->counter, 'Queue'],
            ['/p/cycle-counts/new', $this->manager, 'Create'],
            ['/p/cycle-counts/settings', $this->manager, 'Settings'],
            ['/p/cycle-counts/history', $this->reviewer, 'History'],
            ["/p/cycle-counts/counts/{$count->id}", $this->approver, 'Review'],
            ["/p/cycle-counts/counts/{$count->id}/count", $this->counter, 'Count'],
            ["/p/cycle-counts/counts/{$count->id}/sheet", $this->counter, 'Sheet'],
        ];

        foreach ($pages as [$uri, $user, $component]) {
            $this->app['auth']->forgetGuards();
            $page = $this->actingAs($user)->get($uri)->assertOk()->viewData('page');
            $this->assertSame('Plugin::cycle-counts/'.$component, $page['component'], $uri);
        }

        foreach (['/p/cycle-counts/new', '/p/cycle-counts/settings'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->counter)->get($uri)->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->worker([Permissions::MANAGE]))->get('/p/cycle-counts/new')->assertForbidden();
    }

    public function test_the_product_picker_searches_the_organizations_products_only(): void
    {
        $other = $this->makeOrganization('Other');
        $this->product('BOLT-THEIRS', 'Hex bolt theirs', [], organization: $other);

        $this->app['auth']->forgetGuards();
        $found = $this->actingAs($this->manager)->getJson('/p/cycle-counts/actions/products?search=bolt')->assertOk()->json('products');

        $this->assertSame([$this->bolt->id], array_column($found, 'id'));

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->counter)->getJson('/p/cycle-counts/actions/products?search=bolt')->assertForbidden();
    }

    public function test_every_route_lives_in_the_plugin_namespace(): void
    {
        $mine = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains((string) $route->getActionName(), 'Inventoros\Plugins\CycleCounts')
                || str_starts_with((string) $route->getName(), 'plg.cycle-counts.'));

        $this->assertGreaterThan(20, $mine->count());

        foreach ($mine as $route) {
            $this->assertStringStartsWith('plg.cycle-counts.', (string) $route->getName());
            $uri = trim($route->uri(), '/');
            $this->assertTrue(str_starts_with($uri, 'p/cycle-counts') || str_starts_with($uri, 'api/v1/plugins/cycle-counts/'), $uri);
        }
    }
}
