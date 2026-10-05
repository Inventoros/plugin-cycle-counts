<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use Inventoros\Plugins\CycleCounts\Models\CountEntry;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

final class AccessTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    public function test_guests_are_sent_to_sign_in_and_get_401_from_the_api(): void
    {
        $count = $this->locationCount();

        $this->get('/p/cycle-counts')->assertRedirect('/login');
        $this->get("/p/cycle-counts/counts/{$count->id}/count")->assertRedirect('/login');
        $this->postJson("/p/cycle-counts/actions/counts/{$count->id}/submit")->assertUnauthorized();
        $this->getJson('/api/v1/plugins/cycle-counts/counts')->assertUnauthorized();
    }

    public function test_users_without_a_cycle_count_permission_see_nothing(): void
    {
        $count = $this->locationCount();
        $nobody = $this->worker([]);

        $this->app['auth']->forgetGuards();
        $this->actingAs($nobody)->get('/p/cycle-counts')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($nobody)->get("/p/cycle-counts/counts/{$count->id}/count")->assertForbidden();
        $this->enter($nobody, $count, $this->line($count, $this->nut), 1)->assertForbidden();

        Sanctum::actingAs($nobody, ['*']);
        $this->getJson('/api/v1/plugins/cycle-counts/counts')->assertForbidden();
    }

    public function test_a_token_without_the_count_ability_is_refused(): void
    {
        $this->locationCount();

        $scoped = $this->counter->createToken('scanner', ['view_products'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$scoped)->getJson('/api/v1/plugins/cycle-counts/counts')->assertForbidden();
    }

    public function test_a_token_with_the_count_ability_is_allowed(): void
    {
        $this->locationCount();

        $allowed = $this->counter->createToken('counter', ['cycle-counts.count'])->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$allowed)->getJson('/api/v1/plugins/cycle-counts/counts')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_assignment_decides_who_counts(): void
    {
        $count = $this->locationCount(null, ['assignee_user_id' => $this->counter->id]);
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter2, $count, $line, 1)->assertForbidden();
        $this->enter($this->manager, $count, $this->line($count, $this->bolt), 51137)->assertOk(); // managers may
        $this->enter($this->counter, $count, $line, 64093)->assertOk();
    }

    public function test_team_members_count_team_assignments(): void
    {
        $team = Team::create(['organization_id' => $this->organization->id, 'name' => 'Night shift']);
        $team->members()->attach($this->counter2->id, ['organization_id' => $this->organization->id]);

        $count = $this->locationCount(null, ['assignee_team_id' => $team->id]);

        $this->enter($this->counter, $count, $this->line($count, $this->nut), 1)->assertForbidden();
        $this->enter($this->counter2, $count, $this->line($count, $this->nut), 64093)->assertOk();

        $this->app['auth']->forgetGuards();
        $queue = $this->actingAs($this->counter2)->get('/p/cycle-counts')->viewData('page')['props']['myCounts'];
        $this->assertSame($count->id, $queue[0]['id']);
        $this->assertSame(1, $queue[0]['to_count']);
    }

    public function test_warehouse_access_applies_to_counting_and_review(): void
    {
        $count = $this->locationCount($this->binA);
        $sku = $this->skuCount([$this->nut]);
        $elsewhere = $this->restrictTo($this->worker(['cycle-counts.count', 'cycle-counts.review']), $this->annex);

        $this->app['auth']->forgetGuards();
        $this->actingAs($elsewhere)->get("/p/cycle-counts/counts/{$count->id}/count")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($elsewhere)->get("/p/cycle-counts/counts/{$count->id}")->assertForbidden();
        $this->enter($elsewhere, $count, $this->line($count, $this->nut), 1)->assertForbidden();

        $here = $this->restrictTo($this->worker(['cycle-counts.count']), $this->main);
        $this->enter($here, $count, $this->line($count, $this->nut), 64093)->assertOk();

        // A SKU count spans the organization: unrestricted users only, as
        // for the core audit behind it.
        $this->enter($here, $sku, $this->line($sku, $this->nut), 1)->assertForbidden();
    }

    public function test_another_organization_cannot_see_or_touch_a_count(): void
    {
        $count = $this->locationCount();
        $line = $this->line($count, $this->nut);

        $other = $this->makeOrganization('Other');
        $outsider = $this->worker(['cycle-counts.count', 'cycle-counts.review', 'cycle-counts.approve', 'cycle-counts.manage', 'manage_stock_audits', 'create_stock_audits'], $other);
        $theirAdmin = $this->makeUser($other, 'admin');

        foreach ([$outsider, $theirAdmin] as $user) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($user)->get("/p/cycle-counts/counts/{$count->id}")->assertNotFound();
            $this->app['auth']->forgetGuards();
            $this->actingAs($user)->get("/p/cycle-counts/counts/{$count->id}/count")->assertNotFound();
            $this->enter($user, $count, $line, 1)->assertNotFound();
            $this->act($user, "/p/cycle-counts/actions/counts/{$count->id}/cancel")->assertNotFound();
            $this->act($user, "/p/cycle-counts/actions/counts/{$count->id}/approve")->assertNotFound();

            $this->app['auth']->forgetGuards();
            $queue = $this->actingAs($user)->get('/p/cycle-counts')->viewData('page')['props'];
            $this->assertSame([], $queue['myCounts']);
            $this->assertSame([], $queue['openCounts']);
        }

        Sanctum::actingAs($outsider, ['*']);
        $this->getJson("/api/v1/plugins/cycle-counts/counts/{$count->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/plugins/cycle-counts/counts')->json('data'));

        $this->assertSame(0, CountEntry::count());
    }

    public function test_a_line_from_another_count_is_refused(): void
    {
        $first = $this->locationCount($this->binA);
        $second = $this->locationCount($this->binB);

        $this->enter($this->counter, $first, $this->line($second, $this->bolt), 5)->assertNotFound();
        $this->assertSame(0, CountEntry::count());
    }

    public function test_a_resubmitted_entry_is_a_no_op(): void
    {
        $count = $this->locationCount();
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 64093, 'tap-1')->assertOk()->assertJsonPath('replayed', false);
        $this->enter($this->counter, $count, $line, 64093, 'tap-1')->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame(1, CountEntry::count());
    }

    public function test_two_counters_racing_on_one_line_record_one_count(): void
    {
        $count = $this->locationCount();
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, 64093)->assertOk();
        $this->enter($this->counter2, $count, $line, 64000)->assertStatus(409)->assertJsonPath('error', 'already_counted');

        $line->refresh();
        $this->assertSame(64093, $line->counted_quantity);
        $this->assertSame(CountLine::COUNTED, $line->status);
        $this->assertSame(1, CountEntry::count());
    }

    public function test_the_unique_round_index_backs_up_the_row_locks(): void
    {
        $count = $this->locationCount();
        $line = $this->line($count, $this->nut);
        CountEntry::create(['organization_id' => $this->organization->id, 'line_id' => $line->id, 'user_id' => $this->counter->id, 'round' => 1, 'quantity' => 5, 'client_id' => 'x']);

        $this->expectException(\Illuminate\Database\QueryException::class);
        CountEntry::create(['organization_id' => $this->organization->id, 'line_id' => $line->id, 'user_id' => $this->counter2->id, 'round' => 1, 'quantity' => 6, 'client_id' => 'y']);
    }

    public function test_negative_or_missing_quantities_are_refused(): void
    {
        $count = $this->locationCount();
        $line = $this->line($count, $this->nut);

        $this->enter($this->counter, $count, $line, -1)->assertStatus(422);
        $this->act($this->counter, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/entries", ['client_id' => 'z'])->assertStatus(422);
        $this->assertSame(0, CountEntry::count());
    }
}
