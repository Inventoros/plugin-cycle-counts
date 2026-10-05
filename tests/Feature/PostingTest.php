<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use App\Models\Inventory\ProductLocationStock;
use App\Models\Inventory\StockAdjustment;
use App\Models\Inventory\StockAudit;
use App\Models\Inventory\StockAuditItem;
use App\Services\LocationStockReconciliationService;
use App\Services\ProductLocationStockService;
use App\Exceptions\InvalidStateException;
use App\Services\StockAuditService;
use Illuminate\Support\Facades\DB;
use Inventoros\Plugins\CycleCounts\Models\CountLine;
use Inventoros\Plugins\CycleCounts\Models\CycleCount;
use Inventoros\Plugins\CycleCounts\Tests\Concerns\CountWorld;
use Inventoros\Plugins\CycleCounts\Tests\TestCase;

/**
 * What approval books, and that it books it once, through core only.
 */
final class PostingTest extends TestCase
{
    use CountWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    /**
     * @param  array<int, int>  $quantities  line id => counted
     */
    private function approved(CycleCount $count, array $quantities): CycleCount
    {
        $this->countAll($count, $quantities);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();
        $this->approve($count)->assertOk();

        return $count->fresh();
    }

    public function test_approval_books_core_recount_adjustments_and_moves_each_counted_bin(): void
    {
        $count = $this->skuCount([$this->bolt, $this->nut], ['max_recounts' => 0]);
        $boltA = $this->line($count, $this->bolt, $this->binA);
        $boltB = $this->line($count, $this->bolt, $this->binB);
        $nut = $this->line($count, $this->nut);

        $count = $this->approved($count, [$boltA->id => 51130, $boltB->id => 22790, $nut->id => 64093]);

        // Totals: bolt -7 +9 = +2; nut unchanged.
        $this->assertSame(73920, (int) $this->bolt->fresh()->stock);
        $this->assertSame(64093, (int) $this->nut->fresh()->stock);

        // Bins move by their own differences.
        $this->assertSame(51130, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(22790, $this->binQuantity($this->bolt, $this->binB));
        $this->assertSame(64093, $this->binQuantity($this->nut, $this->binA));

        // One core ledger row per product that differs, booked by the core
        // audit completion and pointing at the audit.
        $row = StockAdjustment::sole();
        $this->assertSame('recount', $row->type);
        $this->assertSame($this->bolt->id, $row->product_id);
        $this->assertSame(2, $row->adjustment_quantity);
        $this->assertSame(73918, $row->quantity_before);
        $this->assertSame(73920, $row->quantity_after);
        $this->assertSame(StockAudit::class, $row->reference_type);
        $this->assertSame($count->stock_audit_id, (int) $row->reference_id);

        $audit = StockAudit::findOrFail($count->stock_audit_id);
        $this->assertSame('completed', $audit->status);
        $this->assertSame(73920, StockAuditItem::where('stock_audit_id', $audit->id)->where('product_id', $this->bolt->id)->value('counted_quantity'));
        $this->assertSame(1, $count->adjustments_posted);
        $this->assertSame(CycleCount::COMPLETED, $count->status);
        $this->assertSame(3, CountLine::where('count_id', $count->id)->where('status', CountLine::POSTED)->count());

        $this->assertBinsAddUp();
    }

    public function test_stock_in_the_wrong_bin_moves_bins_without_a_ledger_row(): void
    {
        $count = $this->skuCount([$this->bolt], ['max_recounts' => 0]);
        $a = $this->line($count, $this->bolt, $this->binA);
        $b = $this->line($count, $this->bolt, $this->binB);

        $this->approved($count, [$a->id => 51127, $b->id => 22791]); // 10 units shelved in B

        $this->assertSame(0, StockAdjustment::count(), 'the total did not change');
        $this->assertSame(73918, (int) $this->bolt->fresh()->stock);
        $this->assertSame(51127, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(22791, $this->binQuantity($this->bolt, $this->binB));
        $this->assertBinsAddUp();
    }

    public function test_a_location_count_leaves_bins_it_did_not_count_alone(): void
    {
        $count = $this->locationCount($this->binB, ['max_recounts' => 0]);

        $this->approved($count, [$this->line($count, $this->bolt)->id => 22700]);

        $this->assertSame(73837, (int) $this->bolt->fresh()->stock, 'other bins are taken as recorded');
        $this->assertSame(51137, $this->binQuantity($this->bolt, $this->binA));
        $this->assertSame(22700, $this->binQuantity($this->bolt, $this->binB));
        $row = StockAdjustment::sole();
        $this->assertSame(-81, $row->adjustment_quantity);
        if ($this->coreBooksAuditBins()) {
            $this->assertSame($this->binB->id, (int) $row->location_id, 'core books a location audit into the audited bin');
        }
        $this->assertBinsAddUp();
    }

    public function test_an_unbinned_product_changes_its_total_only(): void
    {
        $washer = $this->product('WSH-1', 'Washer', [], unbinnedStock: 37, home: $this->annexBin);
        $count = $this->locationCount($this->annexBin, ['max_recounts' => 0]);

        $this->approved($count, [$this->line($count, $washer)->id => 35]);

        $this->assertSame(35, (int) $washer->fresh()->stock);
        $this->assertSame(-2, StockAdjustment::sole()->adjustment_quantity);
        $this->assertLessThanOrEqual(35, (int) ProductLocationStock::where('product_id', $washer->id)->sum('quantity'));
        $this->assertBinsAddUp();
    }

    public function test_approving_twice_books_once(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        $this->approve($count)->assertOk();
        $this->approve($count)->assertStatus(409);
        $this->approve($count, $this->admin)->assertStatus(409);

        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(64000, (int) $this->nut->fresh()->stock);
        $this->assertSame(64000, $this->binQuantity($this->nut, $this->binA));
        $this->assertBinsAddUp();
    }

    public function test_completing_an_open_counts_audit_from_core_is_refused(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        if (! $this->coreHasCompletionFilter()) {
            $this->markTestSkipped('This Inventoros has no stock_audit_completing filter.');
        }

        // The core service (and so the stock audit page and the REST API)
        // asks the plugin first and is refused while the count is open.
        $this->actingAs($this->admin);
        try {
            app(StockAuditService::class)->complete(StockAudit::findOrFail($count->stock_audit_id), $this->admin, allowUncounted: true);
            $this->fail('core completion of an open count should be refused');
        } catch (InvalidStateException $e) {
            $this->assertSame('completion_vetoed', $e->errorCode);
            $this->assertStringContainsString('open cycle count', $e->getMessage());
        }

        $this->assertSame('in_progress', StockAudit::find($count->stock_audit_id)->status);
        $this->assertSame(0, StockAdjustment::count());

        // The plugin's own approval still completes it.
        $this->approve($count)->assertOk();
        $this->assertSame('completed', StockAudit::find($count->stock_audit_id)->status);
        $this->assertSame(64000, (int) $this->nut->fresh()->stock);
        $this->assertBinsAddUp();
    }

    public function test_a_core_audit_removed_elsewhere_closes_the_count_and_books_nothing(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->countAll($count, [$this->line($count, $this->nut)->id => 64000]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        StockAudit::findOrFail($count->stock_audit_id)->delete();

        $this->approve($count)->assertStatus(409);

        $this->assertSame(CycleCount::CLOSED_IN_CORE, $count->fresh()->status);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(64093, (int) $this->nut->fresh()->stock);
    }

    public function test_audits_not_linked_to_an_open_count_complete_as_usual(): void
    {
        $count = $this->skuCount([$this->nut], ['max_recounts' => 0]);
        $this->act($this->manager, "/p/cycle-counts/actions/counts/{$count->id}/cancel")->assertOk();

        $this->actingAs($this->admin);
        $other = app(StockAuditService::class)->create($this->organization->id, $this->admin, [
            'name' => 'Core audit', 'audit_type' => 'spot', 'product_ids' => [$this->nut->id],
        ]);
        app(StockAuditService::class)->start($other, $this->admin);

        $this->assertSame(0, app(StockAuditService::class)->complete($other->fresh(), $this->admin, allowUncounted: true));
        $this->assertSame('completed', $other->fresh()->status);
    }

    public function test_a_bin_emptied_after_counting_refuses_the_approval_and_rolls_everything_back(): void
    {
        $count = $this->skuCount([$this->bolt], ['max_recounts' => 0]);
        $a = $this->line($count, $this->bolt, $this->binA);
        $b = $this->line($count, $this->bolt, $this->binB);
        $this->countAll($count, [$a->id => 51137, $b->id => 22700]);
        $this->giveReasons($count);
        $this->submit($count)->assertOk();

        // Bin B is emptied into bin A after counting.
        DB::transaction(function () {
            $locked = $this->bolt->newQuery()->whereKey($this->bolt->id)->lockForUpdate()->first();
            app(ProductLocationStockService::class)->move($locked, $this->binB->id, $this->binA->id, 22781);
        });

        $this->approve($count)->assertStatus(409)->assertJsonPath('error', 'bin_moved');

        $this->assertSame(CycleCount::PENDING_APPROVAL, $count->fresh()->status);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(73918, (int) $this->bolt->fresh()->stock);
        $this->assertSame('in_progress', StockAudit::find($count->stock_audit_id)->status, 'the core audit completion rolled back too');
        $this->assertNull(StockAuditItem::where('stock_audit_id', $count->stock_audit_id)->value('counted_quantity'));
        $this->assertSame(73918, (int) ProductLocationStock::where('product_id', $this->bolt->id)->sum('quantity'));
    }

    /**
     * Every binned product's bins add up to its recorded stock.
     */
    private function assertBinsAddUp(): void
    {
        $this->assertCount(0, app(LocationStockReconciliationService::class)->discrepancies($this->organization->id), 'bins must add up to the totals');
    }

    private function coreHasCompletionFilter(): bool
    {
        return str_contains((string) file_get_contents((new \ReflectionClass(StockAuditService::class))->getFileName()), 'stock_audit_completing');
    }

    private function coreBooksAuditBins(): bool
    {
        $parameters = (new \ReflectionMethod(StockAdjustment::class, 'adjust'))->getParameters();

        return in_array('syncBins', array_map(fn (\ReflectionParameter $p) => $p->getName(), $parameters), true);
    }
}
