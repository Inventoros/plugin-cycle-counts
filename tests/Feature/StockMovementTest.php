<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\Product;
use App\Models\Inventory\ProductLocation;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\User;
use App\Services\LocationStockReconciliationService;
use App\Services\ProductLocationStockService;
use App\Services\StockReservationService;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Support\Permissions;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * Stock keeps moving while a counted count waits for approval. The approval
 * books the difference that was found, on top of what moved since, and the
 * product total and its bins keep agreeing.
 */
final class StockMovementTest extends TestCase
{
    use CountWorld;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->supervisor = $this->worker([Permissions::APPROVE, 'manage_stock_audits', 'view_stock_audits', 'approve_stock_adjustments']);
    }

    /**
     * @param  array<int, int>  $quantities  line id => counted
     */
    private function submitted(CycleCount $count, array $quantities): CycleCount
    {
        $this->countAll($count, $quantities);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        return $count->fresh();
    }

    private function nutCount(int $counted = 64000): CycleCount
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);

        return $this->submitted($count, [$this->line($count, $this->nut)->id => $counted]);
    }

    private function stockMoves(Product $product, ProductLocation $bin, int $quantity): void
    {
        StockAdjustment::adjust(product: $product->fresh(), quantity: $quantity, type: 'manual', reason: 'Moved meanwhile', actor: $this->admin, locationId: $bin->id);
    }

    /**
     * @return array<int, int> the recount adjustments core booked, in order
     */
    private function recounts(): array
    {
        return StockAdjustment::where('type', 'recount')->orderBy('id')->pluck('adjustment_quantity')->map(fn ($q) => (int) $q)->all();
    }

    private function assertBinsAddUp(): void
    {
        $this->assertCount(0, app(LocationStockReconciliationService::class)->discrepancies($this->organization->id), 'bins must add up to the totals');
    }

    private function assertNothingBooked(CycleCount $count): void
    {
        $this->assertSame(CycleCount::PENDING_APPROVAL, $count->fresh()->status);
        $this->assertSame([], $this->recounts());
        $this->assertSame('in_progress', StockAudit::find($count->stock_audit_id)->status);
        $this->assertBinsAddUp();
    }

    public function test_stock_sold_between_count_and_approval_stays_sold(): void
    {
        foreach ([false, true] as $index => $approvals) {
            $this->approvals(['stock_adjustments_enabled' => $approvals]);
            $before = (int) $this->nut->fresh()->stock;
            $count = $this->nutCount($before - 93);
            $this->stockMoves($this->nut, $this->binA, -10);

            $this->approve($count, $this->supervisor)->assertOk()->assertJsonPath('adjustments_posted', 1);

            $this->assertSame($before - 103, (int) $this->nut->fresh()->stock);
            $this->assertSame($before - 103, $this->binQuantity($this->nut, $this->binA));
            $this->assertSame(array_fill(0, $index + 1, -93), $this->recounts());
            $this->assertBinsAddUp();
        }
        // 64093 - 93 - 10, twice.
        $this->assertSame(63887, (int) $this->nut->fresh()->stock);
    }

    public function test_the_reported_case(): void
    {
        $count = $this->nutCount(64000);
        $this->stockMoves($this->nut, $this->binA, -10);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(63990, (int) $this->nut->fresh()->stock);
        $this->assertSame(63990, $this->binQuantity($this->nut, $this->binA));
        $this->assertSame([-93], $this->recounts());
    }

    public function test_stock_received_between_count_and_approval_is_kept(): void
    {
        $count = $this->nutCount(64000);
        $this->stockMoves($this->nut, $this->binA, 500);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(64500, (int) $this->nut->fresh()->stock);
        $this->assertSame(64500, $this->binQuantity($this->nut, $this->binA));
        $this->assertSame([-93], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_a_count_without_differences_books_nothing_when_stock_moved(): void
    {
        foreach ([false, true] as $approvals) {
            $this->approvals(['stock_adjustments_enabled' => $approvals]);
            $count = $this->nutCount((int) $this->nut->fresh()->stock);
            $this->stockMoves($this->nut, $this->binA, -10);

            // Nothing to review, so no review permission is needed either.
            $this->approve($count)->assertOk()->assertJsonPath('adjustments_posted', 0);
        }

        $this->assertSame(64073, (int) $this->nut->fresh()->stock);
        $this->assertSame(64073, $this->binQuantity($this->nut, $this->binA));
        $this->assertSame([], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_several_bins_of_a_product_keep_their_own_movements(): void
    {
        $count = $this->skuCount([$this->bolt], ['max_recounts' => 0]);
        $a = $this->line($count, $this->bolt, $this->binA);
        $b = $this->line($count, $this->bolt, $this->binB);
        $count = $this->submitted($count, [$a->id => 51130, $b->id => 22790]); // -7 and +9
        $this->stockMoves($this->bolt, $this->binA, -100);
        $this->stockMoves($this->bolt, $this->binB, 40);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(51030, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(22830, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(73860, (int) $this->bolt->fresh()->stock);
        $this->assertSame([2], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_stock_moved_from_bin_to_bin_stays_moved(): void
    {
        $count = $this->skuCount([$this->bolt], ['max_recounts' => 0]);
        $a = $this->line($count, $this->bolt, $this->binA);
        $b = $this->line($count, $this->bolt, $this->binB);
        $count = $this->submitted($count, [$a->id => 51130, $b->id => 22781]);
        DB::transaction(function () {
            $locked = $this->bolt->newQuery()->whereKey($this->bolt->id)->lockForUpdate()->first();
            app(ProductLocationStockService::class)->move($locked, $this->binA->id, $this->binB->id, 1000);
        });

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(50130, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(23781, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame([-7], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_movement_in_a_bin_that_was_not_counted_changes_only_that_bin(): void
    {
        $count = $this->locationCount($this->binB, ['max_recounts' => 0]);
        $count = $this->submitted($count, [$this->line($count, $this->bolt)->id => 22700]); // -81
        $this->stockMoves($this->bolt, $this->binA, -137);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(51000, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(22700, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(73700, (int) $this->bolt->fresh()->stock);
        $this->assertSame([-81], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_movement_in_the_counted_bin_of_a_location_count(): void
    {
        $count = $this->locationCount($this->binB, ['max_recounts' => 0]);
        $count = $this->submitted($count, [$this->line($count, $this->bolt)->id => 22700]); // -81
        $this->stockMoves($this->bolt, $this->binB, -50);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(22650, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(73787, (int) $this->bolt->fresh()->stock);
        $this->assertSame([-81], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_movement_of_a_product_without_bins(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [], unbinnedStock: 37, home: $this->annexBin);
        $count = $this->locationCount($this->annexBin, ['max_recounts' => 0]);
        $count = $this->submitted($count, [$this->line($count, $washer)->id => 35]);
        $this->stockMoves($washer, $this->annexBin, -5);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(30, (int) $washer->fresh()->stock);
        $this->assertSame(30, $this->binQuantity($washer, $this->annexBin));
        $this->assertSame([-2], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_without_movement_the_difference_is_booked_as_before(): void
    {
        $count = $this->nutCount(64000);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(64000, (int) $this->nut->fresh()->stock);
        $this->assertSame(64000, $this->binQuantity($this->nut, $this->binA));
        $this->assertSame([-93], $this->recounts());
    }

    public function test_an_approval_that_would_take_the_total_below_zero_is_refused(): void
    {
        foreach ([false, true] as $approvals) {
            $this->approvals(['stock_adjustments_enabled' => $approvals]);
            $count = $this->nutCount((int) $this->nut->fresh()->stock - 93);
            $left = 50;
            $this->stockMoves($this->nut, $this->binA, $left - (int) $this->nut->fresh()->stock);

            $response = $this->approve($count, $this->supervisor)->assertStatus(409)->assertJsonPath('error', 'stock_moved');
            $this->assertStringContainsString('recount', strtolower($response->json('message')));
            $this->assertNothingBooked($count);
            $this->assertSame($left, (int) $this->nut->fresh()->stock);

            $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/cancel")->assertOk();
            $this->stockMoves($this->nut, $this->binA, 1000);
        }
    }

    public function test_an_approval_that_would_take_a_bin_below_zero_is_refused(): void
    {
        // The total could take it (the other bin holds plenty); the bin could not.
        foreach ([fn () => $this->locationCount($this->binB, ['max_recounts' => 0]), fn () => $this->skuCount([$this->bolt], ['max_recounts' => 0])] as $create) {
            $count = $create();
            $line = $this->line($count, $this->bolt, $this->binB);
            $count = $this->submitted($count, [$line->id => $line->expected_quantity - 81]);
            $this->stockMoves($this->bolt, $this->binB, 50 - $this->binQuantity($this->bolt, $this->binB));

            $this->approve($count, $this->supervisor)->assertStatus(409)->assertJsonPath('error', 'bin_moved');
            $this->assertNothingBooked($count);
            $this->assertSame(50, $this->binQuantity($this->bolt, $this->binB));

            $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/cancel")->assertOk();
            $this->stockMoves($this->bolt, $this->binB, 1000);
        }
    }

    public function test_stock_sold_between_creating_the_count_and_counting_is_not_booked_again(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->stockMoves($this->nut, $this->binA, -10);

        // 64083 on record when it is counted, 93 short.
        $count = $this->submitted($count, [$this->line($count, $this->nut)->id => 63990]);
        $this->assertSame(-93, $this->line($count, $this->nut)->variance());
        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(63990, (int) $this->nut->fresh()->stock);
        $this->assertSame(63990, $this->binQuantity($this->nut, $this->binA));
        $this->assertSame([-93], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_a_product_put_into_bins_after_the_count_was_created_is_measured_in_its_bin(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [], unbinnedStock: 37, home: $this->annexBin);
        $count = $this->locationCount($this->annexBin, ['max_recounts' => 0]);
        DB::transaction(function () use ($washer) {
            $locked = $washer->newQuery()->whereKey($washer->id)->lockForUpdate()->first();
            app(ProductLocationStockService::class)->move($locked, $this->annexBin->id, $this->binA->id, 7);
        });

        $count = $this->submitted($count, [$this->line($count, $washer)->id => 28]); // 30 there, 2 short
        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(35, (int) $washer->fresh()->stock);
        $this->assertSame(28, $this->binQuantity($washer, $this->annexBin));
        $this->assertSame(7, $this->binQuantity($washer, $this->binA));
        $this->assertSame([-2], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_a_refused_count_can_be_recounted_and_approved(): void
    {
        $count = $this->nutCount(64000);
        $this->stockMoves($this->nut, $this->binA, -64043); // 50 left on record
        $this->approve($count, $this->supervisor)->assertStatus(409);

        $line = $this->line($count, $this->nut);
        $this->act($this->supervisor, "/p/cycle-counts/actions/counts/{$count->id}/reject", ['note' => 'Recount'])->assertOk();
        $this->act($this->reviewer, "/p/cycle-counts/actions/counts/{$count->id}/lines/{$line->id}/recount")->assertOk();
        $this->enter($this->counter2, $count, $line, 48)->assertOk();
        $this->giveReasons($count);
        $this->submit($count)->assertOk();
        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(48, (int) $this->nut->fresh()->stock);
        $this->assertSame(48, $this->binQuantity($this->nut, $this->binA));
        $this->assertSame([-2], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_a_bin_core_adds_to_a_binned_product_is_not_counted_twice(): void
    {
        // All the stock is in bin A; its home location has no bin row yet.
        $screw = $this->product('SCR-1', 'Screw', [[$this->binA, 5]], home: $this->annexBin);
        $count = $this->skuCount([$screw], ['max_recounts' => 0]);
        $count = $this->submitted($count, [$this->line($count, $screw)->id => 8]);

        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(8, (int) $screw->fresh()->stock);
        $this->assertSame(8, $this->binQuantity($screw, $this->binA));
        $this->assertSame(0, $this->binQuantity($screw, $this->annexBin));
        $this->assertSame([3], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_stock_found_missing_from_a_bin_with_holds_can_be_approved(): void
    {
        if (! class_exists(StockReservationService::class)) {
            $this->markTestSkipped('This Inventoros has no bin holds.');
        }

        $screw = $this->product('SCR-1', 'Screw', [[$this->binA, 5], [$this->binB, 10]]);
        app(StockReservationService::class)->reserve($screw, null, 5, 'shop', 'CART-1', $this->binA->id);
        $count = $this->skuCount([$screw], ['max_recounts' => 0]);
        $count = $this->submitted($count, [$this->line($count, $screw, $this->binA)->id => 3]);

        // Core takes the two units from the free ones in bin B first.
        $this->approve($count, $this->supervisor)->assertOk();

        $this->assertSame(13, (int) $screw->fresh()->stock);
        $this->assertSame(3, $this->binQuantity($screw, $this->binA));
        $this->assertSame(10, $this->binQuantity($screw, $this->binB));
        $this->assertSame([-2], $this->recounts());
        $this->assertBinsAddUp();
    }

    public function test_a_difference_is_not_cut_short_when_stock_is_back_at_its_starting_quantity(): void
    {
        // Without a home location the product stays out of the bins.
        $washer = $this->product('WSH-1', 'Washer', [], unbinnedStock: 10);
        $count = $this->skuCount([$washer], ['max_recounts' => 0]);
        $moves = fn (int $quantity) => StockAdjustment::adjust(product: $washer->fresh(), quantity: $quantity, type: 'manual', reason: 'Moved meanwhile', actor: $this->admin);
        $moves(5);
        $count = $this->submitted($count, [$this->line($count, $washer)->id => 0]); // 15 on record
        $moves(-5);

        $this->approve($count, $this->supervisor)->assertStatus(409)->assertJsonPath('error', 'stock_moved');

        $this->assertNothingBooked($count);
        $this->assertSame(10, (int) $washer->fresh()->stock);
    }

    public function test_a_product_below_zero_without_a_difference_does_not_block_the_count(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [[$this->annexBin, 0]], unbinnedStock: -3);
        $count = $this->skuCount([$washer, $this->nut], ['max_recounts' => 0]);
        $count = $this->submitted($count, [$this->line($count, $this->nut)->id => 64000]);

        $this->approve($count, $this->supervisor)->assertOk()->assertJsonPath('adjustments_posted', 1);

        $this->assertSame(-3, (int) $washer->fresh()->stock);
        $this->assertSame([-93], $this->recounts());
    }
}
