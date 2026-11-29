<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAuditItem;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * Nothing reaches stock or the core audit before an approver says so, and
 * the approver is a different person with the core permission to complete
 * stock audits.
 */
final class ApprovalTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    private function countedWithDifference(): CycleCount
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);

        return $count->fresh();
    }

    public function test_counting_and_review_book_nothing(): void
    {
        $count = $this->countedWithDifference();
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->assertSame(CycleCount::PENDING_APPROVAL, $count->fresh()->status);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(64093, (int) $this->nut->fresh()->stock);
        $this->assertSame(64093, $this->binQuantity($this->nut, $this->binA));
        $this->assertNull(StockAuditItem::where('stock_audit_id', $count->stock_audit_id)->value('counted_quantity'),
            'counts stay out of the core audit, so completing it from core cannot book them early');
    }

    public function test_every_difference_needs_a_reason_before_submission(): void
    {
        $count = $this->countedWithDifference();

        $this->submit($count)->assertStatus(422)->assertJsonPath('error', 'reasons_missing');
        $this->giveReasons($count);
        $this->submit($count)->assertOk();
    }

    public function test_a_count_still_being_counted_cannot_be_submitted(): void
    {
        $count = $this->skuCount([$this->bolt]);
        $this->enter($this->counter, $count, $this->line($count, $this->bolt, $this->binA), 51137)->assertOk();

        $this->submit($count)->assertStatus(409);
    }

    public function test_only_an_approver_with_core_manage_stock_audits_approves(): void
    {
        $count = $this->countedWithDifference();
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count, $this->reviewer)->assertForbidden();
        $this->approve($count, $this->worker([Permissions::APPROVE]))->assertForbidden();
        $this->approve($count, $this->counter)->assertForbidden();
        $this->assertSame(0, StockAdjustment::count());

        $this->approve($count)->assertOk();
        $this->assertSame(CycleCount::COMPLETED, $count->fresh()->status);
    }

    public function test_the_submitter_cannot_approve_their_own_count(): void
    {
        $both = $this->worker([Permissions::REVIEW, Permissions::APPROVE, 'manage_stock_audits']);
        $count = $this->countedWithDifference();
        $this->giveReasons($count);
        $this->submit($count, $both)->assertOk();

        $this->approve($count, $both)->assertForbidden();
        $this->assertSame(0, StockAdjustment::count());
        $this->approve($count)->assertOk();
    }

    public function test_admins_self_approve_only_when_the_organization_allows_it(): void
    {
        $count = $this->countedWithDifference();
        $this->giveReasons($count);
        $this->submit($count, $this->admin)->assertOk();

        $this->approvals(['admins_can_self_approve' => false]);
        $this->approve($count, $this->admin)->assertForbidden();

        $this->approvals(['admins_can_self_approve' => true]);
        $this->approve($count, $this->admin)->assertOk();
    }

    public function test_core_adjustment_approval_rules_need_approve_stock_adjustments(): void
    {
        $this->approvals(['stock_adjustments_enabled' => true, 'stock_adjustments_quantity_threshold' => 50]);

        $count = $this->countedWithDifference(); // 93 units short: over the core threshold
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count)->assertForbidden();

        $approver = $this->worker([Permissions::APPROVE, 'manage_stock_audits', 'view_stock_audits', 'approve_stock_adjustments']);
        $this->approve($count, $approver)->assertOk();
    }

    public function test_rejection_sends_the_count_back_to_review_and_books_nothing(): void
    {
        $count = $this->countedWithDifference();
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->act($this->approver, "/p/cycle-counts/actions/counts/{$count->id}/reject", ['note' => ''])->assertStatus(422);
        $this->act($this->approver, "/p/cycle-counts/actions/counts/{$count->id}/reject", ['note' => 'Recount aisle A'])->assertOk();

        $count->refresh();
        $this->assertSame(CycleCount::REVIEW, $count->status);
        $this->assertSame('Recount aisle A', $count->decision_note);
        $this->assertSame(0, StockAdjustment::count());

        // Back in review: recount, resubmit, approve.
        $line = $this->line($count, $this->nut);
        $this->act($this->reviewer, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount")->assertOk();
        $this->enter($this->counter2, $count, $line, 64093)->assertOk();
        $this->submit($count)->assertOk();
        $this->approve($count)->assertOk()->assertJsonPath('adjustments_posted', 0);
    }
}
