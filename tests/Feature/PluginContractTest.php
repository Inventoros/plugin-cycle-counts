<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\StockAudit;
use App\Services\StockAuditService;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Support\PluginContract;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * The cycle_counts_create_count and cycle_counts_count_results filters other
 * plugins call to run their counts through Basic Cycle Counts (contract 1).
 */
final class PluginContractTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function draftAudit(array $productIds, ?int $locationId = null): StockAudit
    {
        return app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Planned elsewhere',
            'audit_type' => 'cycle',
            'warehouse_location_id' => $locationId,
            'product_ids' => $productIds,
        ]);
    }

    /**
     * @param  array<string, mixed>  $request
     */
    private function create(array $request): mixed
    {
        return apply_filters('cycle_counts_create_count', null, $request + ['organization_id' => $this->organization->id, 'actor_id' => $this->manager->id]);
    }

    public function test_both_filters_are_registered(): void
    {
        $this->assertTrue(has_filter('cycle_counts_create_count'));
        $this->assertTrue(has_filter('cycle_counts_count_results'));
    }

    public function test_a_draft_audit_becomes_a_count_with_the_requested_policy_assignee_and_bins(): void
    {
        $audit = $this->draftAudit([$this->bolt->id, $this->nut->id]);

        $answer = $this->create([
            'stock_audit_id' => $audit->id,
            'location_ids' => [$this->binB->id],
            'blind' => false,
            'tolerance_percent' => 2.5,
            'tolerance_value' => 40,
            'require_second_counter' => false,
            'max_recounts' => 3,
            'assignee_user_id' => $this->counter->id,
            'due_on' => '2026-10-06',
            'name' => 'Aisle A walk',
        ]);

        $this->assertSame(PluginContract::VERSION, $answer['contract']);
        $count = CycleCount::findOrFail($answer['count_id']);
        $this->assertSame($audit->id, $answer['stock_audit_id']);
        $this->assertSame(1, $answer['lines'], 'only the bolt in bin B; the nut has no stock there');
        $this->assertSame([[$this->bolt->id, $this->binB->id, 22781]], CountLine::query()->where('count_id', $count->id)->get()->map(fn ($l) => [$l->product_id, $l->location_id, $l->expected_quantity])->all());
        $this->assertFalse($count->blind);
        $this->assertSame(2.5, (float) $count->tolerance_percent);
        $this->assertSame(40.0, (float) $count->tolerance_value);
        $this->assertFalse($count->require_second_counter);
        $this->assertSame(3, $count->max_recounts);
        $this->assertSame($this->counter->id, $count->assignee_user_id);
        $this->assertSame('2026-10-06', $count->due_on->toDateString());
        $this->assertSame('in_progress', $audit->fresh()->status, 'the core audit is started, so its system quantities are snapshotted');
        $this->assertStringContainsString('/p/cycle-counts/counts/'.$count->id, (string) $answer['url']);
    }

    public function test_without_location_ids_every_bin_of_the_audit_products_is_counted(): void
    {
        $audit = $this->draftAudit([$this->bolt->id]);

        $answer = $this->create(['stock_audit_id' => $audit->id]);

        $this->assertSame(2, $answer['lines']);
    }

    public function test_refusals_come_back_as_codes_and_create_nothing(): void
    {
        $audit = $this->draftAudit([$this->bolt->id]);

        $forbidden = apply_filters('cycle_counts_create_count', null, ['organization_id' => $this->organization->id, 'actor_id' => $this->counter->id, 'stock_audit_id' => $audit->id]);
        $this->assertSame('forbidden', $forbidden['error']);

        $empty = $this->create(['stock_audit_id' => $audit->id, 'location_ids' => [$this->annexBin->id]]);
        $this->assertSame('empty', $empty['error']);

        $foreign = $this->makeOrganization('Elsewhere');
        $stranger = $this->makeUser($foreign, 'admin');
        $wrongOrg = apply_filters('cycle_counts_create_count', null, ['organization_id' => $this->organization->id, 'actor_id' => $stranger->id, 'stock_audit_id' => $audit->id]);
        $this->assertSame('invalid', $wrongOrg['error']);

        $this->assertSame(0, CycleCount::query()->count());
        $this->assertSame('draft', $audit->fresh()->status);

        $this->create(['stock_audit_id' => $audit->id]);
        $twice = $this->create(['stock_audit_id' => $audit->id]);
        $this->assertSame('stock_audit_id', $twice['error'], 'the audit is no longer a draft');
        $this->assertNotEmpty($twice['message']);
        $this->assertSame(1, CycleCount::query()->count());
    }

    public function test_an_answer_from_another_callback_is_passed_through(): void
    {
        $this->assertSame(['mine'], PluginContract::createCount(['mine'], ['organization_id' => 1]));
        $this->assertSame(['mine'], PluginContract::results(['mine'], 1, 2));
        $this->assertNull(PluginContract::createCount(null, 'not an array'));
    }

    public function test_results_are_the_per_bin_lines_once_the_count_is_approved(): void
    {
        $audit = $this->draftAudit([$this->bolt->id, $this->nut->id]);
        $answer = $this->create(['stock_audit_id' => $audit->id, 'max_recounts' => 0, 'tolerance_percent' => 50]);
        $count = CycleCount::findOrFail($answer['count_id']);

        $this->assertNull(apply_filters('cycle_counts_count_results', null, $this->organization->id, $audit->id), 'nothing before completion');

        $boltA = $this->line($count, $this->bolt, $this->binA);
        $this->countAll($count, [$boltA->id => 51130]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();
        $this->approve($count)->assertOk();

        $results = apply_filters('cycle_counts_count_results', null, $this->organization->id, $audit->id);

        $this->assertSame(PluginContract::VERSION, $results['contract']);
        $this->assertSame(CycleCount::COMPLETED, $results['status']);
        $this->assertCount(3, $results['lines']);
        $line = collect($results['lines'])->first(fn ($l) => $l['product_id'] === $this->bolt->id && $l['location_id'] === $this->binA->id);
        $this->assertSame(51137, $line['expected']);
        $this->assertSame(51130, $line['counted']);
        $this->assertSame($this->counter->id, $line['counter_user_id']);
        $this->assertTrue($line['binned']);

        $this->assertNull(apply_filters('cycle_counts_count_results', null, $this->makeOrganization('Other')->id, $audit->id), 'never another organization\'s count');
    }
}
