<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\User;
use App\Services\Organizations\OrganizationMembershipService;
use App\Services\StockAuditService;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Models\Recount;
use Inventoros\Plugins\CycleCounts\Models\Team;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * Members who work in the organization through a membership (their home
 * organization is another one) can be given counting work like everyone
 * else; users of other organizations without a membership cannot.
 */
final class OrganizationMembershipTest extends TestCase
{
    use CountWorld;

    private User $guest;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(OrganizationMembershipService::class)) {
            $this->markTestSkipped('This core has no organization memberships.');
        }

        $this->setUpWorld();

        $this->guest = $this->makeUser($this->makeOrganization('Operator'), 'admin');
        app(OrganizationMembershipService::class)->add($this->organization->refresh(), $this->guest, 'admin');
        $this->stranger = $this->makeUser($this->makeOrganization('Globex'), 'admin');
    }

    public function test_a_member_from_another_organization_is_offered_as_a_counter(): void
    {
        $this->app['auth']->forgetGuards();
        $counters = $this->actingAs($this->manager)->get('/p/cycle-counts/new')->assertOk()->viewData('page')['props']['counters'];
        $ids = array_column($counters, 'id');

        $this->assertContains($this->guest->id, $ids);
        $this->assertContains($this->counter->id, $ids);
        $this->assertNotContains($this->stranger->id, $ids);
    }

    public function test_a_count_can_be_assigned_to_a_member_from_another_organization(): void
    {
        $this->act($this->manager, '/p/cycle-counts/actions/counts', [
            'kind' => 'location', 'location_id' => $this->binA->id, 'assignee_user_id' => $this->guest->id,
        ])->assertCreated();
        $count = CycleCount::latest('id')->firstOrFail();
        $this->assertSame($this->guest->id, $count->assignee_user_id);

        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/assign", ['assignee_user_id' => $this->stranger->id])->assertStatus(422);
        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/assign", ['assignee_user_id' => $this->counter->id])->assertOk();
        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/assign", ['assignee_user_id' => $this->guest->id])->assertOk();
        $this->assertSame($this->guest->id, $count->fresh()->assignee_user_id);
    }

    public function test_a_member_from_another_organization_can_join_a_team(): void
    {
        $this->act($this->manager, '/p/cycle-counts/actions/teams', ['name' => 'Days', 'member_ids' => [$this->counter->id, $this->guest->id, $this->stranger->id]])->assertOk();

        $team = Team::where('organization_id', $this->organization->id)->firstOrFail();
        $members = $team->members()->pluck('users.id')->sort()->values()->all();
        $this->assertSame([$this->counter->id, $this->guest->id], $members);
    }

    public function test_a_recount_can_be_given_to_a_member_from_another_organization(): void
    {
        $count = $this->skuCount([$this->nut]);
        $line = $this->line($count, $this->nut);
        $this->enter($this->counter, $count, $line, 64093)->assertOk();

        $uri = "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount";
        $this->act($this->reviewer, $uri, ['assigned_to' => $this->stranger->id])->assertStatus(422);
        $this->act($this->reviewer, $uri, ['assigned_to' => $this->guest->id])->assertOk();

        $this->assertSame($this->guest->id, Recount::sole()->assigned_to);
    }

    public function test_another_plugin_can_create_a_count_acting_as_a_member_from_another_organization(): void
    {
        $audit = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Planned elsewhere',
            'audit_type' => 'cycle',
            'product_ids' => [$this->bolt->id],
        ]);

        $refused = apply_filters('cycle_counts_create_count', null, ['organization_id' => $this->organization->id, 'actor_id' => $this->stranger->id, 'stock_audit_id' => $audit->id]);
        $this->assertSame('invalid', $refused['error']);

        $answer = apply_filters('cycle_counts_create_count', null, ['organization_id' => $this->organization->id, 'actor_id' => $this->guest->id, 'stock_audit_id' => $audit->id]);

        $this->assertArrayNotHasKey('error', $answer, (string) ($answer['message'] ?? ''));
        $count = CycleCount::findOrFail($answer['count_id']);
        $this->assertSame($this->organization->id, $count->organization_id);
    }
}
