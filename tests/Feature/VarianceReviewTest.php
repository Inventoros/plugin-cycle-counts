<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Models\Inventory\StockAuditReview;
use App\Models\User;
use App\Services\ProductLocationStockService;
use App\Services\StockAuditReviewService;
use App\Services\StockAuditService;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * Core asks for a variance review before it books a stock audit of an
 * organization that sends stock adjustments to approval. Approving the count
 * is that review: it is recorded in core, as the approver, under core's rules.
 */
final class VarianceReviewTest extends TestCase
{
    use CountWorld;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(StockAuditReviewService::class) || ! method_exists(StockAuditService::class, 'organizationRequiresReview')) {
            $this->markTestSkipped('This Inventoros does not require a variance review.');
        }

        $this->setUpWorld();
        $this->approvals(['stock_adjustments_enabled' => true]);
        $this->supervisor = $this->worker($this->supervisorPermissions());
    }

    /**
     * @return array<int, string>
     */
    private function supervisorPermissions(): array
    {
        return [Permissions::APPROVE, 'manage_stock_audits', 'view_stock_audits', 'approve_stock_adjustments'];
    }

    private function submitted(int $counted = 64000, ?User $counter = null): CycleCount
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => $counted], $counter);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        return $count->fresh();
    }

    private function assertNothingBooked(CycleCount $count): void
    {
        $this->assertSame(CycleCount::PENDING_APPROVAL, $count->fresh()->status);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, StockAuditReview::count());
        $this->assertSame('in_progress', StockAudit::find($count->stock_audit_id)->status);
    }

    public function test_approving_a_difference_under_or_over_the_threshold_records_the_core_review_and_books_it(): void
    {
        foreach ([500, 50] as $index => $threshold) { // 93 units short each time
            $this->approvals(['stock_adjustments_enabled' => true, 'stock_adjustments_quantity_threshold' => $threshold]);
            $count = $this->submitted((int) $this->nut->fresh()->stock - 93);

            $this->act($this->supervisor, "/p/cycle-counts/actions/counts/{$count->id}/approve", ['note' => 'Seen on the shelf'])
                ->assertOk()->assertJsonPath('adjustments_posted', 1);

            $item = StockAuditItem::where('stock_audit_id', $count->stock_audit_id)->sole();
            $review = StockAuditReview::where('stock_audit_id', $count->stock_audit_id)->sole();
            $this->assertSame('approved', $review->decision);
            $this->assertSame($this->supervisor->id, (int) $review->reviewed_by);
            $this->assertSame($item->count_sequence, $review->count_sequence);
            $this->assertSame('Basic Cycle Counts approval: Seen on the shelf', $review->notes);
            $this->assertSame('approved', $item->review_status);
            $this->assertSame($this->counter->id, (int) $item->counted_by);

            $this->assertSame($index + 1, StockAdjustment::count());
            $this->assertSame(64093 - 93 * ($index + 1), (int) $this->nut->fresh()->stock);
            $this->assertSame('completed', StockAudit::find($count->stock_audit_id)->status);
        }
    }

    public function test_a_count_without_differences_needs_no_review(): void
    {
        $count = $this->submitted(64093);

        $this->approve($count)->assertOk()->assertJsonPath('adjustments_posted', 0);

        $this->assertSame(0, StockAuditReview::count());
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(CycleCount::COMPLETED, $count->fresh()->status);
    }

    public function test_only_the_products_that_differ_are_reviewed(): void
    {
        $count = $this->skuCount([$this->bolt, $this->nut], ['max_recounts' => 0]);
        $a = $this->line($count, $this->bolt, $this->binA);
        $b = $this->line($count, $this->bolt, $this->binB);
        // Ten bolts in the wrong bin: the total is right. Nuts are short.
        $this->countAll($count, [$a->id => 51127, $b->id => 22791, $this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count, $this->supervisor)->assertOk();

        $reviewed = StockAuditItem::whereKey(StockAuditReview::sole()->stock_audit_item_id)->sole();
        $this->assertSame($this->nut->id, $reviewed->product_id);
        $this->assertSame(51127, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(22791, $this->binQuantity($this->bolt, $this->binB));
    }

    public function test_a_second_approval_reviews_and_books_nothing(): void
    {
        $count = $this->submitted();

        $this->approve($count, $this->supervisor)->assertOk();
        $this->approve($count, $this->supervisor)->assertStatus(409);
        $this->approve($count, $this->admin)->assertStatus(409);

        $this->assertSame(1, StockAuditReview::count());
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(64000, (int) $this->nut->fresh()->stock);
    }

    public function test_an_approver_without_a_core_review_permission_is_refused_with_the_reason(): void
    {
        $this->approvals(['stock_adjustments_enabled' => true, 'stock_adjustments_quantity_threshold' => 500]);
        $count = $this->submitted();

        foreach (['view_stock_audits', 'approve_stock_adjustments'] as $missing) {
            $approver = $this->worker(array_values(array_diff($this->supervisorPermissions(), [$missing])));

            $response = $this->approve($count, $approver)->assertForbidden();
            $this->assertStringContainsString('View Stock Audits and Approve Stock Adjustments', $response->json('message'));
        }

        $this->assertNothingBooked($count);
        $this->approve($count, $this->supervisor)->assertOk();
    }

    public function test_an_approver_cannot_approve_a_difference_they_counted(): void
    {
        $both = $this->worker([...$this->supervisorPermissions(), Permissions::COUNT]);
        $count = $this->submitted(64000, $both);

        $response = $this->approve($count, $both)->assertForbidden();
        $this->assertStringContainsString('someone else has to approve', $response->json('message'));
        $this->assertNothingBooked($count);

        $this->approve($count, $this->supervisor)->assertOk();
    }

    public function test_counting_one_bin_of_a_product_is_enough_to_be_its_counter(): void
    {
        $both = $this->worker([...$this->supervisorPermissions(), Permissions::COUNT]);
        $count = $this->skuCount([$this->bolt], ['max_recounts' => 0]);
        $this->enter($both, $count, $this->line($count, $this->bolt, $this->binA), 51130)->assertOk();
        $this->enter($this->counter, $count, $this->line($count, $this->bolt, $this->binB), 22781)->assertOk();
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count, $both)->assertForbidden();
        $this->assertNothingBooked($count);
    }

    public function test_an_admin_who_counted_approves_only_when_the_organization_allows_it(): void
    {
        $count = $this->submitted(64000, $this->admin);

        $this->approvals(['stock_adjustments_enabled' => true, 'admins_can_self_approve' => false]);
        $this->approve($count, $this->admin)->assertForbidden();
        $this->assertNothingBooked($count);

        $this->approvals(['stock_adjustments_enabled' => true, 'admins_can_self_approve' => true]);
        $this->approve($count, $this->admin)->assertOk();
        $this->assertSame(1, StockAuditReview::count());
    }

    public function test_approvals_turned_on_after_the_count_started_are_reviewed_too(): void
    {
        $this->approvals(['stock_adjustments_enabled' => false]);
        $count = $this->submitted();
        $this->approvals(['stock_adjustments_enabled' => true]);

        $this->approve($count)->assertForbidden();
        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(1, StockAuditReview::count());
        $this->assertSame(1, StockAdjustment::count());
    }

    public function test_an_adopted_audit_that_requires_review_is_reviewed_without_the_organization_setting(): void
    {
        $this->approvals(['stock_adjustments_enabled' => false]);
        $this->actingAs($this->admin);
        $audit = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Reviewed audit', 'audit_type' => 'spot', 'product_ids' => [$this->nut->id], 'require_variance_approval' => true,
        ]);
        $count = $this->createCount(['kind' => 'audit', 'stock_audit_id' => $audit->id, 'max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count)->assertForbidden();
        $this->approve($count, $this->supervisor)->assertOk();
        $this->assertSame(1, StockAuditReview::count());
    }

    public function test_a_counter_who_lost_the_warehouse_does_not_block_the_approval(): void
    {
        $count = $this->locationCount($this->binA, ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        foreach ([$this->reviewer, $this->supervisor] as $user) {
            $this->restrictTo($user, $this->main);
        }
        $this->restrictTo($this->counter, $this->annex);

        $this->approve($count, $this->supervisor->fresh())->assertOk();

        $item = StockAuditItem::where('stock_audit_id', $count->stock_audit_id)->where('product_id', $this->nut->id)->sole();
        $this->assertSame($this->reviewer->id, (int) $item->counted_by, 'recorded under whoever submitted it, not under the approver');
    }

    public function test_the_review_is_rolled_back_with_a_refused_approval(): void
    {
        $count = $this->skuCount([$this->bolt], ['max_recounts' => 0]);
        $a = $this->line($count, $this->bolt, $this->binA);
        $b = $this->line($count, $this->bolt, $this->binB);
        $this->countAll($count, [$a->id => 51137, $b->id => 22700]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        DB::transaction(function () {
            $locked = $this->bolt->newQuery()->whereKey($this->bolt->id)->lockForUpdate()->first();
            app(ProductLocationStockService::class)->move($locked, $this->binB->id, $this->binA->id, 22781);
        });

        $this->approve($count, $this->supervisor)->assertStatus(409)->assertJsonPath('error', 'bin_moved');
        $this->assertNothingBooked($count);
    }
}
